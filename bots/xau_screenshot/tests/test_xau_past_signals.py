"""Stage 2 — Historical Signal Markers (approved 2026-10-10). Offline: synthetic 15m/1m history behind a fake
read-only endpoint; markers come from the Stage 1 replay only."""
import hashlib
import json
import time
from datetime import timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.backtest.history import validate
from bots.xau_screenshot.backtest.replay import replay
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import MAP_HEIGHT, MAP_WIDTH, CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.inspector import History, HistoryCache, past_signals
from bots.xau_screenshot.coach.market_map import candle_anchor, candle_box
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries

from test_xau_candle_inspector import Endpoint, history_at, market

MAP_W, MAP_H = MAP_WIDTH, MAP_HEIGHT  # the cockpit map canvas the markers are drawn on


@pytest.fixture(scope="module")
def world():
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)
    h = history_at(endpoint, now)
    return endpoint, h, now


def chart_ctx(h, now):
    """The live coach's view at `now`: its 299 completed candles + the forming bar (what the map is drawn from)."""
    series = CandleSeries(list(h.completed[-299:]), Candle(h.forming.opened_at, *(h.forming.open,) * 4))
    return build_context(series, now + timedelta(seconds=20))


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.destroy()


def window(root, world, tmp_path, log=None):
    endpoint, h, now = world
    win = CoachWindow(root, DesktopBridge())
    win.history_cache = HistoryCache(fetch=lambda t: h, clock=lambda: now)
    win.signals_log_path = log or tmp_path / "none.jsonl"
    ctx = chart_ctx(h, now)
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    return win


def wait_for(root, win, timeout=10):
    end = time.monotonic() + timeout
    while time.monotonic() < end:
        root.update()
        if win._signals is not None and win._signals_pending is None:
            return
        time.sleep(0.02)
    raise AssertionError("past signals did not load")


def drawn(win):
    c = win.map_canvas
    return {int(next(t for t in c.gettags(i) if t.startswith("past_signal:")).split(":")[1]):
            next(t for t in c.gettags(i) if t in ("past_buy", "past_sell", "past_differs", "past_wait"))
            for i in c.find_withtag("past_signal")}


# --- logic ---------------------------------------------------------------------------------------------------------------------


def test_markers_are_the_replayed_signals_and_never_wait(world):
    endpoint, h, now = world
    ctx = chart_ctx(h, now)
    candles = ctx.series.completed[-40:]
    sig = past_signals(h, candles)
    v, all_candles, _ = validate(endpoint.rows["15"], endpoint.rows["1"])
    expected = {p.candle.opened_at: p.signal.value for p in replay(all_candles, v.valid)
                if p.candle.opened_at in {c.opened_at for c in candles} and p.signal is not None}
    assert sig.replayed == len(candles) and not sig.unavailable and sig.for_last == candles[-1].opened_at
    assert {t: m.replay for t, m in sig.markers.items()} == {t: s for t, s in expected.items() if s != "WAIT"}
    assert sig.count("BUY") > 0 and all(m.replay != "WAIT" for m in sig.markers.values())


def test_no_markers_from_missing_broken_or_different_history(world):
    endpoint, h, now = world
    candles = chart_ctx(h, now).series.completed[-40:]
    holed = History(h.fetched_at, tuple(c for c in h.completed if c.opened_at != candles[5].opened_at),
                    h.forming, h.bad, h.gaps)
    sig = past_signals(holed, candles)
    reasons = dict(sig.unavailable)
    assert reasons[candles[5].opened_at] == "not in the requested history"
    assert all("gap" in reasons[c.opened_at] for c in candles[6:])  # their 299-candle windows contain the hole
    assert not any(t in sig.markers for t in reasons)
    changed = list(candles)
    c = changed[10]
    changed[10] = Candle(c.opened_at, c.open, c.high + Decimal("0.01"), c.low, c.close)
    differ = past_signals(h, changed)
    assert dict(differ.unavailable)[c.opened_at] == "the history candle differs from the chart's candle"
    assert c.opened_at not in differ.markers


def test_no_look_ahead_in_markers(world):
    endpoint, h, now = world
    candles = chart_ctx(h, now).series.completed[-40:]
    full = past_signals(h, candles)
    cut = candles[25].opened_at
    later = tuple(Candle(c.opened_at, Decimal(5000), Decimal(5001), Decimal(4999), Decimal(5000))
                  if c.opened_at > candles[26].opened_at else c for c in h.completed)
    altered = past_signals(History(h.fetched_at, later, h.forming, h.bad, h.gaps), candles[:26])
    assert {t: m.replay for t, m in altered.markers.items() if t <= cut} == \
           {t: m.replay for t, m in full.markers.items() if t <= cut}


