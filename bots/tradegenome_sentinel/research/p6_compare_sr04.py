"""P6 validation for the sr-0.4 P6 run (13_… §20; CTO decision 2026-10-17): the new run against the authoritative P6 run
record for record by natural key (P6-1 … P6-4 as p6_compare), and SIM-OR-1 against its published records.

    python -I -c "import runpy,sys; sys.argv=['x','prereg']; runpy.run_module('bots.tradegenome_sentinel.research.p6_compare_sr04', run_name='__main__')"
    python -I -c "import runpy,sys; sys.argv=['x','compare','p6_<new>']; runpy.run_module(...)"
    python -I -c "import runpy,sys; sys.argv=['x','oracle','p6_<new>']; runpy.run_module(...)"

`prereg` writes `sr04_validation/preregistered_p6.json` before the sr-0.4 P6 run exists. Every other expectation is
p6_compare's: identical trades, fills, costs and metrics. One field, `decision_instants_from_p4_summary.first_reason`,
is a count of the P4 replay's per-instant first reason, which D1 changes (fewer held stays): it is set aside here in
advance and assessed by the replay comparison's S4-6 (decision class at every instant, leading reasons outside the
allowed set). This allowance was learned from sr-0.3 (its post-run P6-2 note) and is fixed here before the run.
Reuses p6_compare's readers unchanged; writes only into `sr04_validation/` (write-once).
"""
from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import compare_runs_sr04 as c4
from bots.tradegenome_sentinel.research import p6_compare as pc

OUT = c4.OUT
FIELD = "decision_instants_from_p4_summary.first_reason"


def prereg() -> dict:
    return {"status": "pre-registered before the sr-0.4 P6 run; never edited",
            "old_p6": pc.OLD_P6, "old_p6_manifest_sha256": pc.OLD_P6_MANIFEST,
            "expected": "P6-1 new plan hash and write-once directory naming the sr-0.4 ledger; P6-2 sim.jsonl identical "
                        "by natural key (only the 2026-03-30 13:39 bo tie may swap attribution, with identical "
                        "economics); P6-2 metrics.json identical except the field below; P6-3 SIM-OR-1 0 failures; "
                        "P6-4 the authoritative P6 run untouched",
            "set_aside_field": FIELD, "assessed_by": "comparison_<sr-0.4 run>.json S4-6 (and the comparison passing)"}


