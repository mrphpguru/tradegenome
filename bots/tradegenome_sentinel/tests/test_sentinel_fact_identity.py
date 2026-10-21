"""Fact identity: the six pool collisions found in snapshot 0ac34bf32998, uniqueness over the complete current snapshot,
determinism, and event references resolving to exactly one fact."""
import hashlib
import json
from collections import Counter
from datetime import datetime
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.facts.model import Fact

SNAPSHOTS = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "observer" / "1bc363b5ff5c"
OLD = SNAPSHOTS / "snapshot_lq-0.2_regime-0.1_0ac34bf32998.json"
COLLIDING = {"0e9a3f0c34ba9f2a", "c2e8dd3e8e2ccce5", "5d2a59b1a473b461", "2f8fd53c58fc494f", "c94913d3b98defd5",
             "7d8bf1ec44e50630"}


def legacy_id(f: dict) -> str:
    body = [f["kind"], f["tf"], f["side"], f["price"], datetime.fromisoformat(f["formed_at"]).isoformat(), "lq-0.2"]
    return hashlib.sha256(json.dumps(body).encode()).hexdigest()[:16]


def as_fact(f: dict) -> Fact:
    return Fact(f["kind"], f["tf"], f["side"], Decimal(f["price"]), datetime.fromisoformat(f["formed_at"]),
                datetime.fromisoformat(f["confirmed_at"]), tuple(f["derived_from"]), f["attributes"])


def current_paths() -> list[Path]:
    """Every snapshot of the dataset except OLD (the recorded pre-fix collisions), by name, never by file mtime: a
    fresh checkout gives every file the same mtime, and mtime then picked OLD itself."""
    return sorted(p for p in SNAPSHOTS.glob("snapshot_*.json") if p.name != OLD.name) if SNAPSHOTS.exists() else []


@pytest.mark.skipif(not OLD.exists(), reason="original snapshot not present")
def test_the_six_recorded_collisions_now_get_distinct_ids():
    old = json.loads(OLD.read_bytes())
    pairs = {}
    for f in old["facts"]:
        if f["id"] in COLLIDING:
            pairs.setdefault(f["id"], []).append(f)
    assert set(pairs) == COLLIDING and all(len(v) == 2 for v in pairs.values())
    with definition.active("lq-0.2"):
        check_pairs(pairs)


def check_pairs(pairs):
    for old_id, (a, b) in pairs.items():
        assert legacy_id(a) == legacy_id(b) == old_id  # reproduces the collision under the old rule
        new_a, new_b = as_fact(a).id, as_fact(b).id
        assert new_a != new_b, old_id  # resolved
        assert as_fact(a).id == new_a  # deterministic


@pytest.mark.skipif(not SNAPSHOTS.exists(), reason="no snapshot present")
def test_a_current_snapshot_exists_besides_the_recorded_collision_one():
    assert current_paths()


@pytest.mark.parametrize("path", current_paths(), ids=lambda p: p.name)
def test_every_fact_id_in_the_complete_current_snapshot_is_unique_and_events_resolve(path):
    snap = json.loads(path.read_bytes())
    ids = Counter(f["id"] for f in snap["facts"])
    assert not [k for k, n in ids.items() if n > 1]
    with definition.active(snap["definition"]):
        assert all(as_fact(f).id == f["id"] for f in snap["facts"])  # stored ids equal the rule of their version
    events = Counter((f["id"], e["kind"], e["at"]) for f in snap["facts"] for e in f["events"])
    assert not [k for k, n in events.items() if n > 1]
    refs = [e["attributes"][r] for f in snap["facts"] for e in f["events"] for r in ("pool", "superseded_by")
            if r in e["attributes"]]
    assert refs and all(ids[r] == 1 for r in refs)


@definition.active("lq-0.2")
def test_non_pool_identity_is_unchanged_and_pool_identity_includes_confirmation_and_members():
    t = datetime.fromisoformat("2026-03-02T10:00:00+00:00")
    level = Fact("liq.level", "1H", "buy_side", Decimal("4100.5"), t, t)
    assert level.id == legacy_id({"kind": "liq.level", "tf": "1H", "side": "buy_side", "price": "4100.5",
                                  "formed_at": t.isoformat()})
    p1 = Fact("liq.pool", "1H", "buy_side", Decimal("4100.5"), t, t, ("b", "a"))
    p2 = Fact("liq.pool", "1H", "buy_side", Decimal("4100.5"), t, t, ("a", "b"))
    p3 = Fact("liq.pool", "1H", "buy_side", Decimal("4100.5"), t, t, ("a", "b", "c"))
    assert p1.id == p2.id  # member order does not matter (canonical)
    assert p3.id != p1.id
