"""ez-0.1 — entry / exit zones for the execution refinement panel (owner decision 2026-10-19). Read-only, never stored.

The zone-0.1 FVG / OB rules (facts/zones01.py: detection, lifecycle, R5-X1 `known_at`) run unchanged on every timeframe
the entry / exit selector offers (execution_selector.ENTRY_TFS + EXIT_TFS: 1M / 3M / 5M / 15M). zone-0.1 itself and its
accepted rows are untouched: this is a separate layer with its own version.

Window: an evaluation at instant T reads the minutes from `window_start(T)` = UTC midnight WARMUP_DAYS before T's UTC
date. Replay of a day evaluates from that day's window start, Live at T from T's, so both show the same rows for the
same day. From a later start the zones after the first day are the same (doc 30 Stage 2 contract, tested here too).

Rejection (owner): a closed candle of the zone's own timeframe that trades into the zone and closes outside it on the
trade side (bull: close > top; bear: close < bottom). No body-direction condition. R1 and R5–R7 of rej-0.1 apply
unchanged (bar after the zone exists, every minute present, zone live, within the observed lifecycle).

Trade levels per rejection, in price points: entry reference = the rejection close; stop = the zone's far edge
± STOP_BUFFER (bull: bottom − 0.5; bear: top + 0.5); risk = |entry − stop|. Display only; no orders.
"""
from __future__ import annotations

from collections.abc import Mapping
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START
from bots.tradegenome_sentinel.facts import rejection_quality as rq
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts import zones01_reject as zr
from bots.tradegenome_sentinel.facts import zones01_stream as zs

VERSION = "ez-0.1"
TFS = (Timeframe.M1, Timeframe.M3, Timeframe.M5, Timeframe.M15)
WARMUP_DAYS = 2
STOP_BUFFER = Decimal("0.5")
UTC = timezone.utc
RULE = ("closed candle of the zone's timeframe trades into the zone and closes outside it on the trade side "
        "(bull: close > top, bear: close < bottom)")


def window_start(t: datetime, history_start: datetime = HISTORY_START) -> datetime:
    day = datetime.combine(t.astimezone(UTC).date(), datetime.min.time(), UTC) - timedelta(days=WARMUP_DAYS)
    return max(history_start, day)


def closes_outside(q: z.Zone, bar) -> bool:
    if not (bar.low <= q.top and bar.high >= q.bottom):
        return False
    return bar.close > q.top if q.side == "bull" else bar.close < q.bottom


@dataclass(frozen=True)
class Entry:
    rejection: zr.Rejection
    side: str  # long | short
    entry: Decimal
    stop: Decimal
    risk: Decimal


def levels(q: z.Zone, x: zr.Rejection, buffer: Decimal = STOP_BUFFER) -> Entry:
    bull = q.side == "bull"
    stop = q.bottom - buffer if bull else q.top + buffer
    return Entry(x, "long" if bull else "short", x.close, stop, abs(x.close - stop))


@dataclass
class Result:
    view: zs.View
    entries: dict[str, tuple[Entry, ...]]  # by zone key
    start: datetime
    # ez-0.2 (facts/rejection_quality.py): one verdict per entry, same order; grades only, ez-0.1 is unchanged
    quality: dict[str, tuple[rq.Verdict, ...]] = field(default_factory=dict)


def evaluate(stream: zs.Stream, T: datetime, start: datetime, buffer: Decimal = STOP_BUFFER) -> Result:
    """`buffer`: the stop buffer in the market's price points (instrument/profile.py); the default is gold's."""
    view = zs.evaluate(stream, T, start, TFS)
    resolvers = {tf.label: zr._Resolver(stream, T, start, tf) for tf in TFS}
    out, quality, atrs = {}, {}, {}
    for tf, rows in view.zones.items():
        for k in rows:
            rj = zr.rejections(k, resolvers[tf], T, closes_outside)
            if rj:
                out[k.zone.key] = tuple(levels(k.zone, x, buffer) for x in rj)
                own = resolvers[tf].own
                if tf not in atrs:
                    atrs[tf] = rq.atr_series(own)
                quality[k.zone.key] = rq.grade(k.zone, own, atrs[tf], rj)
    return Result(view, out, start, quality)


def final_window(m1: Mapping[datetime, Bar], day_start: datetime, T: datetime, buffer: Decimal = STOP_BUFFER) -> Result:
    """Replay of the UTC day opening at `day_start`, over final data, evaluated at T (at most the day's end): the
    minutes of [window_start(day_start), T) — the window Live uses at any instant of that day."""
    start = window_start(day_start)
    return evaluate(zs.final({t: b for t, b in m1.items() if start <= t and b.closes_at <= T}), T, start, buffer)