def compare(new_p6: str) -> dict:
    pre = json.loads((OUT / "preregistered_p6.json").read_text(encoding="utf-8"))
    res, fail = {}, []

    def put(name, ok, detail):
        res[name] = {"pass": bool(ok), "detail": detail}
        if not ok:
            fail.append(name)

    old_dir, new_dir = cr.RESEARCH / pc.OLD_P6, cr.RESEARCH / new_p6
    assert cr.sha256(old_dir / "manifest.json") == pc.OLD_P6_MANIFEST
    old_man = json.loads((old_dir / "manifest.json").read_text(encoding="utf-8"))
    new_man = json.loads((new_dir / "manifest.json").read_text(encoding="utf-8"))
    new_plan = json.loads((new_dir / "plan.json").read_text(encoding="utf-8"))
    ledger_run = new_plan["inputs"]["ledger_run"]
    replay_cmp = OUT / f"comparison_{ledger_run}.json"
    rc = json.loads(replay_cmp.read_text(encoding="utf-8"))
    put("P6-1", new_man["plan_hash"] != old_man["plan_hash"] and new_dir.name == f"p6_{new_man['plan_hash']}"
        and rc["new_run"] == ledger_run and "sweep_reclaim@sr-0.4" in new_plan["inputs"]["modules"]
        and all(cr.sha256(new_dir / n) == h for n, h in new_man["files"].items())
        and new_man["reconciliation_passed"] and new_man["vocabulary_guard_passed"],
        {"plan_hash": new_man["plan_hash"], "files": new_man["files"], "ledger": ledger_run})
    old_run, new_run = cr.Run(cr.RESEARCH / cr.OLD_RUN), cr.Run(cr.RESEARCH / ledger_run)
    old_ids = {cid: json.dumps(k) for cid, k in old_run.key.items()}
    new_ids = {cid: json.dumps(k) for cid, k in new_run.key.items()}
    so, sn = pc._sim(old_dir, old_ids), pc._sim(new_dir, new_ids)
    differ = sorted(str(k) for k in set(so) & set(sn) if so[k] != sn[k])
    only = {"old": sorted(map(str, set(so) - set(sn))), "new": sorted(map(str, set(sn) - set(so)))}
    tie = [str(k) for k in set(so) | set(sn) if (so.get(k) or sn.get(k))["C"] == pc.TIE_INSTANT]
    unexplained = [k for k in differ + only["old"] + only["new"] if k not in tie]
    econ = lambda r: (r.get("entry"), r.get("exit"), r.get("gross"), r.get("codes"), r.get("kind"))  # noqa: E731
    tie_ok = sorted(json.dumps(econ(r), sort_keys=True) for k, r in so.items() if str(k) in tie) == \
        sorted(json.dumps(econ(r), sort_keys=True) for k, r in sn.items() if str(k) in tie)
    put("P6-2 sim.jsonl", not unexplained and tie_ok,
        {"records": [len(so), len(sn)], "differ": differ, "only": only, "tie_records": len(tie),
         "tie_economics_identical": tie_ok})
    mo = pc._replace_ids(json.loads((old_dir / "metrics.json").read_text(encoding="utf-8")), old_ids)
    mn = pc._replace_ids(json.loads((new_dir / "metrics.json").read_text(encoding="utf-8")), new_ids)
    head, leaf = FIELD.split(".")
    aside = {"old": mo[head].pop(leaf), "new": mn[head].pop(leaf)}
    s46 = rc["results"]["S4-6"]
    put("P6-2 set-aside field via S4-6", rc["passed"] and s46["pass"],
        {"field": FIELD, "replay_comparison": {"file": replay_cmp.name, "sha256": cr.sha256(replay_cmp)}, **aside})
    mdiff = [k for k in sorted(set(mo) | set(mn)) if mo.get(k) != mn.get(k)]
    put("P6-2 metrics.json", mdiff == [] and not unexplained, {"top_level_keys_differing": mdiff})
    put("P6-4 authoritative P6 run untouched", all(cr.sha256(old_dir / n) == h for n, h in old_man["files"].items()),
        {"manifest": pc.OLD_P6_MANIFEST})
    return {"new_p6": new_p6, "old_p6": pc.OLD_P6, "preregistered_p6_sha256": cr.sha256(OUT / "preregistered_p6.json"),
            "code_sha256": cr.sha256(Path(__file__)), "results": res, "failed": fail, "passed": not fail,
            "prereg_expected": pre["expected"]}


def _write(out: Path, rep: dict) -> None:
    if out.exists():
        raise SystemExit(f"{out.name} exists")
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
    print(out, hashlib.sha256(out.read_bytes()).hexdigest())


def main(argv):
    OUT.mkdir(parents=True, exist_ok=True)
    if argv[0] == "prereg":
        _write(OUT / "preregistered_p6.json", prereg())
    elif argv[0] == "compare":
        rep = compare(argv[1])
        print(json.dumps({k: v["pass"] for k, v in rep["results"].items()}), "passed" if rep["passed"] else "FAILED")
        _write(OUT / f"p6_comparison_{argv[1]}.json", rep)
    elif argv[0] == "oracle":
        from bots.tradegenome_sentinel.research import p6_sr03_oracle_check as oc
        rep = oc.check(argv[1], "sr-0.4")
        print(json.dumps({k: rep[k] for k in ("compared_per_variant", "compared", "passed")}), len(rep["failures"]),
              "failures")
        _write(OUT / f"p6_sim_or_1_{argv[1]}.json", rep)
    else:
        raise SystemExit(f"unknown command {argv[0]!r}")


if __name__ == "__main__":
    main(sys.argv[1:])
