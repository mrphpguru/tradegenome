"""P3 acceptance, part 2: a third fake module (scripted gamma, a graph starting DEVELOPING) added after the engine
core was frozen. Every invalid proposal is rejected, logged as a module defect and leaves the candidate unchanged."""
from __future__ import annotations

import ast
from datetime import timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, DEVELOPING, EXPIRED, INVALIDATED, LONG, Evidence, Levels, Seed, Step, Target)
from bots.tradegenome_sentinel.tests import engine_scenario as sc
from bots.tradegenome_sentinel.tests.fakes import fake_gamma
from bots.tradegenome_sentinel.tests.fakes.fake_alpha import FakeAlpha
from bots.tradegenome_sentinel.tests.fakes.fake_gamma import FakeGamma

PKG = Path(__file__).resolve().parents[1]
F = sc.facts()
L1, TGT = F["L1"].id, F["TGT_UP"].id
T1, T2, T3, T4 = sc.at(2, 6), sc.at(2, 9), sc.at(2, 12), sc.at(2, 15)


def seed(phase="g_open", anchors=(L1,), direction=LONG, reason="fg.WAITING", evidence=()):
    return Seed(anchors, direction, phase, reason, evidence)


def levels(t, stop="3990.00", target="9000.00"):
    return Levels(Decimal("4000.00"), Decimal(stop), "fixed", (Target(Decimal(target), TGT),), t + timedelta(hours=1))


def run(seeds, steps, times, lifetime=None, with_alpha=False):
    h = sc.history()
    mods = ([FakeAlpha()] if with_alpha else []) + [FakeGamma(seeds, steps, lifetime)]
    e, _ = sc.engine(hist=h, modules=mods)
    out = [e.evaluate(h.at(t)) for t in times]
    return e, h, out


def gamma(e):
    return [c for c in e.candidates() if c.module_id == "fake_gamma"]


def defects(e):
    return [r for r in e.ledger.records if r["type"] == "module_defect"]


def rules(e):
    return [v[0] for r in defects(e) for v in r["violations"]]


# ---- a third graph through the unchanged core -------------------------------------------------------------------

def test_a_third_module_with_a_new_graph_runs_through_the_same_core():
    steps = {T2: {L1: Step("advance", "fg.WAITING", to_state=DEVELOPING, to_phase="g_mid")},
             T3: {L1: Step("advance", "fg.WAITING", to_state=AWAITING, to_phase="g_armed", levels=levels(T3))},
             T4: {L1: Step("end", "fg.GONE", to_state=INVALIDATED)}}
    e, _, out = run({T1: [seed()]}, steps, [T1, T2, T3, T4], with_alpha=True)
    (g,) = gamma(e)
    assert [(h.phase, h.state) for h in g.history] == [
        ("g_open", DEVELOPING), ("g_mid", DEVELOPING), ("g_armed", AWAITING), ("g_armed", INVALIDATED)]
    assert defects(e) == []
    alpha = next(c for c in e.candidates() if c.module_id == "fake_alpha")
    assert alpha.anchors == g.anchors and alpha.direction == g.direction and alpha.id != g.id
    assert out[0].clusters == (tuple(sorted((alpha.id, g.id))),)  # one cluster, two separate records
    assert out[2].decision == "WATCH" and out[2].best == g.id


def test_the_core_names_nothing_from_gamma_either():
    m = fake_gamma.manifest()
    names = {m.module_id, m.reason_prefix} | {p for p, _ in m.phases} | {r.code for r in m.reason_codes}
    for d in ("engine", "context", "instrument"):
        for f in sorted((PKG / d).glob("*.py")):
            consts = {n.value for n in ast.walk(ast.parse(f.read_text(encoding="utf-8")))
                      if isinstance(n, ast.Constant) and isinstance(n.value, str)}
            assert not consts & names, f.name


# ---- invalid proposals: rejected, logged, never repaired --------------------------------------------------------

def assert_rejected(steps_at_t2, rule, phase="g_open", state=DEVELOPING):
    e, _, _ = run({T1: [seed()]}, {T2: {L1: steps_at_t2}}, [T1, T2])
    (g,) = gamma(e)
    assert (g.phase, g.state, len(g.history)) == (phase, state, 1), "candidate changed"
    assert rule in rules(e), rules(e)
    d = defects(e)[0]
    assert d["module_id"] == "fake_gamma" and d["where"] == "step" and d["candidate"] == g.id and d["proposal"]
    return e


def test_a_phase_skip_is_rejected():
    assert_rejected(Step("advance", "fg.WAITING", to_state=AWAITING, to_phase="g_armed", levels=levels(T2)),
                    "phase_skip")


def test_a_state_skip_is_rejected():
    assert_rejected(Step("advance", "fg.WAITING", to_state=ACTIONABLE, to_phase="g_mid", levels=levels(T2)),
                    "state_skip")


