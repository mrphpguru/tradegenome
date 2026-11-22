"""The live bus between the CoinDCX feed worker and its subscribers (docs/api-work/14 P2, decision D1: Redis streams).

One message per worker poll and market, so a subscriber applies a poll exactly as the poll applied it
(feed.LiveFeed.apply): the completed minutes it returned (with the fetch time each became known), the provisional
minutes (forming / still settling, never stored), and the poll's health. Bars travel in the standard market record
(contracts/market_record.schema.json); the poll envelope and its status are this feed's own.

The recording files stay the store of completed minutes: the worker writes them exactly as the viewers did. A stream
keeps about two days (MAXLEN), so a subscriber that loads the files and then reads the stream from its start misses
nothing; applying a minute twice changes nothing.

    worker_markets()                  the markets the worker serves (live/feed_worker_markets.json); the rest poll alone
    RedisBus / MemoryBus              publish(pair, message) · read(pair, after_id, block_ms) → [(id, message)]
    message(feed, ...) / candle(bar)  a poll as a message · a bar record back to a Candle
"""
from __future__ import annotations

import json
from datetime import datetime, timezone
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.store.candles import Candle

UTC = timezone.utc
PROVIDER = "coindcx"
MAXLEN = 20_000  # ~2 days of 10-second polls per market
SWITCH = Path(__file__).resolve().parent / "feed_worker_markets.json"
PREFIX = "md:feed"  # feed_worker --shadow uses "md:shadow"


def worker_markets() -> set[str]:
    """The instrument profile keys whose feed the worker owns; a market is either here or polled by its viewer, never
    both, so a recording file has one writer."""
    try:
        return set(json.loads(SWITCH.read_text(encoding="utf-8")).get("worker", []))
    except (OSError, ValueError):
        return set()


def stream(pair: str) -> str:
    return f"{PREFIX}:{PROVIDER}:{pair}"


def iso_ms(ms: int | None) -> str | None:
    return None if ms is None else datetime.fromtimestamp(ms / 1000, UTC).isoformat(timespec="milliseconds")


def ms_of(iso: str | None) -> int | None:
    return None if iso is None else round(datetime.fromisoformat(iso).timestamp() * 1000)


def _dec(v: Decimal | None) -> str | None:
    return None if v is None else format(v, "f")


def bar(c: Candle, instrument_id: int, state: str, received_ms: int, revision: int = 0, granularity: str = "m1") -> dict:
    """A Candle as the standard bar record (contracts/market_record.schema.json)."""
    return {"record": "bar", "instrument_id": instrument_id, "granularity": granularity, "open_time": iso_ms(c.open_ms),
            "open": _dec(c.open), "high": _dec(c.high), "low": _dec(c.low), "close": _dec(c.close),
            "volume": _dec(c.volume), "open_interest": None, "provider": PROVIDER, "received_at": iso_ms(received_ms),
            "state": state, "revision": revision}


def candle(rec: dict, pair: str, resolution: str = "1") -> Candle:
    return Candle(pair, resolution, ms_of(rec["open_time"]), Decimal(rec["open"]), Decimal(rec["high"]), Decimal(rec["low"]),
                  Decimal(rec["close"]), None if rec["volume"] is None else Decimal(rec["volume"]))


def _when(t: datetime | None) -> str | None:
    return None if t is None else t.isoformat()


def message(feed, instrument_id: int, added: list[tuple[Candle, int]], revised: list[tuple[Candle, int]]) -> dict:
    """One poll of `feed` (a live.feed.LiveFeed): `added` / `revised` are (candle, fetched_ms) as that poll stored them."""
    final = [bar(c, instrument_id, "final", f) for c, f in added] + [bar(c, instrument_id, "final", f, 1) for c, f in revised]
    polled_ms = int(feed.last_attempt.timestamp() * 1000) if feed.last_attempt is not None else 0
    return {"record": "poll", "provider": PROVIDER, "pair": feed.pair, "instrument_id": instrument_id,
            "final": sorted(final, key=lambda b: b["open_time"]),
            "provisional": [bar(c, instrument_id, "provisional", polled_ms) for c in feed.pending],
            "status": {"last_attempt": _when(feed.last_attempt), "last_success": _when(feed.last_success),
                       "last_error": feed.last_error, "failures": feed.failures, "rejected": feed.rejected,
                       "refilled": feed.refilled}}


class MemoryBus:
    """The bus in one process (tests)."""

    def __init__(self) -> None:
        self.streams: dict[str, list[tuple[str, dict]]] = {}

    def publish(self, pair: str, msg: dict) -> None:
        s = self.streams.setdefault(stream(pair), [])
        s.append((f"{len(s) + 1}-0", json.loads(json.dumps(msg))))

    def read(self, pair: str, after_id: str = "0", block_ms: int = 0) -> list[tuple[str, dict]]:
        after = int(after_id.split("-")[0])
        return [(i, m) for i, m in self.streams.get(stream(pair), []) if int(i.split("-")[0]) > after]


class RedisBus:
    """Redis streams on this machine: host and port from the Laravel .env (REDIS_HOST / REDIS_PORT), the one config."""

    def __init__(self, env: dict | None = None) -> None:
        import redis
        from bots.tradegenome_sentinel.store import db
        e = env if env is not None else db._read_env(db.LARAVEL_ENV)
        self.r = redis.Redis(host=e.get("REDIS_HOST") or "127.0.0.1", port=int(e.get("REDIS_PORT") or 6379),
                             password=e.get("REDIS_PASSWORD") or None, decode_responses=True, socket_timeout=10)

    def publish(self, pair: str, msg: dict) -> None:
        self.r.xadd(stream(pair), {"m": json.dumps(msg)}, maxlen=MAXLEN, approximate=True)

    def read(self, pair: str, after_id: str = "0", block_ms: int = 1000) -> list[tuple[str, dict]]:
        out = self.r.xread({stream(pair): after_id}, count=1000, block=block_ms or None)
        return [(i, json.loads(f["m"])) for _, entries in out or [] for i, f in entries]
