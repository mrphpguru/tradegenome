"""Sentinel's one reader of the platform's bar store (docs/api-work/14 P3): CoinDCX 1-minute history from
`instrument_bars` (written only through Laravel's BarWriter), replacing the direct reads of `sentinel_raw_candles`.

Rows come back in the shape those reads returned — (open_ms, open, high, low, close[, volume]) as Decimal, oldest
first — so a caller changes its query, not its code. Each minute is the first settled observation (the live
recording's where one exists, else the archive's; api-work 14 P3 import).

`ts_utc` is a DATETIME in UTC; the epoch is taken with TIMESTAMPDIFF, never UNIX_TIMESTAMP (which reads a DATETIME in
the session's time zone, IST on the T40, and would shift every minute by 5 h 30 m).
"""
from __future__ import annotations

import json
from functools import lru_cache

from bots.tradegenome_sentinel.store import db

CONTRACT = db.REPO / "contracts" / "venues" / "coindcx.json"
FAR = 2 ** 62


@lru_cache(maxsize=None)
def _keys() -> dict[str, str]:
    venue = json.loads(CONTRACT.read_text(encoding="utf-8"))
    return {m["pair"]: f"{venue['venue']['code']}:{m['symbol']}:PERP" for m in venue["markets"]}


_IDS: dict[str, int] = {}


def instrument_id(conn, pair: str) -> int:
    if pair not in _IDS:
        with conn.cursor() as c:
            c.execute("SELECT id FROM instruments WHERE canonical_key=%s", (_keys()[pair],))
            row = c.fetchone()
        if row is None:
            raise LookupError(f"{pair}: no platform instrument (php artisan marketdata:onboard-coindcx)")
        _IDS[pair] = int(row[0])
    return _IDS[pair]


def minutes(conn, pair: str, since_ms: int = 0, before_ms: int | None = None, volume: bool = False) -> list[tuple]:
    """The pair's 1-minute bars opening in [since_ms, before_ms), oldest first."""
    cols = "open, high, low, close, volume" if volume else "open, high, low, close"
    with conn.cursor() as c:
        c.execute(f"SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, {cols} FROM instrument_bars "
                  "WHERE instrument_id=%s AND granularity='m1' AND ts_utc >= %s AND ts_utc < %s ORDER BY ts_utc",
                  (instrument_id(conn, pair), _dt(since_ms), _dt(min(before_ms if before_ms is not None else FAR, FAR))))
        return [(int(r[0]), *r[1:]) for r in c.fetchall()]


def _dt(ms: int) -> str:
    from datetime import datetime, timezone
    ms = min(ms, 253402300799000)  # 9999-12-31 23:59:59
    return datetime.fromtimestamp(ms / 1000, timezone.utc).strftime("%Y-%m-%d %H:%M:%S")
