"""zone-0.1 over a 1M arrival stream — Phase 2B Slice 3 (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md revision 6, §8; R5-X1
Option A).

A stream is the input facts `(minute, ohlcv, available_at)` (§8.1). `evaluate(stream, T)` is the one function live and
replay run: what zone-0.1 publishes at processing instant T (§8.2–8.3, A-3). Every published row carries `known_at`,
the earliest processing instant at which evaluation publishes it, derived from `available_at` and the deadlines only
(never `recorded_at` or the wall clock). A row is visible at t iff `at <= t` and `known_at <= t`.

`resolved(m)`: `available_at(m)` when the minute is present by its deadline, else `D(m)` (confirmed missing). A zone or
count at instant c depends on every minute closing by c; an event at x on every minute closing by x; `z_gap` on the
minutes up to m*. `known_at` = max(at, resolved(m) over those minutes). On final data (`available_at` = close) it equals
`at` (§8.6). Never persisted here: live persistence stays disabled; `records` only states the stored form.
"""
from __future__ import annotations

import bisect
from collections.abc import Iterable, Mapping
from dataclasses import dataclass
from datetime import datetime, timedelta

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe, bucket_open
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.facts import zones01 as z

LATE_MINUTE, LATE_REVISION = "late_minute", "late_revision"
SETTLE = timedelta(seconds=z.SETTLE_SECONDS)
KNOWN_AT = "known_at_ms"  # the attributes key of the stored form (§10, R5-X1 Option A)


@dataclass(frozen=True)
class Arrival:
    bar: Bar
    available_at: datetime


@dataclass(frozen=True)
class Observation:
    """One `LiveCache` observation of a minute (`bar.opened_at`)."""
    bar: Bar
    fetched_at: datetime


@dataclass(frozen=True)
class Stream:
    arrivals: Mapping[datetime, Arrival]  # by minute open
    revisions: tuple[z.Count, ...] = ()  # late_revision (A-2), dated at the first differing settled observation


def final(m1: Mapping[datetime, Bar]) -> Stream:
    """Final-data replay: `available_at` = the minute's close (§8.1)."""
    return Stream({t: Arrival(b, b.closes_at) for t, b in m1.items()})


def recorded(observations: Iterable[Observation], archive: Mapping[datetime, Bar] | None = None) -> Stream:
    """§8.1: the first settled observation (`fetched_at >= close + 20 s`, A-1) gives the content and `available_at`
    (A-2: frozen at presence; a later different content is counted once as late_revision). A LiveCache arrival wins
    over the archive (A-4); archive-only minutes have `available_at` = close."""
    by: dict[datetime, list[Observation]] = {}
    for o in sorted(observations, key=lambda o: (o.bar.opened_at, o.fetched_at)):
        by.setdefault(o.bar.opened_at, []).append(o)
    arrivals, revisions = {}, []
    for minute, obs in by.items():
        settled = [o for o in obs if o.fetched_at >= o.bar.closes_at + SETTLE]
        if not settled:
            continue
        first = settled[0]
        arrivals[minute] = Arrival(first.bar, first.fetched_at)
        rev = next((o for o in settled[1:] if o.bar != first.bar), None)
        if rev is not None:
            revisions.append(z.Count(LATE_REVISION, minute.isoformat(), rev.fetched_at))
    for t, b in (archive or {}).items():
        arrivals.setdefault(t, Arrival(b, b.closes_at))
    return Stream(dict(sorted(arrivals.items())), tuple(revisions))


def _by_deadline(minute: datetime, available_at: datetime) -> bool:
    """available_at <= D(m); D(m) is never earlier than 60 minutes after m's open, so most minutes skip the walk."""
    return available_at <= minute + z.DEADLINE_OPEN_MINUTES * z.MINUTE or available_at <= z.deadline(minute)


def present(stream: Stream, minute: datetime, T: datetime) -> bool:
    """§8.2: available_at(m) <= min(T, D(m))."""
    a = stream.arrivals.get(minute)
    return a is not None and a.available_at <= T and _by_deadline(minute, a.available_at)


@dataclass(frozen=True)
class KnownEvent:
    event: z.ZoneEvent
    known_at: datetime


@dataclass(frozen=True)
class KnownZone:
    zone: z.Zone
    known_at: datetime
    events: tuple[KnownEvent, ...]
    state: str  # at T
    observation_pending: bool  # at T; a flag, not a row


@dataclass(frozen=True)
class KnownCount:
    count: z.Count
    known_at: datetime


@dataclass(frozen=True)
class View:
    T: datetime
    zones: Mapping[str, tuple[KnownZone, ...]]  # by tf label
    counts: Mapping[str, tuple[KnownCount, ...]]  # formation counts (Z-2, duplicate, B-1) by tf label
    late: tuple[KnownCount, ...]  # late_minute (§8.3.4), then late_revision (A-2)
    unresolved: datetime | None  # u: the first unresolved minute (A-3), if any


