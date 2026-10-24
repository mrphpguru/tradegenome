"""CTO approval of the sr-0.5 post-run amendment (AC-7A, AC-9A, AC-13A) and acceptance of sr-0.5 / eng-0.3 on the
reported evidence (CTO decision 2026-10-18), recorded as its own write-once file beside the amendment.

    python -c "import runpy,sys; sys.argv=['x']; runpy.run_module('bots.tradegenome_sentinel.research.accept_sr05', run_name='__main__')"

`amendment_ac7_ac9_ac13.json` keeps `amendment_approved: false`, the state it was written and reviewed in: its hash is
recorded in the amended comparisons, so it is never rewritten. The approval lives here instead, with every record it
rests on pinned by hash, and the acceptance matrix of all 19 criteria (26_ §6): the original pre-registered result of
each, and for AC-7, AC-9 and AC-13 the approved amended criterion. Authority, the P6 default profile and the viewer
defaults are not changed by this record.
"""
from __future__ import annotations

import json
from pathlib import Path

from bots.tradegenome_sentinel.research import amend_sr05 as am
from bots.tradegenome_sentinel.research import compare_runs as cr

OUT = am.OUT
RESEARCH = OUT.parent
ACCEPTANCE = OUT / "acceptance_sr05.json"
EVIDENCE = {
    "sr05_validation/amendment_ac7_ac9_ac13.json": "f6746694ef32da8f6201f54f330abc7e3aa0c39159e2d902c308f82899c45fbd",
    f"sr05_validation/comparison_amended_{am.RUN}.json":
        "325cfc0bfb95fe691442468c27dc9f057d2580ef6e4bd7c9d5c200b69cee9f06",
    f"sr05_validation/p6_comparison_amended_{am.P6_RUN}.json":
        "e4a4c1858f05f8b9f87803303c408a4c1291407ea30e2b8b30d61728adb186b1",
    "sr05_validation/zero_condition_report.json": "2129e20f02a9d97011a8caef9ece78e41f86c1bed0f26d4121cf2c7bec20fb1b",
    "oracle_st3_bt3_sr05/report.json": "c3d320ffc0e22128fb984ca4143ed06d9820183ebad299b6655ee46aab210e91",
    "oracle_st3_bt3/report.json": "2d3754c68b1ddd78743192d0e3587d4d66aac9b9e63d810386ad00fdc2998075",
    "oracle_st3_bt3_sr04/report.json": "86c214cc876172c867175e47c082278ca2ca2828d8997322c47512b0408388ca",
    f"{am.RUN}/summary.json": "e15a83aab56938d13583652f299c2c6f88bb627149708f95790756d6b5ad8fc2",
    f"{am.P6_RUN}/manifest.json": am.P6_MANIFEST,
}
AUTHORITATIVE = {"p4": "p4_fbb36b5102a1", "p6": "p6_682c7a465b785170", "module": "sr-0.2", "engine": "eng-0.2"}
CRITERIA = {
    "AC-1": "Determinism", "AC-2": "Old-version replay", "AC-3": "Pending set", "AC-4": "New reason",
    "AC-5": "PO-1b", "AC-6": "Hold", "AC-7": "Ranking", "AC-8": "Decisions", "AC-9": "Leading reasons",
    "AC-10": "Lifecycles", "AC-11": "Stage 4 guard (PO-4)", "AC-12": "SETUP parity", "AC-13": "P6 parity",
    "AC-14": "New oracle", "AC-15": "Old oracles", "AC-16": "bo under eng-0.3", "AC-17": "Unit fixtures",
    "AC-18": "Viewer / vocabulary", "AC-19": "Protected state",
}
TEST_EVIDENCE = {
    "AC-17": "unit fixtures in tests/test_sentinel_sr05.py (lifecycle, precedence incl. PO-1b, hold, rank, "
             "2-tuple as pending 0), run 2026-10-18 (22_ §7.3)",
    "AC-18": "P6 vocabulary guard and viewer ledger-contract tests passed; the viewer has no reason-label map, so no "
             "label text was added; the viewer default run is unchanged (22_ §7.3)",
    "AC-19": "full Sentinel suite 761 passed, 1 skipped (1D / B-1); PHP SentinelSchemaPlanTest 10 passed; database, "
             "artifact, DDL, snapshots, migration ledger and every historical run unchanged (22_ §7.3 - §7.6)",
}


def _verified() -> dict:
    am._pinned()
    got = {n: cr.sha256(RESEARCH / n) for n in EVIDENCE}
    assert got == EVIDENCE, ("sr-0.5 evidence changed", got)
    return {**{f"sr05_validation/{n}": s for n, s in am.PINNED.items()}, **got,
            f"{am.RUN}/ledger.jsonl (git-ignored)": am.RUN_SHA}


def _json(rel: str) -> dict:
    return json.loads((RESEARCH / rel).read_text(encoding="utf-8"))


