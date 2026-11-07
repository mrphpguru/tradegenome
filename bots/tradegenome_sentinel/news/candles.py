"""1-minute candles WITH volume for one market, read-only: the live recorder's day files, else the daily archive.
open ms → (open, high, low, close, volume) as floats (measurement only, never trading arithmetic)."""
from __future__ import annotations

import json
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.live.feed import read_rows

MINUTE = 60_000
SETTLE_MS = 20_000


def live_dir(market: str) -> Path:
    return native.STORAGE / "live" / "1m" if market == "xau" else native.STORAGE / "instruments" / market / "live" / "1m"


def archive_dir(market: str) -> Path:
    return native.STORAGE / "archive" / "1" if market == "xau" else native.STORAGE / "instruments" / market / "archive" / "1"


def _live_day(market: str, day: str) -> dict:
    try:
        rows, _ = read_rows(live_dir(market) / f"{day}.jsonl")
    except OSError:
        return {}
    obs: dict[int, list] = {}
    for r in rows:
        obs.setdefault(int(r["t"]), []).append(r)
    out = {}
    for t, rs in obs.items():
        settled = [r for r in rs if int(r.get("fetched_at_ms") or 0) - (t + MINUTE) >= SETTLE_MS]
        r = settled[0] if settled else rs[-1]
        out[t] = (float(r["o"]), float(r["h"]), float(r["l"]), float(r["c"]), float(r.get("v") or 0))
    return out


def _archive_day(market: str, day: str) -> dict:
    p = archive_dir(market) / day[:4] / day[5:7] / f"{day}.json"
    try:
        d = json.loads(p.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}
    b = d.get("response_body")
    b = json.loads(b) if isinstance(b, str) else b
    rows = b.get("data", b) if isinstance(b, dict) else b
    return {int(x["time"]): (float(x["open"]), float(x["high"]), float(x["low"]), float(x["close"]), float(x.get("volume") or 0))
            for x in rows or []}


def minutes(market: str, start_ms: int, end_ms: int) -> dict:
    """Every recorded minute with start_ms <= t < end_ms. Archive first, the live recording on top (it is newer)."""
    out: dict = {}
    d = datetime.fromtimestamp(start_ms / 1000, UTC).date()
    last = datetime.fromtimestamp((end_ms - 1) / 1000, UTC).date()
    while d <= last:
        day = d.isoformat()
        for src in (_archive_day(market, day), _live_day(market, day)):
            out.update({t: v for t, v in src.items() if start_ms <= t < end_ms})
        d += timedelta(days=1)
    return dict(sorted(out.items()))


def last_price(market: str, now_ms: int) -> tuple[int, float] | None:
    m = minutes(market, now_ms - 30 * MINUTE, now_ms + MINUTE)
    if not m:
        return None
    t = max(m)
    return t, m[t][3]
