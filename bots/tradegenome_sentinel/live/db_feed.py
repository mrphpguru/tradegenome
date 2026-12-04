"""A market whose minutes the platform already stores (doc 103 step 5, NIFTY): history and live 1M bars read from
Laravel's `instrument_bars` (store/instrument_bars.py) instead of a CoinDCX poll and a recording of our own. Laravel
writes the canonical minute (doc 18: SmartAPI first, Fyers a labelled live fallback); Sentinel only reads.

  · history: every minute from the profile's history start up to `before` (today's midnight IST), with the dataset
    identity (rows + sha256 over every minute's content) and, per IST day, how many minutes each broker supplied;
  · live: DbFeed is a LiveFeed whose poll reads the store. The same rules as the CoinDCX feed: a minute is stored the
    first time it is seen, a later different copy is a REVISION (counted, never applied), health and states as
    LiveFeed. Each live minute keeps when Laravel stored it (`available_ms`, the arrival the zone stream replays) and
    which broker it came from (`providers`). There is no forming minute: Laravel stores completed minutes only.

Laravel writes NIFTY in batches about every 2 minutes, a minute 1.5-2.5 min after it opens (measured 4 Dec 2026), so
the feed counts as stale only when the newest minute closed more than STALE_AFTER ago. Holes Laravel fills later (a
failover, a backfill) are picked up by a whole-day re-read every DAY_REREAD_POLLS polls.
"""
from __future__ import annotations

import hashlib
from collections import Counter, defaultdict
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.live.feed import MINUTE_MS, RESOLUTION, LiveFeed
from bots.tradegenome_sentinel.store.candles import content_sha256, parse

UTC = timezone.utc
IST = timezone(timedelta(hours=5, minutes=30))
POLL_SECONDS = 15
STALE_AFTER = timedelta(minutes=5)
OVERLAP_MINUTES = 30
DAY_REREAD_POLLS = 40  # ~10 minutes


@dataclass(frozen=True)
class History:
    m1: dict[datetime, Bar]
    rows: int
    sha256: str
    first: datetime | None
    last: datetime | None
    by_day: dict[date, dict[str, int]]  # IST day -> {provider: minutes}

    @property
    def identity(self) -> dict:
        return {"source": "instrument_bars", "rows": self.rows, "sha256": self.sha256,
                "first_utc": None if self.first is None else self.first.isoformat(),
                "last_utc": None if self.last is None else self.last.isoformat(),
                "providers": dict(sum((Counter(v) for v in self.by_day.values()), Counter()))}


def _bar(t: datetime, o, h, lo, c, v) -> Bar:
    return Bar(Timeframe.M1, t, Decimal(o), Decimal(h), Decimal(lo), Decimal(c), None if v is None else Decimal(v))


def history(rows: list[tuple], pair: str) -> History:
    """`rows` as instrument_bars.minutes_sourced returns them (oldest first)."""
    m1, h, by_day = {}, hashlib.sha256(), defaultdict(Counter)
    for t_ms, o, hi, lo, c, v, provider, _arrived in rows:
        t = datetime.fromtimestamp(t_ms / 1000, UTC)
        m1[t] = _bar(t, o, hi, lo, c, v)
        h.update(f"{content_sha256(pair, RESOLUTION, t_ms, Decimal(o), Decimal(hi), Decimal(lo), Decimal(c), None if v is None else Decimal(v))}\n".encode())
        by_day[t.astimezone(IST).date()][str(provider)] += 1
    times = list(m1)
    return History(m1, len(m1), h.hexdigest(), times[0] if times else None, times[-1] if times else None,
                   {d: dict(c) for d, c in by_day.items()})


def load_history(conn, pair: str, since: datetime, before: datetime) -> History:
    from bots.tradegenome_sentinel.store import instrument_bars
    return history(instrument_bars.minutes_sourced(conn, pair, int(since.timestamp() * 1000), int(before.timestamp() * 1000)), pair)


def today_midnight_ist(now: datetime) -> datetime:
    return datetime.combine(now.astimezone(IST).date(), datetime.min.time(), IST).astimezone(UTC)


@dataclass
class DbFeed(LiveFeed):
    """`read(since_ms)` returns instrument_bars.minutes_sourced rows from since_ms on (a fresh connection per call is
    the caller's choice; an exception is a failed poll, backed off like the CoinDCX feed's)."""

    read: Callable[[int], list[tuple]] | None = None
    providers: dict[int, str] = field(default_factory=dict)
    poll_seconds: int = POLL_SECONDS
    stale_after: timedelta = STALE_AFTER

    def refill_holes(self) -> int:  # the store is the platform's own: nothing to refill from here
        return 0

    def poll(self) -> int:
        now = self.clock()
        self.last_attempt, self.polls = now, self.polls + 1
        newest = self.newest_ms()
        if newest is None or self.polls % DAY_REREAD_POLLS == 1:
            since = max(self.start_ms, (newest or self.start_ms) - 1440 * MINUTE_MS)
        else:
            since = max(self.start_ms, newest - OVERLAP_MINUTES * MINUTE_MS)
        try:
            rows = self.read(since)
        except Exception as e:  # noqa: BLE001 - any store failure is a failed poll, never a candle
            self._fail(now, f"{type(e).__name__}: {e}"[:300])
            self._store([], [], int(now.timestamp() * 1000))
            return 0
        fetched_ms = int(now.timestamp() * 1000)
        meta = {r[0]: (r[6], r[7]) for r in rows}
        done, rejected, _ = parse([{"time": r[0], "open": r[1], "high": r[2], "low": r[3], "close": r[4], "volume": r[5]}
                                   for r in rows], self.pair, RESOLUTION, fetched_ms)
        self.rejected += len(rejected)
        added, revised = [], []
        with self.lock:
            for c in done:
                if c.open_ms < self.start_ms:
                    continue
                have = self.candles.get(c.open_ms)
                if have is None:
                    provider, arrived = meta[c.open_ms]
                    self.candles[c.open_ms] = c
                    self.available_ms[c.open_ms] = arrived if arrived is not None else fetched_ms
                    self.providers[c.open_ms] = str(provider)
                    added.append(c)
                elif have.content_sha256 != c.content_sha256 and c.content_sha256 not in self.revision_shas:
                    self.revision_shas.add(c.content_sha256)
                    self.revisions += 1
                    revised.append(c)
            self.pending, self.forming = [], None
        self.failures, self.last_error = 0, None
        self.last_success = now
        self.next_due = now + timedelta(seconds=self.poll_seconds)
        self._store(added, revised, fetched_ms)
        return len(added)

    def status(self, now: datetime | None = None) -> dict:
        st = super().status(now)
        st["source"] = "instrument_bars"
        st["providers"] = dict(Counter(self.providers.values()))
        return st

