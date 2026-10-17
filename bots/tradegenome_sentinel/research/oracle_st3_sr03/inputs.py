"""The oracle's only inputs: the gated 1M cache and the lq-0.5 snapshot, read as files (doc 19 §2 "Input").

1M rows follow lq-0.1 §7 DQ-2 / §9: exact decimal text, whole-minute alignment, closed by the download time,
consistent OHLC; identical duplicates kept once, conflicting duplicates excluded. Everything at or after the
development end is dropped here, before any other use (validation and holdout are never read beyond hashing).
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from .calendar import parse

REPO = Path(__file__).resolve().parents[4]
CACHE_1M = REPO / "storage/bot-backtest/xau_usdt_1m.json"
SNAPSHOT = REPO / "storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
LEDGER_RUN = "p4_e09d8d6df46b"  # the sr-0.3 development run (R-1 … R-7 passed with addendum v1, 2026-10-16)
LEDGER = REPO / "storage/bot-sentinel/research" / LEDGER_RUN / "ledger.jsonl"
LEDGER_SHA256 = "24201c8b1862ac93aca0f5c37a05047a5719977c9167a3994ae2dcca548101bd"
FACTS_SHA256 = "dcd2bbfc5e78e8bf7eacbb9d4dcf0f1f0d81aef781df40f82876b6413dabb996"

HISTORY_START = parse("2026-01-19T12:00:00+00:00")      # lq-0.2 §0.1
DEV_FROM = parse("2026-02-19T00:00:00+05:30")          # lq-0.2 §5 (amendment D1)
DEV_TO = parse("2026-06-24T00:00:00+05:30")


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


@dataclass(frozen=True)
class M1:
    o: Decimal
    h: Decimal
    l: Decimal
    c: Decimal


def load_m1(path: Path = CACHE_1M, end: int = DEV_TO) -> tuple[dict[int, M1], dict]:
    data = json.loads(path.read_text(encoding="utf-8"), parse_float=Decimal)
    stamp = data.get("downloaded_at")
    as_of = _epoch_seconds(stamp) if stamp else None
    seen: dict[int, tuple] = {}
    excluded: set[int] = set()
    stats = {"rows": 0, "misaligned": 0, "unfinished": 0, "duplicate": 0, "conflicting": 0, "inconsistent": 0,
             "dropped_at_or_after_dev_end": 0}
    for row in data["rows"]:
        stats["rows"] += 1
        ms = int(row["time"])
        if ms % 60000:
            stats["misaligned"] += 1
            continue
        m = ms // 60000
        if m + 1 > end:  # a minute closing after the development end is never read
            stats["dropped_at_or_after_dev_end"] += 1
            continue
        if as_of is not None and (m + 1) * 60 > as_of:
            stats["unfinished"] += 1
            continue
        v = tuple(Decimal(str(row[k])) for k in ("open", "high", "low", "close"))
        if m in seen:
            if seen[m] == v:
                stats["duplicate"] += 1
            else:
                stats["conflicting"] += 1
                excluded.add(m)
            continue
        seen[m] = v
    bars = {}
    for m in sorted(seen):
        if m in excluded:
            continue
        o, h, l, c = seen[m]
        if not (l <= min(o, c) and max(o, c) <= h):
            stats["inconsistent"] += 1
            continue
        bars[m] = M1(o, h, l, c)
    return bars, stats


def _epoch_seconds(stamp: str) -> int:
    """Download time in epoch seconds: a bar must have closed by it."""
    return int(datetime.fromisoformat(stamp).timestamp())


def load_snapshot(path: Path = SNAPSHOT) -> dict:
    return json.loads(path.read_text(encoding="utf-8"))


def identity() -> dict:
    """File hashes the run depends on, checked against the values the authoritative run recorded."""
    snap = load_snapshot()
    cache = sha256(CACHE_1M)
    recorded = {f["name"]: f["sha256"] for f in snap["identity"]["source_files"]}
    return {"cache_1m_sha256": cache, "cache_matches_snapshot_identity": recorded.get("xau_usdt_1m.json") == cache,
            "snapshot_sha256": sha256(SNAPSHOT), "snapshot_facts_sha256": snap["facts_sha256"],
            "facts_sha256_matches_run": snap["facts_sha256"] == FACTS_SHA256,
            "ledger_sha256": sha256(LEDGER), "ledger_matches_authoritative": sha256(LEDGER) == LEDGER_SHA256}
