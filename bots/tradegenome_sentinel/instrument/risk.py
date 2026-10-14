"""Risk-policy contract: per instrument, carried inside a research plan (architecture §3.3, §6). Values live in the
adapter or the plan, never in the engine or a module."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import timedelta
from decimal import Decimal


@dataclass(frozen=True)
class RiskPolicy:
    version: str
    min_room: Decimal | None  # price points; None → no point floor
    min_rr: Decimal  # gross: room >= min_rr × stop_distance
    stop_sanity_atr: tuple[str, Decimal]  # (timeframe, multiple): stop_distance >= multiple × ATR(timeframe)
    max_entries_per_day: int
    daily_stop_r: Decimal
    max_hold: timedelta
