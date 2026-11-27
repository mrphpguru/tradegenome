"""The auto job's log (99_AUTO_TRADE_EXECUTION.md §4, 98 §6.5): append-only JSON lines, each carrying the previous line's
hash, fsynced before anything else happens. Every signal the job looks at is written here with every gate's result and
what it did (DRY: the exact order it would have sent). In LIVE the same log carries the intent states before a send.

One line per (setup, market, wallet): a key that has a line is never planned again, across restarts.
"""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path

from bots.tradegenome_sentinel.data import native

PATH = native.STORAGE / "auto" / "log.jsonl"
GENESIS = "0" * 64


def _hash(prev: str, body: dict) -> str:
    return hashlib.sha256((prev + json.dumps(body, sort_keys=True, ensure_ascii=False, separators=(",", ":"))).encode()).hexdigest()


def read(path: Path = PATH) -> list[dict]:
    try:
        lines = path.read_text(encoding="utf-8").splitlines()
    except OSError:
        return []
    return [json.loads(x) for x in lines if x.strip()]


def check(rows: list[dict]) -> int | None:
    """None when the chain is whole; else the index of the first line that does not follow."""
    prev = GENESIS
    for i, r in enumerate(rows):
        body = {k: v for k, v in r.items() if k not in ("prev", "hash")}
        if r.get("prev") != prev or r.get("hash") != _hash(prev, body):
            return i
        prev = r["hash"]
    return None


class Log:
    def __init__(self, path: Path = PATH) -> None:
        self.path = path
        rows = read(path)
        self.last = rows[-1]["hash"] if rows else GENESIS
        self.keys = {r["key"] for r in rows if r.get("key")}
        self.rows = rows

    def seen(self, key: str) -> bool:
        return key in self.keys

    def write(self, body: dict) -> dict:
        """Appends one line and fsyncs it; raises if it cannot be written (then nothing may be sent)."""
        row = {**body, "prev": self.last}
        row["hash"] = _hash(self.last, body)
        self.path.parent.mkdir(parents=True, exist_ok=True)
        with open(self.path, "a", encoding="utf-8") as f:
            f.write(json.dumps(row, ensure_ascii=False) + "\n")
            f.flush()
            os.fsync(f.fileno())
        self.last = row["hash"]
        if body.get("key"):
            self.keys.add(body["key"])
        self.rows.append(row)
        return row
