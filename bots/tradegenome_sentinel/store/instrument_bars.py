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
VENUES = db.REPO / "contracts" / "venues"
FAR = 2 ** 62


@lru_cache(maxsize=None)
def _keys() -> dict[str, str]:
    """pair -> the platform's canonical_key: CoinDCX perpetuals are <VENUE>:<SYMBOL>:PERP; an NSE market's pair IS its
    canonical key (contracts/venues/nse.json, doc 103 step 4)."""
    venue = json.loads(CONTRACT.read_text(encoding="utf-8"))
    out = {m["pair"]: f"{venue['venue']['code']}:{m['symbol']}:PERP" for m in venue["markets"]}
    nse = VENUES / "nse.json"
    if nse.exists():
        out.update({m["pair"]: m["pair"] for m in json.loads(nse.read_text(encoding="utf-8"))["markets"]})
    return out


def venue_pairs(code: str) -> list[str]:
    """The pairs of one venue (its code as canonical keys start with it: "COINDCX", "NSE")."""
    return [p for p, key in _keys().items() if key.startswith(code + ":")]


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


def minutes_sourced(conn, pair: str, since_ms: int = 0, before_ms: int | None = None) -> list[tuple]:
    """(open_ms, open, high, low, close, volume, provider, arrived_ms) per 1-minute bar in [since_ms, before_ms), oldest
    first. `arrived_ms` is created_at: when Laravel's writer first stored the minute (its arrival in the platform);
    `provider` says which broker the canonical minute came from (doc 18: SmartAPI first, Fyers a labelled fallback)."""
    with conn.cursor() as c:
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open, high, low, close, volume, "
                  "provider, TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', created_at) * 1000 FROM instrument_bars "
                  "WHERE instrument_id=%s AND granularity='m1' AND ts_utc >= %s AND ts_utc < %s ORDER BY ts_utc",
                  (instrument_id(conn, pair), _dt(since_ms), _dt(min(before_ms if before_ms is not None else FAR, FAR))))
        return [(int(r[0]), *r[1:6], r[6], None if r[7] is None else int(r[7])) for r in c.fetchall()]


def _dt(ms: int) -> str:
    from datetime import datetime, timezone
    ms = min(ms, 253402300799000)  # 9999-12-31 23:59:59
    return datetime.fromtimestamp(ms / 1000, timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


# ---- the archive ingest's view of the store (store/ingest.py, api-work 14 P3 clean-up) -----------------------------
# Sentinel's resolutions ('1', '15' minutes) are the store's granularities m1 / m15.
GRANULARITY = {"1": "m1", "15": "m15"}
RESOLUTION = {v: k for k, v in GRANULARITY.items()}


def _content(pair: str, res: str, row) -> str:
    from bots.tradegenome_sentinel.store.candles import Candle
    return Candle(pair, res, int(row[0]), *row[1:5], row[5]).content_sha256


def shas(conn, pair: str, res: str, lo_ms: int, hi_ms: int) -> dict[int, str]:
    """Per stored minute in [lo_ms, hi_ms]: the content sha of its candle (the same canonical hash Sentinel uses)."""
    with conn.cursor() as c:
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open, high, low, close, volume "
                  "FROM instrument_bars WHERE instrument_id=%s AND granularity=%s AND ts_utc BETWEEN %s AND %s",
                  (instrument_id(conn, pair), GRANULARITY[res], _dt(lo_ms), _dt(hi_ms)))
        return {int(r[0]): _content(pair, res, r) for r in c.fetchall()}


def open_times(conn, pair: str, res: str) -> list[int]:
    with conn.cursor() as c:
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000 FROM instrument_bars "
                  "WHERE instrument_id=%s AND granularity=%s ORDER BY ts_utc", (instrument_id(conn, pair), GRANULARITY[res]))
        return [int(r[0]) for r in c.fetchall()]


def resolutions(conn, pair: str) -> list[str]:
    with conn.cursor() as c:
        c.execute("SELECT DISTINCT granularity FROM instrument_bars WHERE instrument_id=%s", (instrument_id(conn, pair),))
        return [RESOLUTION[r[0]] for r in c.fetchall() if r[0] in RESOLUTION]


def coverage(conn, pair: str) -> dict:
    with conn.cursor() as c:
        c.execute("SELECT granularity, COUNT(*), MIN(ts_utc), MAX(ts_utc) FROM instrument_bars WHERE instrument_id=%s "
                  "GROUP BY granularity", (instrument_id(conn, pair),))
        return {RESOLUTION[g]: {"rows": n, "first_utc": str(a), "last_utc": str(b)} for g, n, a, b in c.fetchall()
                if g in RESOLUTION}


def digest(conn, pair: str) -> tuple[int, str]:
    """(rows, sha256 over every stored candle's identity + content, resolution then time) — the dataset identity."""
    import hashlib
    import MySQLdb.cursors
    h, n = hashlib.sha256(), 0
    with conn.cursor(MySQLdb.cursors.SSCursor) as c:  # streamed: millions of rows, flat memory
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open, high, low, close, volume, "
                  "granularity FROM instrument_bars WHERE instrument_id=%s AND granularity IN ('m1', 'm15') "
                  "ORDER BY granularity, ts_utc", (instrument_id(conn, pair),))
        for row in c:
            res = RESOLUTION[row[6]]
            h.update(f"{pair}|{res}|{int(row[0])}|{_content(pair, res, row[:6])}\n".encode())
            n += 1
    return n, h.hexdigest()


def write(records: list[dict]) -> dict:
    """Standard bar records into instrument_bars through Laravel's one writer (php artisan marketdata:write-bars):
    {"instruments": {id: {inserted, updated}}, "conflicts": [...]}; raises if the command fails."""
    import subprocess
    import tempfile
    if not records:
        return {"instruments": {}, "conflicts": []}
    with tempfile.NamedTemporaryFile("w", suffix=".jsonl", delete=False) as f:
        f.write("".join(json.dumps(r) + "\n" for r in records))
        path = f.name
    try:
        p = subprocess.run(["php", "artisan", "marketdata:write-bars", path], cwd=db.REPO, capture_output=True, text=True,
                           timeout=1800)
    finally:
        import os
        os.unlink(path)
    if p.returncode != 0:
        raise RuntimeError(f"marketdata:write-bars failed: {(p.stderr or p.stdout).strip()[:400]}")
    return json.loads(next(line for line in reversed(p.stdout.splitlines()) if line.startswith("{")))
