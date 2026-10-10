"""Historical Candle Inspector — Stage 1 (approved 2026-10-10). Offline, deterministic: history comes from a fake
read-only endpoint over synthetic 15m/1m candles that aggregate exactly."""
import hashlib
import json
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.backtest.history import validate
from bots.xau_screenshot.backtest.replay import WINDOW, evaluate_window, replay
from bots.xau_screenshot.backtest.simulate import BASELINE, simulate_trade
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.inspector import (
    EXACT,
    HISTORY_BARS,
    UNAVAILABLE,
    History,
    fetch_history,
    inspect,
    live_records,
    reconstruct,
    rule_lines,
    simulate_outcome,
)
from bots.xau_screenshot.coach.inspector_view import AMBIGUITY, BANNER, CandleInspector
from bots.xau_screenshot.coach.market_map import VISIBLE_CANDLES, candle_box, candle_index_at
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries, parse_candles, split_forming
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics
from bots.xau_screenshot.models import Signal

from test_xau_backtest import synthetic_rows
from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

MAP_W, MAP_H = 440, 575


class Endpoint:
    """Fake public candle endpoint: rows whose open time is in [from, to] (like the real one), counts requests."""

    def __init__(self, rows15, rows1):
        self.rows = {"15": rows15, "1": rows1}
        self.calls = []

    def __call__(self, resolution, start, end):
        self.calls.append((resolution, start, end))
        lo, hi = start.timestamp() * 1000, end.timestamp() * 1000
        data = [r for r in self.rows[resolution] if lo <= r["time"] <= hi]
        return {"s": "ok", "data": data} if data else {"s": "no_data"}


def market(seed=3, drift=2, n15=380):
    rows15, rows1 = synthetic_rows(n15=n15, seed=seed, drift=drift)
    first = datetime.fromtimestamp(rows15[0]["time"] / 1000, CHART_TZ)
    return Endpoint(rows15, rows1), first


def history_at(endpoint, now):
    return fetch_history(now=now, get=endpoint)


@pytest.fixture(scope="module")
def buy_world():
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)  # inside candle 372; candles up to 371 completed
    h = history_at(endpoint, now)
    return endpoint, h


def first_with(h, signal):
    for c in h.completed[-VISIBLE_CANDLES:]:
        d = reconstruct(h, c)
        if d.status == EXACT and d.signal is signal:
            return c, d
    raise AssertionError(f"no {signal} in the synthetic window")


# --- history request ------------------------------------------------------------------------------------------------------


def test_history_is_one_read_only_340_candle_request(buy_world):
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)
    h = history_at(endpoint, now)
    assert endpoint.calls == [("15", now - BAR * HISTORY_BARS, now)]
    assert len(h.completed) == HISTORY_BARS - 1 and h.forming.opened_at == h.completed[-1].closes_at
    assert all(c.closes_at <= now for c in h.completed) and not h.gaps and not h.bad


# --- replayed decision: parity with the engine, no look-ahead -----------------------------------------------------------


def test_decision_equals_the_engine_on_the_same_history(buy_world):
    _, h = buy_world
    rows15 = buy_world[0].rows["15"]
    v, candles, _ = validate(rows15, buy_world[0].rows["1"])
    points = {p.candle.opened_at: p for p in replay(candles, v.valid)}
    for c in h.completed[-VISIBLE_CANDLES:-1]:
        d = reconstruct(h, c)
        assert d.status == EXACT
        assert d.signal is points[c.opened_at].signal  # the backtest replay on the full history
        i = h.completed.index(c)
        window = list(h.completed[i - WINDOW + 1: i + 1])
        evaluation, _ = evaluate_window(window, h.completed[i + 1].open)
        assert d.ctx.evaluation == evaluation
        live = build_diagnostics(CandleSeries(window, Candle(c.closes_at, *(h.completed[i + 1].open,) * 4)),
                                 c.closes_at + timedelta(seconds=20))
        assert d.ctx.evaluation == live.evaluation  # the live coach's own pipeline


