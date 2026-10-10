"""Deterministic chart-fact extraction from completed candles (definitions approved 2026-10-08)."""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal

from bots.xau_screenshot.config import LEVEL_LOOKBACK_BARS, SWING_CONFIRM_BARS
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.models import MarketControl, StructureState, TransitionDirection


@dataclass(frozen=True)
class Swing:
    index: int
    price: Decimal


def swing_highs(candles: list[Candle], confirm: int = SWING_CONFIRM_BARS) -> list[Swing]:
    """High strictly greater than the highs of `confirm` bars before and after. Only fully confirmed swings."""
    out = []
    for i in range(confirm, len(candles) - confirm):
        neighbours = candles[i - confirm : i] + candles[i + 1 : i + 1 + confirm]
        if all(candles[i].high > n.high for n in neighbours):
            out.append(Swing(i, candles[i].high))
    return out


def swing_lows(candles: list[Candle], confirm: int = SWING_CONFIRM_BARS) -> list[Swing]:
    """Low strictly lower than the lows of `confirm` bars before and after. Only fully confirmed swings."""
    out = []
    for i in range(confirm, len(candles) - confirm):
        neighbours = candles[i - confirm : i] + candles[i + 1 : i + 1 + confirm]
        if all(candles[i].low < n.low for n in neighbours):
            out.append(Swing(i, candles[i].low))
    return out


@dataclass(frozen=True)
class StructureReading:
    state: StructureState
    transition_direction: TransitionDirection
    recent_swing_high: Decimal | None
    recent_swing_low: Decimal | None


def market_structure(candles: list[Candle], highs: list[Swing], lows: list[Swing]) -> StructureReading:
    recent_high = highs[-1].price if highs else None
    recent_low = lows[-1].price if lows else None
    if len(highs) < 2 or len(lows) < 2 or not candles:
        return StructureReading(StructureState.UNCLEAR, TransitionDirection.UNCLEAR, recent_high, recent_low)

    higher_high = highs[-1].price > highs[-2].price
    lower_high = highs[-1].price < highs[-2].price
    higher_low = lows[-1].price > lows[-2].price
    lower_low = lows[-1].price < lows[-2].price

    if higher_high and higher_low:
        return StructureReading(StructureState.HH_HL, TransitionDirection.UNCLEAR, recent_high, recent_low)
    if lower_high and lower_low:
        return StructureReading(StructureState.LH_LL, TransitionDirection.UNCLEAR, recent_high, recent_low)

    close = candles[-1].close
    if close > recent_high:
        direction = TransitionDirection.BULLISH
    elif close < recent_low:
        direction = TransitionDirection.BEARISH
    else:
        direction = TransitionDirection.UNCLEAR
    return StructureReading(StructureState.TRANSITION, direction, recent_high, recent_low)


def market_control(candles: list[Candle]) -> MarketControl:
    if len(candles) < 2:
        return MarketControl.UNCLEAR
    current, previous = candles[-1], candles[-2]
    span = current.high - current.low
    if span <= 0:
        return MarketControl.UNCLEAR
    position = (current.close - current.low) / span
    if current.close > current.open and position * 3 >= 2 and current.close > previous.close:
        return MarketControl.BUYERS
    if current.close < current.open and position * 3 <= 1 and current.close < previous.close:
        return MarketControl.SELLERS
    return MarketControl.UNCLEAR


def support_resistance(
    candles: list[Candle],
    highs: list[Swing],
    lows: list[Swing],
    lookback: int = LEVEL_LOOKBACK_BARS,
) -> tuple[Decimal | None, Decimal | None]:
    """Nearest confirmed swing low below / swing high above the completed close, within the last `lookback` bars."""
    if not candles:
        return None, None
    close = candles[-1].close
    first = len(candles) - lookback
    supports = [s.price for s in lows if s.index >= first and s.price < close]
    resistances = [s.price for s in highs if s.index >= first and s.price > close]
    return (max(supports) if supports else None), (min(resistances) if resistances else None)