class SeriesReuse:
    """The zone series of the previous evaluation, reused up to the 4H bucket of the first minute that changed
    (doc 96 B1a, 2 Dec 2026; the proven method of LiveSource._series). Every zone timeframe's buckets are epoch-aligned
    and fit inside a 4H bucket, so entries opening before that bucket cannot change; only the rest is rebuilt. A
    removed minute, a different start / timeframes, an earlier T or a change at the start rebuilds everything. Exact:
    the result equals the full build (tests/test_sentinel_zones01_reuse.py). One instance per evaluation chain."""

    def __init__(self) -> None:
        self.prev: tuple | None = None  # (data, series by tf, m1 series, T, start, tfs)
        self.reused = self.full = 0
        self.n = 0                      # builds so far
        self.cut: datetime | None = None  # the last build's reuse cut (None: it was a full build)
        self._own: dict = {}            # tf -> (series, build number): other timeframes kept by own() (doc 96 B1c)

    def build(self, data: dict, T: datetime, start: datetime, tfs: tuple) -> tuple[dict, SessionSeries]:
        cut, p = None, self.prev
        if p is not None and p[4] == start and p[5] == tfs and T >= p[3] and all(t in data for t in p[0]):
            old = p[0]
            first = min((t for t, b in data.items() if (was := old.get(t)) is not b and was != b), default=T)
            cut = bucket_open(min(first, p[3] - z.MINUTE), Timeframe.H4)
            if cut <= start:
                cut = None
        if cut is None:
            series = z.build_series(data, T, start, tfs)
            with definition.active(z.CALENDAR):
                m1 = build(Timeframe.M1, data, None, T, start=start)
            self.full += 1
            self.cut = None
        else:
            recent = {t: b for t, b in data.items() if t >= cut}
            fresh = z.build_series(recent, T, cut, tfs)
            with definition.active(z.CALENDAR):
                m1_new = build(Timeframe.M1, recent, None, T, start=cut)
            series = {tf: SessionSeries(tf, p[1][tf].entries[:p[1][tf].first_index_from(cut)] + fresh[tf].entries)
                      for tf in tfs}
            m1 = SessionSeries(Timeframe.M1, p[2].entries[:p[2].first_index_from(cut)] + m1_new.entries)
            self.reused += 1
            self.cut = cut
        self.n += 1
        self.prev = (data, series, m1, T, start, tfs)
        return series, m1

    def latest(self, T: datetime, start: datetime) -> tuple[dict, SessionSeries] | None:
        """The data and 1M series of the last build when it was made at (T, start), else None."""
        p = self.prev
        return (p[0], p[2]) if p is not None and p[3] == T and p[4] == start else None

    def own(self, tf: Timeframe) -> SessionSeries:
        """The `tf` series over the last build's data (doc 96 B1c: rejections' 3M), kept like the zone series: reused
        up to the last build's cut when it was computed at the previous build, else built in full. Exact."""
        data, _, m1, T, start, _ = self.prev
        if tf is Timeframe.M1:
            return m1
        kept = self._own.get(tf)
        if kept is not None and kept[1] == self.n:
            return kept[0]
        with definition.active(z.CALENDAR):
            if kept is not None and kept[1] == self.n - 1 and self.cut is not None:
                recent = {t: b for t, b in data.items() if t >= self.cut}
                new = build(tf, recent, {tf: aggregate(recent, tf)}, T, start=self.cut)
                series = SessionSeries(tf, kept[0].entries[:kept[0].first_index_from(self.cut)] + new.entries)
            else:
                series = build(tf, data, {tf: aggregate(data, tf)}, T, start=start)
        self._own[tf] = (series, self.n)
        return series


