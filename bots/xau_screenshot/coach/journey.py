"""Phase 3 — EMA Journey. A readable view of the existing E1/E2/E3 marks; it detects nothing itself.

Every step comes from `phase_timeline` (stored on CoachContext as `marks` / `sequence`). The only arithmetic
here is counting completed candles since E1 against the approved E2 window. E1/E2/E3 are labels only.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.coach.context import E2_WINDOW_BARS, CoachContext, Phase, ema_by_index
from bots.xau_screenshot.models import Direction

JOURNEY_NOTE = "E1/E2/E3 describe the EMA path. BUY/SELL/WAIT comes only from the six rules."

OBSERVED, PENDING, EXPIRED, NEEDS_E2 = "observed", "pending", "expired", "needs_e2"
_SYMBOL = {OBSERVED: "✓", PENDING: "○", EXPIRED: "✗", NEEDS_E2: "–"}


def _p(value: Decimal | None) -> str:
    return "n/a" if value is None else str(value.quantize(Decimal("0.01"), rounding=ROUND_DOWN))


@dataclass(frozen=True)
class JourneyStep:
    label: str  # E1 | E2 | E3
    status: str  # observed | pending | expired | needs_e2
    opened_at: datetime | None
    text: str

    @property
    def symbol(self) -> str:
        return _SYMBOL[self.status]


@dataclass(frozen=True)
class Journey:
    direction: Direction
    steps: tuple[JourneyStep, JourneyStep, JourneyStep]
    this_candle: Phase
    since_e1: int
    previous: str | None
    alignment: str
    e2_ref: tuple[datetime, Decimal] | None  # E2 candle high (bullish) / low (bearish): the E3 definition's level
    e2_ring: tuple[datetime, Decimal] | None  # engine EMA5 at the E2 candle

    @property
    def header(self) -> str:
        e1 = self.steps[0].opened_at
        return f"EMA JOURNEY — {self.direction.value.lower()}, since {e1:%H:%M}   ·   this candle: {self.this_candle.value}"

    @property
    def lines(self) -> tuple[str, ...]:
        rows = [f"{s.symbol} {s.label} {s.text}" for s in self.steps]
        if self.previous:
            rows.append(self.previous)
        return (*rows, self.alignment, JOURNEY_NOTE)

    @property
    def one_line(self) -> str:
        parts = []
        for s in self.steps:
            when = f" {s.opened_at:%H:%M}" if s.status == OBSERVED else ""
            parts.append(f"{s.label} {s.symbol}{when}")
        return f"EMA journey: {' → '.join(parts)} (this candle: {self.this_candle.value})"


def _previous(ctx: CoachContext, e1: int) -> str | None:
    marks = ctx.marks
    start = next((i for i in range(e1 - 1, -1, -1) if marks[i] is not None and marks[i].phase is Phase.E1), None)
    if start is None:
        return None
    reached = {m.phase for m in marks[start + 1:e1] if m is not None}
    if Phase.E3 in reached:
        how = "complete: E1 → E2 → E3"
    elif Phase.E2 in reached:
        how = "reached E2"
    else:
        how = "E1 only"
    lasted = e1 - start
    candles = "candle" if lasted == 1 else "candles"
    when = ctx.series.completed[start].opened_at
    return f"Previous: {marks[start].direction.value.lower()} journey from {when:%H:%M} lasted {lasted} {candles} ({how})"


def build_journey(ctx: CoachContext) -> Journey | None:
    seq, marks = ctx.sequence, ctx.marks
    if seq is None or marks is None or ctx.series is None:
        return None
    completed = ctx.series.completed
    ema = ema_by_index(completed)  # the engine's own EMA5 over the same closes
    bullish = seq.direction is Direction.BULLISH
    side = "above" if bullish else "below"
    since = len(completed) - 1 - seq.e1

    c1 = completed[seq.e1]
    e1 = JourneyStep("E1", OBSERVED, c1.opened_at, f"{c1.opened_at:%H:%M}  close {c1.close} {side} EMA5 {_p(ema[seq.e1])}")

    e2_ref = e2_ring = None
    if seq.e2 is not None:
        c2 = completed[seq.e2]
        touch = f"low {c2.low}" if bullish else f"high {c2.high}"
        e2 = JourneyStep("E2", OBSERVED, c2.opened_at,
                         f"{c2.opened_at:%H:%M}  {touch} came back to EMA5 {_p(ema[seq.e2])}; close {c2.close} held {side}")
        e2_ref = (c2.opened_at, c2.high if bullish else c2.low)
        e2_ring = (c2.opened_at, ema[seq.e2])
    elif since < E2_WINDOW_BARS:
        where = "E1 is this candle" if since == 0 else f"candle {since} of {E2_WINDOW_BARS} after E1"
        e2 = JourneyStep("E2", PENDING, None, f"not observed ({where})")
    else:
        e2 = JourneyStep("E2", EXPIRED, None, f"not observed within {E2_WINDOW_BARS} candles after E1")

    if seq.e3 is not None:
        c3 = completed[seq.e3]
        ref_name = "high" if bullish else "low"
        e3 = JourneyStep("E3", OBSERVED, c3.opened_at,
                         f"{c3.opened_at:%H:%M}  close {c3.close} {side} the E2 {ref_name} {e2_ref[1]}")
    elif seq.e2 is not None:
        ref_name = "high" if bullish else "low"
        e3 = JourneyStep("E3", PENDING, None, f"not observed (no completed close {side} the E2 {ref_name} {e2_ref[1]})")
    else:
        e3 = JourneyStep("E3", NEEDS_E2, None, "needs E2 first")

    this_candle = marks[-1].phase if marks and marks[-1] is not None else Phase.NONE
    alignment = f"{seq.direction.value.capitalize()} EMA journey inside {ctx.market_state.value} structure."
    return Journey(seq.direction, (e1, e2, e3), this_candle, since, _previous(ctx, seq.e1), alignment, e2_ref, e2_ring)


def journey_lines(ctx: CoachContext) -> tuple[str, ...]:
    j = build_journey(ctx)
    if j is None:
        return ("EMA JOURNEY — no E1 in the available candles", JOURNEY_NOTE)
    return (j.header, *j.lines)


def journey_one_line(ctx: CoachContext) -> str:
    j = build_journey(ctx)
    return "EMA journey: no E1 in the available candles" if j is None else j.one_line
