"""4H / 1H market context: read-only. Bars are derived only from complete, present fifteen-minute candles on CoinDCX's
UTC-aligned boundaries; the forming bucket, gaps and short history are reported, never filled; nothing reads a candle
after the shown one; structure decides the label and EMA5 only supports it; mixed or thin structure is explained, never
forced into a direction; and the six-rule engine's results are identical with or without it."""
import ast
import dataclasses
import queue
import time
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import htf_context as H
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import (
    CONTEXT_HEIGHT,
    TAB_HEIGHT,
    CoachWindow,
    DesktopBridge,
    build_view,
)
from bots.xau_screenshot.coach.inspector import History
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.market_data.structure import Swing

PACKAGE = Path(H.__file__).resolve().parents[1]


def _candles(start: datetime, n: int, skip=()):
    out = []
    for i in range(n):
        if i in skip:
            continue
        p = D(4000) + D(i % 23) - D(i % 7) * 2 + (D(i) / 10)
        out.append(Candle(start + BAR * i, p, p + D("1.5"), p - D("1.25"), p + D("0.5")))
    return out


IST = lambda *a: datetime(*a, tzinfo=CHART_TZ)  # noqa: E731


# --- boundaries and aggregation -----------------------------------------------------------------------------------------


def test_buckets_are_coindcx_utc_aligned_boundaries_in_chart_time():
    assert H.bucket_open(IST(2026, 10, 12, 9, 15), 60) == IST(2026, 10, 12, 8, 30)
    assert H.bucket_open(IST(2026, 10, 12, 9, 30), 60) == IST(2026, 10, 12, 9, 30)
    assert H.bucket_open(IST(2026, 10, 12, 9, 15), 240) == IST(2026, 10, 12, 5, 30)
    assert H.bucket_open(IST(2026, 10, 12, 9, 30), 240) == IST(2026, 10, 12, 9, 30)
    assert H.bucket_open(IST(2026, 10, 12, 1, 0), 240) == IST(2026, 10, 11, 21, 30)  # crosses local midnight
    opens = {H.bucket_open(IST(2026, 10, 12, 0, 0) + BAR * k, 240).strftime("%H:%M") for k in range(96)}
    assert opens == {"01:30", "05:30", "09:30", "13:30", "17:30", "21:30"}


def test_a_bar_is_the_exact_aggregate_of_its_complete_fifteen_minute_candles():
    cs = _candles(IST(2026, 10, 12, 5, 30), 16 * 3)
    bars = H.aggregate(cs, "4H", 240)
    assert [b.opened_at for b in bars.candles] == [IST(2026, 10, 12, 5, 30), IST(2026, 10, 12, 9, 30),
                                                    IST(2026, 10, 12, 13, 30)]
    for k, b in enumerate(bars.candles):
        g = cs[16 * k:16 * (k + 1)]
        assert (b.open, b.high, b.low, b.close) == (g[0].open, max(c.high for c in g), min(c.low for c in g),
                                                    g[-1].close)
        assert bars.close_of(b) == b.opened_at + timedelta(hours=4)
    assert bars.in_progress is None and bars.gap_before is None and bars.source == 48


def test_the_forming_bucket_is_reported_never_used_and_a_leading_partial_bucket_is_dropped():
    cs = _candles(IST(2026, 10, 12, 6, 0), 16 * 2 + 5)  # starts 30 min into a 4H bucket, ends 7 into another
    bars = H.aggregate(cs, "4H", 240)
    assert [b.opened_at for b in bars.candles] == [IST(2026, 10, 12, 9, 30)]
    assert bars.in_progress == (IST(2026, 10, 12, 13, 30), 7)
    assert all(bars.close_of(b) <= cs[-1].closes_at for b in bars.candles)


def test_a_gap_is_never_bridged_history_before_it_is_not_used():
    cs = _candles(IST(2026, 10, 12, 1, 30), 4 * 10, skip={13})  # one missing 15m candle inside the 4th hour
    bars = H.aggregate(cs, "1H", 60)
    assert IST(2026, 10, 12, 4, 30) not in {b.opened_at for b in bars.candles}
    assert bars.candles[0].opened_at == IST(2026, 10, 12, 5, 30) and bars.gap_before == IST(2026, 10, 12, 5, 30)
    assert all(b.opened_at - a.opened_at == timedelta(hours=1) for a, b in zip(bars.candles, bars.candles[1:]))


def test_missing_or_short_history_is_unknown_with_its_reason_never_a_guess():
    assert H.context_from([], None) == ()
    assert H.build_htf_context(None, None) == ()
    short = H.context_from(_candles(IST(2026, 10, 12, 5, 30), 16 * 3), IST(2026, 10, 12, 18, 0))
    four = next(c for c in short if c.label == "4H")
    assert four.direction == H.UNKNOWN and four.short == "Only 3 candles" and four.last_close is None
    assert "no direction is claimed" in four.explanation


