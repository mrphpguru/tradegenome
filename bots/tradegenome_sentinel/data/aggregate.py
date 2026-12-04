"""Complete-bucket aggregation of valid 1M bars into 3M / 5M / 15M / 1H / 4H.

A higher-timeframe bar exists only when every one of its 1M bars is present and valid: open of the first, highest
high, lowest low, close of the last, summed volume (unknown if any 1M volume is unknown). Any other bucket inside the
data's span is reported as incomplete with the exact missing minutes. Nothing is filled or bridged.
"""
from __future__ import annotations

from collections.abc import Mapping
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe, bucket_open

MINUTE = timedelta(minutes=1)
LEADING, TRAILING, MISSING = "leading", "trailing", "missing"  # why a bucket is incomplete


@dataclass(frozen=True)
class Incomplete:
    opened_at: datetime
    reason: str  # leading: the data starts inside it · trailing: the data ends inside it · missing: a hole inside
    present: int
    expected: int
    missing: tuple[datetime, ...]  # open times of the absent or invalid 1M bars


@dataclass
class Aggregated:
    tf: Timeframe
    bars: dict[datetime, Bar]
    incomplete: list[Incomplete] = field(default_factory=list)

    def invalid_opens(self) -> list[datetime]:
        """Buckets inside the span that cannot be built because of a hole (leading / trailing edges excluded)."""
        return [i.opened_at for i in self.incomplete if i.reason == MISSING]


def build_bucket(minutes: list[Bar], tf: Timeframe, start: datetime) -> Bar:
    volume = None if any(b.volume is None for b in minutes) else sum((b.volume for b in minutes), Decimal(0))
    return Bar(tf, start, minutes[0].open, max(b.high for b in minutes), min(b.low for b in minutes), minutes[-1].close,
               volume)


def aggregate(m1: Mapping[datetime, Bar], tf: Timeframe) -> Aggregated:
    """`m1`: valid 1M bars by open time. Buckets from the first to the last 1M bar's bucket are all examined."""
    result = Aggregated(tf, {})
    if tf is Timeframe.M1:
        result.bars = dict(sorted(m1.items()))
        return result
    if not m1:
        return result
    first, last = min(m1), max(m1)
    from bots.tradegenome_sentinel.data import calendars
    cal = calendars.current()
    if cal.anchors_bars:
        return _aggregate_anchored(m1, tf, cal, first, last, result)
    start, end = bucket_open(first, tf), bucket_open(last, tf)
    step = tf.delta
    t = start
    while t <= end:
        opens = [t + MINUTE * k for k in range(tf.per_bucket)]
        minutes = [m1.get(o) for o in opens]
        absent = tuple(o for o, b in zip(opens, minutes) if b is None)
        if not absent:
            result.bars[t] = build_bucket(minutes, tf, t)
        else:
            if t == start and opens[0] < first and all(o < first for o in absent):
                reason = LEADING
            elif t == end and all(o > last for o in absent):
                reason = TRAILING
            else:
                reason = MISSING
            result.incomplete.append(Incomplete(t, reason, tf.per_bucket - len(absent), tf.per_bucket, absent))
        t += step
    return result


def _aggregate_anchored(m1: Mapping[datetime, Bar], tf: Timeframe, cal, first: datetime, last: datetime,
                        result: Aggregated) -> Aggregated:
    """A session-anchored calendar (NSE, doc 103 N2): a bucket is built from its SESSION minutes only (none after the
    close, none in a break, never the pre-open); buckets without session minutes are not examined."""
    t, end = bucket_open(first, tf), bucket_open(last, tf)
    while t <= end:
        opens = cal.session_minutes(t, tf)
        if opens:
            minutes = [m1.get(o) for o in opens]
            absent = tuple(o for o, b in zip(opens, minutes) if b is None)
            if not absent:
                result.bars[t] = build_bucket(minutes, tf, t)
            else:
                if opens[0] < first and all(o < first for o in absent):
                    reason = LEADING
                elif all(o > last for o in absent):
                    reason = TRAILING
                else:
                    reason = MISSING
                result.incomplete.append(Incomplete(t, reason, len(opens) - len(absent), len(opens), absent))
        t = cal.next_bucket(t, tf)
    return result

