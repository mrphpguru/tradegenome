"""Senior mode: a short, evidence-only explanation of the engine's reading. The engine's decision is final."""
from __future__ import annotations

from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.coach.context import (
    E2_TOLERANCE,
    EMA_LABEL,
    CoachContext,
    Phase,
    StructureContext,
    completed_label,
    rule_failures,
)
from bots.xau_screenshot.coach.journey import JOURNEY_NOTE, journey_lines, journey_one_line
from bots.xau_screenshot.coach.location import location_lines, location_one_line
from bots.xau_screenshot.coach.psychology import candle_psychology
from bots.xau_screenshot.models import EmaPosition, MarketControl, RoomReason, RoomStatus, StructureState

FORBIDDEN_PHRASES = (
    "will ", "going to", "guarantee", "sure thing", "can't lose", "cannot lose", "must buy", "must sell",
    "should buy", "should sell", "don't miss", "last chance", "make it back", "recover", "easy money",
    "explode", "to the moon", "certain", "definitely",
)

_STRUCTURE = {
    StructureState.HH_HL: "HH/HL",
    StructureState.LH_LL: "LH/LL",
    StructureState.TRANSITION: "TRANSITION",
    StructureState.UNCLEAR: "UNCLEAR",
}


def _p(value: Decimal | None, places: str = "0.01") -> str:
    return "n/a" if value is None else str(Decimal(value).quantize(Decimal(places), rounding=ROUND_DOWN))


def _pct(value: Decimal | None) -> str:
    return "n/a" if value is None else f"{int(value * 100)}%"


def ema_sentence(ctx: CoachContext) -> str:
    d, e = ctx.diagnostics, ctx.evaluation
    close = d.latest.close if d.latest else None
    close_part = f"The completed close {close} is {e.close_vs_ema.value} the 5 EMA ({_p(d.snapshot.completed_ema)})"
    if e.close_vs_ema is EmaPosition.UNCLEAR:
        close_part = "The completed close vs the 5 EMA is UNCLEAR"
    if e.price_vs_ema is e.close_vs_ema and e.price_vs_ema is not EmaPosition.UNCLEAR:
        return f"{close_part}, and live price is still {e.price_vs_ema.value} the live 5 EMA."
    return f"{close_part}; live price is {e.price_vs_ema.value} the live 5 EMA, so the two EMA readings disagree."


def structure_sentence(ctx: CoachContext) -> str:
    d = ctx.diagnostics
    hi = [str(s.price) for s in d.last_highs]
    lo = [str(s.price) for s in d.last_lows]
    swings = f"highs {' -> '.join(hi) or 'n/a'} ({d.high_comparison}), lows {' -> '.join(lo) or 'n/a'} ({d.low_comparison})"
    sc = ctx.structure_context
    if sc is StructureContext.BREAKOUT_ACCEPTANCE:
        return f"Structure: {swings}. The latest swing high {d.bullish_break_level} has been broken by a CLOSE."
    if sc is StructureContext.BREAKDOWN_ACCEPTANCE:
        return f"Structure: {swings}. The latest swing low {d.bearish_break_level} has been broken by a CLOSE."
    if sc is StructureContext.BREAKOUT_ATTEMPT:
        return f"Structure: {swings}. Price traded above the swing high {d.bullish_break_level}, but the close did not hold above it."
    if sc is StructureContext.BREAKDOWN_ATTEMPT:
        return f"Structure: {swings}. Price traded below the swing low {d.bearish_break_level}, but the close did not hold below it."
    return f"Structure: {swings}. The close is between the swing high {_p(d.bullish_break_level)} and swing low {_p(d.bearish_break_level)}."


def phase_sentence(ctx: CoachContext) -> str:
    t = ctx.sequence_times
    side = "above" if ctx.sequence and ctx.sequence.direction.value == "BULLISH" else "below"
    if ctx.phase is Phase.E1:
        return f"EMA cross on this candle: the first close {side} the 5 EMA after a close on the other side."
    if ctx.phase is Phase.E2:
        return (f"EMA retest on this candle: price came back to the 5 EMA (within {E2_TOLERANCE} points) and still "
                f"closed {side} it (EMA cross at {t['E1']:%H:%M}).")
    if ctx.phase is Phase.E3:
        return (f"EMA continuation on this candle: the close went beyond the EMA retest candle from {t['E2']:%H:%M} "
                f"(EMA cross at {t['E1']:%H:%M}).")
    if ctx.sequence is None:
        return "No EMA cross in the available candles."
    stages = ", ".join(f"{EMA_LABEL[k]} {v:%H:%M}" for k, v in t.items())
    return f"No new phase on this candle. Current EMA sequence: {stages}."


def teaching_question(ctx: CoachContext) -> str:
    e = ctx.evaluation
    sc = ctx.structure_context
    if sc in (StructureContext.BREAKOUT_ACCEPTANCE, StructureContext.BREAKDOWN_ACCEPTANCE):
        return "Why is a wick beyond the swing level not enough to call it a break?"
    if sc in (StructureContext.BREAKOUT_ATTEMPT, StructureContext.BREAKDOWN_ATTEMPT):
        return "Price traded beyond the swing level but closed back inside. What does that close tell you?"
    if e.control is MarketControl.UNCLEAR:
        return "Which part of the market-control rule did this candle fail, and what would the next candle need to show?"
    if e.price_vs_ema is not e.close_vs_ema:
        return "The completed close and the live price sit on different sides of the 5 EMA. Which rule does that affect?"
    if e.structure is StructureState.TRANSITION:
        return "Highs and lows disagree. What would need to happen for structure to become clean HH/HL or LH/LL?"
    if e.room is RoomStatus.NO:
        return "Where is the opposing level, and how many price points away is it from the completed close?"
    if ctx.phase is Phase.E2:
        return "Why does a retest that still closes on the accepted side of the 5 EMA matter?"
    return "Which of the six rules is the closest to failing right now, and why?"