def test_readings_use_the_engines_own_functions_and_carry_timestamps_and_freshness():
    cs = _candles(IST(2026, 9, 26, 1, 30), 16 * 96)
    as_of = cs[-1].closes_at + timedelta(seconds=20)
    for c in H.context_from(cs, as_of):
        bars = H.aggregate(cs, c.label, c.minutes)
        k = H.classify(bars.candles, H.swing_highs(bars.candles), H.swing_lows(bars.candles))
        assert (c.direction, c.tag, c.short, c.now) == (k.label, k.tag, k.short, k.now)
        assert c.last_close == bars.close_of(bars.candles[-1]) == cs[-1].closes_at
        assert "0m before this analysis" in c.freshness and c.candles == len(bars.candles)
        assert c.short and c.now and c.ema_short and all(c.lines())


# --- structure first: every label, from hand-built swings (no EMA input exists) ---------------------------------------


def _bars(closes_last: str, n: int = 12, high: str = "110", low: str = "90"):
    cs = [Candle(IST(2026, 10, 1, 1, 30) + BAR * i, D(100), D(high), D(low), D(100)) for i in range(n - 1)]
    return cs + [Candle(IST(2026, 10, 1, 1, 30) + BAR * (n - 1), D(100), D(high), D(low), D(closes_last))]


def _sw(*pairs):
    return [Swing(i, D(p)) for i, p in pairs]


@pytest.mark.parametrize("highs, lows, close, label, tag", [
    ((("1", "120"), ("6", "125")), (("3", "95"), ("8", "98")), "110", H.BULLISH, "HH / HL confirmed"),
    ((("1", "125"), ("6", "120")), (("3", "98"), ("8", "95")), "100", H.BEARISH, "LH / LL confirmed"),
    ((("1", "125"), ("6", "120")), (("3", "95"), ("8", "98")), "110", H.RANGE, "Mixed structure"),  # narrowing
    ((("1", "120"), ("6", "125")), (("3", "98"), ("8", "95")), "110", H.RANGE, "Mixed structure"),  # widening
    ((("1", "120"), ("6", "120")), (("3", "95"), ("8", "98")), "110", H.RANGE, "Mixed structure"),  # equal highs
    ((("1", "125"), ("6", "120")), (("3", "95"), ("8", "98")), "121", H.TRANSITION, "Mixed structure"),  # close above
    ((("1", "120"), ("6", "125")), (("3", "95"), ("8", "98")), "97", H.TRANSITION, "Break developing"),  # HH/HL broken
    ((("1", "125"), ("6", "120")), (("3", "98"), ("8", "95")), "121", H.TRANSITION, "Break developing"),  # LH/LL broken
    ((("6", "125"),), (("3", "95"), ("8", "98")), "110", H.UNKNOWN, "Not enough swings"),
])
def test_each_label_comes_from_confirmed_swings_and_the_close_only(highs, lows, close, label, tag):
    highs = _sw(*((int(i), p) for i, p in highs))
    lows = _sw(*((int(i), p) for i, p in lows))
    k = H.classify(_bars(close), highs, lows)
    assert (k.label, k.tag) == (label, tag)
    assert k.short and k.now and k.structure


def test_a_new_extreme_after_the_last_swing_is_developing_never_confirmed():
    cs = _bars("110")
    cs[10] = Candle(cs[10].opened_at, D(100), D(130), D(90), D(100))  # higher than the last confirmed high, unconfirmed
    k = H.classify(cs, _sw((1, "120"), (6, "125")), _sw((3, "95"), (8, "98")))
    assert k.label == H.BULLISH and k.swing_high == D(125)  # the break level is still the confirmed swing
    assert "new high 130 above 125 not yet confirmed" in k.developing and k.now == "New high, unconfirmed"


def test_ema5_supports_or_conflicts_but_never_changes_the_label():
    import inspect

    assert list(inspect.signature(H.classify).parameters) == ["candles", "highs", "lows"]  # no EMA input exists
    up = [Candle(IST(2026, 9, 1, 1, 30) + timedelta(hours=4) * i, D(4000 + i), D(4006 + i), D(3994 + i),
                 D(4000 + i)) for i in range(70)]
    for i in range(5, 66, 6):  # a rising zigzag: confirmed higher highs and higher lows
        up[i] = Candle(up[i].opened_at, up[i].open, up[i].high + 20, up[i].low, up[i].close)
        up[i + 3] = Candle(up[i + 3].opened_at, up[i + 3].open, up[i + 3].high, up[i + 3].low - 20, up[i + 3].close)
    last = up[-1]
    up[-1] = Candle(last.opened_at, last.open, last.high, last.low - 30, last.low - 25)  # one deep close below EMA5
    bars = H.Bars("4H", 240, up, None, None, len(up) * 16)
    c = H.read(bars, None)
    assert c.ema_agrees is False and "conflicts" in c.ema_short
    k = H.classify(up, H.swing_highs(up), H.swing_lows(up))
    assert c.direction == k.label  # the same structural label whatever EMA5 says


