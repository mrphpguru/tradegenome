"""Load an observer_mtf artifact (regime-0.3 + struct-0.1) into MySQL — exactly as stored, no recalculation (D-6).

    python -m bots.tradegenome_sentinel.store.mtf_load ARTIFACT.json            read-only plan (SELECT only)
    python -m bots.tradegenome_sentinel.store.mtf_load ARTIFACT.json --commit   load (owner-approved step)

Prerequisites: the lq-0.5 snapshot is loaded (its sentinel_datasets row exists — this loader never creates one), and
DDL 0019 (sentinel_structure_events, database/sentinel/ddl/) is applied. Before anything is written the
artifact must verify: rows_sha256 recomputes, counts match, no duplicate identities, every ATR fits DECIMAL(40,28) and
every reference price DECIMAL(18,6), and regime-0.3 4H / 1H / 15M rows equal the loaded regime-0.2 rows. Then, in ONE
transaction:
  sentinel_regime_labels     version 'regime-0.3', keyed (dataset, version, tf, opened_at_ms)
  sentinel_structure_events  keyed (dataset, version, tf, label, direction, ref_opened_at_ms, confirmed_at_ms)
A row whose identity exists with identical content is skipped (idempotent re-load); with DIFFERENT content the whole
load stops and is rolled back (Conflict). regime-0.2 rows are only read, never written.

Before migration 0019 (Gate 6C): the read-only plan also works while sentinel_structure_events does not exist yet,
but only when 0019 is verifiably PENDING — its DDL file is in database/sentinel/ddl/, the migration ledger has no row
for it, and the table is absent (checked in information_schema, never by catching SQL errors). The plan then treats the
table as empty and says so in `assumptions`. Any other missing-table situation is refused, and `--commit` always
requires the table.
"""
from __future__ import annotations

import hashlib
import json
import sys
from collections import Counter
from datetime import datetime
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.store.observer_load import (Conflict, SnapshotInvalid, _atr_ok,  # noqa: E402
                                                           regime_row)

PRIMARY = ("4H", "1H", "15M")
EVENTS_TABLE = "sentinel_structure_events"
DDL_0019 = "0019_sentinel_structure_events.sql"
DDL_DIR = Path(__file__).resolve().parents[3] / "database" / "sentinel" / "ddl"


def events_table_state(c) -> str:
    """`present`, or `pending` (0019 not applied yet: its DDL file exists, the ledger has no row for it, the table is
    absent). Any other absent-table situation raises Conflict — it is not a pre-migration state."""
    c.execute("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s",
              (EVENTS_TABLE,))
    if c.fetchone()[0] == 1:
        return "present"
    if not (DDL_DIR / DDL_0019).is_file():
        raise Conflict(f"{EVENTS_TABLE} is absent and {DDL_0019} is not in {DDL_DIR}: not a pending migration")
    c.execute("SELECT COUNT(*) FROM sentinel_schema_migrations WHERE file = %s", (DDL_0019,))
    if c.fetchone()[0] != 0:
        raise Conflict(f"{EVENTS_TABLE} is absent but the ledger records {DDL_0019} as applied "
                       "(applied_but_objects_missing): fix the schema first")
    return "pending"


def rows_sha256(body: dict) -> str:
    return hashlib.sha256(json.dumps({"regime": body["regime"], "events": body["events"]}, sort_keys=True).encode()).hexdigest()


def event_key(tf: str, e: dict) -> tuple:
    return (tf, e["label"], e["direction"] or "", e["ref_opened_at_ms"] or 0, e["at_ms"])


def event_row(tf: str, e: dict) -> dict:
    ms_of = lambda iso: int(datetime.fromisoformat(iso).timestamp() * 1000)
    return {"tf": tf, "label": e["label"], "direction": e["direction"] or "", "qualifier": e["qualifier"],
            "ref_opened_at_ms": e["ref_opened_at_ms"] or 0,
            "ref_price": None if e["ref_price"] is None else Decimal(e["ref_price"]),
            "formed_at_ms": ms_of(e["formed_at"]), "confirmed_at_ms": e["at_ms"],
            "state_before": ",".join(e["state_before"]), "state_after": ",".join(e["state_after"])}


