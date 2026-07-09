"""Tick WAL — durable write-ahead log of raw ticks (Step 4, Market Data v1 §5B / point 1).

Neo cannot replay missed ticks, so every received tick is appended here BEFORE aggregation. A sidecar
crash then loses no *received* tick: on restart the WAL is replayed to rebuild the in-flight minute
(see tick_replay.restore_aggregator). Rows are truncated once their minute is durable in the outbox.

SQLite in WAL journal mode + synchronous=NORMAL: durable across a process crash (the whole point);
only a hard OS/power loss can drop the sub-second tail — an accepted limitation (TD-7), with
certification as the ultimate backstop for candle correctness.
"""
from __future__ import annotations

import sqlite3
from dataclasses import dataclass
from datetime import datetime, timezone
from typing import Iterator, Optional

from candle_aggregator import Tick

UTC = timezone.utc


@dataclass
class TickWal:
    db_path: str

    def __post_init__(self) -> None:
        self._db = sqlite3.connect(self.db_path)
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=NORMAL")
        self._db.execute(
            """
            CREATE TABLE IF NOT EXISTS tick_wal (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                instrument   TEXT    NOT NULL,
                exchange_ts  TEXT    NOT NULL,   -- ISO 8601, tz-aware
                ltp          REAL    NOT NULL,
                cum_volume   INTEGER,
                oi           INTEGER,
                received_at  TEXT    NOT NULL
            )
            """
        )
        self._db.execute("CREATE INDEX IF NOT EXISTS tick_wal_ts ON tick_wal (exchange_ts)")
        # Per-instrument volume baseline (cum volume at the last finalized minute), so a restart
        # replays the in-flight minute with a correct volume delta instead of a full-day figure.
        self._db.execute(
            "CREATE TABLE IF NOT EXISTS cum_checkpoint (instrument TEXT PRIMARY KEY, cum_volume INTEGER)"
        )
        self._db.commit()

    def append(self, tick: Tick, received_at: Optional[datetime] = None) -> None:
        self._db.execute(
            "INSERT INTO tick_wal (instrument, exchange_ts, ltp, cum_volume, oi, received_at) "
            "VALUES (?, ?, ?, ?, ?, ?)",
            (
                tick.instrument, tick.exchange_ts.isoformat(), tick.ltp,
                tick.cum_volume, tick.oi, (received_at or datetime.now(UTC)).isoformat(),
            ),
        )
        self._db.commit()   # durable across process crash under WAL+NORMAL

    def replay(self) -> Iterator[Tick]:
        """Every retained tick, oldest first — replayed into the aggregator on restart."""
        cur = self._db.execute(
            "SELECT instrument, exchange_ts, ltp, cum_volume, oi FROM tick_wal ORDER BY id"
        )
        for instrument, ts, ltp, cum, oi in cur:
            yield Tick(instrument, datetime.fromisoformat(ts), ltp, cum, oi)

    def truncate_before(self, minute: datetime) -> int:
        """Drop ticks whose minute is already durable in the outbox. Returns rows removed."""
        cur = self._db.execute("DELETE FROM tick_wal WHERE exchange_ts < ?", (minute.isoformat(),))
        self._db.commit()
        return cur.rowcount

    def set_cum_checkpoint(self, instrument: str, cum_volume: Optional[int]) -> None:
        self._db.execute(
            "INSERT INTO cum_checkpoint (instrument, cum_volume) VALUES (?, ?) "
            "ON CONFLICT(instrument) DO UPDATE SET cum_volume = excluded.cum_volume",
            (instrument, cum_volume),
        )
        self._db.commit()

    def cum_checkpoints(self) -> dict[str, Optional[int]]:
        cur = self._db.execute("SELECT instrument, cum_volume FROM cum_checkpoint")
        return {inst: cum for inst, cum in cur}

    def count(self) -> int:
        return int(self._db.execute("SELECT COUNT(*) FROM tick_wal").fetchone()[0])

    def close(self) -> None:
        self._db.close()
