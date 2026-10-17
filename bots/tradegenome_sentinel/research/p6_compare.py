"""P6-1 … P6-4 for the sr-0.3 P6 run (21_SR_0_3_FIX_PLAN.md §5 step 4): the new run against the authoritative
P6 run, record for record by natural key.

    python -I -c "import runpy,sys; sys.argv=['x','p6_<new>']; runpy.run_module('bots.tradegenome_sentinel.research.p6_compare', run_name='__main__')"

Every candidate id in either run is replaced by its natural key (compare_runs.natural_key, from that run's own
ledger). Identity fields that must differ between versions are set aside and listed: `module` (the version string),
`params_hash`, `ledger_seq`, `plan_hash`, and the plan's input identity. Everything else must be equal, except the
pre-registered allowance: the 2026-03-30 13:39 bo same-instant tie may swap attribution between its two candidates
only if their economics are identical. Writes `sr03_validation/p6_comparison_<new>.json` (write-once).
"""
from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.research import compare_runs as cr

OLD_P6 = "p6_682c7a465b785170"
OLD_P6_MANIFEST = "48deb1835ee606f362212a13e1c54c98f056bf4834bf8734f91214b0a9c113cb"
IDENTITY = {"module", "params_hash", "ledger_seq", "plan_hash"}
TIE_INSTANT = "2026-03-30T13:39:00+00:00"


def _replace_ids(x, ids: dict):
    if isinstance(x, dict):
        return {k: _replace_ids(v, ids) for k, v in x.items() if k not in IDENTITY}
    if isinstance(x, list):
        return [_replace_ids(v, ids) for v in x]
    if isinstance(x, str) and x in ids:
        return ids[x]
    return x


def _sim(run_dir: Path, ids: dict) -> dict:
    out = {}
    for line in (run_dir / "sim.jsonl").read_text(encoding="utf-8").splitlines():
        r = json.loads(line)
        key = (r.get("variant"), r["book"], ids[r["candidate"]])
        assert key not in out, key
        out[key] = _replace_ids(r, ids)
    return out