def verify(body: dict) -> None:
    if rows_sha256(body) != body["rows_sha256"]:
        raise SnapshotInvalid("rows_sha256 does not recompute")
    if body["regime_version"] != "regime-0.3" or body["struct_version"] != "struct-0.1":
        raise SnapshotInvalid(f"unexpected versions {body['regime_version']} / {body['struct_version']}")
    for kind in ("regime", "events"):
        if {k: len(v) for k, v in body[kind].items()} != body["counts"][kind]:
            raise SnapshotInvalid(f"{kind} counts do not match the artifact header")
    for tf, rows in body["regime"].items():
        if len({r["opened_at"] for r in rows}) != len(rows):
            raise SnapshotInvalid(f"duplicate regime rows on {tf}")
        for r in rows:
            if r["atr"] is not None and not _atr_ok(Decimal(r["atr"])):
                raise SnapshotInvalid(f"ATR {r['atr']} does not fit DECIMAL(40,28)")
    for tf, rows in body["events"].items():
        keys = Counter(event_key(tf, e) for e in rows)
        if any(n > 1 for n in keys.values()):
            raise SnapshotInvalid(f"duplicate structure-event identities on {tf}")
        for e in rows:
            if e["ref_price"] is not None and -Decimal(e["ref_price"]).as_tuple().exponent > 6:
                raise SnapshotInvalid(f"reference price {e['ref_price']} does not fit DECIMAL(18,6)")


def _dataset_id(c, body: dict) -> int:
    c.execute("SELECT id FROM sentinel_datasets WHERE dataset_key=%s", (body["identity"]["lq02_dataset_id"],))
    row = c.fetchone()
    if not row:
        raise Conflict(f"dataset {body['identity']['lq02_dataset_id']} is not loaded; load the lq-0.5 snapshot first")
    return row[0]


def _regime_state(c, dataset_id: int, version: str) -> dict:
    c.execute("SELECT tf, opened_at_ms, at_ms, label, structure, volatility, atr FROM sentinel_regime_labels "
              "WHERE dataset_id=%s AND version=%s", (dataset_id, version))
    return {(r[0], r[1]): (r[2], r[3], r[4], r[5], None if r[6] is None else Decimal(r[6])) for r in c.fetchall()}


def _diff(c, dataset_id: int, body: dict, events_table: str = "present") -> tuple[list, list, Counter]:
    stats = Counter()
    base = _regime_state(c, dataset_id, "regime-0.2")
    for tf in PRIMARY:  # regime-0.3 must reproduce the loaded regime-0.2 rows exactly
        mine = {(tf, x["opened_at_ms"]): (x["at_ms"], x["label"], x["structure"], x["volatility"], x["atr"])
                for x in (regime_row(tf, r) for r in body["regime"].get(tf, []))}
        theirs = {k: v for k, v in base.items() if k[0] == tf}
        if not theirs:  # R2: the equality proof needs the regime-0.2 baseline; never skip it
            raise Conflict(f"regime-0.2 {tf} rows are not loaded for this dataset; load the lq-0.5 snapshot first")
        if mine != theirs:
            raise Conflict(f"regime-0.3 {tf} differs from the loaded regime-0.2 rows")
        stats[f"primary_checked_{tf}"] = len(theirs)
    have = _regime_state(c, dataset_id, "regime-0.3")
    new_rg = []
    for tf, rows in body["regime"].items():
        for r in (regime_row(tf, x) for x in rows):
            h = have.get((tf, r["opened_at_ms"]))
            v = (r["at_ms"], r["label"], r["structure"], r["volatility"], r["atr"])
            if h is None:
                new_rg.append(r)
            elif h != v:
                raise Conflict(f"regime-0.3 {tf}@{r['opened_at_ms']} exists with different content")
            else:
                stats["regime_existing"] += 1
    if events_table == "pending":  # read-only plan before 0019: the table will be created empty
        have_ev = {}
    else:
        c.execute("SELECT tf, label, direction, ref_opened_at_ms, confirmed_at_ms, qualifier, ref_price, formed_at_ms, "
                  "state_before, state_after FROM sentinel_structure_events WHERE dataset_id=%s AND version=%s",
                  (dataset_id, body["struct_version"]))
        have_ev = {tuple(r[:5]): (r[5], None if r[6] is None else Decimal(r[6]), r[7], r[8], r[9]) for r in c.fetchall()}
    new_ev = []
    for tf, rows in body["events"].items():
        for e in rows:
            r = event_row(tf, e)
            k = (tf, r["label"], r["direction"], r["ref_opened_at_ms"], r["confirmed_at_ms"])
            v = (r["qualifier"], r["ref_price"], r["formed_at_ms"], r["state_before"], r["state_after"])
            h = have_ev.get(k)
            if h is None:
                new_ev.append(r)
            elif h != v:
                raise Conflict(f"structure event {k} exists with different content")
            else:
                stats["events_existing"] += 1
    return new_rg, new_ev, stats


