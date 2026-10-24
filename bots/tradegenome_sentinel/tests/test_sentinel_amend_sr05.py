"""The post-run amendment of AC-7, AC-9 and AC-13 for sr-0.5 (`research/amend_sr05.py`; CTO decision 2026-10-18) and the
eng-0.3 zero-condition report: the original pre-registration and failed comparisons stay byte-unchanged, the amendment
says it is post-run and not yet approved, every change outside the approved semantic ones is classed as an id tie, the
re-run comparisons reproduce the original results and pass only the amended expectations, and the zero-condition rule
changes no order in either recorded run.
"""
from __future__ import annotations

import json

import pytest

from bots.tradegenome_sentinel.research import amend_sr05 as am
from bots.tradegenome_sentinel.research import compare_runs as cr


def _load(name):
    p = am.OUT / name
    if not p.exists():
        pytest.skip(f"{name} is not built here")
    return json.loads(p.read_text(encoding="utf-8"))


def test_the_preregistration_and_the_original_results_are_unchanged():
    _load(am.AMENDMENT.name)
    for name, sha in am.PINNED.items():
        assert cr.sha256(am.OUT / name) == sha, name
    orig = _load(f"comparison_{am.RUN}.json")
    assert orig["failed"] == ["AC-7", "AC-9"] and not orig["passed"]
    assert _load(f"p6_comparison_{am.P6_RUN}.json")["failed"] == ["AC-13 first_reason delta"]


def test_the_amendment_is_post_run_unapproved_and_keeps_the_semantic_changes():
    a = _load(am.AMENDMENT.name)
    assert "NOT pre-registered" in a["status"] and a["approval"]["amendment_approved"] is False
    assert a["original"]["AC-7"]["pass"] is False and a["original"]["AC-9"]["pass"] is False
    assert a["original"]["AC-13"]["pass"] is False
    a7, a9 = a["amended"]["AC-7A"], a["amended"]["AC-9A"]
    assert a7["counts"] == {"order_changed": 989, "best_changed": 556}
    assert a7["classes"] == {"best id_tie": 518, "best semantic": 38, "order id_tie": 949, "order semantic": 40}
    assert a9["classes"] == {"lead id_tie": 446, "lead semantic": 249}
    assert a9["composition"]["sr.EMA_AGAINST -> sr.STAGE3_PENDING"] == 246
    assert a9["composition"]["sr.NO_DISPLACEMENT -> sr.STAGE3_PENDING"] == 3
    assert a["amended"]["AC-13A"]["delta"] == {"bo.RUN_UNDECIDED": 48, "sr.EMA_AGAINST": -246,
                                               "sr.NO_DISPLACEMENT": -3, "sr.STAGE3_PENDING": 249,
                                               "sr.TAKE_UNDECIDED": -48}
    assert all(a["provenance"]["observed_match"].values())


def test_the_rechecks_reproduce_the_original_and_pass_only_the_amended_criteria():
    r = _load(f"comparison_amended_{am.RUN}.json")
    assert r["as_preregistered"]["identical_to_original_comparison"]
    assert r["as_preregistered"]["failed"] == ["AC-7", "AC-9"]
    assert r["AC-7A"]["pass"] and r["AC-9A"]["pass"] and r["failed_other_than_AC-7_AC-9"] == []
    assert r["amendment_sha256"] == cr.sha256(am.AMENDMENT)
    p = _load(f"p6_comparison_amended_{am.P6_RUN}.json")
    assert p["as_preregistered"]["identical_to_original_comparison"]
    assert p["as_preregistered"]["failed"] == ["AC-13 first_reason delta"]
    assert p["AC-13A"]["pass"] and all(p["retained"].values())


def test_the_zero_condition_rule_changes_no_order_in_either_recorded_run():
    z = _load("zero_condition_report.json")
    for label, res in z["results"].items():
        assert res["count"] == 0 and res["top_candidate_changes"] == 0 and res["pairs"] == {}, label
