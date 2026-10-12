"""Phase 2 — Market State (approved 2026-10-10): descriptive mapping of the engine's structure result."""
import inspect
from dataclasses import replace
from decimal import Decimal
from pathlib import Path

import pytest

import bots.xau_screenshot.coach.context as context_module
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_compact, render_senior
from bots.xau_screenshot.coach.context import (
    SIDEWAYS_OBSERVATION,
    MarketState,
    build_context,
    market_state,
    market_state_line,
    market_state_note,
)
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view, senior_lines
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import Candle, CandleSeries
from bots.xau_screenshot.models import (
    EmaPosition,
    MarketControl,
    RoomReason,
    RoomStatus,
    RuleEvaluation,
    Signal,
    StructureState,
    TransitionDirection,
)
from bots.xau_screenshot.rules import evaluate

SCENARIOS = load_scenarios()
PACKAGE = Path(context_module.__file__).parents[1]


def ev(structure, direction=TransitionDirection.UNCLEAR, close=EmaPosition.ABOVE, signal=Signal.WAIT):
    return RuleEvaluation(MarketControl.UNCLEAR, EmaPosition.ABOVE, close, structure, direction, RoomStatus.UNCLEAR,
                          None, RoomReason.UNCLEAR, None, signal)


def scen(sid):
    s = SCENARIOS[sid]
    return build_context(s.series, s.now)


def engine(ctx):
    return evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)


# --- Exact mapping ------------------------------------------------------------------------------------


@pytest.mark.parametrize(
    ("structure", "direction", "state"),
    [
        (StructureState.HH_HL, TransitionDirection.UNCLEAR, MarketState.TRENDING_BULLISH),
        (StructureState.LH_LL, TransitionDirection.UNCLEAR, MarketState.TRENDING_BEARISH),
        (StructureState.TRANSITION, TransitionDirection.BULLISH, MarketState.TRANSITION),
        (StructureState.TRANSITION, TransitionDirection.BEARISH, MarketState.TRANSITION),
        (StructureState.TRANSITION, TransitionDirection.UNCLEAR, MarketState.SIDEWAYS),
        (StructureState.UNCLEAR, TransitionDirection.UNCLEAR, MarketState.UNCLEAR),
    ],
)
def test_mapping(structure, direction, state):
    assert market_state(ev(structure, direction)) is state


def test_state_values():
    assert [s.value for s in MarketState] == ["TRENDING BULLISH", "TRENDING BEARISH", "TRANSITION",
                                              "SIDEWAYS / NO COMMITMENT", "UNCLEAR"]


@pytest.mark.parametrize(
    ("structure", "close", "note"),
    [
        (StructureState.HH_HL, EmaPosition.BELOW, "close is below EMA5 inside a bullish structure"),
        (StructureState.HH_HL, EmaPosition.ABOVE, None),
        (StructureState.HH_HL, EmaPosition.UNCLEAR, None),
        (StructureState.LH_LL, EmaPosition.ABOVE, "close is above EMA5 inside a bearish structure"),
        (StructureState.LH_LL, EmaPosition.BELOW, None),
        (StructureState.TRANSITION, EmaPosition.BELOW, None),
        (StructureState.UNCLEAR, EmaPosition.BELOW, None),
    ],
)
def test_ema_opposite_side_qualifier_only_for_trending(structure, close, note):
    assert market_state_note(ev(structure, close=close)) == note


def test_line_format():
    assert market_state_line(ev(StructureState.HH_HL)) == "MARKET STATE: TRENDING BULLISH"
    assert market_state_line(ev(StructureState.HH_HL, close=EmaPosition.BELOW)) == (
        "MARKET STATE: TRENDING BULLISH — close is below EMA5 inside a bullish structure")
    assert market_state_line(ev(StructureState.TRANSITION, TransitionDirection.BEARISH)) == (
        "MARKET STATE: TRANSITION (bearish break)")
    assert market_state_line(ev(StructureState.TRANSITION)) == "MARKET STATE: SIDEWAYS / NO COMMITMENT"
    assert market_state_line(ev(StructureState.UNCLEAR)) == "MARKET STATE: UNCLEAR"


@pytest.mark.parametrize(
    ("sid", "line"),
    [
        ("candles_20261008_180217@20261006_1415", "MARKET STATE: TRENDING BULLISH"),
        ("candles_20261008_180217@20261007_0715", "MARKET STATE: TRENDING BEARISH"),
        ("candles_20261008_180217@20261008_1645",
         "MARKET STATE: TRENDING BEARISH — close is above EMA5 inside a bearish structure"),
        ("candles_20261008_180217@20261008_1730", "MARKET STATE: SIDEWAYS / NO COMMITMENT"),
        ("candles_20261008_180217@20261008_1745", "MARKET STATE: TRANSITION (bullish break)"),
    ],
)
def test_real_examples_from_the_approved_proposal(sid, line):
    assert scen(sid).market_state_line == line


