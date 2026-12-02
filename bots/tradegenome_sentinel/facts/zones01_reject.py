"""rej-0.1 — closed-candle rejection confirmation of zone-0.1 zones (doc 30 Stage 3). Read-only, never persisted.

The rule is the owner-approved P28 confirming candle (01_DEFINITIONS lq-0.1 §2.6; sr-0.1 §6.2), applied to every
zone-0.1 zone instead of sr-0.1's own 3M zone. No new threshold is introduced. A bar of the confirmation timeframe
(3M, P28's) closing at C is a rejection of zone q when, all evaluated on closed bars only:

  R1  the bar opens at or after q's confirmation (the whole bar is after the zone exists);
  R2  it traded into the zone: low <= top and high >= bottom (the touch test of zones01 / lq-0.1 §2.6);
  R3  it closes in the zone's direction: bull close > open, bear close < open;
  R4  it closes beyond the near edge: bull close > top, bear close < bottom;
  R5  every minute of the bar is present (an incomplete bar confirms nothing);
  R6  q is live at C: its state from its events with at <= C is not INVALIDATED / EXPIRED / UNKNOWN;
  R7  C is within q's observed lifecycle: no minute q's lifecycle has not read (absent, §8.3.1) closes by C.

Every qualifying bar is one rejection (a zone can be rejected again on a later retest). Timing follows R5-X1 Option A
like every zone-0.1 row: `known_at` = max(the zone's known_at, the resolution of every minute closing by C); on final
data it equals C. A rejection is published once and never revised: it reads only bars closed by C and zone events at
or before C. P28's decision availability for an engine is C + 20 s; this layer only states the confirmation.
"""
from __future__ import annotations

import bisect
from dataclasses import dataclass
from datetime import datetime

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, build
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts import zones01_stream as zs

VERSION = "rej-0.1"
CONFIRM_TF = Timeframe.M3  # P28's confirmation timeframe
ENDED = (z.INVALIDATED, z.EXPIRED, z.UNKNOWN)


@dataclass(frozen=True)
class Rejection:
    zone_key: str
    at: datetime  # C: the close of the confirming bar
    known_at: datetime
    opened_at: datetime
    open: object
    high: object
    low: object
    close: object
    n: int  # 1 = the zone's first rejection


def is_rejection(q: z.Zone, bar) -> bool:
    """R2–R4 on one closed bar."""
    if not (bar.low <= q.top and bar.high >= q.bottom):
        return False
    if q.side == "bull":
        return bar.close > bar.open and bar.close > q.top
    return bar.close < bar.open and bar.close < q.bottom


class _Resolver:
    """The R5-X1 resolution of the minutes present at T — the same rule as zones01_stream.evaluate (tested equal)."""

    def __init__(self, stream: zs.Stream, T: datetime, start: datetime, tf: Timeframe = CONFIRM_TF,
                 reuse: zs.SeriesReuse | None = None) -> None:
        latest = None if reuse is None else reuse.latest(T, start)
        if latest is not None:  # doc 96 B1c: the zone evaluation's own data + 1M series of this T (same rule, exact)
            self.data, self.m1 = latest
            self.own = reuse.own(tf)
        else:
            self.data = {t: a.bar for t, a in stream.arrivals.items()
                         if t >= start and a.bar.closes_at <= T and zs.present(stream, t, T)}
            with definition.active(z.CALENDAR):
                self.m1 = build(Timeframe.M1, self.data, None, T, start=start)
                self.own = self.m1 if tf is Timeframe.M1 else build(tf, self.data, {tf: aggregate(self.data, tf)}, T,
                                                                     start=start)
        self.closes, self.resolved = self.m1._closes, []
        for e in self.m1.entries:
            if e.valid:
                r = stream.arrivals[e.opened_at].available_at
            elif T >= z.deadline(e.opened_at):
                r = z.deadline(e.opened_at)
            else:
                break
            self.resolved.append(max(self.resolved[-1], r) if self.resolved else r)
        self.absent = [e.opened_at for e in self.m1.entries if not e.valid]

    def known(self, at: datetime, through: datetime) -> datetime | None:
        n = bisect.bisect_right(self.closes, through)
        if n > len(self.resolved):
            return None
        return max(at, self.resolved[n - 1]) if n else at

    def horizon(self, q: z.Zone, T: datetime) -> datetime:
        """R7: the open of the first minute at or after q's confirmation that is absent at T (where q's lifecycle
        stops), else T."""
        i = bisect.bisect_left(self.absent, q.confirmed_at)
        return self.absent[i] if i < len(self.absent) else T


def rejections(k: zs.KnownZone, r: _Resolver, T: datetime, rule=is_rejection) -> tuple[Rejection, ...]:
    q, events = k.zone, tuple(e.event for e in k.events)
    stop = min(r.horizon(q, T), T)
    end = next((e.at for e in events if e.kind in z.TERMINAL), None)
    s = r.own
    out: list[Rejection] = []
    for j in range(s.first_index_from(q.confirmed_at), bisect.bisect_right(s._closes, stop)):
        e = s.entries[j]
        C = s._closes[j]
        if end is not None and C >= end:  # R6: ended at or before C (a terminal event at C wins, §6.4 rule 3)
            break
        if not e.valid or not rule(q, e.bar):  # R5, R2–R4
            continue
        if z.state_at(q, events, C) in ENDED:
            break
        known = r.known(C, C)
        if known is None:
            break
        out.append(Rejection(q.key, C, max(k.known_at, known), e.opened_at, e.bar.open, e.bar.high, e.bar.low,
                             e.bar.close, len(out) + 1))
    return tuple(out)


def evaluate(stream: zs.Stream, view: zs.View, start: datetime = HISTORY_START,
             reuse: zs.SeriesReuse | None = None) -> dict[str, tuple[Rejection, ...]]:
    """Rejections at `view.T` of every zone in `view` (the zones01_stream evaluation of the same stream at T).
    `reuse` (live, doc 96 B1c): the zone evaluation's SeriesReuse of the same T, whose series are reused."""
    r = _Resolver(stream, view.T, start, reuse=reuse)
    out = {}
    for rows in view.zones.values():
        for k in rows:
            rj = rejections(k, r, view.T)
            if rj:
                out[k.zone.key] = rj
    return out


def visible(rejs: dict[str, tuple[Rejection, ...]], t: datetime) -> dict[str, tuple[Rejection, ...]]:
    """R5-X1 Option A: a rejection exists for a reader at t when `at <= t` and `known_at <= t`."""
    out = {key: tuple(x for x in rs if x.at <= t and x.known_at <= t) for key, rs in rejs.items()}
    return {key: rs for key, rs in out.items() if rs}
