"""CoinDCX candles -> the same structured facts contract the vision layer produces, for the unchanged rule engine."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.xau_screenshot.config import EMA_MIN_BARS, LEVEL_LOOKBACK_BARS, SWING_CONFIRM_BARS, SYMBOL, TIMEFRAME
from bots.xau_screenshot.market_data.candles import CandleSeries, ema, ema_with_live
from bots.xau_screenshot.market_data.structure import (
    market_control,
    market_structure,
    support_resistance,
    swing_highs,
    swing_lows,
)
from bots.xau_screenshot.models import (
    CompletedCandle,
    DataQuality,
    Ema5,
    EmaPosition,
    LevelStatus,
    Levels,
    Structure,
    VisionFacts,
)
from bots.xau_screenshot.rules import expected_completed_candle_open


@dataclass(frozen=True)
class MarketSnapshot:
    facts: VisionFacts
    expected_candle: datetime
    completed_bars: int
    live_price: Decimal | None
    live_ema: Decimal | None
    completed_ema: Decimal | None


def _position(price: Decimal | None, reference: Decimal | None) -> EmaPosition:
    if price is None or reference is None or price == reference:
        return EmaPosition.UNCLEAR
    return EmaPosition.ABOVE if price > reference else EmaPosition.BELOW


def _level_status(level: Decimal | None, completed_bars: int) -> LevelStatus:
    """NONE_IN_LOOKBACK only when the full lookback window exists and holds no qualifying swing."""
    if level is not None:
        return LevelStatus.FOUND
    return LevelStatus.NONE_IN_LOOKBACK if completed_bars >= LEVEL_LOOKBACK_BARS else LevelStatus.UNCLEAR


def _f(value: Decimal | None) -> float | None:
    return None if value is None else float(value)


def build_facts(series: CandleSeries, now: datetime) -> MarketSnapshot:
    expected = expected_completed_candle_open(now)
    completed = series.completed
    if not completed:
        return MarketSnapshot(VisionFacts.unclear(), expected, 0, None, None, None)

    last = completed[-1]
    candle_fresh = last.opened_at == expected

    ema_values = ema([c.close for c in completed])
    ema_ready = len(completed) >= EMA_MIN_BARS and bool(ema_values)
    completed_ema = ema_values[-1] if ema_ready else None

    forming = series.forming
    live_price = forming.close if forming is not None and forming.opened_at == last.closes_at else None
    live_ema = ema_with_live(completed_ema, live_price) if completed_ema is not None and live_price is not None else None

    highs = swing_highs(completed)
    lows = swing_lows(completed)
    structure = market_structure(completed, highs, lows)
    support, resistance = support_resistance(completed, highs, lows)

    facts = VisionFacts(
        symbol=SYMBOL,
        timeframe=TIMEFRAME,
        completed_candle=CompletedCandle(
            timestamp=f"{last.opened_at:%Y-%m-%d %H:%M}",
            open=_f(last.open),
            high=_f(last.high),
            low=_f(last.low),
            close=_f(last.close),
        ),
        ema_5=Ema5(
            visible=ema_ready,
            value=_f(completed_ema),
            price_vs_ema=_position(live_price, live_ema),
            close_vs_ema=_position(last.close, completed_ema),
        ),
        market_control=market_control(completed),
        structure=Structure(
            state=structure.state,
            transition_direction=structure.transition_direction,
            recent_swing_high=_f(structure.recent_swing_high),
            recent_swing_low=_f(structure.recent_swing_low),
        ),
        levels=Levels(
            nearest_support=_f(support),
            support_status=_level_status(support, len(completed)),
            nearest_resistance=_f(resistance),
            resistance_status=_level_status(resistance, len(completed)),
        ),
        data_quality=DataQuality(
            chart_readable=True,
            price_scale_readable=True,
            ema_readable=ema_ready,
            candle_readable=candle_fresh,
            structure_readable=len(completed) >= 2 * SWING_CONFIRM_BARS + 1,
        ),
    )
    return MarketSnapshot(facts, expected, len(completed), live_price, live_ema, completed_ema)
