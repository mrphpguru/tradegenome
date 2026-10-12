"""Backward-looking context for the latest completed candle, read from the existing engine.

E1/E2/E3 are context labels only; they never change BUY/SELL/WAIT, which comes from the engine.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from enum import StrEnum

from bots.xau_screenshot.rulebook.store import BUILTIN, Version
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.market_data.diagnostics import MarketDiagnostics, build_diagnostics
from bots.xau_screenshot.market_data.ema_phases import (  # noqa: F401 — re-exported
    E2_TOLERANCE,
    E2_WINDOW_BARS,
    Phase,
    PhaseMark,
    PhaseSequence,
    _side,
    ema_by_index,
    phase_timeline,
)
from bots.xau_screenshot.models import (
    Direction,
    EmaPosition,
    MarketControl,
    RoomStatus,
    RuleEvaluation,
    Signal,
    StructureState,
    TransitionDirection,
)


def completed_label(candle: Candle, with_date: bool = False) -> str:
    """How a completed candle is named to the trader: by its CLOSE time, with its open-close span.

    CoinDCX stamps each bar with its OPEN time (the engine and the log keep that); the chart labels bars by open
    time too, so the span keeps both readings visible: "closed 10:00 (09:45–10:00)".
    """
    close = candle.closes_at
    when = f"{close:%Y-%m-%d %H:%M}" if with_date else f"{close:%H:%M}"
    return f"closed {when} ({candle.opened_at:%H:%M}–{close:%H:%M})"


def next_close(candle: Candle) -> datetime:
    """Close time of the candle that follows a completed candle (the next one the coach will process)."""
    return candle.closes_at + BAR


# D4: the EMA-sequence phases are context labels, shown as these names (the codes E1/E2/E3 stay internal and in the
# learning log). E1/E2/E3 on screen mean the ladder entries only.
EMA_LABEL = {"E1": "EMA cross", "E2": "EMA retest", "E3": "EMA continuation", "NONE": "no EMA phase"}


class StructureContext(StrEnum):
    BREAKOUT_ACCEPTANCE = "BREAKOUT ACCEPTANCE"
    BREAKDOWN_ACCEPTANCE = "BREAKDOWN ACCEPTANCE"
    BREAKOUT_ATTEMPT = "BREAKOUT ATTEMPT"
    BREAKDOWN_ATTEMPT = "BREAKDOWN ATTEMPT"
    INSIDE_STRUCTURE = "INSIDE STRUCTURE"
    UNKNOWN = "UNKNOWN"


def structure_context(d: MarketDiagnostics) -> StructureContext:
    latest = d.latest
    if latest is None or d.bullish_break_level is None or d.bearish_break_level is None:
        return StructureContext.UNKNOWN
    if d.broke_above:
        return StructureContext.BREAKOUT_ACCEPTANCE
    if d.broke_below:
        return StructureContext.BREAKDOWN_ACCEPTANCE
    if latest.high > d.bullish_break_level:
        return StructureContext.BREAKOUT_ATTEMPT
    if latest.low < d.bearish_break_level:
        return StructureContext.BREAKDOWN_ATTEMPT
    return StructureContext.INSIDE_STRUCTURE


RULE_NAMES = {
    1: "Market control",
    2: "Live price vs 5 EMA",
    3: "Completed close vs 5 EMA",
    4: "Structure",
    5: "Room",
    6: "Structural SL",
}


def rule_failures(e: RuleEvaluation) -> list[tuple[int, str]]:
    """(rule number, reason) for each of the six rules that fails, for the side control (or structure) points to."""
    if e.signal is not Signal.WAIT:
        return []
    if e.control is MarketControl.BUYERS:
        side = Direction.BULLISH
    elif e.control is MarketControl.SELLERS:
        side = Direction.BEARISH
    else:
        failures = [(1, "market control is UNCLEAR")]
        if e.structure is StructureState.TRANSITION and e.transition_direction is TransitionDirection.UNCLEAR:
            failures.append((4, "structure is TRANSITION with no direction"))
        return failures

    want = EmaPosition.ABOVE if side is Direction.BULLISH else EmaPosition.BELOW
    supports = (
        e.structure is (StructureState.HH_HL if side is Direction.BULLISH else StructureState.LH_LL)
        or (
            e.structure is StructureState.TRANSITION
            and e.transition_direction
            is (TransitionDirection.BULLISH if side is Direction.BULLISH else TransitionDirection.BEARISH)
        )
    )
    failures = []
    if e.price_vs_ema is not want:
        failures.append((2, f"live price is not {want.value} the live 5 EMA ({e.price_vs_ema.value})"))
    if e.close_vs_ema is not want:
        failures.append((3, f"completed close is not {want.value} the 5 EMA ({e.close_vs_ema.value})"))
    if not supports:
        label = e.structure.value + (f"/{e.transition_direction.value}" if e.structure is StructureState.TRANSITION else "")
        failures.append((4, f"structure does not support the {side.value.lower()} side ({label})"))
    if e.room is not RoomStatus.YES:
        failures.append((5, f"room is {e.room.value}"))
    if e.structural_sl is None:
        failures.append((6, "no valid structural SL"))
    return failures


def missing_conditions(e: RuleEvaluation) -> list[str]:
    return [text for _, text in rule_failures(e)]


class MarketState(StrEnum):
    """Phase 2 (approved 2026-10-10): a descriptive one-to-one reading of the engine's structure result.

    Never an input to evaluate() and never a seventh rule.
    """

    TRENDING_BULLISH = "TRENDING BULLISH"
    TRENDING_BEARISH = "TRENDING BEARISH"
    TRANSITION = "TRANSITION"
    SIDEWAYS = "SIDEWAYS / NO COMMITMENT"
    UNCLEAR = "UNCLEAR"


def market_state(e: RuleEvaluation) -> MarketState:
    if e.structure is StructureState.HH_HL:
        return MarketState.TRENDING_BULLISH
    if e.structure is StructureState.LH_LL:
        return MarketState.TRENDING_BEARISH
    if e.structure is StructureState.TRANSITION:
        if e.transition_direction is TransitionDirection.UNCLEAR:
            return MarketState.SIDEWAYS
        return MarketState.TRANSITION
    return MarketState.UNCLEAR


def market_state_note(e: RuleEvaluation) -> str | None:
    """Approved qualifier: a trending state whose completed close is on the other side of EMA5."""
    state = market_state(e)
    if state is MarketState.TRENDING_BULLISH and e.close_vs_ema is EmaPosition.BELOW:
        return "close is below EMA5 inside a bullish structure"
    if state is MarketState.TRENDING_BEARISH and e.close_vs_ema is EmaPosition.ABOVE:
        return "close is above EMA5 inside a bearish structure"
    return None


def market_state_line(e: RuleEvaluation) -> str:
    state = market_state(e)
    text = f"MARKET STATE: {state.value}"
    if state is MarketState.TRANSITION:
        text += f" ({e.transition_direction.value.lower()} break)"
    note = market_state_note(e)
    return f"{text} — {note}" if note else text


SIDEWAYS_OBSERVATION = ("Swing highs and lows disagree and the close is inside both break levels; "
                        "no complete six-rule setup.")


@dataclass(frozen=True)
class CoachContext:
    diagnostics: MarketDiagnostics
    phase: Phase
    sequence: PhaseSequence | None
    sequence_times: dict[str, datetime]
    structure_context: StructureContext
    changes: list[str]
    missing: list[str]
    observation: str | None = None  # set only for SIDEWAYS / NO COMMITMENT (always WAIT by construction)
    series: CandleSeries | None = None  # the same candles the engine evaluated (for visualization only)
    marks: tuple[PhaseMark | None, ...] | None = None  # the existing phase_timeline marks (for the EMA journey view)
    previous: MarketDiagnostics | None = None  # the previous completed candle's existing evaluation (candle psychology)
    as_of: datetime | None = None  # when these candles were fetched (the analysis or live-check time)
    rules: Version = BUILTIN  # the rulebook version this context was evaluated with (Rule 5 room)

    @property
    def evaluation(self) -> RuleEvaluation:
        return self.diagnostics.evaluation

    @property
    def market_state(self) -> MarketState:
        return market_state(self.evaluation)

    @property
    def market_state_line(self) -> str:
        return market_state_line(self.evaluation)


def _changes(current: MarketDiagnostics, previous: MarketDiagnostics | None, cur_ctx: StructureContext,
             prev_ctx: StructureContext | None) -> list[str]:
    """Completed-candle facts only; live-price rules are not compared (the earlier live price is unknown)."""
    if previous is None or previous.latest is None:
        return ["No previous completed candle to compare."]
    c, p = current.evaluation, previous.evaluation
    lines = []
    if c.control is not p.control:
        lines.append(f"Control: {p.control.value} -> {c.control.value}")
    if c.close_vs_ema is not p.close_vs_ema:
        lines.append(f"Close vs 5 EMA: {p.close_vs_ema.value} -> {c.close_vs_ema.value}")
    cur_s = c.structure.value + (f"/{c.transition_direction.value}" if c.structure is StructureState.TRANSITION else "")
    prev_s = p.structure.value + (f"/{p.transition_direction.value}" if p.structure is StructureState.TRANSITION else "")
    if cur_s != prev_s:
        lines.append(f"Structure: {prev_s} -> {cur_s}")
    if cur_ctx is not prev_ctx:
        if cur_ctx is StructureContext.BREAKOUT_ACCEPTANCE:
            lines.append(f"Current candle closed above {current.bullish_break_level}; the previous candle did not.")
        elif cur_ctx is StructureContext.BREAKDOWN_ACCEPTANCE:
            lines.append(f"Current candle closed below {current.bearish_break_level}; the previous candle did not.")
        else:
            lines.append(f"Context: {prev_ctx.value if prev_ctx else 'n/a'} -> {cur_ctx.value}")
    return lines or ["No change in control, close vs 5 EMA, structure or break context."]


def build_context(series: CandleSeries, now: datetime, rules: Version | None = None) -> CoachContext:
    """`rules`: the rulebook version to evaluate with; None = the active version (callers that coach or replay a run
    pass it explicitly, so a whole run uses one version)."""
    if rules is None:
        from bots.xau_screenshot.rulebook import current

        rules = current().version
    min_room = rules.rules.min_room
    d = build_diagnostics(series, now, min_room=min_room)
    completed = series.completed
    marks, seq = phase_timeline(completed)
    phase = marks[-1].phase if completed and marks[-1] is not None else Phase.NONE

    times = {}
    if seq is not None:
        times["E1"] = completed[seq.e1].opened_at
        if seq.e2 is not None:
            times["E2"] = completed[seq.e2].opened_at
        if seq.e3 is not None:
            times["E3"] = completed[seq.e3].opened_at

    previous = None
    prev_ctx = None
    if len(completed) >= 2:
        previous = build_diagnostics(CandleSeries(completed[:-1], None), completed[-1].opened_at, min_room=min_room)
        prev_ctx = structure_context(previous)
    ctx = structure_context(d)

    return CoachContext(
        diagnostics=d,
        phase=phase,
        sequence=seq,
        sequence_times=times,
        structure_context=ctx,
        changes=_changes(d, previous, ctx, prev_ctx),
        missing=missing_conditions(d.evaluation),
        observation=SIDEWAYS_OBSERVATION if market_state(d.evaluation) is MarketState.SIDEWAYS else None,
        series=series,
        marks=tuple(marks),
        previous=previous,
        as_of=now,
        rules=rules,
    )
