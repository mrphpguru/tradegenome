"""Vision fact contract (what the chart shows) and rule-engine result (what the rules allow).

The vision contract deliberately has no signal field: BUY/SELL/WAIT is decided
only by the deterministic rule engine in rules.py. Every key is required (values
may be null/UNCLEAR) so a provider that drops a field fails validation instead of
silently defaulting.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
from enum import StrEnum
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, model_validator

from bots.xau_screenshot.config import SYMBOL, TIMEFRAME


class MarketControl(StrEnum):
    BUYERS = "BUYERS"
    SELLERS = "SELLERS"
    UNCLEAR = "UNCLEAR"


class EmaPosition(StrEnum):
    ABOVE = "ABOVE"
    BELOW = "BELOW"
    UNCLEAR = "UNCLEAR"


class StructureState(StrEnum):
    HH_HL = "HH_HL"
    LH_LL = "LH_LL"
    TRANSITION = "TRANSITION"
    UNCLEAR = "UNCLEAR"


class TransitionDirection(StrEnum):
    BULLISH = "BULLISH"
    BEARISH = "BEARISH"
    UNCLEAR = "UNCLEAR"


class RoomStatus(StrEnum):
    YES = "YES"
    NO = "NO"
    UNCLEAR = "UNCLEAR"


class LevelStatus(StrEnum):
    FOUND = "FOUND"
    NONE_IN_LOOKBACK = "NONE_IN_LOOKBACK"
    UNCLEAR = "UNCLEAR"


class RoomReason(StrEnum):
    OPPOSING_LEVEL = "OPPOSING_LEVEL"
    BREAKOUT_NO_RESISTANCE = "BREAKOUT_NO_RESISTANCE"
    BREAKDOWN_NO_SUPPORT = "BREAKDOWN_NO_SUPPORT"
    UNCLEAR = "UNCLEAR"


class Signal(StrEnum):
    BUY = "BUY"
    SELL = "SELL"
    WAIT = "WAIT"


class Direction(StrEnum):
    BULLISH = "BULLISH"
    BEARISH = "BEARISH"


Price = Annotated[float, Field(gt=0)] | None


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid", frozen=True, strict=True)


class CompletedCandle(_Strict):
    timestamp: str | None
    open: Price
    high: Price
    low: Price
    close: Price

    @model_validator(mode="after")
    def _ohlc_consistent(self) -> CompletedCandle:
        body = [v for v in (self.open, self.close) if v is not None]
        if self.high is not None and any(v > self.high for v in body):
            raise ValueError("candle high is below open/close")
        if self.low is not None and any(v < self.low for v in body):
            raise ValueError("candle low is above open/close")
        if self.high is not None and self.low is not None and self.low > self.high:
            raise ValueError("candle low is above high")
        return self


class Ema5(_Strict):
    visible: bool
    value: Price
    price_vs_ema: EmaPosition
    close_vs_ema: EmaPosition


class Structure(_Strict):
    state: StructureState
    transition_direction: TransitionDirection
    recent_swing_high: Price
    recent_swing_low: Price


class Levels(_Strict):
    """NONE_IN_LOOKBACK means the full lookback window was checked and holds no confirmed opposing
    swing level. It is distinct from UNCLEAR (could not be determined) and never implies unlimited room."""

    nearest_support: Price
    support_status: LevelStatus
    nearest_resistance: Price
    resistance_status: LevelStatus

    @model_validator(mode="after")
    def _status_matches_value(self) -> Levels:
        for value, status, name in (
            (self.nearest_support, self.support_status, "support"),
            (self.nearest_resistance, self.resistance_status, "resistance"),
        ):
            if (status is LevelStatus.FOUND) != (value is not None):
                raise ValueError(f"{name}_status must be FOUND exactly when nearest_{name} is set")
        return self


class DataQuality(_Strict):
    chart_readable: bool
    price_scale_readable: bool
    ema_readable: bool
    candle_readable: bool
    structure_readable: bool


class VisionFacts(_Strict):
    symbol: Literal["XAU-USDT"]
    timeframe: Literal["15m"]
    completed_candle: CompletedCandle
    ema_5: Ema5
    market_control: MarketControl
    structure: Structure
    levels: Levels
    data_quality: DataQuality

    @classmethod
    def from_json(cls, text: str) -> VisionFacts:
        return cls.model_validate_json(text)

    @classmethod
    def unclear(cls) -> VisionFacts:
        return cls(
            symbol=SYMBOL,
            timeframe=TIMEFRAME,
            completed_candle=CompletedCandle(timestamp=None, open=None, high=None, low=None, close=None),
            ema_5=Ema5(
                visible=False,
                value=None,
                price_vs_ema=EmaPosition.UNCLEAR,
                close_vs_ema=EmaPosition.UNCLEAR,
            ),
            market_control=MarketControl.UNCLEAR,
            structure=Structure(
                state=StructureState.UNCLEAR,
                transition_direction=TransitionDirection.UNCLEAR,
                recent_swing_high=None,
                recent_swing_low=None,
            ),
            levels=Levels(
                nearest_support=None,
                support_status=LevelStatus.UNCLEAR,
                nearest_resistance=None,
                resistance_status=LevelStatus.UNCLEAR,
            ),
            data_quality=DataQuality(
                chart_readable=False,
                price_scale_readable=False,
                ema_readable=False,
                candle_readable=False,
                structure_readable=False,
            ),
        )


@dataclass(frozen=True)
class RuleEvaluation:
    control: MarketControl
    price_vs_ema: EmaPosition
    close_vs_ema: EmaPosition
    structure: StructureState
    transition_direction: TransitionDirection
    room: RoomStatus
    room_points: Decimal | None  # price points from the completed close
    room_reason: RoomReason
    structural_sl: Decimal | None
    signal: Signal
