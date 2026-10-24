"""The CTO approval of the sr-0.5 amendment and acceptance of sr-0.5 / eng-0.3 (`research/accept_sr05.py`; CTO
decision 2026-10-18): a separate write-once record that pins the original pre-registration, the failed comparisons,
the amendment and the re-checks by hash; lists all 19 criteria with AC-7A, AC-9A and AC-13A identified as the approved
post-run amendments; and changes no authority or default.
"""
from __future__ import annotations

import json

import pytest

from bots.tradegenome_sentinel.research import accept_sr05 as ac
from bots.tradegenome_sentinel.research import amend_sr05 as am
from bots.tradegenome_sentinel.research import compare_runs as cr
from bots.tradegenome_sentinel.research import plan, replay
from bots.tradegenome_sentinel.engine.engine import ENGINE_VERSION


def _load():
    if not ac.ACCEPTANCE.exists():
        pytest.skip("acceptance_sr05.json is not built here")
    return json.loads(ac.ACCEPTANCE.read_text(encoding="utf-8"))


def test_the_record_pins_the_originals_and_the_amendment_unchanged():
    a = _load()
    for rel, sha in a["provenance"]["files_sha256"].items():
        if "git-ignored" not in rel:
            assert cr.sha256(ac.RESEARCH / rel) == sha, rel
    assert json.loads(am.AMENDMENT.read_text(encoding="utf-8"))["approval"]["amendment_approved"] is False
    assert a["approval"]["amendment"]["approved"] is True
    assert a["approval"]["amendment"]["sha256"] == cr.sha256(am.AMENDMENT)
    assert "NOT pre-registered" in a["status"]


def test_all_19_criteria_with_the_three_approved_amendments_identified():
    m = _load()["acceptance_matrix"]
    assert sorted(m, key=lambda k: int(k[3:])) == [f"AC-{i}" for i in range(1, 20)]
    assert sorted(k for k, r in m.items() if not r["original"]) == ["AC-13", "AC-7", "AC-9"]
    for ac_, key in (("AC-7", "AC-7A"), ("AC-9", "AC-9A"), ("AC-13", "AC-13A")):
        assert m[ac_]["approved_amendment"] == key and m[ac_]["amended"] is True
        assert "NOT pre-registered" in m[ac_]["amendment"]
    assert all(r["original"] for k, r in m.items() if k not in ("AC-7", "AC-9", "AC-13"))


def test_acceptance_changes_no_authority_or_default():
    a = _load()["approval"]
    assert a["not_changed"]["authoritative"] == {"p4": "p4_fbb36b5102a1", "p6": "p6_682c7a465b785170",
                                                 "module": "sr-0.2", "engine": "eng-0.2"}
    assert replay.LATEST == "0.2" and plan.DEFAULT_PROFILE == "sr-0.2" and ENGINE_VERSION == "eng-0.2"