def test_latest_completed_candle_uses_the_forming_open(buy_world):
    _, h = buy_world
    d = reconstruct(h, h.completed[-1])
    assert d.status == EXACT and d.next_open == h.forming.open


def test_no_future_information(buy_world):
    endpoint, h = buy_world
    target = h.completed[-20]
    before = reconstruct(h, target)
    i = h.completed.index(target)
    nxt = h.completed[i + 1]
    altered = tuple(h.completed[: i + 1]) + (Candle(nxt.opened_at, nxt.open, Decimal(9999), Decimal(1), Decimal(5000)),) \
        + tuple(Candle(c.opened_at, Decimal(5000), Decimal(5001), Decimal(4999), Decimal(5000)) for c in h.completed[i + 2:])
    after = reconstruct(History(h.fetched_at, altered, h.forming, h.bad, h.gaps), target)
    assert after.ctx.evaluation == before.ctx.evaluation and after.window_start == before.window_start


def test_swing_confirmation_needs_two_later_candles(buy_world):
    _, h = buy_world
    i = len(h.completed) - 10
    base = list(h.completed[i - WINDOW + 1: i + 1])
    spike = base[-1]
    # a candle whose high towers over its neighbours is still not a swing at its own close (needs 2 later candles)
    towering = Candle(spike.opened_at, spike.open, spike.high + 50, spike.low, spike.close)
    window = base[:-1] + [towering]
    ctx = build_context(CandleSeries(window, Candle(towering.closes_at, *(h.completed[i + 1].open,) * 4)),
                        towering.closes_at + timedelta(seconds=20))
    assert all(s.candle.opened_at != towering.opened_at for s in ctx.diagnostics.last_highs)


def test_insufficient_or_broken_history_is_unavailable(buy_world):
    endpoint, h = buy_world
    early = h.completed[WINDOW - 3]
    d = reconstruct(h, early)
    assert d.status == UNAVAILABLE and d.reason == f"only {WINDOW - 2} of the {WINDOW} candles the live engine sees are available"
    target = h.completed[-5]
    holed = tuple(c for c in h.completed if c.opened_at != h.completed[-50].opened_at)
    assert "gap" in reconstruct(History(h.fetched_at, holed, h.forming, h.bad, h.gaps), target).reason
    bad = reconstruct(History(h.fetched_at, h.completed, h.forming, frozenset({h.completed[-30].opened_at}), ()), target)
    assert bad.status == UNAVAILABLE and "failed validation" in bad.reason
    last = reconstruct(History(h.fetched_at, h.completed, None, h.bad, h.gaps), h.completed[-1])
    assert last.status == UNAVAILABLE and last.reason == "the next candle's open is not available"
    outside = Candle(h.completed[0].opened_at - BAR, Decimal(1), Decimal(1), Decimal(1), Decimal(1))
    assert reconstruct(h, outside).reason == "the candle is not in the requested history"


def test_rule_lines_are_the_cockpit_rows_and_engine_reasons(buy_world):
    _, h = buy_world
    for c in h.completed[-VISIBLE_CANDLES:]:
        d = reconstruct(h, c)
        view = build_view(d.ctx, None)
        lines = rule_lines(d.ctx)
        assert [(r.number, r.ok) for r in lines] == [(r.number, r.ok) for r in view.rules]
        assert all(bool(r.reason) == (r.ok is False) for r in lines)


# --- outcome: existing simulator, verified minutes only ----------------------------------------------------------------------


def test_buy_outcome_is_the_existing_simulator(buy_world):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.BUY)
    out = simulate_outcome(h, d, get=endpoint)
    assert out.status == "completed" and out.baseline.side == "BUY" and out.baseline.resolved
    assert out.baseline.entry == d.next_open and out.baseline.entry_at == c.closes_at
    rows15, rows1 = endpoint.rows["15"], endpoint.rows["1"]
    v, candles, minutes = validate(rows15, rows1, as_of=h.fetched_at)
    points = replay(candles, v.valid)
    emas = {p.candle.opened_at: p.completed_ema for p in points if p.signal is not None}
    expected = simulate_trade("BUY", c.closes_at, d.next_open, {t: b for t, b in minutes.items() if t >= c.closes_at},
                              lambda t: emas.get(t.replace(minute=t.minute - t.minute % 15) - BAR),
                              max(t for t in minutes), BASELINE, c.opened_at)
    assert (out.baseline.outcome, out.baseline.gross_pips, out.baseline.exit_at, out.baseline.fills) == \
           (expected.outcome, expected.gross_pips, expected.exit_at, expected.fills)
    assert out.pessimistic is not None and out.pessimistic.side == "BUY"


