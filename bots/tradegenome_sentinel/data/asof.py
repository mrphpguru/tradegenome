"""The point-in-time door. `MarketData` holds every series; readers only ever get an `AsOfView(t)`.

`AsOfView.completed(tf)` returns bars whose close is at or before `t` — nothing else. The bar still forming at `t`
is available only through the separate `forming(tf)` call, as a `FormingBar` (a different type, so it can never be
passed where a completed `Bar` is expected). A forming bar is built from 1M bars that had closed by `t`.
"""
from __future__ import annotations

import bisect
from collections.abc import Mapping
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.aggregate import MINUTE, Aggregated, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe, bucket_open, require_utc


@dataclass(frozen=True)
class FormingBar:
    """The bucket in progress at `as_of`, from the 1M bars closed so far. Never a completed bar."""

    tf: Timeframe
    opened_at: datetime
    as_of: datetime
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal  # the latest 1M close so far
    volume: Decimal | None
    minutes_closed: int  # 1M bars that have closed in this bucket by as_of (present or not)
    minutes_present: int  # of those, how many are valid
    expected: int

    @property
    def complete_so_far(self) -> bool:
        return self.minutes_present == self.minutes_closed


class _Index:
    def __init__(self, bars: list[Bar]) -> None:
        self.bars = bars
        self.closes = [b.closes_at for b in bars]

    def upto(self, t: datetime) -> int:
        """Number of bars with closes_at <= t."""
        return bisect.bisect_right(self.closes, t)


class MarketData:
    def __init__(self, m1: Mapping[datetime, Bar]) -> None:
        self._m1 = dict(sorted(m1.items()))
        self.aggregates: dict[Timeframe, Aggregated] = {tf: aggregate(self._m1, tf) for tf in AGGREGATED}
        self._index = {Timeframe.M1: _Index(list(self._m1.values()))}
        for tf, agg in self.aggregates.items():
            self._index[tf] = _Index(list(agg.bars.values()))

    def as_of(self, t: datetime) -> AsOfView:
        return AsOfView(self, require_utc(t))


class AsOfView:
    def __init__(self, data: MarketData, t: datetime) -> None:
        self._data = data
        self.t = t

    def completed(self, tf: Timeframe) -> tuple[Bar, ...]:
        idx = self._data._index[tf]
        return tuple(idx.bars[: idx.upto(self.t)])

    def last(self, tf: Timeframe, n: int = 1) -> tuple[Bar, ...]:
        idx = self._data._index[tf]
        end = idx.upto(self.t)
        return tuple(idx.bars[max(0, end - n): end])

    def forming(self, tf: Timeframe) -> FormingBar | None:
        """None for 1M (no data inside a minute), when `t` is exactly on a bucket boundary, or when no 1M bar of the
        bucket has closed yet."""
        if tf is Timeframe.M1:
            return None
        start = bucket_open(self.t, tf)
        if start == self.t:
            return None
        closed = int((self.t - start) / MINUTE)
        minutes = [self._data._m1.get(start + MINUTE * k) for k in range(closed)]
        present = [b for b in minutes if b is not None]
        if not present:
            return None
        volume = None if any(b.volume is None for b in present) else sum((b.volume for b in present), Decimal(0))
        return FormingBar(tf, start, self.t, present[0].open, max(b.high for b in present),
                          min(b.low for b in present), present[-1].close, volume, closed, len(present), tf.per_bucket)
