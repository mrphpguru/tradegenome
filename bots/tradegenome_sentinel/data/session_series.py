"""lq-0.2 session-aware series (01_DEFINITIONS_LQ_0_2.md §0.2–§0.4).

For one timeframe, the ordered input series every indicator, swing, state and lifecycle rule reads:
  · nothing before the history start (the January cut, 2026-01-19 12:00 UTC);
  · buckets lying wholly inside a closed window are omitted (never inputs, valid or not);
  · every other bucket is an entry: a valid `Bar`, or an INVALID marker when its data is missing or rejected
    (strict: an invalid entry is never skipped, filled or bridged);
  · `mixed` marks a bucket that holds both open and closed minutes (only the 4H 20:00 UTC bucket in practice); it is
    an ordinary input, built from all of its minutes, and any missing minute — closed part included — invalidates it.
No bar is ever created here that the aggregation did not build from complete 1M data.
"""
from __future__ import annotations

import bisect
from collections.abc import Mapping
from dataclasses import dataclass
from datetime import datetime, timedelta
from itertools import chain, islice
from operator import attrgetter

from bots.tradegenome_sentinel.data.aggregate import MINUTE, Aggregated
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe, bucket_open, require_utc
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed

HISTORY_START = datetime(2026, 1, 19, 12, 0, tzinfo=UTC)  # lq-0.2 January cut (owner decision 2026-10-13)

_opened_at = attrgetter("opened_at")


@dataclass(frozen=True, slots=True)  # held hundreds of thousands of times by every viewer (F48)
class Entry:
    tf: Timeframe
    opened_at: datetime
    bar: Bar | None  # None: invalid open-market (or mixed) bucket
    mixed: bool = False

    @property
    def closes_at(self) -> datetime:
        return self.opened_at + self.tf.delta

    @property
    def valid(self) -> bool:
        return self.bar is not None


def is_mixed(opened_at: datetime, tf: Timeframe) -> bool:
    """Some but not all minutes closed. Closed windows start and end on whole hours, so sampling every whole hour
    inside the bucket plus its last minute is exact."""
    probes = [opened_at + timedelta(minutes=m) for m in range(0, tf.minutes, 60)] + [opened_at + tf.delta - MINUTE]
    kinds = {closed(p) is None for p in probes}
    return len(kinds) == 2


def _build_anchored(tf: Timeframe, m1, aggregates, end: datetime, start: datetime, cal) -> "SessionSeries":
    """A session-anchored calendar (NSE, doc 103 N2): one entry per bucket holding session minutes, from the calendar's
    anchors; a bucket is an entry once every session minute of it has closed by `end` (the short last bar of a session
    when the session ends). Fixed length: closes_at = open + tf, so no reader can see a bar before that."""
    entries: list[Entry] = []
    o = bucket_open(start, tf)
    if o < start:
        o = cal.next_bucket(o, tf)
    bars = aggregates[tf].bars
    while o < end:
        if cal.session_minutes(o, tf):  # a bucket holding session minutes (it may start in a break)
            if not cal.bucket_done(o, tf, end):
                break
            entries.append(Entry(tf, o, bars.get(o), is_mixed(o, tf)))
        o = cal.next_bucket(o, tf)
    return SessionSeries(tf, entries)


class SessionSeries:
    def __init__(self, tf: Timeframe, entries: list[Entry]) -> None:
        self.tf = tf
        self.entries = entries
        # a close that is the next entry's open is that same object: one datetime instead of two per entry (doc 96 §7.5)
        self._closes = [n.opened_at if n is not None and n.opened_at == c else c
                        for c, n in zip((e.closes_at for e in entries), chain(islice(entries, 1, None), (None,)))]
        self._index_map: dict[datetime, int] | None = None  # built when first asked: most series are never looked up

    def upto(self, t: datetime) -> list[Entry]:
        """Entries closed by t — the only entries a reader at t may see."""
        return self.entries[: bisect.bisect_right(self._closes, require_utc(t))]

    def first_index_from(self, t: datetime) -> int:
        """Index of the first entry opening at or after t."""
        return bisect.bisect_left(self.entries, t, key=_opened_at)

    def index_of(self, opened_at: datetime) -> int | None:
        if self._index_map is None:
            self._index_map = {e.opened_at: i for i, e in enumerate(self.entries)}
        return self._index_map.get(opened_at)

    def invalid(self) -> list[Entry]:
        return [e for e in self.entries if not e.valid]

    def __len__(self) -> int:
        return len(self.entries)


def build(tf: Timeframe, m1: Mapping[datetime, Bar], aggregates: Mapping[Timeframe, Aggregated] | None,
          end: datetime, start: datetime = HISTORY_START) -> SessionSeries:
    """`end`: buckets must close at or before it (the data's end). `m1`: valid 1M bars. For 1M itself, every
    open-market minute in [start, end) is an entry."""
    require_utc(end)
    from bots.tradegenome_sentinel.data import calendars
    cal = calendars.current()
    if cal.anchors_bars and tf is not Timeframe.M1:
        return _build_anchored(tf, m1, aggregates, end, start, cal)
    entries: list[Entry] = []
    o = bucket_open(start, tf)
    if o < start:
        o += tf.delta  # a bucket that began before the cut is not used
    bars = m1 if tf is Timeframe.M1 else aggregates[tf].bars
    while o + tf.delta <= end:
        if bar_closed(o, tf) is None:
            b = bars.get(o)  # the entry's time is its bar's own object when there is one (doc 96 §7.5)
            entries.append(Entry(tf, o if b is None else b.opened_at, b, tf is not Timeframe.M1 and is_mixed(o, tf)))
        o += tf.delta
    return SessionSeries(tf, entries)
