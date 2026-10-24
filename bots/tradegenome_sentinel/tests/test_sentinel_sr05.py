"""sr-0.5 / eng-0.3 (13_… §21, 12_… §23; 26_PENDING_CONDITIONS_SPEC_DRAFT.md §5, CTO approval 2026-10-17).

AC-17 fixtures: the stage-3 EMA condition is PENDING until the window's first 15M entry closes, then MET or UNMET and
never PENDING again; `sr.STAGE3_PENDING` takes `sr.EMA_AGAINST`'s place in the §5.2 order (PO-1b), and only there;
eng-0.3's rank key 4 puts "1 of 2, 1 pending" above an evaluated "1 of 2" and below "2 of 2", and orders exactly as
eng-0.2 when nothing is pending; the defaults (module set, engine, P6 profile) are unchanged. Real-data tests read the
sr-0.5 run and skip when it is not built here.
"""
from __future__ import annotations

import json
import random
from dataclasses import replace
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D
from types import SimpleNamespace
from unittest import mock

import pytest

from bots.tradegenome_sentinel.engine import lifecycle, rank
from bots.tradegenome_sentinel.engine.contracts import Evidence, Step, params_hash
from bots.tradegenome_sentinel.engine.engine import ENGINE_VERSION, Engine
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest02
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as srm
from bots.tradegenome_sentinel.modules.sweep_reclaim.module import (
    MANIFEST, MANIFEST_04, MANIFEST_05, SweepReclaim03, SweepReclaim04, SweepReclaim05)
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.research import replay as rp
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.tests.p4_fixtures import e1, e1_at

UTC = timezone.utc
PARAMS = {p.name: p.default for p in MANIFEST.params_schema}
PENDING, EMA = "sr.STAGE3_PENDING", "sr.EMA_AGAINST"


def _run(sc, frm, to, mods, version):
    h = fx.history(sc)
    cal = cx.CoinDcxCalendar()
    ledger = Ledger(None)
    e = Engine(cx.SPEC.instrument_id, cal, cx.FEES, cx.RISK_POLICY, cx.DECISION_DELAY, D("0.10"), ledger, h.versions,
               version)
    for m in mods:
        e.register(m)
    out = {}
    for entry in h._series["3M"].entries:
        t = entry.closes_at
        if frm <= t <= to and cal.closed(t) is None:
            out[t] = e.evaluate(h.at(t))
    return e, out, ledger


def _stage3_inputs(r):
    return [x["inputs"] for x in r.get("evidence") or [] if x["code"] == "sr.stage3"]


# ---- versions and defaults -------------------------------------------------------------------------------------------

def test_sr05_is_a_new_version_with_one_new_wait_code_and_only_the_stage3_hook():
    assert MANIFEST_05.version == "sr-0.5"
    assert MANIFEST_05.reason_codes == MANIFEST_04.reason_codes + (srm.ReasonCode(PENDING, "WAIT"),)
    assert replace(MANIFEST_05, version="sr-0.4", reason_codes=MANIFEST_04.reason_codes) == MANIFEST_04
    assert params_hash("sweep_reclaim", "sr-0.5", PARAMS) != params_hash("sweep_reclaim", "sr-0.4", PARAMS)
    own = {k for k, v in vars(SweepReclaim05).items() if callable(v) or isinstance(v, staticmethod)}
    assert own == {"_stage3", "_with_ema_state"}
    assert issubclass(SweepReclaim05, SweepReclaim04)


def test_defaults_are_unchanged_and_only_the_new_set_runs_on_eng_0_3():
    assert ENGINE_VERSION == "eng-0.2" and rp.LATEST == "0.2" and pl.DEFAULT_PROFILE == "sr-0.2"
    assert rp.ENGINE_FOR == {"0.5": "eng-0.3"}
    assert [type(m) for m in rp.modules("0.5")] == [SweepReclaim05, BreakoutRetest02]
    e = Engine(cx.SPEC.instrument_id, cx.CoinDcxCalendar(), cx.FEES, cx.RISK_POLICY, cx.DECISION_DELAY, D("0.10"),
               Ledger(None), {})
    assert e.versions["engine"] == "eng-0.2"
    with pytest.raises(KeyError):
        Engine(cx.SPEC.instrument_id, cx.CoinDcxCalendar(), cx.FEES, cx.RISK_POLICY, cx.DECISION_DELAY, D("0.10"),
               Ledger(None), {}, "eng-9.9")


