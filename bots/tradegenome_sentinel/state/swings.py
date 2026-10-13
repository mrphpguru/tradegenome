"""Swing confirmation over a session series (lq-0.1 §1.1, unchanged definition; lq-0.2 §1.1 series rules).

Swing high at entry i: high >= the k entries before and > the k entries after (mirror for lows). All 2k + 1 entries
must be valid and in one contiguous run (no invalid entry inside; closed-window buckets are simply not in the
series). Confirmed at the close of entry i + k — never earlier.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.state.indicators import segments

SWING_K = 2
HIGH, LOW = "high", "low"


@dataclass(frozen=True)
class Swing:
    kind: str
    opened_at: datetime  # the pivot entry
    price: Decimal
    confirmed_at: datetime


def swings(series: SessionSeries, k: int = SWING_K) -> list[Swing]:
    out = []
    for run in segments(series):
        for i in range(k, len(run) - k):
            left, right, b = run[i - k:i], run[i + 1:i + 1 + k], run[i].bar
            confirm = run[i + k].closes_at
            if all(b.high >= x.bar.high for x in left) and all(b.high > x.bar.high for x in right):
                out.append(Swing(HIGH, run[i].opened_at, b.high, confirm))
            if all(b.low <= x.bar.low for x in left) and all(b.low < x.bar.low for x in right):
                out.append(Swing(LOW, run[i].opened_at, b.low, confirm))
    return sorted(out, key=lambda s: (s.confirmed_at, s.opened_at, s.kind))