def test_discrepancy_with_the_live_log_is_marked(world, tmp_path):
    endpoint, h, now = world
    candles = chart_ctx(h, now).series.completed[-40:]
    base = past_signals(h, candles)
    buy_at = next(t for t, m in base.markers.items() if m.replay == "BUY")
    wait_at = next(c.opened_at for c in candles if c.opened_at not in base.markers)
    log = tmp_path / "a.jsonl"
    log.write_text("\n".join(json.dumps({"candle": t.isoformat(), "decision": d})
                             for t, d in ((buy_at, "WAIT"), (wait_at, "SELL"), (candles[-1].opened_at, "x"))) + "\nbad\n",
                   encoding="utf-8")
    before = log.read_bytes()
    sig = past_signals(h, candles, log)
    assert sig.markers[buy_at].differs and sig.markers[buy_at].live == "WAIT"
    assert sig.markers[wait_at].replay == "WAIT" and sig.markers[wait_at].differs  # shown only because it differs
    assert sig.discrepancies >= 2 and log.read_bytes() == before


def test_history_cache_is_one_request_per_15_minute_candle(world):
    endpoint, h, now = world
    calls, clock = [], {"t": now}
    cache = HistoryCache(fetch=lambda t: calls.append(t) or h, clock=lambda: clock["t"])
    cache.get(); clock["t"] = now + timedelta(minutes=5); cache.get()
    assert len(calls) == 1
    clock["t"] = now + timedelta(minutes=9)  # a newer candle has closed (now is 7 minutes into its bar)
    cache.get()
    assert len(calls) == 2


# --- window ---------------------------------------------------------------------------------------------------------------------


def test_hidden_by_default(root, world, tmp_path):
    win = window(root, world, tmp_path)
    root.update()
    assert win.show_signals.get() is False and not win.map_canvas.find_withtag("past_signal")
    assert win.signals_toggle.cget("text") == "Show past signals" and win.signals_status.cget("text") == ""


def test_toggle_shows_and_hides_without_touching_the_chart(root, world, tmp_path):
    win = window(root, world, tmp_path)
    c = win.map_canvas
    chart_items = [(c.type(i), tuple(c.coords(i)), c.gettags(i)) for i in c.find_all()]
    win.signals_toggle.invoke()
    assert win.signals_status.cget("text") == "loading past signals…"
    wait_for(root, win)
    marks = drawn(win)
    assert marks and set(marks.values()) <= {"past_buy", "past_sell", "past_differs"}
    assert win.signals_status.cget("text").endswith("SELL replayed in 40 candles")
    others = [(c.type(i), tuple(c.coords(i)), c.gettags(i)) for i in c.find_all() if "past_signal" not in c.gettags(i)]
    assert others == chart_items  # candles, EMA, swings, levels, live marker untouched
    win.signals_toggle.invoke()
    assert not c.find_withtag("past_signal") and win.signals_status.cget("text") == ""
    assert [(c.type(i), tuple(c.coords(i)), c.gettags(i)) for i in c.find_all()] == chart_items


def test_markers_sit_on_their_candles(root, world, tmp_path):
    endpoint, h, now = world
    win = window(root, world, tmp_path)
    win.signals_toggle.invoke()
    wait_for(root, win)
    index = {c.opened_at: i for i, c in enumerate(win._chart.candles)}
    for t, m in win._signals.markers.items():
        i = index[t]
        items = win.map_canvas.find_withtag(f"past_signal:{i}")
        assert items
        cx, y_high, y_low, top, bottom = candle_anchor(win._chart, MAP_W, MAP_H, i)
        x0, _, x1, _ = candle_box(win._chart, MAP_W, MAP_H, i)
        for item in items:
            xs = win.map_canvas.coords(item)[0::2]
            assert all(x0 <= x <= x1 for x in xs)
            ys = win.map_canvas.coords(item)[1::2]
            assert all(top <= y <= bottom for y in ys)
        if m.replay == "BUY":
            poly = next(i_ for i_ in items if "past_buy" in win.map_canvas.gettags(i_))
            assert min(win.map_canvas.coords(poly)[1::2]) > y_low  # below the candle
        elif m.replay == "SELL":
            poly = next(i_ for i_ in items if "past_sell" in win.map_canvas.gettags(i_))
            assert max(win.map_canvas.coords(poly)[1::2]) < y_high  # above the candle


