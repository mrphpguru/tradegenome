"""Append-only JSONL ledger with canonical serialization (architecture §8.1, files first).

Every record has a sequence number and a type; the bytes of a run depend only on its inputs (sorted keys, no wall
clock, decimals as strings, times as ISO-8601 UTC). A ledger file is created new for a run and never truncated or
rewritten.
"""
from __future__ import annotations

import dataclasses
import json
from collections.abc import Mapping
from datetime import datetime
from decimal import Decimal
from pathlib import Path


def jsonable(x):
    if dataclasses.is_dataclass(x) and not isinstance(x, type):
        return {f.name: jsonable(getattr(x, f.name)) for f in dataclasses.fields(x)}
    if isinstance(x, Mapping):
        return {str(k): jsonable(v) for k, v in sorted(x.items(), key=lambda kv: str(kv[0]))}
    if isinstance(x, (list, tuple)):
        return [jsonable(v) for v in x]
    if isinstance(x, (set, frozenset)):
        return sorted(jsonable(v) for v in x)
    if isinstance(x, Decimal):
        return str(x)
    if isinstance(x, datetime):
        return x.isoformat()
    return x


def dumps(x) -> str:
    return json.dumps(jsonable(x), sort_keys=True, separators=(",", ":"), ensure_ascii=False)


class Ledger:
    def __init__(self, path: str | Path | None = None) -> None:
        self.path = None if path is None else Path(path)
        if self.path is not None and self.path.exists() and self.path.stat().st_size:
            raise FileExistsError(f"{self.path} already holds a run; a ledger is never appended across runs")
        self.records: list[dict] = []

    def write(self, kind: str, body: dict) -> dict:
        record = {"seq": len(self.records), "type": kind, **jsonable(body)}
        self.records.append(record)
        if self.path is not None:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            with open(self.path, "a", encoding="utf-8", newline="\n") as f:
                f.write(dumps(record) + "\n")
        return record
