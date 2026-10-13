"""Phase 3 — EMA Journey (approved 2026-10-10): a view of the existing E1/E2/E3 marks; labels only."""
import inspect
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import journey as journey_module
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_compact, render_senior
from bots.xau_screenshot.coach.context import E2_WINDOW_BARS, Phase, build_context, ema_by_index, phase_timeline
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.journey import (
    EXPIRED,
    JOURNEY_NOTE,
    NEEDS_E2,
    OBSERVED,
    PENDING,
    build_journey,
    journey_lines,
    journey_one_line,
)
from bots.xau_screenshot.coach.market_map import Frame, build_market_map, draw_market_map, price_range
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import Candle, CandleSeries
from bots.xau_screenshot.models import Direction
from bots.xau_screenshot.rules import evaluate

from test_xau_coach import BASE, build

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

SCENARIOS = load_scenarios()
D = Decimal


def scen(t):
    s = SCENARIOS[f"candles_20261008_180217@{t}"]
    return build_context(s.series, s.now)


def statuses(j):
    return [s.status for s in j.steps]


def synthetic(closes, lows=None, highs=None):
    completed = build(closes, lows, highs)
    last = completed[-1]
    forming = Candle(last.closes_at, last.close, last.close, last.close, last.close)
    return build_context(CandleSeries(completed, forming), last.closes_at)