def render_senior(ctx: CoachContext) -> str:
    d, e = ctx.diagnostics, ctx.evaluation
    room = e.room.value
    if e.room_reason is RoomReason.OPPOSING_LEVEL and e.room_points is not None:
        room += f" ({_p(e.room_points, '0.01')} points)"
    elif e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        room += f" ({e.room_reason.value})"

    psych = candle_psychology(ctx)
    candle = list(psych.sentences) if psych else ["There are not enough completed candles to describe this candle."]
    coach_lines = [*candle, ema_sentence(ctx), structure_sentence(ctx), phase_sentence(ctx)]
    if ctx.missing:
        coach_lines.append("Missing for a signal: " + "; ".join(ctx.missing) + ".")

    lines = [
        "XAU-USDT | 15M",
        "-------------------------",
        f"Candle: {completed_label(d.latest, with_date=True)}, latest completed" if d.latest else "Candle: n/a",
        f"Price: {d.snapshot.live_price if d.snapshot.live_price is not None else 'n/a'}",
        f"EMA5: {_p(d.snapshot.live_ema)}",
        "",
        f"Control: {e.control.value}",
        f"Structure: {_STRUCTURE[e.structure]}" + (f" ({e.transition_direction.value})" if e.structure is StructureState.TRANSITION else ""),
        f"EMA: {e.price_vs_ema.value}",
        f"Close: {e.close_vs_ema.value}" + (" EMA" if e.close_vs_ema is not EmaPosition.UNCLEAR else ""),
        f"Room: {room}",
        f"SL: {_p(e.structural_sl) if e.structural_sl is not None else 'UNCLEAR'}",
        "",
        f"EMA phase: {EMA_LABEL[ctx.phase.value]}",
        f"Context: {ctx.structure_context.value}",
        ctx.market_state_line,
        "",
        *journey_lines(ctx),
        "",
        "What changed:",
        *ctx.changes,
        "",
        "Senior Coach:",
        *coach_lines,
        "",
        "Entry location:",
        *location_lines(ctx),
        "",
        "Teaching question:",
        teaching_question(ctx),
        "",
        "Decision:",
        e.signal.value,
        "",
        "Your decision.",
    ]
    return "\n".join(lines)


def coach_summary(ctx: CoachContext) -> list[str]:
    """One or two sentences, straight from the engine's evaluation. Never a different decision."""
    e = ctx.evaluation
    if e.signal.value in ("BUY", "SELL"):
        return [f"All six rules currently support {e.signal.value}."]
    failures = rule_failures(e)
    if [n for n, _ in failures] == [2]:
        side = "below" if e.price_vs_ema is EmaPosition.BELOW else "above" if e.price_vs_ema is EmaPosition.ABOVE else "unclear vs"
        lines = [f"The completed candle satisfies rules 1, 3, 4, 5 and 6, but Rule 2 currently fails: live price is {side} EMA5."]
    else:
        lines = ["WAIT: " + "; ".join(f"Rule {n} {text}" for n, text in failures) + "."]
    if ctx.observation:
        lines.append(ctx.observation)
    return lines


def render_compact(ctx: CoachContext, question: str | None = None) -> str:
    d, e = ctx.diagnostics, ctx.evaluation
    snap = d.snapshot
    room = e.room.value
    if e.room_reason is RoomReason.OPPOSING_LEVEL and e.room_points is not None:
        room += f" ({_p(e.room_points, '0.01')} points)"
    elif e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        room += f" ({e.room_reason.value})"
    structure = _STRUCTURE[e.structure] + (f" ({e.transition_direction.value})" if e.structure is StructureState.TRANSITION else "")
    lines = [
        "XAU-USDT | 15M",
        f"Candle: {completed_label(d.latest)}" if d.latest else "Candle: n/a",
        f"Live: {snap.live_price if snap.live_price is not None else 'n/a'}",
        f"EMA5: {_p(snap.live_ema)} (live)",
        "",
        "Completed candle:",
        f"  Control: {e.control.value}",
        *([f"  {psych.one_line()}"] if (psych := candle_psychology(ctx)) else []),
        f"  Structure: {structure}",
        f"  Close vs EMA: {e.close_vs_ema.value}",
        f"  Room: {room}",
        f"  SL: {_p(e.structural_sl) if e.structural_sl is not None else 'UNCLEAR'}",
        f"  EMA phase: {EMA_LABEL[ctx.phase.value]} | {ctx.structure_context.value}",
        f"  {journey_one_line(ctx)}",
        f"  {location_one_line(ctx)}",
        f"  ({JOURNEY_NOTE})",
        "Live:",
        f"  Live price vs EMA: {e.price_vs_ema.value}",
        "",
        f"Decision: {e.signal.value}",
        ctx.market_state_line,
        "",
        "What changed:",
        *[f"- {c}" for c in ctx.changes],
        "",
        "Coach:",
        *[f'"{line}"' for line in coach_summary(ctx)],
    ]
    if question:
        lines += ["", "Question:", f'"{question}"']
    return "\n".join(lines)