def build() -> dict:
    files = _verified()
    orig = _json(f"sr05_validation/comparison_{am.RUN}.json")
    orig6 = _json(f"sr05_validation/p6_comparison_{am.P6_RUN}.json")
    amd = _json(f"sr05_validation/comparison_amended_{am.RUN}.json")
    amd6 = _json(f"sr05_validation/p6_comparison_amended_{am.P6_RUN}.json")
    amendment_sha = EVIDENCE["sr05_validation/amendment_ac7_ac9_ac13.json"]
    assert amd["amendment_sha256"] == amendment_sha == amd6["amendment_sha256"]
    assert amd["as_preregistered"]["identical_to_original_comparison"] and amd["passed_with_amendment"]
    assert amd6["as_preregistered"]["identical_to_original_comparison"] and amd6["passed_with_amendment"]
    assert orig["failed"] == ["AC-7", "AC-9"] and orig6["failed"] == ["AC-13 first_reason delta"]

    new = _json("oracle_st3_bt3_sr05/report.json")["counts"]
    ac14 = (new["candidate_instant"].get("DISCREPANCY", 0) == 0 and new["candidate_instant"].get("UNEVALUABLE", 0) == 0
            and new["decision"] == {"PASS": 40412} and _json("oracle_st3_bt3_sr05/report.json")["setups"][
                "documents_only_vs_ledger"]["same"] == 45)
    ac15 = all(_json(f"{d}/report.json")["counts"]["candidate_instant"]["UNEVALUABLE"] == 265
               for d in ("oracle_st3_bt3", "oracle_st3_bt3_sr04"))
    assert ac14 and ac15

    comparison = f"sr05_validation/comparison_{am.RUN}.json"
    matrix = {}
    for ac, name in CRITERIA.items():
        row = {"criterion": name, "wording": "26_PENDING_CONDITIONS_SPEC_DRAFT.md §6"}
        if ac in orig["results"]:
            row.update(original=orig["results"][ac]["pass"], evidence=f"{comparison} results.{ac}")
        elif ac == "AC-13":
            row.update(original=not orig6["failed"], evidence=f"sr05_validation/p6_comparison_{am.P6_RUN}.json",
                       sub_checks={k: v["pass"] for k, v in orig6["results"].items()})
        elif ac == "AC-14":
            row.update(original=ac14, evidence="oracle_st3_bt3_sr05/report.json counts, setups")
        elif ac == "AC-15":
            row.update(original=ac15, evidence="oracle_st3_bt3/report.json, oracle_st3_bt3_sr04/report.json "
                                               "(stored files unchanged; 265 UNEVALUABLE each)")
        else:
            row.update(original=True, evidence=TEST_EVIDENCE[ac], evidence_kind="test run, not a stored file")
        matrix[ac] = row
    for ac, key, rec, rel in (("AC-7", "AC-7A", amd, f"comparison_amended_{am.RUN}.json"),
                              ("AC-9", "AC-9A", amd, f"comparison_amended_{am.RUN}.json"),
                              ("AC-13", "AC-13A", amd6, f"p6_comparison_amended_{am.P6_RUN}.json")):
        assert matrix[ac]["original"] is False and rec[key]["pass"] is True
        matrix[ac].update(original_note="fails as written; kept as the pre-registered result",
                          approved_amendment=key, amended=True, amended_evidence=f"sr05_validation/{rel} {key}",
                          amendment="sr05_validation/amendment_ac7_ac9_ac13.json, approved post-run, NOT "
                                    "pre-registered")
    accepted = all(r["original"] or r.get("amended") for r in matrix.values())
    assert accepted and len(matrix) == 19
    return {
        "status": "CTO approval of the post-run amendment of AC-7, AC-9 and AC-13 and acceptance of sr-0.5 / eng-0.3, "
                  "2026-10-18. The amendment was written after the run and is NOT pre-registered; the original "
                  "pre-registration and its failed comparisons stay unchanged and are pinned below. Authority is not "
                  "changed by this record.",
        "approval": {
            "by": "CTO", "date": "2026-10-18", "basis": "the reported evidence (22_PRE_P7_GATE_RECORDS.md §7)",
            "amendment": {"file": "sr05_validation/amendment_ac7_ac9_ac13.json", "sha256": amendment_sha,
                          "approved": True, "criteria": ["AC-7A", "AC-9A", "AC-13A"],
                          "note": "the file itself still reads amendment_approved: false, its state when written and "
                                  "reviewed; it is write-once and its hash is recorded in the amended comparisons"},
            "accepted": {"module": "sweep_reclaim@sr-0.5", "params_hash": "487932def4df119b", "engine": "eng-0.3",
                         "run": [am.RUN, am.RUN_SHA], "p6": [am.P6_RUN, am.P6_MANIFEST]},
            "not_changed": {"authoritative": AUTHORITATIVE, "replay LATEST": "0.2", "P6 DEFAULT_PROFILE": "sr-0.2",
                            "engine default": "eng-0.2", "viewer defaults": "unchanged",
                            "review records": "unchanged"},
            "authority_switch": "not made; needs a separate explicit CTO decision"},
        "acceptance_matrix": matrix,
        "summary": {"criteria": len(matrix), "pass_as_preregistered": sum(r["original"] for r in matrix.values()),
                    "fail_as_preregistered": [a for a, r in matrix.items() if not r["original"]],
                    "pass_under_approved_amendment": [r["approved_amendment"] for r in matrix.values()
                                                      if r.get("amended")],
                    "accepted": accepted},
        "eng_0_3_zero_condition": {"file": "sr05_validation/zero_condition_report.json",
                                   "result": "0 instants, 0 pairs, 0 top-candidate changes in both recorded runs",
                                   "decision": "rule kept as specified, as part of accepting eng-0.3; the recommendation "
                                               "to take any held-stay count question to the PO-5 review is not "
                                               "separately decided here"},
        "provenance": {"files_sha256": files, "code_sha256": {"accept_sr05.py": cr.sha256(Path(__file__)),
                                                              "amend_sr05.py": cr.sha256(Path(am.__file__))}},
    }


def main() -> None:
    if ACCEPTANCE.exists():
        raise SystemExit(f"{ACCEPTANCE.name} exists; it is never rewritten")
    rep = build()
    ACCEPTANCE.write_text(json.dumps(rep, indent=1, sort_keys=True), encoding="utf-8", newline="\n")
    print(json.dumps(rep["summary"]), ACCEPTANCE, cr.sha256(ACCEPTANCE))


if __name__ == "__main__":
    main()