# --- Exact correspondence with phase_timeline ------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::3])
def test_journey_is_exactly_the_existing_phase_timeline(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    completed = s.series.completed
    marks, seq = phase_timeline(completed)
    assert ctx.marks == tuple(marks) and ctx.sequence == seq
    j = build_journey(ctx)
    if seq is None:
        assert j is None
        return
    e1, e2, e3 = j.steps
    assert j.direction is seq.direction and e1.opened_at == completed[seq.e1].opened_at
    assert (e2.status == OBSERVED) == (seq.e2 is not None)
    assert (e3.status == OBSERVED) == (seq.e3 is not None)
    if seq.e2 is not None:
        assert e2.opened_at == completed[seq.e2].opened_at
    if seq.e3 is not None:
        assert e3.opened_at == completed[seq.e3].opened_at
    assert j.this_candle is (marks[-1].phase if marks[-1] is not None else Phase.NONE)
    assert j.this_candle is ctx.phase


def test_no_second_e1_e2_e3_algorithm():
    source = Path(journey_module.__file__).read_text(encoding="utf-8")
    for token in ("E2_TOLERANCE", "_side(", ".close >", ".close <", "low <=", "high >=", "phase_timeline(",
                  "from bots.xau_screenshot.market_data.candles import ema", "evaluate("):
        assert token not in source, token
    assert list(inspect.signature(build_journey).parameters) == ["ctx"]


# --- The cases -----------------------------------------------------------------------------------------------


def test_e1_only_journey_on_its_e1_candle():
    j = build_journey(scen("20261008_1630"))
    assert j.direction is Direction.BEARISH and j.this_candle is Phase.E1 and j.since_e1 == 0
    assert statuses(j) == [OBSERVED, PENDING, NEEDS_E2]
    assert j.lines[:3] == ("✓ EMA cross 16:30  close 4122.12 below EMA5 4124.03",
                           "○ EMA retest not observed (the EMA cross is this candle)",
                           "– EMA continuation needs the EMA retest first")


def test_e1_inside_the_e2_window():
    j = build_journey(scen("20261007_0600"))
    assert j.since_e1 == 1 and statuses(j) == [OBSERVED, PENDING, NEEDS_E2]
    assert j.steps[1].text == f"not observed (candle 1 of {E2_WINDOW_BARS} after the EMA cross)"


def test_e2_window_expiry():
    closes = BASE + ["102"] + [str(102 + 2 * k) for k in range(1, E2_WINDOW_BARS + 2)]
    for extra, expected in ((E2_WINDOW_BARS - 1, PENDING), (E2_WINDOW_BARS, EXPIRED), (E2_WINDOW_BARS + 1, EXPIRED)):
        ctx = synthetic(closes[: 61 + extra])
        j = build_journey(ctx)
        assert ctx.sequence.e2 is None and j.since_e1 == extra
        assert j.steps[1].status == expected
    assert j.steps[1].text == f"not observed within {E2_WINDOW_BARS} candles after the EMA cross"
    assert j.steps[2].status == NEEDS_E2


def test_e2_without_e3_keeps_e3_open_without_a_window():
    j = build_journey(scen("20261008_0930"))
    assert statuses(j) == [OBSERVED, OBSERVED, PENDING]
    assert j.steps[2].text == "not observed (no completed close above the retest high 4142.74)"
    later = build_journey(scen("20261008_1730"))  # 3 candles after the 16:45 E1; E3 still not observed
    assert later.since_e1 == 3 and later.steps[2].status == PENDING


def test_bearish_full_journey_and_wording():
    j = build_journey(scen("20261007_0630"))
    assert statuses(j) == [OBSERVED, OBSERVED, OBSERVED] and j.this_candle is Phase.E3
    assert j.steps[1].text == "06:15  high 4166.03 came back to EMA5 4164.82; close 4159.5 held below"
    assert j.steps[2].text == "06:30  close 4156.1 below the retest low 4159.21"


def test_new_opposite_e1_resets_the_journey_and_previous_is_correct():
    j1 = build_journey(scen("20261008_1630"))
    j2 = build_journey(scen("20261008_1645"))
    assert (j1.direction, j2.direction) == (Direction.BEARISH, Direction.BULLISH)
    assert j1.previous == "Previous: bullish journey from 16:15 lasted 1 candle (EMA cross only)"
    assert j2.previous == "Previous: bearish journey from 16:30 lasted 1 candle (EMA cross only)"
    assert build_journey(scen("20261008_0945")).previous == (
        "Previous: bullish journey from 08:45 lasted 4 candles (reached the EMA retest)")


def test_structure_change_does_not_cancel_the_journey():
    seen = {t: scen(t) for t in ("20261008_1700", "20261008_1730", "20261008_1745")}
    states = {t: c.market_state.value for t, c in seen.items()}
    assert len(set(states.values())) == 3  # TRENDING BEARISH -> SIDEWAYS -> TRANSITION
    journeys = {t: build_journey(c) for t, c in seen.items()}
    assert {j.steps[0].opened_at for j in journeys.values()} == {journeys["20261008_1700"].steps[0].opened_at}
    assert journeys["20261008_1730"].alignment == "Bullish EMA journey inside SIDEWAYS / NO COMMITMENT structure."


def test_forming_candle_is_excluded():
    ctx = scen("20261008_1745")
    s = SCENARIOS["candles_20261008_180217@20261008_1745"]
    f = s.series.forming
    crossing = Candle(f.opened_at, f.open, f.open, f.open - D("20"), f.open - D("20"))  # far below EMA5
    moved = build_context(CandleSeries(s.series.completed, crossing), s.now)
    assert build_journey(moved) == build_journey(ctx)
    chart = build_market_map(moved)
    assert all(t <= s.series.completed[-1].opened_at for _, t in chart.journey_marks)


# --- No hindsight / determinism ------------------------------------------------------------------------------


def test_no_hindsight():
    full = SCENARIOS["candles_20261008_180217@live"].series.completed
    for sid in [s for s in SCENARIOS if s.startswith("candles_20261008_180217@2026")][::15]:
        s = SCENARIOS[sid]
        cut = s.series.completed[-1].opened_at
        upto = [c for c in full if c.opened_at <= cut]
        nxt = next(c for c in full if c.opened_at > cut)
        again = build_context(CandleSeries(upto, Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)), s.now)
        assert build_journey(again) == build_journey(build_context(s.series, s.now))


def test_deterministic():
    assert journey_lines(scen("20261008_1745")) == journey_lines(scen("20261008_1745"))


# --- Engine, decision and Market State untouched -----------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::4])
def test_decision_and_market_state_unchanged(sid, root):
    import tkinter as tk

    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    state = ctx.market_state
    build_journey(ctx)
    draw_market_map(tk.Canvas(root, width=440, height=780), build_market_map(ctx), 440, 780)
    assert ctx.evaluation == engine and ctx.market_state is state
    assert build_view(ctx, rule_question(ctx)).decision == engine.signal.value


# --- Market Map -----------------------------------------------------------------------------------------------


def test_map_values_match_engine_and_context():
    ctx = scen("20261008_1745")
    chart = build_market_map(ctx)
    completed = ctx.series.completed
    seq = ctx.sequence
    assert chart.journey_marks == (("E1", completed[seq.e1].opened_at), ("E2", completed[seq.e2].opened_at),
                                   ("E3", completed[seq.e3].opened_at))
    assert chart.e2_ring == (completed[seq.e2].opened_at, ema_by_index(completed)[seq.e2])
    assert chart.e3_ref == (completed[seq.e2].opened_at, completed[seq.e2].high) == (chart.e3_ref[0], D("4134.63"))
    e3 = [lv for lv in chart.levels if lv.kind == "e3_ref"]
    assert len(e3) == 1 and e3[0].label == "retest high 4134.63 (continuation ref)"


