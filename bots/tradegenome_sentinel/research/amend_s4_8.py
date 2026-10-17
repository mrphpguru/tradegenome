"""S4-8 expectation amendment for sr-0.4 (CTO approval 2026-10-17), recorded beside the pre-registration, never in it.

    python -c "import runpy,sys; sys.argv=['x','amend']; runpy.run_module('bots.tradegenome_sentinel.research.amend_s4_8', run_name='__main__')"
    python -c "import runpy,sys; sys.argv=['x','recheck','p4_960ed0f706a1','<repeat run dir>']; runpy.run_module(...)"
    python -c "import runpy,sys; sys.argv=['x','p6','p6_e5e1c392e3445fcb']; runpy.run_module(...)"

The pre-registered S4-8 expectation (46 absorptions split 26 / 15 / 5) failed on run `p4_960ed0f706a1` with 26 / 14 / 6.
The CTO approved the corrected expectation 26 / 14 / 6 after seeing that result. `preregistered.json`,
`comparison_p4_960ed0f706a1.json`, `p6_comparison_p6_e5e1c392e3445fcb.json`, `compare_runs_sr04.py` and
`p6_compare_sr04.py` are left exactly as they are; this module adds three write-once files to `sr04_validation/`:
- `amendment_s4_8.json`: original expectation and failure (by file hash), the approved expectation, the cause, the
  approval and the evidence.
- `comparison_amended_<run>.json`: compare_runs_sr04.compare re-run from the ledgers (S4-8 still fails as pre-registered),
  plus S4-8A, the amended expectation with the case-level identity checks.
- `p6_comparison_amended_<p6>.json`: p6_compare_sr04.compare re-run (its set-aside check still fails as pre-registered),
  SIM-OR-1 re-run against its published report, and the set-aside field re-assessed on the amended replay comparison.
"""
from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import compare_runs_sr04 as c4
from bots.tradegenome_sentinel.research import o2_scratch as o2
from bots.tradegenome_sentinel.research import p6_compare_sr04 as p4

OUT = c4.OUT
RUN, RUN_SHA = "p4_960ed0f706a1", "8620654f22239becc030c330014a15529c6444296d56b7d63bd7e9d078fa597b"
P6_RUN = "p6_e5e1c392e3445fcb"
PREREG, PREREG_SHA = OUT / "preregistered.json", "2580e34e681e74fdea67d096ce656e47d2e5e9e1b43e271e8209281797d30cf0"
ORIGINAL = OUT / f"comparison_{RUN}.json"
ORIGINAL_SHA = "1f4e749ed0d7ded43046d696233983ef222a52f6e5d538c33dbd24cdf0de8207"
ORIGINAL_P6 = OUT / f"p6_comparison_{P6_RUN}.json"
ORIGINAL_P6_SHA = "3ce846cdaa5eb2c57d9d8806e5835a0dabff959083ca048402ccab75d2f220c4"
SIM_OR_1 = OUT / f"p6_sim_or_1_{P6_RUN}.json"
SIM_OR_1_SHA = "7161a4c8a23391e2db19a8b629b21f1630a308266aa8a6edb053c33594de0c05"
AMENDMENT = OUT / "amendment_s4_8.json"
CLASSES = ("open", "ended_earlier_instant", "ended_same_instant")
AMENDED = {"total": 46, "open": 26, "ended_earlier_instant": 14, "ended_same_instant": 6}
CASE = {
    "absorbed": '["sweep_reclaim", "short", "baadab6e9e9edc4d"]', "absorbed_at": "2026-05-11T13:30:00+00:00",
    "sr02_survivor": '["sweep_reclaim", "short", "poi", "2026-05-11T13:21:00+00:00", '
                     '["ae0fb2a2d0183d7b", "eff2baaa1bf5abc7"]]',
    "sr02_survivor_end": ["2026-05-11T13:21:00+00:00", "sr.CONTEXT_INVALIDATED"],
    "sr04_survivor": '["sweep_reclaim", "short", "poi", "2026-05-11T13:03:00+00:00", '
                     '["ae0fb2a2d0183d7b", "eff2baaa1bf5abc7"]]',
    "sr04_survivor_primary": "eff2baaa1bf5abc7",
    "sr04_survivor_end": ["2026-05-11T13:30:00+00:00", "sr.CONTEXT_INVALIDATED"],
    "class": ["ended_earlier_instant", "ended_same_instant"]}
CAUSE = ("Under D2's approved frozen-primary rule (option (b), 13_… §20.2) the 2026-05-11 POI group has one candidate, "
         "the OB-primary candidate seeded at 13:03, which ends CONTEXT_INVALIDATED at 13:30. The sweep candidate absorbed "
         "at 13:30 now links to it, so its survivor ended in the same instant. Under sr-0.2 it linked to the duplicate "
         "FVG candidate re-seeded at 13:21, which ended at 13:21, an earlier instant. The sweep candidate's own lifecycle "
         "is unchanged. This corrects the expectation to the observed behaviour; no code was changed.")


def _sha(p: Path) -> str:
    return cr.sha256(p)


