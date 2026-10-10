"""Shared synthetic-candle builders for the market-data tests."""
from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries

D = Decimal
T0 = datetime(2026, 10, 8, 0, 0, tzinfo=CHART_TZ)


def bar(i: int, o, h, l, c) -> Candle:
    return Candle(T0 + i * BAR, D(str(o)), D(str(h)), D(str(l)), D(str(c)))


def trend_bars(n: int, bullish: bool = True, start: str = "4000") -> list[Candle]:
    """Zig-zag trend: 4 impulse bars of 2.00 then 4 pullback bars of 1.00, repeating."""
    bars, mid = [], D(start)
    for i in range(n):
        step = D(2) if i % 8 < 4 else D(-1)
        if not bullish:
            step = -step
        o, c = mid, mid + step
        up = c > o
        h = max(o, c) + (D("0.3") if up else D("0.1"))
        l = min(o, c) - (D("0.1") if up else D("0.3"))
        bars.append(Candle(T0 + i * BAR, o, h, l, c))
        mid = c
    return bars


def series_with_forming(completed: list[Candle], live_offset: str) -> tuple[CandleSeries, datetime]:
    last = completed[-1]
    live = last.close + D(live_offset)
    forming = Candle(last.closes_at, last.close, max(last.close, live), min(last.close, live), live)
    now = last.closes_at + timedelta(minutes=5)
    return CandleSeries(completed=completed, forming=forming), now
