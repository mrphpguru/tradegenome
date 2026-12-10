"""Read-only candle loading and validation, for any timeframe. Nothing is repaired, filled or replaced.

A row becomes a valid bar only if it parses, is aligned to its timeframe, had closed by the download time, has
consistent OHLC and a non-negative volume. Exact duplicate rows are dropped (one kept); rows that share an open time
with different values are all excluded. Every rejection is reported as an Issue. Missing open times inside the
series' span are gaps.
"""
from __future__ import annotations

import json
from collections.abc import Iterable
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe, is_aligned

MALFORMED, MISALIGNED, UNFINISHED, INCONSISTENT, NEGATIVE_VOLUME, MISSING_VOLUME, DUPLICATE, CONFLICTING = (
    "malformed", "misaligned", "unfinished_at_download", "inconsistent_ohlc", "negative_volume", "missing_volume",
    "exact_duplicate", "conflicting_duplicate")
EXCLUDING = (INCONSISTENT, NEGATIVE_VOLUME, CONFLICTING)  # a row with data, but not usable


@dataclass(frozen=True)
class Issue:
    kind: str
    at: datetime | None
    detail: str


@dataclass
class Series:
    tf: Timeframe
    bars: dict[datetime, Bar]  # valid bars only, by open time, sorted
    rows: int
    issues: list[Issue] = field(default_factory=list)
    excluded: set[datetime] = field(default_factory=set)  # open times whose rows exist but are not usable
    gaps: list[tuple[datetime, int]] = field(default_factory=list)  # (first missing open time, bars missing)
    as_of: datetime | None = None

    @property
    def first(self) -> datetime | None:
        return next(iter(self.bars), None)

    @property
    def last(self) -> datetime | None:
        return next(reversed(self.bars), None) if self.bars else None

    def count(self, kind: str) -> int:
        return sum(1 for i in self.issues if i.kind == kind)

    def missing(self) -> list[datetime]:
        """Every open time inside the span with no row at all (gaps), one entry per bar."""
        return [start + self.tf.delta * k for start, n in self.gaps for k in range(n)]


def _dec(value) -> Decimal:
    if isinstance(value, Decimal):
        return value
    if isinstance(value, bool) or value is None:
        raise InvalidOperation(value)
    return Decimal(str(value))


def parse_rows(rows: Iterable[dict], tf: Timeframe, as_of: datetime | None = None) -> Series:
    """Validate raw CoinDCX rows (`time` in ms, open/high/low/close/volume) into a Series. Input is not modified."""
    rows = list(rows)
    series = Series(tf, {}, len(rows), as_of=as_of)
    seen: dict[datetime, tuple] = {}
    for row in rows:
        try:
            ms = int(row["time"])
            ohlc = tuple(_dec(row[k]) for k in ("open", "high", "low", "close"))
        except (KeyError, TypeError, ValueError, InvalidOperation):
            series.issues.append(Issue(MALFORMED, None, str(row)[:160]))
            continue
        at = datetime.fromtimestamp(ms / 1000, UTC)
        if ms % 1000 or not is_aligned(at, tf):
            series.issues.append(Issue(MISALIGNED, at, f"time={ms}"))
            continue
        if as_of is not None and at + tf.delta > as_of:
            series.issues.append(Issue(UNFINISHED, at, f"closes after download time {as_of.isoformat()}"))
            continue
        volume: Decimal | None
        if "volume" not in row or row["volume"] is None:
            volume = None
        else:
            try:
                volume = _dec(row["volume"])
            except (InvalidOperation, ValueError):
                series.issues.append(Issue(MALFORMED, at, f"volume={row['volume']!r}"))
                continue
        values = (*ohlc, volume)
        if at in seen:
            if seen[at] == values:
                series.issues.append(Issue(DUPLICATE, at, "identical row repeated; one kept"))
            else:
                series.issues.append(Issue(CONFLICTING, at, f"{seen[at]} vs {values}"))
                series.excluded.add(at)
            continue
        seen[at] = values
        bar = Bar(tf, at, *ohlc, volume)
        if not bar.ohlc_consistent():
            series.issues.append(Issue(INCONSISTENT, at, str(ohlc)))
            series.excluded.add(at)
        elif volume is not None and volume < 0:
            series.issues.append(Issue(NEGATIVE_VOLUME, at, str(volume)))
            series.excluded.add(at)
        elif volume is None:
            series.issues.append(Issue(MISSING_VOLUME, at, "no volume field; bar kept, volume unknown"))
    for at in sorted(seen):
        if at not in series.excluded:
            o, h, lo, c, v = seen[at]
            series.bars[at] = Bar(tf, at, o, h, lo, c, v)
    present = sorted(seen)
    step = tf.delta
    series.gaps = [(a + step, int((b - a) / step) - 1) for a, b in zip(present, present[1:]) if b - a != step]
    return series


def read_cache(path: Path) -> tuple[dict, list[dict]]:
    """A CoinDCX cache file: metadata and raw rows. Decimals are parsed from the JSON text exactly (no float)."""
    # One Decimal per distinct number text, shared by every bar that repeats it (Decimals are immutable): about a third
    # less memory for a market's history (doc 96 §7). Keyed on the exact text, so 1.0 and 1.00 stay different.
    # Shared inside the parse, not after it: replacing objects afterwards fragments the heap and keeps the memory.
    pool: dict[str, Decimal] = {}

    def shared(text: str) -> Decimal:
        d = pool.get(text)
        if d is None:
            d = pool[text] = Decimal(text)
        return d

    data = json.loads(path.read_text(encoding="utf-8"), parse_float=shared)
    meta = {k: v for k, v in data.items() if k != "rows"}
    return meta, data["rows"]


def load_cache(path: Path, tf: Timeframe) -> Series:
    """Load one cache file read-only. Bars still forming at its `downloaded_at` / `fetched_at` are rejected."""
    meta, rows = read_cache(path)
    stamp = meta.get("downloaded_at") or meta.get("fetched_at")
    as_of = datetime.fromisoformat(stamp).astimezone(UTC) if stamp else None
    return parse_rows(rows, tf, as_of)
