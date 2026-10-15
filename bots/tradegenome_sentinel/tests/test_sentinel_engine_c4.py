"""eng-0.2 (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §20): the C4 same-module hold reports the conflict code.

While two candidates of one module in opposite directions are both at or past `conflict_from_phase`, no stage
result is reported (13_… §5.2 "stay (no stage is evaluated) sr.CONFLICT_CONTEXT"; §14 C4) and no phase advances;
terminal and expiry ends still apply. The synthetic scenario of `engine_scenario`: fake_beta short (F2) and long (F3)
are both past `settle` from 02:45 until the long's zone is mitigated at 03:00."""
from __future__ import annotations

from dataclasses import replace

import pytest

from bots.tradegenome_sentinel.engine.contracts import ReasonCode, Step
from bots.tradegenome_sentinel.tests import engine_scenario as sc
from bots.tradegenome_sentinel.tests.fakes import fake_beta
from bots.tradegenome_sentinel.tests.fakes.fake_alpha import FakeAlpha
from bots.tradegenome_sentinel.tests.fakes.fake_beta import FakeBeta

CODE = fake_beta.MANIFEST.conflict_code


@pytest.fixture(scope="module")
def scenario():
    return sc.run()


def cand(e, module_id, direction):
    return next(c for c in e.candidates() if c.module_id == module_id and c.direction == direction)


def records(e, cid, *types):
    return [r for r in e.ledger.records if r.get("candidate") == cid and r["type"] in types]


def hm(r):
    return r["t"][11:16]


def test_a_blocking_opposite_conflict_starts_when_both_reach_the_conflict_phase(scenario):
    e, out = scenario
    assert [c.kind for c in out[sc.at(2, 42)].conflicts] == []
    assert [(c.kind, c.blocking) for c in out[sc.at(2, 45)].conflicts] == [("held", True)]
    assert [(c.kind, c.blocking) for c in out[sc.at(2, 57)].conflicts] == [("held", True)]
    assert out[sc.at(3, 3)].conflicts == ()


def test_no_phase_advances_while_held_and_the_proposal_is_kept_in_a_held_record(scenario):
    e, _ = scenario
    long = cand(e, "fake_beta", "long")
    assert [(h.at, h.phase) for h in long.history if sc.at(2, 45) <= h.at < sc.at(3)] == [(sc.at(2, 45), "settle")]
    held = records(e, long.id, "held")
    assert [hm(r) for r in held] == ["02:45", "02:48", "02:51", "02:54", "02:57"]
    assert all(r["code"] == CODE and r["proposal"]["kind"] == "advance" for r in held)  # the advance-hold path


def test_a_held_stay_reports_the_conflict_code_and_keeps_levels_conditions_and_evidence(scenario):
    e, out = scenario
    short = cand(e, "fake_beta", "short")
    stays = [(hm(r), r["reason"]) for r in records(e, short.id, "stay") if "02:45" <= hm(r) <= "03:03"]
    assert stays == [("02:48", CODE), ("03:03", "fb.NOT_READY")]  # eng-0.1 recorded fb.NOT_READY throughout
    rec = next(r for r in records(e, short.id, "stay") if hm(r) == "02:48")
    assert rec["evidence"] and rec["evidence"][0]["code"] == "against.regime_label"  # the module's own items
    assert not rec["engine_reason"]
    keys = {k["id"]: k for k in out[sc.at(2, 48)].rank_keys}
    assert keys[short.id]["conditions"] == "1 of 2"  # conditions of the stay are kept (rank key 4 unchanged)
    assert [h.phase for h in short.history if sc.at(2, 48) <= h.at < sc.at(3, 15)] == []


def test_the_conflict_ends_and_normal_evaluation_resumes(scenario):
    e, out = scenario
    long, short = cand(e, "fake_beta", "long"), cand(e, "fake_beta", "short")
    assert [(h.at, h.state, h.reason) for h in long.history][-1] == (sc.at(3), "EXPIRED", "fb.MITIGATED")  # end passes
    assert out[sc.at(3, 3)].reasons[:1] != (CODE,)
    assert [(h.at.strftime("%H:%M"), h.phase) for h in short.history if h.at >= sc.at(3)] == \
        [("03:15", "ready"), ("04:00", "ready")]  # advances again once unblocked, then its own terminal


def test_a_candidate_without_an_opposite_one_keeps_its_stage_reasons():
    fs = {k: v for k, v in sc.facts().items() if k != "F3"}  # no bull zone: no long fake_beta, no conflict
    e, h = sc.engine(hist=sc.history(fs=fs))
    out = {t: e.evaluate(h.at(t)) for t in sc.instants()}
    assert not any(r["type"] == "held" for r in e.ledger.records)
    assert not any(a.conflicts for a in out.values() if any(c.kind == "held" for c in a.conflicts))
    assert all(r.get("reason") != CODE for r in e.ledger.records if r["type"] in ("stay", "transition"))
    short = cand(e, "fake_beta", "short")
    assert [(h.at.strftime("%H:%M"), h.phase, h.reason) for h in short.history][2:] == [
        ("02:45", "settle", "fb.NOT_RANGING"), ("02:45", "regime_ok", "fb.NOT_READY"), ("03:15", "ready", "fb.WAITING"),
        ("04:00", "ready", "fb.ZONE_INVALID")]
    full, _ = sc.run()
    alpha = cand(full, "fake_alpha", "long")  # a module without conflict_from_phase is never re-coded
    assert all(r["reason"] != CODE for r in records(full, alpha.id, "stay"))
    assert [r["reason"] for r in records(full, alpha.id, "stay")] == \
        [r["reason"] for r in records(e, cand(e, "fake_alpha", "long").id, "stay")]


class _BetaWithU(FakeBeta):
    """fake_beta whose short reports an evaluability (U) code while held: it must outrank the conflict."""
    manifest = replace(fake_beta.MANIFEST, reason_codes=fake_beta.MANIFEST.reason_codes
                       + (ReasonCode("fb.DATA_U", "UNEVALUABLE"),))

    def step(self, c, ctx, params):
        st = super().step(c, ctx, params)
        window = sc.at(2, 48) <= ctx.t < sc.at(3)
        if c.direction == "short" and c.phase == "regime_ok" and st.kind == "stay" and window:
            return Step("stay", "fb.DATA_U", evidence=st.evidence)
        return st


def test_an_evaluability_code_outranks_the_conflict_code():
    e, h = sc.engine(modules=(FakeAlpha(), _BetaWithU()))
    for t in sc.instants():
        e.evaluate(h.at(t))
    short = cand(e, "fake_beta", "short")
    assert [(hm(r), r["reason"]) for r in records(e, short.id, "stay") if "02:45" <= hm(r) <= "03:03"] == \
        [("02:48", "fb.DATA_U"), ("03:00", CODE), ("03:03", "fb.NOT_READY")]  # 03:00: U no longer reported, still held