def plan(conn, body: dict) -> dict:
    """Read-only: what a load would insert / skip. Issues SELECTs only; never writes, commits or touches the ledger."""
    verify(body)
    c = conn.cursor()
    try:
        state = events_table_state(c)
        dataset_id = _dataset_id(c, body)
        new_rg, new_ev, stats = _diff(c, dataset_id, body, state)
    finally:
        c.close()
    by_tf = lambda rows: dict(sorted(Counter(r["tf"] for r in rows).items()))
    assumptions = [] if state == "present" else [
        f"{EVENTS_TABLE} does not exist: migration {DDL_0019} is pending (DDL file present, no ledger row); "
        "treated as an empty table for this read-only plan"]
    return {"dataset_id": dataset_id, "structure_events_table": state, "assumptions": assumptions,
            "target_tables": {"sentinel_regime_labels": body["regime_version"], EVENTS_TABLE: body["struct_version"]},
            "regime_to_insert": len(new_rg), "regime_to_insert_by_tf": by_tf(new_rg),
            "events_to_insert": len(new_ev), "events_to_insert_by_tf": by_tf(new_ev),
            "regime_skipped_identical": stats.get("regime_existing", 0), "events_skipped_identical": stats.get("events_existing", 0),
            "updates": 0, "duplicate_identities": 0, "conflicts": 0,
            "regime_02_equal": {tf: stats[f"primary_checked_{tf}"] for tf in PRIMARY}}


def load(conn, path: Path) -> dict:
    body = json.loads(path.read_bytes())
    verify(body)
    c = conn.cursor()
    try:
        if events_table_state(c) != "present":  # a load never runs on the pre-migration assumption
            raise Conflict(f"{EVENTS_TABLE} does not exist: apply migration {DDL_0019} before --commit")
        dataset_id = _dataset_id(c, body)
        new_rg, new_ev, stats = _diff(c, dataset_id, body)
        c.executemany("INSERT INTO sentinel_regime_labels (dataset_id, version, tf, opened_at_ms, at_ms, label, structure, "
                      "volatility, atr) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                      [(dataset_id, body["regime_version"], r["tf"], r["opened_at_ms"], r["at_ms"], r["label"],
                        r["structure"], r["volatility"], r["atr"]) for r in new_rg])
        c.executemany("INSERT INTO sentinel_structure_events (dataset_id, version, tf, label, direction, qualifier, "
                      "ref_opened_at_ms, ref_price, formed_at_ms, confirmed_at_ms, state_before, state_after) VALUES "
                      "(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                      [(dataset_id, body["struct_version"], r["tf"], r["label"], r["direction"], r["qualifier"],
                        r["ref_opened_at_ms"], r["ref_price"], r["formed_at_ms"], r["confirmed_at_ms"],
                        r["state_before"], r["state_after"]) for r in new_ev])
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        c.close()
    return {"artifact": path.name, "dataset_id": dataset_id, "regime_inserted": len(new_rg),
            "events_inserted": len(new_ev), **stats}


def main(argv: list[str]) -> int:
    from bots.tradegenome_sentinel.store.db import connect, settings

    path = Path(argv[0]).resolve()
    print(f"target: {settings().describe()}")
    conn = connect()
    try:
        r = load(conn, path) if "--commit" in argv[1:] else plan(conn, json.loads(path.read_bytes()))
    finally:
        conn.close()
    print(json.dumps(r, indent=1, default=str))
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
