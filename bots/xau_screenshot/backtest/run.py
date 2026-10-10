"""Signals -> trades: one simulated position at a time; signals generated while one is open are counted and skipped."""
from __future__ import annotations

from collections.abc import Mapping, Sequence
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.backtest.history import Bar
from bots.xau_screenshot.backtest.replay import Point
from bots.xau_screenshot.backtest.simulate import BASELINE, OPEN_AT_END, Trade, simulate_trade
from bots.xau_screenshot.market_data.candles import BAR
from bots.xau_screenshot.models import Signal

SIDES = ("BUY", "SELL")


@dataclass
class Result:
    mode: str
    trades: list[Trade] = field(default_factory=list)
    signals: dict[str, int] = field(default_factory=lambda: dict.fromkeys(SIDES, 0))
    skipped_open: dict[str, int] = field(default_factory=lambda: dict.fromkeys(SIDES, 0))
    evaluated: int = 0
    not_evaluable: int = 0
    waits: int = 0
    first_candle: datetime | None = None
    last_candle: datetime | None = None


def _bar_open(t: datetime) -> datetime:
    return t.replace(minute=t.minute - t.minute % 15, second=0, microsecond=0)


def simulate_all(points: Sequence[Point], minutes: Mapping[datetime, Bar], mode: str = BASELINE) -> Result:
    points = sorted(points, key=lambda p: p.candle.opened_at)
    emas = {p.candle.opened_at: p.completed_ema for p in points if p.signal is not None}

    def ema_before(t: datetime) -> Decimal | None:  # EMA5 of the last completed 15m candle at minute t
        return emas.get(_bar_open(t) - BAR)

    last_minute = max(minutes) if minutes else datetime.min
    result = Result(mode)
    busy_until: datetime | None = None
    for p in points:
        if p.signal is None:
            result.not_evaluable += 1
            continue
        result.evaluated += 1
        result.first_candle = result.first_candle or p.candle.opened_at
        result.last_candle = p.candle.opened_at
        if p.signal is Signal.WAIT:
            result.waits += 1
            continue
        side = p.signal.value
        result.signals[side] += 1
        if busy_until is not None and p.decided_at < busy_until:
            result.skipped_open[side] += 1
            continue
        trade = simulate_trade(side, p.entry_at, p.entry_price, minutes, ema_before, last_minute, mode,
                               p.candle.opened_at)
        result.trades.append(trade)
        busy_until = trade.exit_at if trade.outcome != OPEN_AT_END else trade.exit_at + timedelta(days=36500)
    return result