def evaluate(stream: Stream, T: datetime, start: datetime = HISTORY_START,
             tfs: tuple[Timeframe, ...] = z.ZONE_TFS, reuse: SeriesReuse | None = None) -> View:
    """What zone-0.1 publishes at T from the minutes present at T (A-3 withholding, §8.3 lifecycle). `reuse` (live):
    keep the previous evaluation's series history (exact; doc 96 B1a)."""
    data = {t: a.bar for t, a in stream.arrivals.items()
            if t >= start and a.bar.closes_at <= T and present(stream, t, T)}
    if reuse is not None:
        series, m1 = reuse.build(data, T, start, tfs)
    else:
        series = z.build_series(data, T, start, tfs)
        with definition.active(z.CALENDAR):
            m1 = build(Timeframe.M1, data, None, T, start=start)
    closes, resolved, u = m1._closes, [], None
    for e in m1.entries:
        if e.valid:
            r = stream.arrivals[e.opened_at].available_at
        elif T >= z.deadline(e.opened_at):
            r = z.deadline(e.opened_at)
        else:
            u = e.opened_at
            break
        resolved.append(max(resolved[-1], r) if resolved else r)

    def known(at: datetime, through: datetime) -> datetime | None:
        """None while a minute closing by `through` is unresolved (the row is withheld)."""
        n = bisect.bisect_right(closes, through)
        if n > len(resolved):
            return None
        return max(at, resolved[n - 1]) if n else at

    zones_out, counts = {}, {}
    for tf in tfs:
        # zone-0.1's own timeframes keep the one-argument call; a reusing layer (facts/entry_zones.py) widens them
        own = series[tf]
        det = z.detect(own) if set(tfs) <= set(z.ZONE_TFS) else z.detect(own, tfs)
        counts[tf.label] = tuple(KnownCount(c, k) for c in det.counts
                                 if c.at <= T and (k := known(c.at, c.at)) is not None)
        rows = []
        for q in det.zones:
            kz = known(q.confirmed_at, q.confirmed_at) if q.confirmed_at <= T else None
            if kz is None:
                continue
            lc = z.lifecycle(q, own, m1, T)
            events = []
            for ev in lc.events:
                through = datetime.fromisoformat(dict(ev.attributes)["minute"]) + z.MINUTE if ev.kind == z.Z_GAP \
                    else ev.at
                events.append(KnownEvent(ev, max(kz, known(ev.at, through))))
            rows.append(KnownZone(q, kz, tuple(events), z.state_at(q, lc.events, T), lc.observation_pending))
        zones_out[tf.label] = tuple(rows)
    late = [KnownCount(z.Count(LATE_MINUTE, t.isoformat(), a.available_at), a.available_at)
            for t, a in stream.arrivals.items()
            if t >= start and a.available_at <= T and not _by_deadline(t, a.available_at)]
    late += [KnownCount(c, c.at) for c in stream.revisions if c.at <= T]
    return View(T, zones_out, counts, tuple(late), u)


def visible(view: View, t: datetime) -> View:
    """The rows of `view` a reader at t may see: `at <= t` and `known_at <= t` (R5-X1 Option A). Applied to a later
    view it gives exactly `evaluate(stream, t)`'s rows (ZT-20); states and pending flags are those of `view.T`."""
    zs = {tf: tuple(KnownZone(k.zone, k.known_at, tuple(e for e in k.events if e.event.at <= t and e.known_at <= t),
                              k.state, k.observation_pending)
                    for k in rows if k.zone.confirmed_at <= t and k.known_at <= t)
          for tf, rows in view.zones.items()}
    def keep(cs):
        return tuple(c for c in cs if c.count.at <= t and c.known_at <= t)
    return View(t, zs, {tf: keep(cs) for tf, cs in view.counts.items()}, keep(view.late), None)


def rows(view: View) -> tuple:
    """The published rows without the T-dependent state and pending flag."""
    return (tuple((tf, k.zone, k.known_at, k.events) for tf, zs in sorted(view.zones.items()) for k in zs),
            tuple(sorted(view.counts.items())), view.late)


def _with_known(attributes: dict, at: datetime, known_at: datetime) -> dict:
    if KNOWN_AT in attributes:
        raise ValueError(f"attribute {KNOWN_AT} is reserved")
    return attributes | ({KNOWN_AT: z.ms(known_at)} if known_at != at else {})


def records(view: View) -> tuple[dict[str, dict], dict[tuple[str, str, int], dict]]:
    """The stored form (§10, Z-6 reuse, no schema change): facts by zone_key, events by (zone_key, kind, at_ms).
    `known_at` sits in `attributes` as `known_at_ms` only when it differs from the market instant (`confirmed_at` /
    `at`); absent means equal, so final-data rows are unchanged. Read back with `known_at_ms`."""
    facts, events = {}, {}
    for tf, zs in view.zones.items():
        for k in zs:
            q = k.zone
            facts[q.key] = {"kind": q.kind, "tf": tf, "side": q.side, "price": str(q.price),
                            "top": str(q.top), "bottom": str(q.bottom),
                            "formed_at_ms": z.ms(q.formed_at), "confirmed_at_ms": z.ms(q.confirmed_at),
                            "derived_from": list(q.derived_from),
                            "attributes": _with_known(dict(q.attributes), q.confirmed_at, k.known_at)}
            for e in k.events:
                events[(q.key, e.event.kind, z.ms(e.event.at))] = _with_known(dict(e.event.attributes), e.event.at,
                                                                               e.known_at)
    return facts, events


def known_at_ms(at_ms: int, attributes: dict) -> int:
    return attributes.get(KNOWN_AT, at_ms)