def amend() -> dict:
    assert _sha(PREREG) == PREREG_SHA and _sha(ORIGINAL) == ORIGINAL_SHA and _sha(ORIGINAL_P6) == ORIGINAL_P6_SHA
    pre, orig = json.loads(PREREG.read_text(encoding="utf-8")), json.loads(ORIGINAL.read_text(encoding="utf-8"))
    return {
        "status": "post-run amendment approved by the CTO; NOT pre-registered. The pre-registered expectation and its "
                  "failure are kept unchanged in the files named below.",
        "check": "S4-8",
        "approval": {"by": "CTO", "date": "2026-10-17", "scope": "the S4-8 expected split only; no code change"},
        "original": {"preregistered": {"file": PREREG.name, "sha256": PREREG_SHA,
                                       "assertion": pre["assertions"]["S4-8"],
                                       "expected": pre["expected"]["absorptions"]},
                     "result": {"file": ORIGINAL.name, "sha256": ORIGINAL_SHA, "pass": orig["results"]["S4-8"]["pass"],
                                "observed": orig["results"]["S4-8"]["detail"], "failed": orig["failed"]},
                     "dependent_p6": {"file": ORIGINAL_P6.name, "sha256": ORIGINAL_P6_SHA,
                                      "failed": json.loads(ORIGINAL_P6.read_text(encoding="utf-8"))["failed"]}},
        "amended_expected": AMENDED,
        "case": CASE,
        "cause": CAUSE,
        "evidence": {"runs": {"sr-0.2": [cr.OLD_RUN, cr.OLD_SHA], "sr-0.3": [c4.SR03_RUN, c4.SR03_SHA],
                              "sr-0.4": [RUN, RUN_SHA], "p6": P6_RUN},
                     "files": {SIM_OR_1.name: SIM_OR_1_SHA}},
    }


def _cases(run: cr.Run) -> dict:
    return {json.dumps(run.key[c["candidate"]]): {**c, "survivor_key": json.dumps(run.key[c["survivor"]])
                                                   if c["survivor"] else None}
            for c in o2.classify(o2.load(run.path))}


def recheck(new_run: str, repeat_run: str | None) -> dict:
    am = json.loads(AMENDMENT.read_text(encoding="utf-8"))
    assert _sha(PREREG) == PREREG_SHA and _sha(ORIGINAL) == ORIGINAL_SHA
    base = c4.compare(new_run, repeat_run)
    orig = json.loads(ORIGINAL.read_text(encoding="utf-8"))
    same_as_original = base["results"] == orig["results"] and base["failed"] == orig["failed"]
    old, s3, new = cr.Run(cr.RESEARCH / cr.OLD_RUN), cr.Run(cr.RESEARCH / c4.SR03_RUN), cr.Run(cr.RESEARCH / new_run)
    co, c3, cn = _cases(old), _cases(s3), _cases(new)
    split = {"total": len(cn), **{k: sum(c["class"] == k for c in cn.values()) for k in CLASSES}}
    moved = sorted(k for k in set(co) | set(cn) if (co.get(k) or {}).get("class") != (cn.get(k) or {}).get("class"))
    survivor_changed = sorted(k for k in set(co) & set(cn) if co[k]["survivor_key"] != cn[k]["survivor_key"])
    case = am["case"]
    k = case["absorbed"]
    a, b = co.get(k), cn.get(k)
    group = c4._groups(new)
    gkey = next((g for g, cids in group.items() if cn.get(k) and
                 json.dumps(new.key[cids[0]]) == b["survivor_key"]), None)
    end = lambda run, ck: [run.recs[run.by_key[cr._k(ck)]][-1]["t"],  # noqa: E731
                           run.recs[run.by_key[cr._k(ck)]][-1].get("reason")]
    lc = lambda run: cr.lifecycle(run.recs[run.by_key[cr._k(k)]])  # noqa: E731
    ident = {
        "only_this_case_changes_class": moved == [k],
        "absorbed_at": b is not None and b["absorbed_at"] == case["absorbed_at"],
        "class_moves": a is not None and b is not None and [a["class"], b["class"]] == case["class"],
        "sr02_survivor": a is not None and a["survivor_key"] == case["sr02_survivor"]
        and end(old, case["sr02_survivor"]) == case["sr02_survivor_end"],
        "sr04_survivor": b is not None and b["survivor_key"] == case["sr04_survivor"]
        and end(new, case["sr04_survivor"]) == case["sr04_survivor_end"],
        "sr04_survivor_is_the_groups_only_candidate_with_the_frozen_primary": gkey is not None
        and len(group[gkey]) == 1 and new.cands[group[gkey][0]]["anchors"][0] == case["sr04_survivor_primary"],
        "sr02_survivor_is_a_removed_duplicate": any(m[0] == case["sr02_survivor"] and m[1] == "old"
                                                    for m in base["results"]["S4-5"]["detail"]["unmatched"]),
        "absorbed_lifecycle_identical_sr02_sr03_sr04": lc(old) == lc(new) and lc(s3) == lc(new),
    }
    other_survivor_changes = {x: {"class": [co[x]["class"], cn[x]["class"]], "survivor": [co[x]["survivor_key"],
                                                                                         cn[x]["survivor_key"]],
                                  "survivor_end": [co[x]["survivor_end"], cn[x]["survivor_end"]],
                                  "sr03_survivor": c3[x]["survivor_key"] if x in c3 else None}
                              for x in survivor_changed if x != k}
    dup = {m[0] for m in base["results"]["S4-5"]["detail"]["unmatched"] if m[1] == "old"}
    ident["other_survivor_changes_keep_class_and_leave_a_removed_duplicate"] = all(
        v["class"][0] == v["class"][1] and v["survivor"][0] in dup for v in other_survivor_changes.values())
    ok = split == am["amended_expected"] and all(ident.values())
    others = [n for n in base["failed"] if n != "S4-8"]
    return {"new_run": new_run, "repeat_run": repeat_run, "new_ledger_sha256": base["new_ledger_sha256"],
            "amendment_sha256": _sha(AMENDMENT), "preregistered_sha256": base["preregistered_sha256"],
            "code_sha256": _sha(Path(__file__)), "compare_code_sha256": base["code_sha256"],
            "as_preregistered": {"results": base["results"], "failed": base["failed"], "passed": base["passed"],
                                 "identical_to_original_comparison": same_as_original,
                                 "original_comparison_sha256": ORIGINAL_SHA},
            "S4-8A": {"pass": ok, "expected": am["amended_expected"], "observed": split, "identity": ident,
                      "other_survivor_changes": other_survivor_changes},
            "failed_other_than_S4-8": others,
            "passed_with_amendment": ok and not others and same_as_original}