def test_sell_outcome_and_symmetry():
    endpoint, first = market(7, -3)
    h = history_at(endpoint, first + BAR * 372 + timedelta(minutes=7))
    c, d = first_with(h, Signal.SELL)
    out = simulate_outcome(h, d, get=endpoint)
    assert out.baseline.side == "SELL" and out.baseline.fills[0].kind == "entry"


def test_wait_has_no_outcome_and_no_1m_request(buy_world):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.WAIT)
    before = len(endpoint.calls)
    assert simulate_outcome(h, d, get=endpoint) is None and len(endpoint.calls) == before


def test_unverified_minutes_are_never_used(buy_world):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.BUY)
    full = simulate_outcome(h, d, get=endpoint).baseline
    assert full.exit_at - c.closes_at > BAR * 3
    corrupt_at = int((c.closes_at + BAR * 2 + timedelta(minutes=4)).timestamp() * 1000)  # before the exit
    # +50 so the corrupted minute changes its 15-minute aggregate (parity only sees errors that change OHLC)
    rows1 = [dict(r, high=str(Decimal(r["high"]) + 50)) if r["time"] == corrupt_at else r for r in endpoint.rows["1"]]
    out = simulate_outcome(h, d, get=Endpoint(endpoint.rows["15"], rows1))
    assert out.status == "unavailable" and out.baseline.outcome == "data gap during the trade"
    assert out.baseline.exit_at == c.closes_at + BAR * 2  # stopped where the unverified 15-minute candle begins
    assert "1 mismatched" in out.checks[1] and "no result" in out.note
    entry_ms = int(c.closes_at.timestamp() * 1000)
    entry_bad = [dict(r, high=str(Decimal(r["high"]) + 50)) if r["time"] == entry_ms else r for r in endpoint.rows["1"]]
    none = simulate_outcome(h, d, get=Endpoint(endpoint.rows["15"], entry_bad))
    assert none.status == "unavailable" and none.baseline is None


def test_failed_minute_request_is_reported(buy_world):
    _, h = buy_world
    c, d = first_with(h, Signal.BUY)

    def down(*a):
        raise OSError("offline")

    out = simulate_outcome(h, d, get=down)
    assert out.status == "unavailable" and "could not be fetched" in out.note and out.baseline is None


def test_still_open_trade_is_not_given_a_result(buy_world):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.BUY)
    later = History(c.closes_at + timedelta(minutes=40), h.completed, h.forming, h.bad, h.gaps)
    out = simulate_outcome(later, d, get=endpoint)  # two verified 15-minute candles; the trade runs until 17:13
    assert out.status == "open" and not out.baseline.resolved and "the result is not known yet" in out.note
    assert out.verified_until == c.closes_at + BAR * 2
    first_minutes = History(c.closes_at + timedelta(minutes=2), h.completed, h.forming, h.bad, h.gaps)
    early = simulate_outcome(first_minutes, d, get=endpoint)  # the entry's 15-minute candle is not complete yet
    assert early.status == "unavailable" and early.baseline is None


# --- live coach records (read-only) ---------------------------------------------------------------------------------------


def test_live_records_match_by_candle_open_and_skip_bad_lines(tmp_path, buy_world):
    _, h = buy_world
    c = h.completed[-3]
    log = tmp_path / "attempts.jsonl"
    rec = {"candle": c.opened_at.isoformat(), "decision": "WAIT", "question": "Which rule?", "answers": {"rule": 5, "text": "room"},
           "score": 100, "user_decision": "none", "timestamp": "2026-01-14T09:00:00+05:30"}
    log.write_text("not json\n" + json.dumps(rec) + "\n" + json.dumps(dict(rec, candle="2026-01-01T00:00:00+05:30")) + "\n",
                   encoding="utf-8")
    before = log.read_bytes()
    assert live_records(c, log) == [rec]
    assert live_records(h.completed[-4], log) == [] and live_records(c, tmp_path / "missing.jsonl") == []
    assert log.read_bytes() == before