# --- how 1H relates to 4H -----------------------------------------------------------------------------------------------


def _ctx(label, direction, close=None, high=None, low=None):
    return H.TimeframeContext(label, 240 if label == "4H" else 60, direction, "", "", "", "", "", None, "", "", "", "",
                              "", "", "", close=None if close is None else D(close),
                              swing_high=None if high is None else D(high), swing_low=None if low is None else D(low))


def test_relationship_aligned_pullback_break_range_and_unknown():
    up4 = _ctx("4H", H.BULLISH, high="4250", low="4180")
    r = H.relate(up4, _ctx("1H", H.BULLISH, close="4220"), "BUY", "BULLISH")
    assert r.rows[1][2] == "With 4H" and r.rows[2][2] == "With 4H"
    r = H.relate(up4, _ctx("1H", H.BEARISH, close="4200"), "WAIT", "BEARISH")
    assert r.rows[1][2] == "Pullback" and "countertrend" in r.summary and "4180" in r.summary
    assert r.rows[2][2] == "Against 4H"
    r = H.relate(up4, _ctx("1H", H.BEARISH, close="4170"), "WAIT", "")
    assert r.rows[1][2] == "Break developing" and "4180" in r.summary
    down4 = _ctx("4H", H.BEARISH, high="4250", low="4180")
    assert H.relate(down4, _ctx("1H", H.BULLISH, close="4240")).rows[1][2] == "Pullback"
    rng = H.relate(_ctx("4H", H.RANGE, high="4250", low="4180"), _ctx("1H", H.BEARISH, close="4200"))
    assert rng.rows[1][2] == "Inside 4H range" and "4180–4250" in rng.summary
    unk = H.relate(_ctx("4H", H.UNKNOWN), _ctx("1H", H.BULLISH, close="4200"))
    assert unk.rows[1][2] == "Unclear" and "no relation is claimed" in unk.summary
    assert H.relate(None, None).rows == ()


# --- no look-ahead --------------------------------------------------------------------------------------------------------


def test_the_deep_source_never_returns_a_candle_after_the_cut_even_when_the_fetch_reaches_further():
    cs = _candles(IST(2026, 9, 20, 1, 30), 16 * 140)
    cut = cs[16 * 100 - 1].closes_at  # a 4H (and 1H) boundary
    calls = []

    def fetch(now, bars):
        calls.append((now, bars))
        return History(now, tuple(c for c in cs if c.closes_at <= now), None, frozenset({cs[5].opened_at}), ())

    src = H.HtfSource(fetch, clock=lambda: cs[-1].closes_at)
    got = src.candles_until(cut)
    assert got and max(c.closes_at for c in got) == cut and cs[5] not in got  # bad candles excluded too
    assert calls[0][0] > cut  # the request itself reached past the cut (REACH) …
    future = H.context_from([c for c in cs if c.closes_at <= cut + timedelta(days=1)], None)
    assert src.context(cut, None) != future  # … yet the reading at the cut is not the later one
    assert [c.last_close for c in src.context(cut, None)] == [cut, cut]
    src.candles_until(cut - timedelta(hours=2))
    assert len(calls) == 1  # reused while it covers the cut


def test_history_mode_context_is_cut_at_the_shown_candle():
    for s in list(load_scenarios().values())[::5]:
        ctx = build_context(s.series, s.now)
        view = build_view(ctx, None)
        if ctx.diagnostics.latest is None:
            continue
        assert view.htf_cut == ctx.diagnostics.latest.closes_at
        assert all(c.last_close is None or c.last_close <= view.htf_cut for c in view.htf)


# --- the engine is untouched -------------------------------------------------------------------------------------------


def test_context_never_changes_a_decision_or_any_rule_evaluation(monkeypatch):
    import bots.xau_screenshot.coach.desktop as desktop

    scenarios = list(load_scenarios().values())
    with_context = [build_view(c := build_context(s.series, s.now), rule_question(c)) for s in scenarios]
    monkeypatch.setattr(desktop, "build_htf_context", lambda series, as_of: ())
    without = [build_view(c := build_context(s.series, s.now), rule_question(c)) for s in scenarios]
    assert any(v.htf for v in with_context)
    for a, b in zip(with_context, without):
        assert dataclasses.replace(a, htf=()) == b  # decision, rules, seeing, question … identical


