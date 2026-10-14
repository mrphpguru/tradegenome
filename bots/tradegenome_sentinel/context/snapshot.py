"""Read an Observer snapshot (observer.py output) into the existing fact and regime types, after verifying it.

The snapshot is content-addressed: `facts_sha256` must equal the hash of its facts, computed exactly as observer.py
computes it. Facts become `facts/model.Fact` objects again, so their state at `t` is the existing `Fact.state_at`
projection, not a copy of it. Nothing is rebuilt or re-detected here.
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.facts.regime import RegimeRow


class SnapshotMismatch(ValueError):
    pass


@dataclass(frozen=True)
class Snapshot:
    path: str
    definition: str
    regime_version: str
    dataset_id: str
    facts_sha256: str
    facts: tuple[tuple[str, Fact], ...]  # (stored id, fact), in snapshot order (confirmed_at, kind)
    regime: dict[str, tuple[RegimeRow, ...]]  # by timeframe label, ordered by close


def _at(s: str) -> datetime:
    return datetime.fromisoformat(s)


def _fact(d: dict) -> Fact:
    return Fact(d["kind"], d["tf"], d["side"], Decimal(d["price"]), _at(d["formed_at"]), _at(d["confirmed_at"]),
                tuple(d["derived_from"]), dict(d["attributes"]),
                [Event(e["kind"], _at(e["at"]), dict(e["attributes"])) for e in d["events"]])


def load(path: str | Path) -> Snapshot:
    body = json.loads(Path(path).read_text(encoding="utf-8"))
    digest = hashlib.sha256(json.dumps(body["facts"], sort_keys=True).encode()).hexdigest()
    if digest != body["facts_sha256"]:
        raise SnapshotMismatch(f"{path}: facts hash {digest[:12]} differs from the recorded {body['facts_sha256'][:12]}")
    facts = []
    for d in body["facts"]:
        f = _fact(d)
        f.version = body["definition"]  # the id rule includes the definition the fact was built under
        if f.id != d["id"]:
            raise SnapshotMismatch(f"{path}: fact {d['id']} does not reproduce its id ({f.id})")
        if any(a.at > b.at for a, b in zip(f.events, f.events[1:])):
            raise SnapshotMismatch(f"{path}: fact {d['id']} has events out of time order")
        facts.append((d["id"], f))
    regime = {tf: tuple(RegimeRow(tf, _at(r["opened_at"]), _at(r["at"]), r["label"], r["structure"], r["volatility"],
                                  None if r["atr"] is None else Decimal(r["atr"])) for r in rows)
              for tf, rows in body["regime"].items()}
    return Snapshot(str(path), body["definition"], body["regime_version"], body["identity"]["lq02_dataset_id"],
                    body["facts_sha256"], tuple(facts), regime)
