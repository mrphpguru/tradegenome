"""Read-only download of CoinDCX's own (native) candles, for parity checks only.

Public, unauthenticated GET of the candle endpoint — no credentials, no other endpoint. Downloads go to
`storage/bot-sentinel/native/`, never to the coach's cache, each with its provenance (request parameters, time
of fetch, row count, page count, HTTP outcome). Native bars are compared against 1M aggregates; they never replace
one.
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from dataclasses import dataclass
from datetime import datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.data.bars import UTC

REPO_ROOT = Path(__file__).resolve().parents[3]
STORAGE = REPO_ROOT / "storage" / "bot-sentinel"
NATIVE_DIR = STORAGE / "native"
URL = "https://public.coindcx.com/market_data/candlesticks"
PAIR = "B-XAU_USDT"
USER_AGENT = "tradegenome-sentinel-reader/1"
PAGE_BARS = 10_000
PAUSE_SECONDS = 0.5
TIMEOUT_SECONDS = 30


class NativeError(RuntimeError):
    pass


@dataclass(frozen=True)
class Response:
    status: int | None  # HTTP status (None: no response)
    payload: dict | None
    error: str | None = None


def http_get(resolution: str, start: datetime, end: datetime) -> Response:
    query = urllib.parse.urlencode({"pair": PAIR, "from": int(start.timestamp()), "to": int(end.timestamp()),
                                    "resolution": resolution, "pcode": "f"})
    request = urllib.request.Request(f"{URL}?{query}", headers={"Accept": "application/json", "User-Agent": USER_AGENT})
    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as response:
            return Response(response.status, json.loads(response.read().decode("utf-8")))
    except urllib.error.HTTPError as e:
        return Response(e.code, None, f"HTTP {e.code} {e.reason}")
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError) as e:
        return Response(None, None, str(e))


def fetch(resolution: str, minutes: int, start: datetime, end: datetime, get: Callable = http_get,
          pause: float = PAUSE_SECONDS) -> tuple[list[dict], list[dict]]:
    """All raw rows in [start, end), page by page, plus a log of every request. Raises on a failed page."""
    step = timedelta(minutes=minutes * PAGE_BARS)
    rows: list[dict] = []
    log: list[dict] = []
    cursor = start
    while cursor < end:
        page_end = min(cursor + step, end)
        r = get(resolution, cursor, page_end)
        status = r.payload.get("s") if r.payload else None
        log.append({"from": cursor.isoformat(), "to": page_end.isoformat(), "http": r.status, "s": status,
                    "rows": len((r.payload or {}).get("data") or []), "error": r.error})
        if r.payload is None:
            raise NativeError(f"resolution {resolution} {cursor:%Y-%m-%d}: {r.error}")
        if status == "ok":
            rows.extend(r.payload.get("data") or [])
        elif status != "no_data":
            raise NativeError(f"resolution {resolution}: unexpected payload {str(r.payload)[:200]}")
        cursor = page_end
        if cursor < end and pause:
            time.sleep(pause)
    return rows, log


def save(rows: list[dict], log: list[dict], resolution: str, start: datetime, end: datetime, fetched_at: datetime,
         directory: Path = NATIVE_DIR, label: str = "") -> Path:
    directory.mkdir(parents=True, exist_ok=True)
    name = f"native_{resolution}_{start:%Y%m%d}_{end:%Y%m%d}{'_' + label if label else ''}.json"
    path = directory / name
    path.write_text(json.dumps({
        "provenance": {"source": URL, "pair": PAIR, "resolution": resolution, "pcode": "f",
                       "user_agent": USER_AGENT, "credentials": "none (public endpoint)",
                       "purpose": "parity reference for the TradeGenome Sentinel data gate; never used as bars"},
        "from": start.isoformat(), "to": end.isoformat(), "fetched_at": fetched_at.isoformat(),
        "requests": log, "rows": rows}), encoding="utf-8")
    return path


def probe(resolution: str, get: Callable = http_get, now: datetime | None = None) -> dict:
    """One small request: does the endpoint serve this resolution at all?"""
    now = now or datetime.now(UTC)
    r = get(resolution, now - timedelta(hours=6), now)
    return {"resolution": resolution, "probed_at": now.isoformat(), "http": r.status,
            "s": r.payload.get("s") if r.payload else None,
            "rows": len((r.payload or {}).get("data") or []), "error": r.error}