# ---- the lifecycle on a synthetic market (e1: a 4H POI touched at 04:38, inside the 15M bar closing 04:45) -----------

@pytest.fixture(scope="module")
def e1_runs():
    a = _run(e1(), e1_at("04:00"), e1_at("05:30"), (SweepReclaim04(), BreakoutRetest02()), "eng-0.2")
    b = _run(e1(), e1_at("04:00"), e1_at("05:30"), (SweepReclaim05(), BreakoutRetest02()), "eng-0.3")
    return a, b


def test_pending_until_the_first_window_entry_closes_then_evaluated(e1_runs):
    (_, out4, led4), (_, out5, led5) = e1_runs
    poi = next(r["candidate"]["id"] for r in led5.records if r["type"] == "candidate"
               and r["candidate"]["module_id"] == "sweep_reclaim" and r["candidate"]["phase"] == "context_confirmed")
    stays = [r for r in led5.records if r["type"] == "stay" and r["candidate"] == poi]
    assert [(r["t"][11:16], r["reason"]) for r in stays] == [("04:39", PENDING)]
    assert _stage3_inputs(stays[0])[0]["ema_state"] == "pending" and _stage3_inputs(stays[0])[0]["window_entries"] == "0"
    for hm in ("04:39", "04:42"):
        a4, a5 = out4[e1_at(hm)], out5[e1_at(hm)]
        assert a4.reasons == (EMA,) and a5.reasons == (PENDING,)
        assert [k["conditions"] for k in a5.rank_keys] == ["1 of 2, 1 pending", "0 of 1", "0 of 1"]
        assert [k["conditions"] for k in a4.rank_keys] == ["1 of 2", "0 of 1", "0 of 1"]
    assert out5[e1_at("04:45")].reasons == (EMA,)  # the sweep context's first window entry has closed: UNMET


def test_once_evaluated_never_pending_again_and_ema_state_follows_its_definition(e1_runs):
    (_, _, _), (_, _, led5) = e1_runs
    seen = {}
    for r in led5.records:
        for i in _stage3_inputs(r):
            cid = r["candidate"]["id"] if r["type"] == "candidate" else r["candidate"]
            assert (i["ema_state"] == "pending") == (i["window_entries"] == "0")
            if i["ema_state"] != "pending":
                seen[cid] = True
            else:
                assert cid not in seen, "PENDING after the condition was evaluated"
            if r.get("reason") == PENDING:
                assert i["ema_state"] == "pending"


def test_lifecycles_equal_sr04_on_the_golden_scenarios_apart_from_the_pending_reason():
    for sc, frm, to in ((e1(), e1_at("04:00"), e1_at("06:30")), (fx.e1(target="4171.00"), e1_at("04:00"), e1_at("06:30")),
                        (fx.b0(), fx.b0_at("00:00"), fx.b0_at("23:00"))):
        e4, _, _ = _run(sc, frm, to, (SweepReclaim04(), BreakoutRetest02()), "eng-0.2")
        e5, _, _ = _run(sc, frm, to, (SweepReclaim05(), BreakoutRetest02()), "eng-0.3")
        key = lambda c: (c.module_id, c.direction, c.anchors, c.detected_at)  # noqa: E731
        p4 = {key(c): [(h.at, h.state, h.phase, h.reason) for h in c.history] for c in e4.candidates()}
        p5 = {key(c): [(h.at, h.state, h.phase, h.reason) for h in c.history] for c in e5.candidates()}
        assert p4 == p5


# ---- §5.2 precedence and the step itself (the parent step is stubbed; the pending test is sr-0.5's own) ---------------

def _step(reason, conditions, polarity="against"):
    ev = Evidence("sr.stage3", polarity, "derived", datetime(2026, 1, 5, 4, 39, tzinfo=UTC),
                  inputs={"class": "WITH_TREND", "window_entries": "0", "close": "none", "ema5": "1"},
                  provider="context:ema5(15M)")
    return Step("stay", reason, evidence=(ev,), conditions=conditions)