# --- window ---------------------------------------------------------------------------------------------------------------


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


def texts(widget):
    out = []
    for child in widget.winfo_children():
        if child.winfo_class() == "Label":
            out.append(child.cget("text"))
        out.extend(texts(child))
    return out


def inspector(root, endpoint, h, log_path):
    ins = CandleInspector(root, history_source=lambda: h, get=endpoint, log_path=log_path)
    ins._history_is_stale = lambda: False
    return ins


def test_window_for_a_buy(root, buy_world, tmp_path):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.BUY)
    ins = inspector(root, endpoint, h, tmp_path / "none.jsonl")
    ins.show_candle(c, wait=True)
    all_text = "\n".join(texts(ins.top))
    assert BANNER in all_text and f"Candle closed {c.closes_at:%Y-%m-%d %H:%M} ({c.opened_at:%H:%M}–{c.closes_at:%H:%M})" in all_text
    assert "REPLAYED ENGINE DECISION" in all_text and "BUY" in texts(ins.body)
    assert "THE SIX RULES" in all_text and "WHAT HAPPENED NEXT — historical simulation, not an executed trade" in all_text
    assert AMBIGUITY in all_text and "No recorded answer was found for this candle." in all_text
    assert "No live coach record for this candle" in all_text


def test_window_for_a_wait_lists_the_blocking_rules(root, buy_world, tmp_path):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.WAIT)
    ins = inspector(root, endpoint, h, tmp_path / "none.jsonl")
    ins.show_candle(c, wait=True)
    all_text = "\n".join(texts(ins.top))
    assert "WAIT: the engine did not signal a trade here, so there is no outcome to simulate." in all_text
    blocking = [r for r in ins.inspection.rules if r.reason]
    assert blocking and all(f"Rule {r.number} — {r.name}: {r.reason}" in all_text for r in blocking)
    assert "Entry (100%)" not in all_text


def test_window_shows_the_live_record_and_flags_discrepancy(root, buy_world, tmp_path):
    endpoint, h = buy_world
    c, d = first_with(h, Signal.WAIT)
    log = tmp_path / "a.jsonl"
    rec = {"candle": c.opened_at.isoformat(), "decision": "WAIT", "question": "Which rule is blocking a signal right now? (1-6)",
           "answers": {"rule": 2, "text": "live below"}, "score": 0, "timestamp": "2026-01-14T09:00:20+05:30",
           "user_decision": "none"}
    log.write_text(json.dumps(rec) + "\n", encoding="utf-8")
    ins = inspector(root, endpoint, h, log)
    ins.show_candle(c, wait=True)
    all_text = "\n".join(texts(ins.top))
    assert "Live coach logged: WAIT — matches the replay." in all_text
    assert 'Your answer: Rule 2 — "live below" · score 0/100' in all_text
    log.write_text(json.dumps(dict(rec, decision="BUY")) + "\n", encoding="utf-8")
    ins.show_candle(c, wait=True)
    assert "⚠ Live coach logged: BUY — the replay says WAIT. Discrepancy flagged" in "\n".join(texts(ins.top))


def test_window_unavailable_and_errors(root, buy_world, tmp_path):
    endpoint, h = buy_world
    ins = inspector(root, endpoint, h, tmp_path / "none.jsonl")
    ins.show_candle(h.completed[WINDOW - 3], wait=True)
    all_text = "\n".join(texts(ins.top))
    assert "Unavailable: only" in all_text and "no approximation" in all_text and "THE SIX RULES" not in all_text

    def broken():
        raise OSError("network down")

    bad = CandleInspector(root, history_source=broken, get=endpoint, log_path=tmp_path / "x.jsonl")
    bad.show_candle(h.completed[-2], wait=True)
    assert bad.status.cget("text") == "Could not inspect this candle: network down. Nothing was inferred."


