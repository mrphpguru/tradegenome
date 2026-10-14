"""Session calendar contract: closed windows, trading days, bucket alignment and the session series policy.

Timeframes are named by label ("1M", "3M", "5M", "15M", "1H", "4H") so that callers need no market-specific type.
Alignment belongs to the calendar, not the core (architecture finding F5).
"""
from __future__ import annotations

from collections.abc import Mapping
from datetime import date, datetime
from typing import Protocol

from bots.tradegenome_sentinel.data.bars import Bar
from bots.tradegenome_sentinel.data.session_series import SessionSeries


class SessionCalendar(Protocol):
    version: str  # the definition whose calendar this is, e.g. "lq-0.5"
    timeframes: tuple[str, ...]

    def closed(self, t: datetime) -> str | None: ...

    def trading_day(self, t: datetime) -> date | None: ...

    def trading_day_close(self, d: date) -> datetime: ...

    def next_trading_day(self, d: date) -> date: ...

    def bucket_open(self, t: datetime, tf: str) -> datetime: ...

    def build_series(self, m1: Mapping[datetime, Bar], end: datetime) -> dict[str, SessionSeries]: ...