def test_bearish_map_reference_is_the_e2_low():
    ctx = scen("20261007_0630")
    chart = build_market_map(ctx)
    assert chart.e3_ref[1] == ctx.series.completed[ctx.sequence.e2].low == D("4159.21")
    assert [lv.label for lv in chart.levels if lv.kind == "e3_ref"] == ["retest low 4159.21 (continuation ref)"]


def test_no_e3_reference_before_e2():
    chart = build_market_map(scen("20261008_1645"))
    assert chart.e3_ref is None and chart.e2_ring is None
    assert [m[0] for m in chart.journey_marks] == ["E1"]
    assert not [lv for lv in chart.levels if lv.kind == "e3_ref"]


def test_e3_reference_is_explanatory_only():
    ctx = scen("20261008_1745")
    chart = build_market_map(ctx)
    d, e = ctx.diagnostics, ctx.evaluation
    assert [lv.price for lv in chart.levels if lv.kind == "opposing"] == [d.room_level]
    assert e.room_points == D("1.52") and e.signal.value == "BUY"  # unaffected by the E3 reference at 4134.63


def test_canvas_journey_drawing(root):
    import tkinter as tk

    ctx = scen("20261008_1745")
    chart = build_market_map(ctx)
    canvas = tk.Canvas(root, width=440, height=780)
    draw_market_map(canvas, chart, 440, 780)
    for label in ("E1", "E2", "E3"):
        assert len(canvas.find_withtag(f"journey:{label}")) == 1
    assert canvas.find_withtag("e2_ring")
    line = [i for i in canvas.find_withtag("level:e3_ref")]
    assert len(line) == 1
    frame = Frame(440, 780)
    lo, hi = price_range(chart)
    slots = len(chart.candles) + 1
    slot = (frame.plot_right - frame.left) / slots
    e2_index = [c.opened_at for c in chart.candles].index(chart.e3_ref[0])
    x0 = canvas.coords(line[0])[0]
    assert x0 == pytest.approx(frame.left + slot * (e2_index + 0.5))  # starts at the E2 candle, not full width


# --- Wording and outputs ----------------------------------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::5])
def test_wording_has_no_prediction_or_advice(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    text = " ".join((*journey_lines(ctx), journey_one_line(ctx))).lower()
    for phrase in FORBIDDEN_PHRASES + ("wait for e2", "enter on e3", "enter", "target", "buy now", "sell now"):
        assert phrase not in text, phrase
    assert JOURNEY_NOTE in journey_lines(ctx)


def test_console_senior_and_auto():
    ctx = scen("20261008_1745")
    senior = render_senior(ctx)
    assert "\nEMA JOURNEY — bullish, since 16:45   ·   this candle: EMA continuation\n" in senior
    assert "\n✓ EMA continuation 17:45  close 4136.23 above the retest high 4134.63\n" in senior and JOURNEY_NOTE in senior
    compact = render_compact(ctx, rule_question(ctx).prompt)
    assert "  EMA journey: EMA cross ✓ 16:45 → EMA retest ✓ 17:00 → EMA continuation ✓ 17:45 (this candle: EMA continuation)\n" in compact
    assert JOURNEY_NOTE in compact
    pending = render_compact(scen("20261008_1645"))
    assert "EMA journey: EMA cross ✓ 16:45 → EMA retest ○ → EMA continuation – (this candle: EMA cross)" in pending


def test_desktop_block(root):
    ctx = scen("20261008_1700")
    view = build_view(ctx, rule_question(ctx))
    win = CoachWindow(root, DesktopBridge())
    win.handle("candle", view)
    assert win.journey_title.cget("text") == "EMA JOURNEY — bullish, since 16:45   ·   this candle: EMA retest"
    body = win.journey.cget("text").splitlines()
    assert body[0] == "✓ EMA cross 16:45  close 4127.94 above EMA5 4125.33"
    assert body[2] == "○ EMA continuation not observed (no completed close above the retest high 4134.63)"
    assert JOURNEY_NOTE not in body and win.journey_note.cget("text") == JOURNEY_NOTE
    assert win.journey_strip.cget("text").startswith("✓ EMA cross 16:45   →   ✓ EMA retest")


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
