"""Daily read-only, append-only archive of CoinDCX candles (owner decision D2, 2026-10-13): gold (XAU-USDT), natural gas
(NATGAS-USDT) since 2026-10-24, silver (XAG-USDT) and WTI crude (CL-USDT) since 2026-11-02, and ether (ETH-USDT) and
bitcoin (BTC-USDT) since 2026-11-09, each of the others in its own folder (MARKETS). Crypto trades around the clock, so
for those two every missing minute counts as a gap (no closed-market window). Owner rule 2026-11-02: every market's candles are kept in MySQL, day by day, so our history does
not depend on CoinDCX continuing to serve it.

One file per complete UTC day and resolution: archive/<res>/<YYYY>/<MM>/<YYYY-MM-DD>.json, holding the HTTP response
body verbatim (exact source text) plus its provenance and a quality summary. Rules:
  · write-once: a day file is created with exclusive create and never rewritten or deleted;
  · a day is archived only after it is complete (UTC midnight + SETTLE) — a forming bar is never stored as final;
  · each run re-fetches the most recent archived days (REVERIFY_DAYS); a response whose parsed candles differ from the
    archived ones is stored as a separate observation (archive/observations/…) and reported — never applied;
  · every written file is listed in archive/manifest.jsonl with its sha256 (append-only);
  · gaps are reported per day, split into open-market and closed-window minutes. Nothing is filled or repaired.
Public endpoint only, no credentials. Shapes mirror the proposed MySQL tables (sentinel_fetches / raw_candles).
"""
from __future__ import annotations

import hashlib
import json
import time
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from dataclasses import dataclass
from functools import partial
from datetime import date, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.data.loader import parse_rows
from bots.tradegenome_sentinel.data.sessions import closed

ARCHIVE_DIR = native.STORAGE / "archive"
RESOLUTIONS = {"1": Timeframe.M1, "15": Timeframe.M15}
FIRST_DAY = date(2026, 1, 9)  # earliest day CoinDCX returned (observed 2026-10-10 and 2026-10-13)
SETTLE = timedelta(minutes=10)
REVERIFY_DAYS = 2
PAUSE_SECONDS = 0.5
CLIENT_VERSION = "sentinel-archive/1"


@dataclass(frozen=True)
class Market:
    key: str
    pair: str
    root: Path
    first: date
    prefix: str  # prefix of this market's archive_file paths in MySQL; "" for gold, whose files came first
    always_open: bool = False  # crypto: no weekend or daily break, every missing minute is an open-market gap


MARKETS = {
    "gold": Market("gold", native.PAIR, ARCHIVE_DIR, FIRST_DAY, ""),
    # first data ~27-31 Mar 2026 (31_MULTI_INSTRUMENT_ARCHITECTURE.md); earlier days are archived as no_data
    "natgas": Market("natgas", "B-NATGAS_USDT", native.STORAGE / "instruments" / "natgas" / "archive", date(2026, 3, 27),
                     "natgas/"),
    # the archive needs only the pair, so these do not wait for the feat/silver and feat/crude profiles
    "silver": Market("silver", "B-XAG_USDT", native.STORAGE / "instruments" / "xag" / "archive", date(2026, 1, 19), "xag/"),
    "crude": Market("crude", "B-CL_USDT", native.STORAGE / "instruments" / "cl" / "archive", date(2026, 3, 27), "cl/"),
    # owner 2026-11-09; owner 2026-11-10 "back fill all the data": from CoinDCX's first day (probed 10 Nov: bitcoin's
    # first row 31 Dec 2020, ether's 31 Jul 2022; nothing the day before)
    "eth": Market("eth", "B-ETH_USDT", native.STORAGE / "instruments" / "eth" / "archive", date(2022, 7, 31), "eth/", True),
    "btc": Market("btc", "B-BTC_USDT", native.STORAGE / "instruments" / "btc" / "archive", date(2020, 12, 31), "btc/", True),
}


@dataclass(frozen=True)
class Raw:
    status: int | None
    body: str | None
    error: str | None = None


