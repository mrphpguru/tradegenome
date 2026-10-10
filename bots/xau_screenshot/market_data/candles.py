from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.config import CHART_TZ, EMA_LENGTH, TIMEFRAME_MINUTES
from bots.xau_screenshot.market_data.coindcx_client import MarketDataError

BAR = timedelta(minutes=TIMEFRAME_MINUTES)


@dataclass(frozen=True)
class Candle:
    opened_at: datetime
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal

    @property
    def closes_at(self) -> datetime:
        return self.opened_at + BAR


@dataclass(frozen=True)
class CandleSeries:
    completed: list[Candle]
    forming: Candle | None


def parse_candles(payload: dict) -> list[Candle]:
    if payload.get("s") != "ok" or not isinstance(payload.get("data"), list):
        raise MarketDataError(f"Unexpected CoinDCX payload: {str(payload)[:200]}")
    candles = {}
    for row in payload["data"]:
        try:
            candle = Candle(
                opened_at=datetime.fromtimestamp(int(row["time"]) / 1000, CHART_TZ),
                open=Decimal(str(row["open"])),
                high=Decimal(str(row["high"])),
                low=Decimal(str(row["low"])),
                close=Decimal(str(row["close"])),
            )
        except (KeyError, TypeError, ValueError) as e:
            raise MarketDataError(f"Malformed candle row: {row}") from e
        if not (candle.low <= min(candle.open, candle.close) and candle.high >= max(candle.open, candle.close)):
            raise MarketDataError(f"Inconsistent OHLC in candle row: {row}")
        candles[candle.opened_at] = candle
    return [candles[t] for t in sorted(candles)]


def split_forming(candles: list[Candle], now: datetime) -> CandleSeries:
    """Bars whose close time has not passed yet are still forming and never count as completed."""
    completed = [c for c in candles if c.closes_at <= now]
    forming = [c for c in candles if c.opened_at <= now < c.closes_at]
    return CandleSeries(completed=completed, forming=forming[-1] if forming else None)


def ema(closes: list[Decimal], length: int = EMA_LENGTH) -> list[Decimal]:
    """Standard EMA, alpha = 2/(length+1), seeded with the SMA of the first `length` closes.

    Returns one value per input close from index length-1 onward (aligned to the end of the input).
    """
    if len(closes) < length:
        return []
    alpha = Decimal(2) / Decimal(length + 1)
    value = sum(closes[:length]) / Decimal(length)
    values = [value]
    for close in closes[length:]:
        value = alpha * close + (1 - alpha) * value
        values.append(value)
    return values


def ema_with_live(last_ema: Decimal, live_price: Decimal, length: int = EMA_LENGTH) -> Decimal:
    """The EMA as the chart shows it while the current bar is forming."""
    alpha = Decimal(2) / Decimal(length + 1)
    return alpha * live_price + (1 - alpha) * last_ema
