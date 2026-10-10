"""Historical candles: read-only paged download from the public CoinDCX endpoint, a local cache, and validation.

Nothing is relied on before it is validated: alignment, duplicates, OHLC consistency, gaps, and that every 15m bar
equals the aggregate of its fifteen 1m bars. Only 15m bars that pass all checks are "valid".
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.xau_screenshot.config import (
    CHART_TZ,
    COINDCX_CANDLES_URL,
    COINDCX_PAIR,
    HTTP_TIMEOUT_SECONDS,
    REPO_ROOT,
)
from bots.xau_screenshot.market_data.candles import Candle

BACKTEST_DIR = REPO_ROOT / "storage" / "bot-backtest"
CACHE_FILES = {"15": "xau_usdt_15m.json", "1": "xau_usdt_1m.json"}
PAGE_BARS = 10_000
PAGE_PAUSE_SECONDS = 0.5
MINUTE = timedelta(minutes=1)
FIFTEEN = timedelta(minutes=15)


class HistoryError(RuntimeError):
    pass


@dataclass(frozen=True)
class Bar:
    """One 1-minute bar (open time in chart time)."""

    opened_at: datetime
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal

    @property
    def closes_at(self) -> datetime:
        return self.opened_at + MINUTE


# --- download (read-only GET, no credentials) ---------------------------------------------------------------------


def _http_get(resolution: str, start: datetime, end: datetime) -> dict:
    query = urllib.parse.urlencode({"pair": COINDCX_PAIR, "from": int(start.timestamp()), "to": int(end.timestamp()),
                                    "resolution": resolution, "pcode": "f"})
    request = urllib.request.Request(f"{COINDCX_CANDLES_URL}?{query}",
                                     headers={"Accept": "application/json", "User-Agent": "tradegenome-xau-backtest/1"})
    try:
        with urllib.request.urlopen(request, timeout=HTTP_TIMEOUT_SECONDS * 3) as response:
            return json.loads(response.read().decode("utf-8"))
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError) as e:
        raise HistoryError(f"CoinDCX history request failed: {e}") from e


def fetch_rows(resolution: str, start: datetime, end: datetime, get: Callable = _http_get,
               pause: float = PAGE_PAUSE_SECONDS) -> list[dict]:
    """All raw rows in [start, end), page by page. Empty pages ("no_data") are skipped, not treated as errors."""
    step = timedelta(minutes=int(resolution) * PAGE_BARS)
    rows: list[dict] = []
    cursor = start
    while cursor < end:
        page_end = min(cursor + step, end)
        payload = get(resolution, cursor, page_end)
        if payload.get("s") == "ok":
            rows.extend(payload.get("data") or [])
        elif payload.get("s") != "no_data":
            raise HistoryError(f"Unexpected CoinDCX payload: {str(payload)[:200]}")
        cursor = page_end
        if cursor < end and pause:
            time.sleep(pause)
    return rows


def download(start: datetime, end: datetime, cache_dir: Path = BACKTEST_DIR, get: Callable = _http_get,
             pause: float = PAGE_PAUSE_SECONDS) -> dict[str, Path]:
    cache_dir.mkdir(parents=True, exist_ok=True)
    out = {}
    for resolution, name in CACHE_FILES.items():
        rows = fetch_rows(resolution, start, end, get, pause)
        path = cache_dir / name
        path.write_text(json.dumps({"pair": COINDCX_PAIR, "resolution": resolution, "from": start.isoformat(),
                                    "to": end.isoformat(), "downloaded_at": datetime.now(CHART_TZ).isoformat(),
                                    "rows": rows}), encoding="utf-8")
        out[resolution] = path
    return out


def load_cache(cache_dir: Path = BACKTEST_DIR) -> tuple[list[dict], list[dict], dict]:
    data = {}
    for resolution, name in CACHE_FILES.items():
        path = cache_dir / name
        if not path.exists():
            raise HistoryError(f"No cached history at {path}; run the 'fetch' command first.")
        data[resolution] = json.loads(path.read_text(encoding="utf-8"))
    meta = {k: {key: v[key] for key in ("from", "to", "downloaded_at")} for k, v in data.items()}
    return data["15"]["rows"], data["1"]["rows"], meta


# --- validation ------------------------------------------------------------------------------------------------------


@dataclass
class SeriesCheck:
    resolution: str
    rows: int = 0
    malformed: list[str] = field(default_factory=list)
    misaligned: list[datetime] = field(default_factory=list)
    inconsistent: list[datetime] = field(default_factory=list)
    duplicates: int = 0  # identical repeated rows (dropped)
    conflicting: list[datetime] = field(default_factory=list)  # same time, different values (excluded)
    gaps: list[tuple[datetime, int]] = field(default_factory=list)  # (last bar before the gap, bars missing)
    unfinished: int = 0  # bars still forming at download time (closing after `as_of`), dropped
    first: datetime | None = None
    last: datetime | None = None


@dataclass
class Validation:
    check_15m: SeriesCheck
    check_1m: SeriesCheck
    parity_checked: int = 0
    parity_mismatched: list[datetime] = field(default_factory=list)
    incomplete_minutes: list[datetime] = field(default_factory=list)  # 15m bars without all fifteen valid 1m bars
    valid: set[datetime] = field(default_factory=set)  # 15m open times that pass every check
    spans: list[tuple[datetime, datetime, int]] = field(default_factory=list)  # (first open, last open, bars)


def _parse(rows: list[dict], minutes: int, check: SeriesCheck,
           as_of: datetime | None = None) -> dict[datetime, tuple[Decimal, ...]]:
    step_ms = minutes * 60_000
    seen: dict[datetime, tuple[Decimal, ...]] = {}
    bad: set[datetime] = set()
    for row in rows:
        try:
            ms = int(row["time"])
            values = tuple(Decimal(str(row[k])) for k in ("open", "high", "low", "close"))
        except (KeyError, TypeError, ValueError, InvalidOperation):
            check.malformed.append(str(row)[:120])
            continue
        at = datetime.fromtimestamp(ms / 1000, CHART_TZ)
        if ms % step_ms:
            check.misaligned.append(at)
            continue
        if as_of is not None and at + timedelta(minutes=minutes) > as_of:
            check.unfinished += 1
            continue
        o, h, lo, c = values
        if not (lo <= min(o, c) and h >= max(o, c)):
            check.inconsistent.append(at)
            bad.add(at)
            continue
        if at in seen:
            if seen[at] == values:
                check.duplicates += 1
            else:
                check.conflicting.append(at)
                bad.add(at)
            continue
        seen[at] = values
    for at in bad:
        seen.pop(at, None)
    times = sorted(seen)
    step = timedelta(minutes=minutes)
    check.gaps = [(a, int((b - a) / step) - 1) for a, b in zip(times, times[1:]) if b - a != step]
    check.rows = len(rows)
    check.first, check.last = (times[0], times[-1]) if times else (None, None)
    return {t: seen[t] for t in times}


def parse_series(rows: list[dict], minutes: int,
                 as_of: datetime | None = None) -> tuple[SeriesCheck, dict[datetime, tuple[Decimal, ...]]]:
    """One series through the same checks as `validate` (alignment, duplicates, OHLC, gaps)."""
    check = SeriesCheck(str(minutes))
    return check, _parse(rows, minutes, check, as_of)


def validate(rows15: list[dict], rows1: list[dict],
             as_of: datetime | None = None) -> tuple[Validation, list[Candle], dict[datetime, Bar]]:
    """Returns the validation result, every clean 15m candle (sorted), and every clean 1m bar by open time.
    Bars that had not closed by `as_of` (the download time) are dropped."""
    c15, c1 = SeriesCheck("15"), SeriesCheck("1")
    bars15 = _parse(rows15, 15, c15, as_of)
    bars1 = _parse(rows1, 1, c1, as_of)
    v = Validation(c15, c1)
    minutes = {t: Bar(t, *vals) for t, vals in bars1.items()}
    for t, (o, h, lo, c) in bars15.items():
        group = [minutes.get(t + MINUTE * k) for k in range(15)]
        if any(b is None for b in group):
            v.incomplete_minutes.append(t)
            continue
        v.parity_checked += 1
        agg = (group[0].open, max(b.high for b in group), min(b.low for b in group), group[-1].close)
        if agg != (o, h, lo, c):
            v.parity_mismatched.append(t)
            continue
        v.valid.add(t)
    candles = [Candle(t, *vals) for t, vals in bars15.items()]
    run_start, run_len, prev = None, 0, None
    for t in sorted(v.valid):
        if prev is not None and t - prev == FIFTEEN:
            run_len += 1
        else:
            if run_start is not None:
                v.spans.append((run_start, prev, run_len))
            run_start, run_len = t, 1
        prev = t
    if run_start is not None:
        v.spans.append((run_start, prev, run_len))
    return v, candles, minutes


def validation_lines(v: Validation) -> list[str]:
    def series(c: SeriesCheck, name: str) -> str:
        return (f"{name}: {c.rows} rows, {c.first:%Y-%m-%d %H:%M} -> {c.last:%Y-%m-%d %H:%M}; gaps {len(c.gaps)} "
                f"({sum(n for _, n in c.gaps)} bars missing), duplicates {c.duplicates}, conflicting "
                f"{len(c.conflicting)}, misaligned {len(c.misaligned)}, inconsistent OHLC {len(c.inconsistent)}, "
                f"malformed {len(c.malformed)}, still forming at download {c.unfinished}") if c.first             else f"{name}: no usable rows"

    lines = [series(v.check_15m, "15m"), series(v.check_1m, "1m"),
             f"1m->15m parity: {v.parity_checked} bars checked, {len(v.parity_mismatched)} mismatched; "
             f"{len(v.incomplete_minutes)} 15m bars without all fifteen 1m bars",
             f"Valid 15m bars: {len(v.valid)} in {len(v.spans)} contiguous span(s)"]
    for a, b, n in sorted(v.spans, key=lambda s: -s[2])[:5]:
        lines.append(f"  span {a:%Y-%m-%d %H:%M} -> {b:%Y-%m-%d %H:%M} ({n} bars)")
    return lines