def test_clicking_a_marker_opens_the_inspector_for_its_candle(root, world, tmp_path):
    win = window(root, world, tmp_path)
    shown = []

    class Fake:
        def __init__(self, r):
            self.top = type("T", (), {"winfo_exists": lambda s: True})()

        def show_candle(self, candle, wait=False, history=None):
            shown.append(candle)

    win.go_to = lambda opened_at, history=None, wait=False: shown.append(opened_at)
    win.signals_toggle.invoke()
    wait_for(root, win)
    i, _ = next(iter(drawn(win).items()))
    item = win.map_canvas.find_withtag(f"past_signal:{i}")[0]
    xs = win.map_canvas.coords(item)[0::2]
    win._on_map_click(type("E", (), {"x": sum(xs) / len(xs), "y": 50})())
    assert shown[-1] == win._chart.candles[i].opened_at  # the marker's candle opens in history mode
    assert win.map_canvas.find_withtag("past_signal")  # clicking does not remove the markers


def test_live_update_keeps_markers_and_live_decision(root, world, tmp_path):
    endpoint, h, now = world
    win = window(root, world, tmp_path)
    win.signals_toggle.invoke()
    wait_for(root, win)
    before = drawn(win)
    decision, header, live = win.decision.cget("text"), win.header.cget("text"), win.live_line.cget("text")
    ctx = chart_ctx(h, now)
    win.handle("live", live_note(ctx, ctx, now + timedelta(minutes=1)))
    assert drawn(win) == before and win.map_canvas.find_withtag("level:live")
    assert (win.decision.cget("text"), win.header.cget("text")) == (decision, header)


def test_new_candle_never_shows_stale_markers(root, world, tmp_path):
    endpoint, h, now = world
    win = window(root, world, tmp_path)
    win.signals_toggle.invoke()
    wait_for(root, win)
    old_for = win._signals.for_last
    later = now + BAR
    h2 = history_at(endpoint, later)
    win.history_cache = HistoryCache(fetch=lambda t: h2, clock=lambda: later)
    ctx2 = chart_ctx(h2, later)
    win.handle("candle", build_view(ctx2, rule_question(ctx2)))
    assert not win.map_canvas.find_withtag("past_signal")  # hidden until recomputed for the new chart
    assert win.signals_status.cget("text") == "loading past signals…"
    wait_for(root, win)
    assert win._signals.for_last == ctx2.series.completed[-1].opened_at != old_for and drawn(win)


def test_failure_is_reported_not_guessed(root, world, tmp_path):
    win = window(root, world, tmp_path)

    def broken():
        raise OSError("network down")

    win.history_cache = type("C", (), {"get": staticmethod(broken)})()
    win.signals_toggle.invoke()
    end = time.monotonic() + 5
    while time.monotonic() < end and win._signals_pending is not None:
        root.update()
        time.sleep(0.02)
    assert win.signals_status.cget("text") == "past signals unavailable: network down"
    assert not win.map_canvas.find_withtag("past_signal")


def test_ui_stays_responsive_while_reconstructing(root, world, tmp_path):
    endpoint, h, now = world
    import threading

    gate = threading.Event()

    def slow(t):
        gate.wait(5)
        return h

    win = window(root, world, tmp_path)
    win.history_cache = HistoryCache(fetch=slow, clock=lambda: now)
    start = time.monotonic()
    win.signals_toggle.invoke()
    assert time.monotonic() - start < 0.5  # the click returns at once; the request runs off the Tk thread
    root.update()
    assert win.signals_status.cget("text") == "loading past signals…" and win._signals is None
    gate.set()
    wait_for(root, win)
    assert drawn(win)


def _coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(folder.glob("*")) if p.is_file()} \
        if folder.exists() else {}


def test_toggle_changes_no_live_state_or_log(root, world, tmp_path):
    endpoint, h, now = world
    log = tmp_path / "a.jsonl"
    log.write_text(json.dumps({"candle": h.completed[-3].opened_at.isoformat(), "decision": "WAIT"}) + "\n",
                   encoding="utf-8")
    win = window(root, world, tmp_path, log)
    win.handle("await_answer", None)
    root.update_idletasks()
    state = (win.decision.cget("text"), win.question.cget("text"), [b.cget("state") for b in win.rule_buttons],
             win.live_line.cget("text"), root.winfo_reqheight())
    files, log_bytes = _coach_files(), log.read_bytes()
    win.signals_toggle.invoke()
    wait_for(root, win)
    win.signals_toggle.invoke()
    root.update_idletasks()
    assert (win.decision.cget("text"), win.question.cget("text"), [b.cget("state") for b in win.rule_buttons],
            win.live_line.cget("text"), root.winfo_reqheight()) == state
    assert state[-1] <= 900 and _coach_files() == files and log.read_bytes() == log_bytes
    assert win.bridge._answers.empty() and win.bridge._decisions.empty()
