"""The EMA sequence — EMA cross (E1) → retest (E2) → continuation (E3) — over completed candles. Pure: no I/O.

Context labels only: they never change BUY/SELL/WAIT (the six-rule engine). Kept here, below every consumer, so the
live context and the backtest experiments share one definition.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
from enum import StrEnum

from bots.xau_screenshot.config import EMA_LENGTH, EMA_MIN_BARS
from bots.xau_screenshot.market_data.candles import Candle, ema
from bots.xau_screenshot.models import Direction
from bots.xau_screenshot.rulebook.builtin import V1

E2_WINDOW_BARS = V1.ema_retest_window  # 6 candles (locked in the rulebook)

E2_TOLERANCE = V1.ema_retest_tolerance  # 0.20 price points (locked in the rulebook)

class Phase(StrEnum):
    NONE = "NONE"
    E1 = "E1"
    E2 = "E2"
    E3 = "E3"

@dataclass(frozen=True)
class PhaseMark:
    phase: Phase
    direction: Direction
    index: int

@dataclass(frozen=True)
class PhaseSequence:
    """The current EMA sequence: the latest E1 and, if they followed, its E2 and E3."""

    direction: Direction
    e1: int
    e2: int | None
    e3: int | None

def ema_by_index(candles: list[Candle]) -> list[Decimal | None]:
    values = ema([c.close for c in candles])
    lead = EMA_LENGTH - 1
    return [None] * min(lead, len(candles)) + values

def _side(close: Decimal, ema_value: Decimal | None) -> Direction | None:
    if ema_value is None or close == ema_value:
        return None
    return Direction.BULLISH if close > ema_value else Direction.BEARISH

def phase_timeline(candles: list[Candle]) -> tuple[list[PhaseMark | None], PhaseSequence | None]:
    """One forward pass; the mark at index i depends only on candles[0..i]."""
    emas = ema_by_index(candles)
    marks: list[PhaseMark | None] = [None] * len(candles)
    seq: PhaseSequence | None = None
    first = max(EMA_MIN_BARS - 1, 1)

    for i in range(first, len(candles)):
        candle, value = candles[i], emas[i]
        prev_side = _side(candles[i - 1].close, emas[i - 1])
        side = _side(candle.close, value)

        if prev_side is not None and side is not None and side is not prev_side:
            seq = PhaseSequence(side, i, None, None)
            marks[i] = PhaseMark(Phase.E1, side, i)
            continue
        if seq is None or value is None:
            continue

        bullish = seq.direction is Direction.BULLISH
        if seq.e2 is None:
            if i - seq.e1 <= E2_WINDOW_BARS:
                touched = candle.low <= value + E2_TOLERANCE if bullish else candle.high >= value - E2_TOLERANCE
                held = candle.close > value if bullish else candle.close < value
                if touched and held:
                    seq = PhaseSequence(seq.direction, seq.e1, i, None)
                    marks[i] = PhaseMark(Phase.E2, seq.direction, i)
        elif seq.e3 is None:
            e2_candle = candles[seq.e2]
            if (bullish and candle.close > e2_candle.high) or (not bullish and candle.close < e2_candle.low):
                seq = PhaseSequence(seq.direction, seq.e1, seq.e2, i)
                marks[i] = PhaseMark(Phase.E3, seq.direction, i)

    return marks, seq