def check(new_p6: str, note: Path | None = None) -> dict:
    """`note`: the owner-approved P6-2 test-change note. It exempts exactly one replay-identity field, assessed instead
    by the replay comparison's C-2 / C-4 checks; nothing else changes."""
    res, fail = {}, []
    exempt = None
    if note is not None:
        n = json.loads(note.read_text(encoding="utf-8"))
        assert n["field"] == "decision_instants_from_p4_summary.first_reason"
        rc_path = cr.OUT / n["assessed_by"]["file"]
        assert cr.sha256(rc_path) == n["assessed_by"]["sha256"], "the replay comparison changed"
        rc = json.loads(rc_path.read_text(encoding="utf-8"))
        r4 = rc["results"]["R-4"]
        c2_c4 = rc["passed"] and r4["pass"] and not r4["detail"]["decision_differences"]             and not r4["detail"]["leading_reason_differences_outside_allowed"]
        exempt = {"field": n["field"], "note": {"file": note.name, "sha256": cr.sha256(note)},
                  "assessed_by": {"file": rc_path.name, "C-2_C-4_passed": c2_c4}}

    def put(name, ok, detail):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    old_dir, new_dir = cr.RESEARCH / OLD_P6, cr.RESEARCH / new_p6
    assert cr.sha256(old_dir / "manifest.json") == OLD_P6_MANIFEST
    old_man = json.loads((old_dir / "manifest.json").read_text(encoding="utf-8"))
    new_man = json.loads((new_dir / "manifest.json").read_text(encoding="utf-8"))
    new_plan = json.loads((new_dir / "plan.json").read_text(encoding="utf-8"))
    # P6-1: a new plan hash and a new write-once directory, naming the sr-0.3 ledger
    put("P6-1", new_man["plan_hash"] != old_man["plan_hash"] and new_dir.name == f"p6_{new_man['plan_hash']}"
        and new_plan["inputs"]["ledger_run"] == "p4_e09d8d6df46b"
        and all(cr.sha256(new_dir / n) == h for n, h in new_man["files"].items())
        and new_man["reconciliation_passed"] and new_man["vocabulary_guard_passed"],
        {"plan_hash": new_man["plan_hash"], "files": new_man["files"], "ledger": new_plan["inputs"]["ledger_run"]})
    old_run, new_run = cr.Run(cr.RESEARCH / cr.OLD_RUN), cr.Run(cr.RESEARCH / "p4_e09d8d6df46b")
    old_ids = {cid: json.dumps(k) for cid, k in old_run.key.items()}
    new_ids = {cid: json.dumps(k) for cid, k in new_run.key.items()}
    so, sn = _sim(old_dir, old_ids), _sim(new_dir, new_ids)
    differ = sorted(str(k) for k in set(so) & set(sn) if so[k] != sn[k])
    only = {"old": sorted(map(str, set(so) - set(sn))), "new": sorted(map(str, set(sn) - set(so)))}
    tie = [str(k) for k in set(so) | set(sn) if (so.get(k) or sn.get(k))["C"] == TIE_INSTANT]
    unexplained = [k for k in differ + only["old"] + only["new"] if k not in tie]
    tie_ok = True
    if any(k in tie for k in differ + only["old"] + only["new"]):
        econ = lambda r: (r.get("entry"), r.get("exit"), r.get("gross"), r.get("codes"), r.get("kind"))  # noqa: E731
        tie_ok = sorted(json.dumps(econ(r), sort_keys=True) for k, r in so.items() if str(k) in tie) == \
            sorted(json.dumps(econ(r), sort_keys=True) for k, r in sn.items() if str(k) in tie)
    put("P6-2 sim.jsonl", not unexplained and tie_ok,
        {"records": [len(so), len(sn)], "differ": differ, "only": only, "tie_records": len(tie),
         "tie_economics_identical": tie_ok})
    mo = _replace_ids(json.loads((old_dir / "metrics.json").read_text(encoding="utf-8")), old_ids)
    mn = _replace_ids(json.loads((new_dir / "metrics.json").read_text(encoding="utf-8")), new_ids)
    if exempt is not None:  # only this one field; the rest of decision_instants_from_p4_summary stays compared
        exempt["old"] = mo["decision_instants_from_p4_summary"].pop("first_reason")
        exempt["new"] = mn["decision_instants_from_p4_summary"].pop("first_reason")
        put("P6-2 exempt field via C-2/C-4", exempt["assessed_by"]["C-2_C-4_passed"], exempt)
    keys = sorted(set(mo) | set(mn))
    mdiff = [k for k in keys if mo.get(k) != mn.get(k)]
    put("P6-2 metrics.json", mdiff == [] and not unexplained,
        {"top_level_keys_differing": mdiff})
    if "disclosures" in mdiff:
        res["P6-2 metrics.json"]["detail"]["disclosures"] = {"old": mo.get("disclosures"), "new": mn.get("disclosures")}
    put("P6-4 authoritative P6 run untouched", all(cr.sha256(old_dir / n) == h for n, h in old_man["files"].items()),
        {"manifest": OLD_P6_MANIFEST})
    return {"new_p6": new_p6, "old_p6": OLD_P6, "code_sha256": cr.sha256(Path(__file__)),
            "test_change_note": None if exempt is None else exempt["note"], "results": res,
            "failed": fail, "passed": not fail}


def main(argv):
    note = cr.OUT / argv[1] if len(argv) > 1 else None
    out = cr.OUT / (f"p6_comparison_{argv[0]}.json" if note is None else
                    f"p6_comparison_{argv[0]}_{note.stem.replace('test_change_note_', 'note_')}.json")
    if out.exists():
        raise SystemExit(f"{out.name} exists")
    rep = check(argv[0], note)
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
    print(json.dumps({k: v["pass"] for k, v in rep["results"].items()}), "passed" if rep["passed"] else "FAILED")
    print(out, hashlib.sha256(out.read_bytes()).hexdigest())


if __name__ == "__main__":
    main(sys.argv[1:])
