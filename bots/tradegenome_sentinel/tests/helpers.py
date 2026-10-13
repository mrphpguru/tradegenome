"""Hand-built deterministic 1M bars for tests (no random data)."""
from __future__ import annotations

from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe

T0 = datetime(2026, 3, 2, 0, 0, tzinfo=UTC)  # a Monday, 00:00 UTC: aligned to every timeframe
MINUTE = timedelta(minutes=1)


def minute_bar(i: int, start: datetime = T0, volume: Decimal | None = Decimal("1.001")) -> Bar:
    """Bar i: open 100+i, high open+2, low open−1, close open+1 (so the series is deterministic and distinct)."""
    o = Decimal(100 + i)
    return Bar(Timeframe.M1, start + MINUTE * i, o, o + 2, o - 1, o + 1, volume)


def minutes(n: int, start: datetime = T0, skip: tuple[int, ...] = ()) -> dict[datetime, Bar]:
    return {b.opened_at: b for b in (minute_bar(i, start) for i in range(n) if i not in skip)}


def row(b: Bar) -> dict:
    return {"time": int(b.opened_at.timestamp() * 1000), "open": b.open, "high": b.high, "low": b.low,
            "close": b.close, "volume": b.volume}