def test_backward_phase_movement_is_rejected():
    steps = {T2: {L1: Step("advance", "fg.WAITING", to_state=DEVELOPING, to_phase="g_mid")},
             T3: {L1: Step("advance", "fg.WAITING", to_state=DEVELOPING, to_phase="g_open")}}
    e, _, _ = run({T1: [seed()]}, steps, [T1, T2, T3])
    (g,) = gamma(e)
    assert g.phase == "g_mid" and "backward_phase" in rules(e)


def test_future_dated_evidence_is_rejected_at_runtime():
    future = Evidence("fg.peek", "for", "derived", T2 + timedelta(minutes=1), provider="test")
    e = assert_rejected(Step("stay", "fg.WAITING", evidence=(future,)), "future_evidence")
    assert all(ev["observed_at"] <= r["t"] for r in e.ledger.records if r["type"] != "module_defect"
               for ev in r.get("evidence") or [])


def test_evidence_on_a_fact_not_yet_confirmed_is_rejected():
    early = Evidence("fg.fact", "for", "fact", sc.at(0, 30), (L1,))  # L1 confirms at 01:00
    e, _, _ = run({sc.at(0, 30): [seed(anchors=(F["TGT_UP"].id,), evidence=(early,))]}, {}, [sc.at(0, 30)])
    assert gamma(e) == [] and "evidence_fact_not_visible" in rules(e)


def test_a_seed_on_an_anchor_not_yet_confirmed_is_rejected():
    e, _, _ = run({sc.at(0, 30): [seed()]}, {}, [sc.at(0, 30)])
    assert gamma(e) == [] and "anchor_not_visible" in rules(e) and defects(e)[0]["where"] == "seed"


def test_undeclared_reasons_and_wrong_end_kinds_are_rejected():
    assert_rejected(Step("stay", "fg.NOT_DECLARED"), "undeclared_reason")
    assert_rejected(Step("stay", "zz.WAITING"), "undeclared_reason")
    assert_rejected(Step("end", "fg.GONE", to_state=EXPIRED), "reason_kind")  # GONE is an INVALIDATED code


def test_levels_are_required_and_checked_from_awaiting_on():
    steps = {T2: {L1: Step("advance", "fg.WAITING", to_state=DEVELOPING, to_phase="g_mid")},
             T3: {L1: Step("advance", "fg.WAITING", to_state=AWAITING, to_phase="g_armed")}}
    e, _, _ = run({T1: [seed()]}, steps, [T1, T2, T3])
    assert gamma(e)[0].phase == "g_mid" and "levels_missing" in rules(e)
    steps[T3] = {L1: Step("advance", "fg.WAITING", to_state=AWAITING, to_phase="g_armed",
                          levels=levels(T3, stop="4010.00"))}
    e, _, _ = run({T1: [seed()]}, steps, [T1, T2, T3])
    assert gamma(e)[0].phase == "g_mid" and "stop_on_wrong_side" in rules(e)


def test_no_transition_after_a_terminal_state():
    e, h, _ = run({T1: [seed()]}, {T2: {L1: Step("end", "fg.GONE", to_state=INVALIDATED)}}, [T1, T2])
    (g,) = gamma(e)
    assert g.state == INVALIDATED
    assert not e.apply_step(g.id, h.at(T3), Step("advance", "fg.WAITING", to_state=DEVELOPING, to_phase="g_mid"))
    assert gamma(e)[0] == g and "post_terminal" in rules(e)


def test_a_module_exception_is_a_logged_defect_not_a_crash():
    class Broken(FakeGamma):
        def seed(self, ctx, params):
            raise RuntimeError("boom")

    h = sc.history()
    e, _ = sc.engine(hist=h, modules=[Broken({}, {})])
    a = e.evaluate(h.at(T1))
    assert a.defects == 1 and defects(e)[0]["violations"] == [["module_exception", "RuntimeError: boom"]]


def test_a_used_anchor_is_refused_and_a_repeated_seed_is_one_candidate():
    e, _, _ = run({T1: [seed(), seed()], T3: [seed()]}, {T2: {L1: Step("end", "fg.GONE", to_state=INVALIDATED)}},
                  [T1, T2, T3])
    assert len(gamma(e)) == 1
    assert [r["code"] for r in e.ledger.records if r["type"] == "seed_refused"] == ["fg.USED"]


def test_the_engine_enforces_the_declared_lifetime():
    e, _, out = run({T1: [seed()]}, {}, [T1, T1 + timedelta(minutes=27), T1 + timedelta(minutes=30)], lifetime=30)
    (g,) = gamma(e)
    assert [(h.state, h.reason) for h in g.history] == [(DEVELOPING, "fg.WAITING"), (EXPIRED, "ENGINE.LIFETIME")]
    assert g.history[-1].at == T1 + timedelta(minutes=30) and out[-1].closed_since_last[0]["reason"] == "ENGINE.LIFETIME"
