"""Durable outbox — closed candles held until Laravel ACKs (Step 4, Market Data v1 §5B).

Producer side of the producer->ACK delivery. On minute close, the finalized candle is committed here
(durable) BEFORE delivery; the row is removed only when Laravel ACKs a successful canonical commit. A
sidecar restart replays pending rows; a lost ACK is harmless because delivery retries and Laravel's
upsert is idempotent on the same key.

The UNIQUE key (instrument, granularity, ts) IS the canonical candle identity — so re-adding the same
closed minute is a no-op (INSERT OR IGNORE). That idempotency key is the anchor of effectively-
exactly-once delivery.
"""
from __future__ import annotations

import sqlite3
from dataclasses import dataclass
from datetime import datetime
from typing import List

from candle_aggregator import Candle


@dataclass
class Outbox:
    db_path: str

    def __post_init__(self) -> None:
        self._db = sqlite3.connect(self.db_path)
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=NORMAL")
        self._db.execute(
            """
            CREATE TABLE IF NOT EXISTS outbox (
                instrument   TEXT NOT NULL,
                granularity  TEXT NOT NULL,
                ts           TEXT NOT NULL,       -- minute start, ISO 8601
                open  REAL NOT NULL, high REAL NOT NULL, low REAL NOT NULL, close REAL NOT NULL,
                volume  INTEGER,
                oi      INTEGER,
                created_at TEXT NOT NULL,
                PRIMARY KEY (instrument, granularity, ts)   -- canonical identity = idempotency key
            )
            """
        )
        self._db.commit()

    def add(self, candle: Candle) -> bool:
        """Durably enqueue a closed candle. Idempotent: a duplicate identity is ignored.
        Returns True if newly enqueued, False if it was already present."""
        cur = self._db.execute(
            "INSERT OR IGNORE INTO outbox "
            "(instrument, granularity, ts, open, high, low, close, volume, oi, created_at) "
            "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            (
                candle.instrument, candle.granularity, candle.ts.isoformat(),
                candle.open, candle.high, candle.low, candle.close, candle.volume, candle.oi,
                datetime.now(candle.ts.tzinfo).isoformat(),
            ),
        )
        self._db.commit()
        return cur.rowcount == 1

    def pending(self, limit: int = 500) -> List[Candle]:
        """Oldest-first batch of candles awaiting ACK."""
        cur = self._db.execute(
            "SELECT instrument, granularity, ts, open, high, low, close, volume, oi "
            "FROM outbox ORDER BY ts LIMIT ?",
            (limit,),
        )
        out: List[Candle] = []
        for instrument, gran, ts, o, h, l, c, v, oi in cur:
            out.append(Candle(instrument, gran, datetime.fromisoformat(ts), o, h, l, c, v, oi))
        return out

    def ack(self, instrument: str, granularity: str, ts: datetime) -> int:
        """Remove a delivered+committed candle. Returns rows removed (0 if already acked)."""
        cur = self._db.execute(
            "DELETE FROM outbox WHERE instrument = ? AND granularity = ? AND ts = ?",
            (instrument, granularity, ts.isoformat()),
        )
        self._db.commit()
        return cur.rowcount

    def depth(self) -> int:
        return int(self._db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0])

    def close(self) -> None:
        self._db.close()
