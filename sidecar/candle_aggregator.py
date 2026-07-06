"""OHLC aggregator — Step 4 of Market Data v1 (docs/api-work/04_MARKET_DATA_CONTROL_PLANE.md §5B).

Pure, dependency-free tick -> 1-minute OHLC(+volume/OI) aggregation. This is the deterministic core
of live candle ingestion; it knows nothing about Neo, WebSockets, the WAL, or delivery — it takes
normalized Ticks and yields closed Candles. Everything here is unit-testable offline.

Frozen rules encoded here:
  - Minute window [M:00.000, M:59.999] keyed by EXCHANGE timestamp (not wall clock).
  - open  = ltp of the earliest-exchange_ts tick in the minute (out-of-order safe).
  - high  = max ltp, low = min ltp.
  - close = ltp of the latest-exchange_ts tick in the minute.
  - volume = cumulative-day-volume delta: cum@close(M) - cum@close(prev closed minute).
            First known minute assumes a session baseline of 0. Index spot has no volume -> None.
  - oi    = OI of the latest-exchange_ts tick. Index spot -> None.
  - close = at wall-clock M_end + grace (default 2s) a minute finalizes even with no newer tick.
  - late  = a tick for an already-closed minute is dropped and counted (recovered downstream).
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime, timedelta
from typing import Iterator, Optional

GRANULARITY = "m1"
_MINUTE = timedelta(minutes=1)


@dataclass(frozen=True)
class Tick:
    instrument: str            # canonical instrument key (e.g. "NIFTY", "CRUDEOIL")
    exchange_ts: datetime      # tz-aware exchange timestamp of the tick
    ltp: float
    cum_volume: Optional[int] = None   # cumulative DAY volume; None for index spot
    oi: Optional[int] = None           # open-interest snapshot; None for index spot


@dataclass
class Candle:
    instrument: str
    granularity: str
    ts: datetime               # minute start (tz-aware)
    open: float
    high: float
    low: float
    close: float
    volume: Optional[int]
    oi: Optional[int]


def floor_minute(ts: datetime) -> datetime:
    return ts.replace(second=0, microsecond=0)


@dataclass
class _Bucket:
    instrument: str
    minute: datetime
    open: float
    high: float
    low: float
    close: float
    open_ts: datetime
    close_ts: datetime
    last_cum_volume: Optional[int]
    last_oi: Optional[int]

    def apply(self, tick: "Tick") -> None:
        self.high = max(self.high, tick.ltp)
        self.low = min(self.low, tick.ltp)
        if tick.exchange_ts < self.open_ts:      # an earlier tick than we've seen -> new open
            self.open = tick.ltp
            self.open_ts = tick.exchange_ts
        if tick.exchange_ts >= self.close_ts:    # the latest tick so far -> new close + snapshots
            self.close = tick.ltp
            self.close_ts = tick.exchange_ts
            self.last_cum_volume = tick.cum_volume
            self.last_oi = tick.oi


class OhlcAggregator:
    """Accumulates ticks into per-(instrument, minute) buckets and finalizes closed minutes."""

    def __init__(self, granularity: str = GRANULARITY, grace_seconds: int = 2) -> None:
        self.granularity = granularity
        self.grace = timedelta(seconds=grace_seconds)
        self._buckets: dict[tuple[str, datetime], _Bucket] = {}
        self._last_closed: dict[str, datetime] = {}          # per-instrument last finalized minute
        self._prev_cum: dict[str, Optional[int]] = {}        # per-instrument volume baseline
        self.late_ticks = 0

    def seed_prev_cum(self, instrument: str, cum_volume: Optional[int]) -> None:
        """Restore the per-instrument volume baseline after a restart (from WAL/state)."""
        self._prev_cum[instrument] = cum_volume

    def prev_cum(self, instrument: str) -> Optional[int]:
        """Current volume baseline for an instrument (checkpointed after each finalize)."""
        return self._prev_cum.get(instrument)

    def add_tick(self, tick: Tick) -> None:
        minute = floor_minute(tick.exchange_ts)
        last_closed = self._last_closed.get(tick.instrument)
        if last_closed is not None and minute <= last_closed:
            self.late_ticks += 1                              # arrived after its minute finalized
            return
        key = (tick.instrument, minute)
        bucket = self._buckets.get(key)
        if bucket is None:
            self._buckets[key] = _Bucket(
                instrument=tick.instrument, minute=minute,
                open=tick.ltp, high=tick.ltp, low=tick.ltp, close=tick.ltp,
                open_ts=tick.exchange_ts, close_ts=tick.exchange_ts,
                last_cum_volume=tick.cum_volume, last_oi=tick.oi,
            )
        else:
            bucket.apply(tick)

    def close_due(self, now: datetime) -> Iterator[Candle]:
        """Finalize every bucket whose minute has ended + grace elapsed, oldest first."""
        due = sorted(
            (k for k, b in self._buckets.items() if b.minute + _MINUTE + self.grace <= now),
            key=lambda k: (k[0], k[1]),
        )
        for key in due:
            yield self._finalize(self._buckets.pop(key))

    def flush_all(self) -> Iterator[Candle]:
        """Finalize every open bucket regardless of time (shutdown / test drain)."""
        for key in sorted(self._buckets.keys(), key=lambda k: (k[0], k[1])):
            yield self._finalize(self._buckets.pop(key))

    def _finalize(self, b: _Bucket) -> Candle:
        volume = self._minute_volume(b.instrument, b.last_cum_volume)
        prev = self._last_closed.get(b.instrument)
        self._last_closed[b.instrument] = b.minute if prev is None else max(prev, b.minute)
        return Candle(
            instrument=b.instrument, granularity=self.granularity, ts=b.minute,
            open=b.open, high=b.high, low=b.low, close=b.close, volume=volume, oi=b.last_oi,
        )

    def _minute_volume(self, instrument: str, cum_at_close: Optional[int]) -> Optional[int]:
        if cum_at_close is None:                 # index spot / no volume feed
            return None
        prev = self._prev_cum.get(instrument)
        self._prev_cum[instrument] = cum_at_close
        if prev is None:                          # first known minute -> session baseline 0
            return cum_at_close
        return max(0, cum_at_close - prev)        # guard against a resync going backwards