def _ctx(closed_15m: int):
    t0 = datetime(2026, 1, 5, 4, 45, tzinfo=UTC)
    entries = [SimpleNamespace(closes_at=t0 + timedelta(minutes=15 * i)) for i in range(closed_15m)]
    return SimpleNamespace(entries=lambda tf: entries), SimpleNamespace(confirmed=datetime(2026, 1, 5, 4, 38, tzinfo=UTC))


@pytest.mark.parametrize("parent, closed, want_reason, want_conditions, want_state", [
    (("sr.COUNTERTREND_NEEDS_SWEEP", (1, 4)), 0, "sr.COUNTERTREND_NEEDS_SWEEP", (1, 4, 1), "pending"),
    (("sr.NO_TARGET", (0, 2)), 0, "sr.NO_TARGET", (0, 2, 1), "pending"),
    ((EMA, (1, 2)), 0, PENDING, (1, 2, 1), "pending"),
    ((EMA, (2, 4)), 0, PENDING, (2, 4, 1), "pending"),  # PO-1b: pending leads the missing 15M break
    ((EMA, (1, 2)), 1, EMA, (1, 2), "unmet"),
    (("sr.COUNTERTREND_NEEDS_15M_BREAK", (3, 4)), 1, "sr.COUNTERTREND_NEEDS_15M_BREAK", (3, 4), "met"),
])
def test_reason_precedence_and_counts(parent, closed, want_reason, want_conditions, want_state):
    reason, conditions = parent
    polarity = "for" if want_state == "met" else "against"
    ctx, c = _ctx(closed)
    with mock.patch.object(SweepReclaim03, "_stage3", lambda *a, **k: _step(reason, conditions, polarity)):
        st = SweepReclaim05()._stage3(None, ctx, c, PARAMS, ())
    assert (st.reason, st.conditions) == (want_reason, want_conditions)
    assert [e.inputs["ema_state"] for e in st.evidence if e.code == "sr.stage3"] == [want_state]
    assert lifecycle._conditions_ok(st.conditions)


def test_end_and_advance_steps_are_not_relabelled():
    ctx, c = _ctx(0)
    end = Step("end", "sr.CONFIRMATION_EXPIRED", to_state="EXPIRED")
    with mock.patch.object(SweepReclaim03, "_stage3", lambda *a, **k: end):
        assert SweepReclaim05()._stage3(None, ctx, c, PARAMS, ()) == end


def test_a_held_pending_candidate_keeps_the_conflict_code_and_its_pending_count():
    """C4 keeps a held stay's conditions and replaces its reason with the conflict code (WAIT kind, unchanged)."""
    assert MANIFEST_05.reason(PENDING).kind == "WAIT" and MANIFEST_05.reason("sr.CONFLICT_CONTEXT").kind == "WAIT"
    st = _step(PENDING, (1, 2, 1))
    held = replace(st, reason=MANIFEST_05.conflict_code)
    assert (held.reason, held.conditions) == ("sr.CONFLICT_CONTEXT", (1, 2, 1))


# ---- eng-0.3 rank key 4 and validation ---------------------------------------------------------------------------------

def _cand(conditions, cid="a", state="DEVELOPING", at=datetime(2026, 1, 5, tzinfo=UTC)):
    return SimpleNamespace(state=state, evidence=(), conditions=conditions, detected_at=at, id=cid)


def test_pending_is_neither_met_nor_failed():
    pending, failed, met = _cand((1, 2, 1), "c"), _cand((1, 2), "a"), _cand((2, 2), "b")
    order = sorted([failed, met, pending], key=lambda c: rank.rank_key_03(c, None))
    assert [c.id for c in order] == ["b", "c", "a"]
    assert rank.rank_view_03(pending, None)["conditions"] == "1 of 2, 1 pending"
    assert rank.rank_view_03(failed, None) == rank.rank_view(failed, None)


