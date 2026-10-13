"""Load an Observer snapshot (observer.py output) into MySQL, exactly as stored — no recalculation.

    python -m bots.tradegenome_sentinel.store.observer_load [snapshot.json]

Before anything is written, the snapshot must verify: its facts_sha256 recomputes, fact ids are unique, (fact, kind,
time) events are unique, every pool reference in an event resolves to exactly one fact, and every ATR fits
DECIMAL(40,28). Then, in ONE transaction:
  sentinel_datasets        the snapshot's dataset (dataset_key = lq02_dataset_id), params = its identity + periods
  sentinel_facts           keyed (dataset, definition, snapshot_key, fact_key = the snapshot's fact id)
  sentinel_fact_events     keyed (fact row, kind, at_ms); attributes kept verbatim (pool references are fact_keys)
  sentinel_regime_labels   keyed (dataset, regime version, tf, opened_at_ms); ATR stored exactly
  sentinel_quality_runs    provenance: report_sha256 = the snapshot file's sha256, report_file = its path
  sentinel_quality_findings one 'observer_snapshot_loaded' record with versions, hashes and counts
A row whose identity exists with identical content is skipped; with DIFFERENT content the whole load stops and is
rolled back (Conflict). `snapshot_key` (the facts' params_hash column) = sha256(definition|regime|facts_sha256)[:16].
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

from bots.tradegenome_sentinel.data.bars import UTC  # noqa: E402

REPO = Path(__file__).resolve().parents[3]
OBSERVER_DIR = REPO / "storage" / "bot-sentinel" / "observer"
LOAD_DEFINITION = "observer-snapshot-load-1"
ATR_SCALE, ATR_INT_DIGITS = 28, 12


class SnapshotInvalid(RuntimeError):
    pass


class Conflict(RuntimeError):
    pass


def ms(iso: str) -> int:
    return int(datetime.fromisoformat(iso).astimezone(UTC).timestamp() * 1000)


def _atr_ok(v: Decimal) -> bool:
    t = v.as_tuple()
    return isinstance(t.exponent, int) and max(0, -t.exponent) <= ATR_SCALE and len(str(int(abs(v)))) <= ATR_INT_DIGITS


def verify(snapshot: dict) -> None:
    facts = snapshot["facts"]
    if hashlib.sha256(json.dumps(facts, sort_keys=True).encode()).hexdigest() != snapshot["facts_sha256"]:
        raise SnapshotInvalid("facts_sha256 does not recompute")
    for f in facts:
        if -Decimal(f["price"]).as_tuple().exponent > 6:
            raise SnapshotInvalid(f"price {f['price']} of {f['id']} does not fit DECIMAL(18,6)")
    ids = Counter(f["id"] for f in facts)
    if any(n > 1 for n in ids.values()):
        raise SnapshotInvalid(f"duplicate fact ids: {[k for k, n in ids.items() if n > 1]}")
    ev = Counter((f["id"], e["kind"], e["at"]) for f in facts for e in f["events"])
    if any(n > 1 for n in ev.values()):
        raise SnapshotInvalid("duplicate (fact, kind, at) events")
    for f in facts:
        for e in f["events"]:
            for ref in ("pool", "superseded_by"):
                if ref in e["attributes"] and ids.get(e["attributes"][ref]) != 1:
                    raise SnapshotInvalid(f"event reference {e['attributes'][ref]} does not resolve to one fact")
    for tf, rows in snapshot["regime"].items():
        if len({r["opened_at"] for r in rows}) != len(rows):
            raise SnapshotInvalid(f"duplicate regime rows on {tf}")
        for r in rows:
            if r["atr"] is not None and not _atr_ok(Decimal(r["atr"])):
                raise SnapshotInvalid(f"ATR {r['atr']} does not fit DECIMAL(40,28)")


def snapshot_key(s: dict) -> str:
    return hashlib.sha256(f"{s['definition']}|{s['regime_version']}|{s['facts_sha256']}".encode()).hexdigest()[:16]


def fact_row(f: dict) -> dict:
    return {"fact_key": f["id"], "kind": f["kind"], "tf": f["tf"], "side": f["side"], "price": Decimal(f["price"]),
            "formed_at_ms": ms(f["formed_at"]), "confirmed_at_ms": ms(f["confirmed_at"]),
            "derived_from": list(f["derived_from"]), "attributes": f["attributes"]}


def regime_row(tf: str, r: dict) -> dict:
    return {"tf": tf, "opened_at_ms": ms(r["opened_at"]), "at_ms": ms(r["at"]), "label": r["label"],
            "structure": r["structure"], "volatility": r["volatility"],
            "atr": None if r["atr"] is None else Decimal(r["atr"])}


def _j(v) -> str:
    return json.dumps(v, sort_keys=True, default=str)


def load(conn, path: Path) -> dict:
    raw = path.read_bytes()
    file_sha = hashlib.sha256(raw).hexdigest()
    snap = json.loads(raw)
    verify(snap)
    ident = snap["identity"]
    key = snapshot_key(snap)
    rel = path.relative_to(REPO).as_posix()
    out = {"snapshot": rel, "file_sha256": file_sha, "facts_sha256": snap["facts_sha256"], "snapshot_key": key,
           "dataset_key": ident["lq02_dataset_id"], "definition": snap["definition"],
           "regime_version": snap["regime_version"], "built_at": snap["built_at"]}
    c = conn.cursor()
    try:
        # dataset
        params = {"identity": ident, "periods": snap["periods"], "source": "observer snapshot (session series built "
                  "from the source dataset files; not derived from sentinel_raw_candles)"}
        content = hashlib.sha256(_j(ident).encode()).hexdigest()
        c.execute("SELECT id, definition, content_sha256 FROM sentinel_datasets WHERE dataset_key=%s", (ident["lq02_dataset_id"],))
        row = c.fetchone()
        if row and (row[1] != ident["definition"] or row[2] != content):
            raise Conflict(f"dataset {ident['lq02_dataset_id']} exists with different definition/content")
        if row:
            dataset_id, out["dataset"] = row[0], "existing"
        else:
            c.execute("INSERT INTO sentinel_datasets (dataset_key, definition, history_start_ms, params, raw_max_id, "
                      "content_sha256) VALUES (%s,%s,%s,%s,%s,%s)",
                      (ident["lq02_dataset_id"], ident["definition"], ms(ident["history_start_utc"]), _j(params), 0, content))
            dataset_id, out["dataset"] = c.lastrowid, "inserted"

        # facts
        rows = [fact_row(f) for f in snap["facts"]]
        c.execute("SELECT fact_key, id, kind, tf, side, price, formed_at_ms, confirmed_at_ms, derived_from, attributes "
                  "FROM sentinel_facts WHERE dataset_id=%s AND definition=%s AND params_hash=%s", (dataset_id, snap["definition"], key))
        have = {r[0]: r for r in c.fetchall()}
        new = []
        stats = Counter()
        for r in rows:
            h = have.get(r["fact_key"])
            if h is None:
                new.append(r)
                continue
            same = (h[2], h[3], h[4], Decimal(h[5]), h[6], h[7], json.loads(h[8]), json.loads(h[9])) == \
                   (r["kind"], r["tf"], r["side"], r["price"], r["formed_at_ms"], r["confirmed_at_ms"],
                    json.loads(_j(r["derived_from"])), json.loads(_j(r["attributes"])))
            if not same:
                raise Conflict(f"fact {r['fact_key']} exists with different content")
            stats["facts_existing"] += 1
        c.executemany("INSERT INTO sentinel_facts (dataset_id, definition, params_hash, fact_key, kind, tf, side, price, "
                      "formed_at_ms, confirmed_at_ms, derived_from, attributes) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                      [(dataset_id, snap["definition"], key, r["fact_key"], r["kind"], r["tf"], r["side"], r["price"],
                        r["formed_at_ms"], r["confirmed_at_ms"], _j(r["derived_from"]), _j(r["attributes"])) for r in new])
        stats["facts_inserted"] = len(new)
        c.execute("SELECT fact_key, id FROM sentinel_facts WHERE dataset_id=%s AND definition=%s AND params_hash=%s",
                  (dataset_id, snap["definition"], key))
        fid = dict(c.fetchall())

        # events
        ids = list(fid.values())
        have_ev = {}
        for i in range(0, len(ids), 1000):
            chunk = ids[i:i + 1000]
            c.execute(f"SELECT fact_id, kind, at_ms, attributes FROM sentinel_fact_events WHERE fact_id IN ({','.join(['%s'] * len(chunk))})", chunk)
            have_ev.update({(r[0], r[1], r[2]): json.loads(r[3]) if r[3] else {} for r in c.fetchall()})
        new_ev = []
        for f in snap["facts"]:
            for e in f["events"]:
                k = (fid[f["id"]], e["kind"], ms(e["at"]))
                if k in have_ev:
                    if have_ev[k] != json.loads(_j(e["attributes"])):
                        raise Conflict(f"event {e['kind']}@{e['at']} of fact {f['id']} exists with different attributes")
                    stats["events_existing"] += 1
                else:
                    new_ev.append((*k, _j(e["attributes"])))
        c.executemany("INSERT INTO sentinel_fact_events (fact_id, kind, at_ms, attributes) VALUES (%s,%s,%s,%s)", new_ev)
        stats["events_inserted"] = len(new_ev)

        # regime labels
        c.execute("SELECT tf, opened_at_ms, at_ms, label, structure, volatility, atr FROM sentinel_regime_labels "
                  "WHERE dataset_id=%s AND version=%s", (dataset_id, snap["regime_version"]))
        have_rg = {(r[0], r[1]): r for r in c.fetchall()}
        new_rg = []
        for tf, rs in snap["regime"].items():
            for r in (regime_row(tf, x) for x in rs):
                h = have_rg.get((tf, r["opened_at_ms"]))
                if h is None:
                    new_rg.append(r)
                elif (h[2], h[3], h[4], h[5], None if h[6] is None else Decimal(h[6])) != \
                        (r["at_ms"], r["label"], r["structure"], r["volatility"], r["atr"]):
                    raise Conflict(f"regime {tf}@{r['opened_at_ms']} exists with different content")
                else:
                    stats["regime_existing"] += 1
        c.executemany("INSERT INTO sentinel_regime_labels (dataset_id, version, tf, opened_at_ms, at_ms, label, structure, "
                      "volatility, atr) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                      [(dataset_id, snap["regime_version"], r["tf"], r["opened_at_ms"], r["at_ms"], r["label"],
                        r["structure"], r["volatility"], r["atr"]) for r in new_rg])
        stats["regime_inserted"] = len(new_rg)

        # provenance (content-addressed by the snapshot file's sha256)
        c.execute("SELECT id FROM sentinel_quality_runs WHERE report_sha256=%s", (file_sha,))
        if c.fetchone():
            stats["provenance_existing"] = 1
        else:
            c.execute("INSERT INTO sentinel_quality_runs (dataset_id, definition, verdict, report_sha256, report_file) "
                      "VALUES (%s,%s,%s,%s,%s)", (dataset_id, LOAD_DEFINITION, "loaded", file_sha, rel))
            run_id = c.lastrowid
            detail = {k: out[k] for k in ("snapshot", "file_sha256", "facts_sha256", "snapshot_key", "definition",
                                          "regime_version", "built_at")}
            detail["counts"] = {"facts": len(rows), "events": sum(len(f["events"]) for f in snap["facts"]),
                                "regime": {tf: len(rs) for tf, rs in snap["regime"].items()}}
            c.execute("INSERT INTO sentinel_quality_findings (run_id, check_code, kind, at_ms, detail) VALUES "
                      "(%s,%s,%s,%s,%s)", (run_id, "OBSERVER", "observer_snapshot_loaded", ms(snap["built_at"]), _j(detail)))
            stats["provenance_inserted"] = 1
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        c.close()
    out["stats"] = dict(stats)
    out["dataset_id"] = dataset_id
    return out


def newest_snapshot() -> Path:
    return max(OBSERVER_DIR.glob("*/snapshot_*.json"), key=lambda p: p.stat().st_mtime)


def main(argv: list[str]) -> int:
    from bots.tradegenome_sentinel.store.db import connect, settings

    path = Path(argv[0]) if argv else newest_snapshot()
    print(f"target: {settings().describe()}")
    conn = connect()
    try:
        r = load(conn, path.resolve())
    finally:
        conn.close()
    print(json.dumps(r, indent=1, default=str))
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
