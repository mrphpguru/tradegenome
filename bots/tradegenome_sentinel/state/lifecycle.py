"""lq-0.2 lifecycle timing rules for a given level or zone (§1.5–§1.8 of 01_DEFINITIONS_LQ_0_2.md).

Only open-market data is read: 1M entries of the session series (closed minutes are not in it). A level crossed
during a closed window is therefore taken at the first open-market minute that still trades beyond it — or not at
all, if price is back by the reopen. An invalid open-market entry before the event makes the outcome unknowable:
GAP is returned with that entry's time (the caller drops the level / zone — §3.2 reset).
"""
from __future__ import annotations

import bisect
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.data.sessions import closed

TICK = Decimal("0.01")
TAKEN, TOUCHED, INVALIDATED, GAP = "taken", "touched", "invalidated", "gap"
BUY_SIDE, SELL_SIDE = "buy_side", "sell_side"


@dataclass(frozen=True)
class Outcome:
    kind: str  # taken | touched | invalidated | gap
    at: datetime  # close of the bar that showed it (gap: close of the invalid entry)


def _scan(series: SessionSeries, after: datetime, until: datetime | None, hit) -> Outcome | None:
    entries, closes = series.entries, series._closes  # the hot loop of a live rebuild: no per-entry property reads
    stop = len(entries) if until is None else bisect.bisect_right(closes, until)
    for i in range(series.first_index_from(after), stop):
        bar = entries[i].bar
        if bar is None:
            return Outcome(GAP, closes[i])
        kind = hit(bar)
        if kind:
            return Outcome(kind, closes[i])
    return None


def taken(m1: SessionSeries, level: Decimal, side: str, after: datetime, until: datetime | None = None,
          tick: Decimal = TICK) -> Outcome | None:
    """First open-market 1M bar (opening at or after `after`) that trades at least one tick beyond the level."""
    if side == BUY_SIDE:
        return _scan(m1, after, until, lambda b: TAKEN if b.high >= level + tick else None)
    return _scan(m1, after, until, lambda b: TAKEN if b.low <= level - tick else None)


def touched(m1: SessionSeries, top: Decimal, bottom: Decimal, after: datetime,
            until: datetime | None = None) -> Outcome | None:
    return _scan(m1, after, until, lambda b: TOUCHED if b.low <= top and b.high >= bottom else None)


def invalidated(own_tf: SessionSeries, top: Decimal, bottom: Decimal, bullish: bool, after: datetime,
                until: datetime | None = None) -> Outcome | None:
    """First own-timeframe session close beyond the far side (bullish zone: close < bottom)."""
    return _scan(own_tf, after, until,
                 lambda b: INVALIDATED if (b.close < bottom if bullish else b.close > top) else None)


def age_bars(own_tf: SessionSeries, confirmed_at: datetime, t: datetime) -> int:
    """Session bars of the fact's own timeframe that opened at/after its confirmation and closed by t."""
    return sum(1 for e in own_tf.upto(t) if e.opened_at >= confirmed_at)


def open_minutes(a: datetime, b: datetime) -> int:
    """Open-market minutes in [a, b) — the clock for wall-time limits such as the POI usable window."""
    n, t = 0, a
    while t < b:
        n += closed(t) is None
        t += timedelta(minutes=1)
    return n