def test_without_pending_and_with_declared_conditions_eng_0_3_orders_exactly_as_eng_0_2():
    rng = random.Random(7)
    for _ in range(300):
        cs = []
        for i in range(rng.randint(2, 7)):
            d = rng.choice([1, 2, 3, 4])
            conds = (rng.randint(0, d), d)
            cs.append(_cand(conds, f"{i:02d}", rng.choice(["DETECTED", "DEVELOPING"]),
                            datetime(2026, 1, 5, tzinfo=UTC) + timedelta(minutes=rng.choice([0, 3]))))
        two = sorted(cs, key=lambda c: rank.rank_key(c, None))
        three = sorted(cs, key=lambda c: rank.rank_key_03(c, None))
        padded = sorted(cs, key=lambda c: rank.rank_key_03(replace_conditions(c), None))
        assert [c.id for c in two] == [c.id for c in three] == [c.id for c in padded]


def test_no_declared_conditions_rank_above_zero_met_under_eng_0_3_as_specified():
    """26_ §5.3: key 4 is (0, 0) when declared = 0. eng-0.2 ties "no conditions" with "0 of d" (both 0); eng-0.3 puts
    "no conditions" first, because "0 of d" has d failed conditions. This holds with nothing pending."""
    none, zero = _cand(None, "b"), _cand((0, 2), "a")
    assert [c.id for c in sorted([none, zero], key=lambda c: rank.rank_key(c, None))] == ["a", "b"]  # tie -> id
    assert [c.id for c in sorted([none, zero], key=lambda c: rank.rank_key_03(c, None))] == ["b", "a"]


def replace_conditions(c):
    return SimpleNamespace(**{**vars(c), "conditions": None if c.conditions is None else (*c.conditions, 0)})


@pytest.mark.parametrize("conditions, ok", [((1, 2), True), ((0, 0), True), ((3, 2), False), ((1, 2, 1), True),
                                            ((2, 2, 1), False), ((1, 2, -1), False), ((-1, 2, 0), False),
                                            ((1, 2, 0, 0), False)])
def test_conditions_validation(conditions, ok):
    assert lifecycle._conditions_ok(conditions) is ok


# ---- the sr-0.5 run (real data) ----------------------------------------------------------------------------------------

def _sr05_run():
    root = pl.RESEARCH
    for p in sorted(root.glob("p4_*/summary.json")):
        s = json.loads(p.read_text(encoding="utf-8"))
        if s.get("versions", {}).get("engine") == "eng-0.3" and (p.parent / "ledger.jsonl").exists():
            return p.parent
    return None


@pytest.fixture(scope="module")
def sr05():
    run = _sr05_run()
    if run is None:
        pytest.skip("the sr-0.5 run is not built here")
    reason, phase, out = {}, {}, []
    for line in (run / "ledger.jsonl").read_text(encoding="utf-8").splitlines():
        r = json.loads(line)
        if r["type"] == "candidate":
            reason[r["candidate"]["id"]], phase[r["candidate"]["id"]] = r["reason"], r["candidate"]["phase"]
        elif r["type"] == "transition":
            reason[r["candidate"]], phase[r["candidate"]] = r["reason"], r["to"][1]
        elif r["type"] == "stay":
            reason[r["candidate"]] = r["reason"]
        elif r["type"] == "assessment":
            out.append((r, {k["id"]: (reason[k["id"]], phase[k["id"]], k["conditions"]) for k in r["rank_keys"]}))
    return run, out


def test_real_the_new_reason_appears_only_with_a_pending_count_and_never_past_stage3(sr05):
    _, out = sr05
    n_pending = n_new = 0
    for _, cands in out:
        for reason, ph, cond in cands.values():
            pending = bool(cond) and cond.endswith("1 pending")
            n_pending += pending
            n_new += reason == PENDING
            assert reason != EMA or not pending
            assert reason != PENDING or pending
            assert not pending or ph == "context_confirmed"
    assert (n_pending, n_new) == (526, 265)


def test_real_summary_records_eng_0_3_and_sr_0_5(sr05):
    run, _ = sr05
    s = json.loads((run / "summary.json").read_text(encoding="utf-8"))
    assert s["versions"]["engine"] == "eng-0.3" and "sweep_reclaim@sr-0.5" in s["versions"]["modules"]
    assert s["module_defects"] == 0 and s["instants"] == 40412