def p6(new_p6: str) -> dict:
    from bots.tradegenome_sentinel.research import p6_sr03_oracle_check as oc
    assert _sha(ORIGINAL_P6) == ORIGINAL_P6_SHA and _sha(SIM_OR_1) == SIM_OR_1_SHA
    base = p4.compare(new_p6)
    orig = json.loads(ORIGINAL_P6.read_text(encoding="utf-8"))
    same = base["results"] == orig["results"] and base["failed"] == orig["failed"]
    sim = oc.check(new_p6, "sr-0.4")
    sim_pub = json.loads(SIM_OR_1.read_text(encoding="utf-8"))
    ledger_run = json.loads((cr.RESEARCH / new_p6 / "plan.json").read_text(encoding="utf-8"))["inputs"]["ledger_run"]
    amended = OUT / f"comparison_amended_{ledger_run}.json"
    rc = json.loads(amended.read_text(encoding="utf-8"))
    s46 = rc["as_preregistered"]["results"]["S4-6"]
    field = {"pass": bool(rc["passed_with_amendment"] and s46["pass"]),
             "detail": {**base["results"]["P6-2 set-aside field via S4-6"]["detail"], "field": p4.FIELD,
                        "replay_comparison": {"file": amended.name, "sha256": _sha(amended)}}}
    others = [n for n in base["failed"] if n != "P6-2 set-aside field via S4-6"]
    return {"new_p6": new_p6, "code_sha256": _sha(Path(__file__)), "compare_code_sha256": base["code_sha256"],
            "as_preregistered": {"results": base["results"], "failed": base["failed"], "passed": base["passed"],
                                 "identical_to_original_comparison": same, "original_comparison_sha256": ORIGINAL_P6_SHA},
            "sim_or_1": {"rerun": sim, "identical_to_published": sim == sim_pub, "published_sha256": SIM_OR_1_SHA},
            "P6-2 set-aside field via S4-6 (S4-8 amended)": field,
            "failed_other_than_set_aside": others,
            "passed_with_amendment": field["pass"] and not others and same and sim["passed"] and sim == sim_pub}


def _write(out: Path, rep: dict) -> None:
    if out.exists():
        raise SystemExit(f"{out.name} exists; it is never rewritten")
    out.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8")
    print(out, hashlib.sha256(out.read_bytes()).hexdigest())


def main(argv):
    if argv[0] == "amend":
        _write(AMENDMENT, amend())
    elif argv[0] == "recheck":
        rep = recheck(argv[1], argv[2] if len(argv) > 2 else None)
        print(json.dumps({"S4-8A": rep["S4-8A"]["pass"], "as_preregistered_failed": rep["as_preregistered"]["failed"],
                          "passed_with_amendment": rep["passed_with_amendment"]}))
        _write(OUT / f"comparison_amended_{argv[1]}.json", rep)
    elif argv[0] == "p6":
        rep = p6(argv[1])
        print(json.dumps({"as_preregistered_failed": rep["as_preregistered"]["failed"],
                          "sim_or_1_identical": rep["sim_or_1"]["identical_to_published"],
                          "passed_with_amendment": rep["passed_with_amendment"]}))
        _write(OUT / f"p6_comparison_amended_{argv[1]}.json", rep)
    else:
        raise SystemExit(f"unknown command {argv[0]!r}")


if __name__ == "__main__":
    main(sys.argv[1:])