def test_worker_thread_delivers_without_blocking(root, buy_world, tmp_path):
    endpoint, h = buy_world
    ins = inspector(root, endpoint, h, tmp_path / "none.jsonl")
    ins.show_candle(h.completed[-2])
    assert ins.status.cget("text") == "Loading history (read-only)…"
    for _ in range(200):
        root.update()
        if ins.inspection is not None:
            break
        import time
        time.sleep(0.02)
    assert ins.inspection is not None and ins.inspection.candle == h.completed[-2]


# --- cockpit: click selects + highlights; nothing live changes -----------------------------------------------------------------


def coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(folder.glob("*")) if p.is_file()} \
        if folder.exists() else {}


class FakeInspector:
    def __init__(self, root):
        self.top = type("T", (), {"winfo_exists": lambda self: True})()
        self.shown = []

    def show_candle(self, candle, wait=False, history=None):
        self.shown.append(candle)


def test_click_selects_the_right_candle_and_highlights_it(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    win.inspector_factory = FakeInspector
    chart = win._chart
    for i in (0, 17, len(chart.candles) - 1):
        x0, _, x1, _ = candle_box(chart, MAP_W, MAP_H, i)
        win._on_map_click(type("E", (), {"x": (x0 + x1) / 2, "y": 100})())
        assert win.inspector.shown[-1] == chart.candles[i]
        box = win.map_canvas.find_withtag("inspect_highlight")
        assert len(box) == 1 and win.map_canvas.coords(box[0]) == pytest.approx(list(candle_box(chart, MAP_W, MAP_H, i)))
    assert candle_index_at(chart, MAP_W, 2) is None and candle_index_at(chart, MAP_W, MAP_W - 20) is None
    shown = len(win.inspector.shown)
    win._on_map_click(type("E", (), {"x": MAP_W - 20, "y": 100})())  # label margin / forming slot: nothing
    assert len(win.inspector.shown) == shown


def test_highlight_survives_live_redraw_and_follows_the_candle(root):
    from bots.xau_screenshot.coach.desktop import live_note

    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.inspector_factory = FakeInspector
    target = win._chart.candles[-5]
    win.inspect_candle(target)
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    assert win.map_canvas.find_withtag("inspect_highlight")
    nxt = ctx_at(at(18, 15, 20))
    win.handle("candle", build_view(nxt, rule_question(nxt)))
    i = [c.opened_at for c in win._chart.candles].index(target.opened_at)
    box = win.map_canvas.find_withtag("inspect_highlight")
    assert win.map_canvas.coords(box[0]) == pytest.approx(list(candle_box(win._chart, MAP_W, MAP_H, i)))


def test_inspecting_changes_nothing_live(root, buy_world, tmp_path):
    endpoint, h = buy_world
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    win.handle("await_answer", None)
    root.update_idletasks()
    state = (win.decision.cget("text"), win.header.cget("text"), win.question.cget("text"),
             [b.cget("state") for b in win.rule_buttons], win.live_line.cget("text"), root.winfo_reqheight())
    map_items = [(win.map_canvas.type(i), win.map_canvas.coords(i)) for i in win.map_canvas.find_all()]
    files = coach_files()
    win.inspector_factory = lambda r: inspector(r, endpoint, h, tmp_path / "none.jsonl")
    win.inspect_candle(h.completed[-2], wait=True)
    root.update_idletasks()
    assert (win.decision.cget("text"), win.header.cget("text"), win.question.cget("text"),
            [b.cget("state") for b in win.rule_buttons], win.live_line.cget("text"), root.winfo_reqheight()) == state
    assert state[-1] <= 900 and coach_files() == files
    after_items = [(win.map_canvas.type(i), win.map_canvas.coords(i)) for i in win.map_canvas.find_all()
                   if "inspect_highlight" not in win.map_canvas.gettags(i)]
    assert after_items == map_items  # the map itself is unchanged; only the highlight was added
    assert win.bridge._answers.empty() and win.bridge._decisions.empty()