def test_no_engine_backtest_or_live_module_imports_the_context():
    allowed = {PACKAGE / "coach" / "desktop.py", PACKAGE / "coach" / "cli.py", PACKAGE / "coach" / "htf_context.py",
               PACKAGE / "coach" / "early_watch.py"}  # display/log only; test_xau_early_watch guards the engine
    for path in PACKAGE.rglob("*.py"):
        if "tests" in path.parts or path in allowed:
            continue
        tree = ast.parse(path.read_text(encoding="utf-8"))
        names = {n.module for n in ast.walk(tree) if isinstance(n, ast.ImportFrom) and n.module} | \
                {a.name for n in ast.walk(tree) if isinstance(n, ast.Import) for a in n.names}
        assert not any("htf_context" in n for n in names), path


# --- the cockpit ----------------------------------------------------------------------------------------------------------


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.update()
    r.destroy()


def _show(win, s):
    c = build_context(s.series, s.now)
    view = build_view(c, rule_question(c))
    win.handle("candle", view)
    return view


def test_cards_and_relationship_fit_the_band_and_the_window_stays_within_900(root):
    win = CoachWindow(root, DesktopBridge())
    for s in list(load_scenarios().values())[::3]:
        view = _show(win, s)
        root.update_idletasks()
        for tf, card in win.context_cards.items():
            assert card["frame"].winfo_reqheight() <= CONTEXT_HEIGHT, (s.id, tf)
            assert all(card[k].winfo_reqheight() <= 16 for k in ("Structure", "Now", "EMA5", "Last close")), s.id
        assert win.relation_summary.master.winfo_reqheight() <= CONTEXT_HEIGHT, s.id
        assert [win.context_cards[c.label]["badge"].cget("text") for c in view.htf] == [c.direction for c in view.htf]
        assert win.context_cards["15M"]["badge"].cget("text") == view.decision  # the engine's own decision
        why = sum(w.winfo_reqheight() for w in (win.senior, win.candle, win.entry))
        assert why <= TAB_HEIGHT, s.id
        assert root.winfo_reqheight() <= 900
    assert "Structure details" in [win.tabs.tab(f, "text") for f in win.tabs.tabs()]


def test_offline_the_window_never_fetches_and_copy_includes_the_context(root, monkeypatch):
    import threading

    started = []
    monkeypatch.setattr(threading.Thread, "start", lambda self: started.append(self.name))
    win = CoachWindow(root, DesktopBridge())
    _show(win, list(load_scenarios().values())[-1])
    assert "xau-coach-htf" not in started
    text = win.copy_text()
    assert "MARKET CONTEXT" in text and "4H ·" in text and "1H ·" in text


def _wait(root, until, seconds=5):
    end = time.monotonic() + seconds
    while time.monotonic() < end and not until():
        root.update()
        time.sleep(0.02)


def test_a_deeper_source_replaces_the_cards_and_a_failing_one_is_said_not_hidden(root):
    s = list(load_scenarios().values())[-1]
    deep = H.context_from([*s.series.completed], None, origin=H.DEEP_ORIGIN)

    class Good:
        def context(self, cut, as_of):
            assert cut == s.series.completed[-1].closes_at
            return deep

    class Bad:
        def context(self, cut, as_of):
            raise RuntimeError("CoinDCX unreachable")

    win = CoachWindow(root, DesktopBridge())
    win.context_source = Good()
    _show(win, s)
    _wait(root, lambda: "16-day" in win.details.get("1.0", "end"))
    assert "16-day" in win.details.get("1.0", "end") and win.context_note.cget("text") == ""

    win.context_source = Bad()
    view = _show(win, s)
    _wait(root, lambda: win.context_note.cget("text"))
    assert "unavailable" in win.context_note.cget("text") and "CoinDCX unreachable" in win.context_note.cget("text")
    assert win.context_cards["4H"]["Structure"].cget("text") == view.htf[0].short  # the engine-window reading stays


def test_a_late_result_for_an_earlier_candle_is_dropped(root):
    scenarios = list(load_scenarios().values())
    gate = queue.Queue()

    class Slow:
        def context(self, cut, as_of):
            gate.get(timeout=5)
            return ()

    win = CoachWindow(root, DesktopBridge())
    win.context_source = Slow()
    _show(win, scenarios[-2])
    win.context_source = None
    view = _show(win, scenarios[-1])  # a newer candle, rendered offline
    gate.put(1)
    _wait(root, lambda: False, seconds=0.5)
    assert win.context_cards["4H"]["Structure"].cget("text") == view.htf[0].short
    assert win.context_note.cget("text") == ""
