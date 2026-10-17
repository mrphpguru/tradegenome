"""The S4-8 expectation amendment for sr-0.4 (`research/amend_s4_8.py`; CTO approval 2026-10-17): the pre-registration
and the original failing results stay byte-unchanged, the amendment says it was not pre-registered, the re-run
comparison reproduces the original results exactly (S4-8 still failing as pre-registered) and passes only the amended
S4-8A with the one identified case, and the dependent P6 check is the only P6 result the amendment resolves.
"""
from __future__ import annotations

import json

import pytest

from bots.tradegenome_sentinel.research import amend_s4_8 as am
from bots.tradegenome_sentinel.research import compare_runs as cr

AMENDED_CMP = am.OUT / f"comparison_amended_{am.RUN}.json"
AMENDED_P6 = am.OUT / f"p6_comparison_amended_{am.P6_RUN}.json"


def _load(p):
    if not p.exists():
        pytest.skip(f"{p.name} is not built here")
    return json.loads(p.read_text(encoding="utf-8"))


def test_the_preregistration_and_the_original_results_are_unchanged():
    _load(am.AMENDMENT)
    for path, sha in ((am.PREREG, am.PREREG_SHA), (am.ORIGINAL, am.ORIGINAL_SHA), (am.ORIGINAL_P6, am.ORIGINAL_P6_SHA),
                      (am.SIM_OR_1, am.SIM_OR_1_SHA)):
        assert cr.sha256(path) == sha, path.name
    pre = json.loads(am.PREREG.read_text(encoding="utf-8"))
    assert pre["expected"]["absorptions"] == {"total": 46, "open": 26, "ended_earlier_instant": 15,
                                              "ended_same_instant": 5}


def test_the_amendment_records_the_original_failure_and_is_marked_post_run():
    a = _load(am.AMENDMENT)
    assert "NOT pre-registered" in a["status"] and a["approval"] == {
        "by": "CTO", "date": "2026-10-17", "scope": "the S4-8 expected split only; no code change"}
    assert a["original"]["preregistered"]["expected"]["ended_earlier_instant"] == 15
    assert a["original"]["result"]["pass"] is False and a["original"]["result"]["failed"] == ["S4-8"]
    assert a["original"]["result"]["observed"] == a["amended_expected"] == am.AMENDED
    assert a["original"]["dependent_p6"]["failed"] == ["P6-2 set-aside field via S4-6"]


def test_the_rerun_reproduces_the_original_and_passes_only_the_amended_s4_8():
    r = _load(AMENDED_CMP)
    assert r["new_ledger_sha256"] == am.RUN_SHA and r["amendment_sha256"] == cr.sha256(am.AMENDMENT)
    assert r["as_preregistered"]["identical_to_original_comparison"]
    assert r["as_preregistered"]["failed"] == ["S4-8"] and not r["as_preregistered"]["passed"]
    s = r["S4-8A"]
    assert s["pass"] and s["observed"] == s["expected"] == am.AMENDED and all(s["identity"].values())
    assert list(s["other_survivor_changes"]) == ['["sweep_reclaim", "long", "c433acb65ef1fdc5"]']
    assert r["failed_other_than_S4-8"] == [] and r["passed_with_amendment"]


def test_the_dependent_p6_check_is_the_only_one_resolved():
    r = _load(AMENDED_P6)
    pre = r["as_preregistered"]
    assert pre["identical_to_original_comparison"] and pre["failed"] == ["P6-2 set-aside field via S4-6"]
    assert pre["results"]["P6-2 sim.jsonl"]["detail"]["records"] == [641, 641]
    assert r["sim_or_1"]["identical_to_published"] and r["sim_or_1"]["rerun"]["compared"] == 641
    f = r["P6-2 set-aside field via S4-6 (S4-8 amended)"]
    assert f["pass"] and f["detail"]["replay_comparison"] == {"file": AMENDED_CMP.name,
                                                              "sha256": cr.sha256(AMENDED_CMP)}
    assert r["failed_other_than_set_aside"] == [] and r["passed_with_amendment"]