def http_raw(resolution: str, start: datetime, end: datetime, pair: str = native.PAIR) -> Raw:
    query = urllib.parse.urlencode({"pair": pair, "from": int(start.timestamp()), "to": int(end.timestamp()),
                                    "resolution": resolution, "pcode": "f"})
    request = urllib.request.Request(f"{native.URL}?{query}",
                                     headers={"Accept": "application/json", "User-Agent": native.USER_AGENT})
    try:
        with urllib.request.urlopen(request, timeout=native.TIMEOUT_SECONDS) as response:
            return Raw(response.status, response.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        return Raw(e.code, None, f"HTTP {e.code} {e.reason}")
    except (urllib.error.URLError, TimeoutError) as e:
        return Raw(None, None, str(e))


def day_path(root: Path, resolution: str, day: date) -> Path:
    return root / resolution / f"{day:%Y}" / f"{day:%m}" / f"{day:%Y-%m-%d}.json"


def _sha(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def candles_key(rows: list[dict]) -> str:
    """Hash of the parsed candles (order-independent) — what 'the same data' means for revision checks."""
    norm = sorted((str(r["time"]), str(r["open"]), str(r["high"]), str(r["low"]), str(r["close"]),
                   str(r.get("volume"))) for r in rows)
    return _sha(json.dumps(norm))


def summarise(rows: list[dict], resolution: str, day: date, always_open: bool = False) -> dict:
    tf = RESOLUTIONS[resolution]
    shut = (lambda t: None) if always_open else closed
    start = datetime.combine(day, datetime.min.time(), UTC)
    series = parse_rows(rows, tf)
    in_day = {t: b for t, b in series.bars.items() if start <= t < start + timedelta(days=1)}
    expected = [start + tf.delta * k for k in range(int(timedelta(days=1) / tf.delta))]
    missing = [t for t in expected if t not in in_day and t not in series.excluded]
    return {"expected": len(expected), "valid": len(in_day),
            "missing_open_market_utc": [t.isoformat() for t in missing if shut(t) is None],
            "missing_closed_window": sum(1 for t in missing if shut(t)),
            "issues": {k: series.count(k) for k in {i.kind for i in series.issues}},
            "outside_day_rows": len(series.bars) - len(in_day)}


def fetch_day(resolution: str, day: date, get: Callable = http_raw,
              pair: str = native.PAIR) -> tuple[dict, str | None, list[dict]]:
    start = datetime.combine(day, datetime.min.time(), UTC)
    end = start + timedelta(days=1)
    fetched = datetime.now(UTC)
    raw = get(resolution, start, end - timedelta(seconds=1))
    rows, payload_status = [], None
    if raw.body is not None:
        try:
            payload = json.loads(raw.body, parse_float=Decimal)
            payload_status = payload.get("s")
            rows = payload.get("data") or []
        except json.JSONDecodeError:
            payload_status = "invalid_json"
    fetch = {"source": "coindcx_public", "endpoint": native.URL, "pair": pair, "resolution": resolution,
             "pcode": "f", "req_from": start.isoformat(), "req_to": (end - timedelta(seconds=1)).isoformat(),
             "fetched_at": fetched.isoformat(), "http_status": raw.status, "payload_status": payload_status,
             "rows_returned": len(rows), "response_sha256": None if raw.body is None else _sha(raw.body),
             "client_version": CLIENT_VERSION, "user_agent": native.USER_AGENT, "error": raw.error}
    return fetch, raw.body, rows


def _write_once(path: Path, content: str) -> bool:
    path.parent.mkdir(parents=True, exist_ok=True)
    try:
        # exclusive create (never overwrites); newline="\n" so the bytes on disk are exactly the text that is hashed
        # (files written before 2026-10-13 have CRLF on disk; their manifest sha256 is of the LF-normalised bytes)
        with open(path, "x", encoding="utf-8", newline="\n") as f:
            f.write(content)
        return True
    except FileExistsError:
        return False


def _manifest(root: Path, entry: dict) -> None:
    root.mkdir(parents=True, exist_ok=True)
    with open(root / "manifest.jsonl", "a", encoding="utf-8") as f:
        f.write(json.dumps(entry, sort_keys=True) + "\n")


def archive_day(root: Path, resolution: str, day: date, get: Callable = http_raw, pair: str = native.PAIR,
                always_open: bool = False) -> dict:
    """Archive one complete day if not yet archived, or re-verify an archived one. Returns what happened."""
    path = day_path(root, resolution, day)
    fetch, body, rows = fetch_day(resolution, day, get, pair)
    if fetch["error"] or fetch["payload_status"] not in ("ok", "no_data"):
        return {"day": day.isoformat(), "resolution": resolution, "action": "fetch_failed", "fetch": fetch}
    record = {"provenance": fetch, "candles_sha256": candles_key(rows), "summary": summarise(rows, resolution, day, always_open),
              "response_body": body}
    if not path.exists():
        text = json.dumps(record, indent=1, default=str)
        if _write_once(path, text):
            entry = {"kind": "day", "path": str(path.relative_to(root)), "sha256": _sha(text),
                     "candles_sha256": record["candles_sha256"], "day": day.isoformat(), "resolution": resolution,
                     "rows": fetch["rows_returned"], "missing_open_market": len(record["summary"]["missing_open_market_utc"]),
                     "written_at": datetime.now(UTC).isoformat()}
            _manifest(root, entry)
            return {"day": day.isoformat(), "resolution": resolution, "action": "archived", **entry}
    existing = json.loads(path.read_text(encoding="utf-8"))
    if existing["candles_sha256"] == record["candles_sha256"]:
        return {"day": day.isoformat(), "resolution": resolution, "action": "verified_identical"}
    obs = root / "observations" / resolution / f"{day:%Y-%m-%d}__{fetch['fetched_at'][:19].replace(':', '')}.json"
    text = json.dumps({**record, "differs_from": str(path.relative_to(root)),
                       "archived_candles_sha256": existing["candles_sha256"]}, indent=1, default=str)
    _write_once(obs, text)
    _manifest(root, {"kind": "observation", "path": str(obs.relative_to(root)), "sha256": _sha(text),
                     "candles_sha256": record["candles_sha256"], "day": day.isoformat(), "resolution": resolution,
                     "written_at": datetime.now(UTC).isoformat()})
    return {"day": day.isoformat(), "resolution": resolution, "action": "revision_observed", "observation": str(obs)}


def complete_days(now: datetime, first: date = FIRST_DAY) -> list[date]:
    last = (now - SETTLE).date() - timedelta(days=1)  # yesterday, once today's 00:00 + SETTLE has passed
    out, d = [], first
    while d <= last:
        out.append(d)
        d += timedelta(days=1)
    return out


def run(root: Path = ARCHIVE_DIR, now: datetime | None = None, get: Callable = http_raw,
        pause: float = PAUSE_SECONDS, first: date = FIRST_DAY, pair: str = native.PAIR, always_open: bool = False) -> dict:
    now = now or datetime.now(UTC)
    if get is http_raw and pair != native.PAIR:
        get = partial(http_raw, pair=pair)
    results = []
    for resolution in RESOLUTIONS:
        days = complete_days(now, first)
        archived = [d for d in days if day_path(root, resolution, d).exists()]
        todo = [d for d in days if d not in archived]
        recheck = archived[-REVERIFY_DAYS:]
        for d in todo + recheck:
            results.append(archive_day(root, resolution, d, get, pair, always_open))
            if pause:
                time.sleep(pause)
    summary = {"run_at": now.isoformat(), "results": [{k: v for k, v in r.items() if k != "fetch"} | (
        {"error": r["fetch"]["error"] or r["fetch"]["payload_status"]} if r["action"] == "fetch_failed" else {})
        for r in results]}
    counts = {}
    for r in results:
        counts[r["action"]] = counts.get(r["action"], 0) + 1
    summary["counts"] = counts
    summary["open_market_gaps"] = [{"day": r["day"], "resolution": r["resolution"], "missing": r["missing_open_market"]}
                                   for r in results if r.get("missing_open_market")]
    root.mkdir(parents=True, exist_ok=True)
    with open(root / "runs.jsonl", "a", encoding="utf-8") as f:
        f.write(json.dumps({"run_at": summary["run_at"], "counts": counts,
                            "open_market_gaps": summary["open_market_gaps"]}) + "\n")
    return summary