# --- The state never touches the decision -----------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS))
def test_every_scenario_keeps_the_engine_decision(sid):
    ctx = scen(sid)
    before = engine(ctx)
    state = ctx.market_state
    assert engine(ctx) == before == ctx.evaluation
    assert market_state(before) is state
    if state is MarketState.SIDEWAYS:
        assert before.signal is Signal.WAIT
        assert ctx.observation == SIDEWAYS_OBSERVATION
    else:
        assert ctx.observation is None
    assert build_view(ctx, rule_question(ctx)).decision == before.signal.value


def test_state_is_only_a_function_of_the_evaluation():
    assert list(inspect.signature(market_state).parameters) == ["e"]
    assert list(inspect.signature(market_state_note).parameters) == ["e"]


def test_engine_code_does_not_import_the_coach():
    for path in [PACKAGE / "rules.py", PACKAGE / "models.py", *sorted((PACKAGE / "market_data").glob("*.py"))]:
        source = path.read_text(encoding="utf-8")
        assert "coach" not in source and "MarketState" not in source, path.name


def test_changing_the_state_inputs_cannot_change_a_signal():
    e = scen("candles_20261008_180217@20261008_1745").evaluation
    for structure in StructureState:
        for direction in TransitionDirection:
            relabelled = replace(e, structure=structure, transition_direction=direction)
            market_state(relabelled)
            assert relabelled.signal is e.signal  # the mapping reads; it never writes


# --- 3-of-8 EMA-flip classifier is gone -------------------------------------------------------------------


def test_three_of_eight_classifier_removed():
    for name in ("SIDEWAYS_WINDOW", "SIDEWAYS_MIN_E1", "sideways_observation"):
        assert not hasattr(context_module, name), name
    source = "\n".join(p.read_text(encoding="utf-8") for p in (PACKAGE / "coach").glob("*.py"))
    for token in ("SIDEWAYS_WINDOW", "SIDEWAYS_MIN_E1", "sideways_observation", "oscillating around EMA5"):
        assert token not in source, token


def test_ema_flips_alone_do_not_make_sideways():
    ctx = scen("candles_20261008_180217@20261008_1745")  # 3 EMA flips in its last 8 candles
    assert ctx.market_state is MarketState.TRANSITION
    # rulebook v1.0: every rule but Rule 5 holds (its room is under 10.00), so the engine says WAIT
    assert ctx.evaluation.signal is Signal.WAIT
    assert [n for n, _ in context_module.rule_failures(ctx.evaluation)] == [5]


# --- Determinism and no hindsight ----------------------------------------------------------------------------


def test_deterministic():
    a = scen("candles_20261008_180217@20261008_1730")
    b = scen("candles_20261008_180217@20261008_1730")
    assert a.market_state_line == b.market_state_line and a.observation == b.observation


def test_no_hindsight_state_depends_only_on_candles_up_to_that_close():
    """Rebuild each state from the full recording cut at that close (future candles dropped): identical result."""
    full = SCENARIOS["candles_20261008_180217@live"].series.completed
    sids = [sid for sid in SCENARIOS if sid.startswith("candles_20261008_180217@2026")][::20]
    assert len(sids) >= 5
    for sid in sids:
        s = SCENARIOS[sid]
        cut = s.series.completed[-1].opened_at
        upto = [c for c in full if c.opened_at <= cut]
        nxt = next(c for c in full if c.opened_at > cut)
        forming = Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)
        again = build_context(CandleSeries(upto, forming), s.now)
        assert again.market_state is scen(sid).market_state
        assert again.evaluation == scen(sid).evaluation


# --- Wording ------------------------------------------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::5])
def test_state_text_has_no_prediction_or_advice(sid):
    ctx = scen(sid)
    from bots.xau_screenshot.coach.location import teaching_line
    from bots.xau_screenshot.models import Signal as _S

    approved = {teaching_line(_S.BUY), teaching_line(_S.SELL)}  # Phase 6A approved wording ("you must enter here")
    text = " ".join(filter(None, [ctx.market_state_line, ctx.observation,
                                  *(x for x in senior_lines(ctx) if x not in approved)])).lower()
    for phrase in FORBIDDEN_PHRASES + ("buy now", "sell now", "don't miss", "hurry", "enter", "target"):
        assert phrase not in text, phrase


# --- Display: desktop, console auto, console senior ----------------------------------------------------------


def test_line_in_console_senior_and_auto():
    ctx = scen("candles_20261008_180217@20261008_1730")
    assert "\nMARKET STATE: SIDEWAYS / NO COMMITMENT\n" in render_senior(ctx)
    compact = render_compact(ctx, rule_question(ctx).prompt)
    assert "\nDecision: WAIT\nMARKET STATE: SIDEWAYS / NO COMMITMENT\n" in compact
    assert compact.count("MARKET STATE:") == 1


def test_line_in_desktop(root):
    ctx = scen("candles_20261008_180217@20261008_1645")
    view = build_view(ctx, rule_question(ctx))
    assert view.market_state == "MARKET STATE: TRENDING BEARISH — close is above EMA5 inside a bearish structure"
    win = CoachWindow(root, DesktopBridge())
    win.handle("candle", view)
    assert win.state.cget("text") == view.market_state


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
