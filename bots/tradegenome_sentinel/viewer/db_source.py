"""Observer facts, events and regime labels for the replay viewer, read from the loaded sentinel_* tables
(store/observer_load.py) — never recalculated.

The dataset is resolved by its key and must match the candles the viewer draws: the identity recomputed from the
candle files has to hash to the dataset row's content_sha256, and the facts/events/regime counts in the DB have to
equal the counts recorded by the load's provenance finding. Anything else raises SourceMismatch and the viewer
refuses to start.
"""
from __future__ import annotations

import hashlib
import json
from collections import defaultdict
from datetime import datetime

from bots.tradegenome_sentinel.data.bars import UTC

DATASET_KEY = "1bc363b5ff5c"
LOAD_DEFINITION = "observer-snapshot-load-1"
DEAD = ("expired", "run", "sweep_failed", "sweep_unresolved", "pooled", "invalid", "mitigated")


class SourceMismatch(RuntimeError):
    pass


def iso(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, UTC).isoformat()


def content_sha256(identity: dict) -> str:
    return hashlib.sha256(json.dumps(identity, sort_keys=True, default=str).encode()).hexdigest()


def read(conn, candle_identity: dict, dataset_key: str = DATASET_KEY) -> dict:
    if candle_identity.get("lq02_dataset_id") != dataset_key:
        raise SourceMismatch(f"candles are dataset {candle_identity.get('lq02_dataset_id')}, not {dataset_key}")
    c = conn.cursor()
    try:
        c.execute("SELECT id, definition, content_sha256, params FROM sentinel_datasets WHERE dataset_key=%s", (dataset_key,))
        row = c.fetchone()
        if not row:
            raise SourceMismatch(f"dataset {dataset_key} is not loaded")
        dataset_id, definition, stored_sha, params = row
        if stored_sha != content_sha256(candle_identity):
            raise SourceMismatch(f"dataset {dataset_key}: candle identity does not match the loaded dataset")

        c.execute("SELECT r.report_sha256, r.report_file, f.detail FROM sentinel_quality_runs r "
                  "JOIN sentinel_quality_findings f ON f.run_id=r.id AND f.kind='observer_snapshot_loaded' "
                  "WHERE r.dataset_id=%s AND r.definition=%s ORDER BY r.id", (dataset_id, LOAD_DEFINITION))
        loads = c.fetchall()
        if len(loads) != 1:
            raise SourceMismatch(f"dataset {dataset_key}: expected one loaded Observer snapshot, found {len(loads)}")
        file_sha, report_file, detail = loads[0]
        prov = json.loads(detail)
        key = prov["snapshot_key"]

        c.execute("SELECT id, fact_key, kind, tf, side, price, formed_at_ms, confirmed_at_ms, derived_from, attributes "
                  "FROM sentinel_facts WHERE dataset_id=%s AND definition=%s AND params_hash=%s ORDER BY id",
                  (dataset_id, prov["definition"], key))
        rows = c.fetchall()
        c.execute("SELECT e.fact_id, e.kind, e.at_ms, e.attributes FROM sentinel_fact_events e "
                  "JOIN sentinel_facts f ON f.id=e.fact_id WHERE f.dataset_id=%s AND f.definition=%s AND f.params_hash=%s "
                  "ORDER BY e.fact_id, e.at_ms, e.id", (dataset_id, prov["definition"], key))
        events = defaultdict(list)
        for fact_id, kind, at_ms, attrs in c.fetchall():
            events[fact_id].append({"kind": kind, "at": iso(at_ms), "at_ms": at_ms,
                                    "attributes": json.loads(attrs) if attrs else {}})
        c.execute("SELECT tf, opened_at_ms, at_ms, label, structure, volatility, atr FROM sentinel_regime_labels "
                  "WHERE dataset_id=%s AND version=%s ORDER BY tf, opened_at_ms", (dataset_id, prov["regime_version"]))
        regime = defaultdict(list)
        for tf, opened, at, label, structure, vol, atr in c.fetchall():
            regime[tf].append({"opened_at": iso(opened), "at": iso(at), "at_ms": at, "label": label,
                               "structure": structure, "volatility": vol, "atr": None if atr is None else str(atr)})
    finally:
        c.close()

    facts = [{"id": r[1], "kind": r[2], "tf": r[3], "side": r[4], "price": str(r[5]), "formed_at": iso(r[6]),
              "confirmed_at": iso(r[7]), "confirmed_at_ms": r[7], "derived_from": json.loads(r[8]) if r[8] else [],
              "attributes": json.loads(r[9]) if r[9] else {}, "events": events.get(r[0], [])} for r in rows]
    counts = {"facts": len(facts), "events": sum(len(f["events"]) for f in facts),
              "regime": {tf: len(v) for tf, v in regime.items()}}
    if counts != prov["counts"]:
        raise SourceMismatch(f"dataset {dataset_key}: DB counts {counts} differ from the loaded snapshot {prov['counts']}")
    return {"dataset_key": dataset_key, "dataset_id": dataset_id, "definition": prov["definition"],
            "regime_version": prov["regime_version"], "snapshot_key": key, "facts_sha256": prov["facts_sha256"],
            "snapshot_file": report_file, "snapshot_file_sha256": file_sha, "identity": json.loads(params)["identity"],
            "periods": json.loads(params)["periods"], "facts": facts, "regime": dict(regime), "counts": counts}


def day_view(source: dict, start_ms: int, end_ms: int, lookback_ms: int) -> dict:
    """Facts confirmed by the end of the day and regime rows closed within [start - lookback, end]. Events after the
    end of the day are not sent; the page then hides anything after its replay time (a fact before its confirmation,
    an event before it happens)."""
    lo = start_ms - lookback_ms
    facts = []
    for f in source["facts"]:
        if f["confirmed_at_ms"] > end_ms:
            continue
        evs = [e for e in f["events"] if e["at_ms"] <= end_ms]
        if evs and evs[-1]["at_ms"] < lo and evs[-1]["kind"] in DEAD:
            continue
        facts.append({**f, "events": evs})
    regime = {tf: [r for r in rows if lo <= r["at_ms"] <= end_ms] for tf, rows in source["regime"].items()}
    return {"facts": facts, "regime": regime}
