"""sr-0.3 (13_… §19; 21_SR_0_3_FIX_PLAN.md §4): D1 window expiry while held and D2 stable POI-group identity, each
reproduced under sr-0.2 and fixed under sr-0.3, plus proof that nothing else changes. Real-data tests run short
windows of the development period (≤ 1 day each) and skip when the gated cache or the authoritative ledger is absent.
"""
from __future__ import annotations

import json
from datetime import timedelta

import pytest

from bots.tradegenome_sentinel.engine.contracts import params_hash
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest02
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as srm
from bots.tradegenome_sentinel.modules.sweep_reclaim.module import (
    MANIFEST, MANIFEST_02, MANIFEST_03, SweepReclaim, SweepReclaim02, SweepReclaim03, poi_groups,
    poi_groups_static)
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.tests.p4_fixtures import e1, e1_at, fact, path, taken, utc, zone

V02 = lambda: (SweepReclaim02(), BreakoutRetest02())  # noqa: E731
V03 = lambda: (SweepReclaim03(), BreakoutRetest02())  # noqa: E731


def _params(m):
    return {p.name: p.default for p in m.params_schema}


# ---- versions --------------------------------------------------------------------------------------------------

def test_sr03_is_a_new_version_and_the_old_ones_are_unchanged():
    assert (MANIFEST.version, MANIFEST_02.version, MANIFEST_03.version) == ("sr-0.1", "sr-0.2", "sr-0.3")
    assert MANIFEST_03 == MANIFEST_02.__class__(**{**MANIFEST_02.__dict__, "version": "sr-0.3"})
    p = _params(MANIFEST)
    assert params_hash("sweep_reclaim", "sr-0.2", p) == pl.MODULES["sweep_reclaim@sr-0.2"]  # the run's hash
    assert params_hash("sweep_reclaim", "sr-0.3", p) != params_hash("sweep_reclaim", "sr-0.2", p)
    assert SweepReclaim02.ranger is SweepReclaim03.ranger
    # the only methods sr-0.3 overrides are the two expiry guards, the grouping hook and the record-only evidence
    own = {k for k, v in vars(SweepReclaim03).items() if callable(v) or isinstance(v, staticmethod)}
    assert own == {"_poi_groups", "_stage3", "_stage4", "_window_over", "_counter"}
    assert set(vars(SweepReclaim02)) <= {"__module__", "__doc__", "manifest", "ranger", "__firstlineno__",
                                         "__static_attributes__"}


def test_the_p6_plan_default_profile_is_the_authoritative_run():
    assert pl.DEFAULT_PROFILE == "sr-0.2"
    assert pl.PROFILES["sr-0.2"] == {"ledger_run": pl.LEDGER_RUN, "ledger_sha256": pl.LEDGER_SHA256,
                                     "modules": pl.MODULES}


# ---- D1 (13_… §19.1) -------------------------------------------------------------------------------------------

def _held_across_window_end():
    """E1's long (detected 04:39; stage-3 window 04:45 … 06:30) passes EMA5 only at its 8th bar (06:30). An E8-style
    short (detected later, so stepped after the long) is open until its sweep fails at 06:30, so at T = 06:30 the
    long's pass is held, and from 06:33 nothing holds it."""
    a = e1_at
    short = fact("liq.level", "1H", "buy_side", "4168.00", a("03:00"),
                 [taken(a("04:41"), "4168.50"), ("sweep", a("04:45"), {"sweep_extreme": "4168.50", "depth": "0.50"}),
                  ("sweep_failed", a("06:30"), {})])
    sc = e1()
    return sc.but(facts=[*sc.facts, short], ema={a("06:15"): fx.D("4163.00")}, ema_default=fx.D("4170.00"))


def _records(e, cid):
    return [(r["t"][11:16], r["type"], r.get("reason") or r.get("code"),
             (r["to"][1] if r["type"] == "transition" else None)) for r in e.ledger.records
            if r.get("candidate") == cid and r["type"] in ("stay", "held", "transition")]


def test_d1_stage3_window_ending_while_held_sr02_defect_and_sr03_fix():
    sc = _held_across_window_end()
    a = e1_at
    e2, _, _ = fx.run(sc, a("04:00"), a("07:00"), mods=V02())
    e3, _, _ = fx.run(sc, a("04:00"), a("07:00"), mods=V03())
    l2 = fx.of(e2, "sweep_reclaim", "long", anchor=sc.facts[0].id)
    l3 = fx.of(e3, "sweep_reclaim", "long", anchor=sc.facts[0].id)
    r2, r3 = _records(e2, l2.id), _records(e3, l3.id)
    assert ("06:30", "held", "sr.CONFLICT_CONTEXT", None) in r2 and ("06:30", "held", "sr.CONFLICT_CONTEXT", None) in r3
    # sr-0.2: after the window's last entry the pass is still proposed, and taken once nothing holds it (D1)
    assert any(t == "06:33" and to == "htf_confirmed" for t, _, _, to in r2)
    # sr-0.3: the window ended at 06:30 (T); the candidate expires at the next instant, still held
    assert path(l3)[-1] == ("06:33", "context_confirmed", "EXPIRED", "sr.CONFIRMATION_EXPIRED")
    assert not any(to == "htf_confirmed" for *_, to in r3)
    ev = [x for x in l3.evidence if x.code == "sr.window_over"]
    assert ev and ev[-1].inputs["last_entry_instant"].endswith("06:30:00+00:00")


def test_d1_not_held_the_pass_at_the_last_entry_is_unchanged():
    """No hold: a pass at T advances in both versions (O-13), so the paths are identical."""
    a = e1_at
    sc = e1().but(ema={a("06:15"): fx.D("4163.00")}, ema_default=fx.D("4170.00"))
    e2, _, _ = fx.run(sc, a("04:00"), a("07:00"), mods=V02())
    e3, _, _ = fx.run(sc, a("04:00"), a("07:00"), mods=V03())
    p2 = path(fx.of(e2, "sweep_reclaim", "long", anchor=sc.facts[0].id))
    p3 = path(fx.of(e3, "sweep_reclaim", "long", anchor=sc.facts[0].id))
    assert p2 == p3 and ("06:30", "htf_confirmed", "DEVELOPING", "") in p3


@pytest.mark.parametrize("scenario", ["e1", "e8", "b0"])
def test_existing_golden_scenarios_give_identical_paths_under_sr03(scenario):
    a = e1_at
    if scenario == "e1":
        sc, frm, to = e1(), a("04:00"), a("05:30")
    elif scenario == "e8":
        short = fact("liq.level", "1H", "buy_side", "4168.00", a("03:00"),
                     [taken(a("04:41"), "4168.50"), ("sweep", a("04:45"), {"sweep_extreme": "4168.50", "depth": "0.50"}),
                      ("sweep_failed", a("05:15"), {})])
        base = e1()
        sc, frm, to = base.but(facts=[*base.facts, short]), a("04:00"), a("05:30")
    else:
        sc, frm, to = fx.b0(), fx.b0_at("14:00"), fx.b0_at("15:30")
    e2, out2, _ = fx.run(sc, frm, to, mods=V02())
    e3, out3, _ = fx.run(sc, frm, to, mods=V03())
    key = lambda c: (c.module_id, c.direction, c.anchors)  # noqa: E731
    assert sorted((key(c), path(c)) for c in e2.candidates()) == sorted((key(c), path(c)) for c in e3.candidates())
    assert [x.decision for x in out2.values()] == [x.decision for x in out3.values()]


# ---- D2 (13_… §19.4) -------------------------------------------------------------------------------------------

def _poi_pair():
    """Two 1H bull POIs touched in the same minute: an OB formed earlier and an FVG formed later."""
    a = e1_at
    ob = zone("ob", "1H", "bull", "4160.00", "4150.00", a("02:00"), [("touch", a("04:38"), {})], formed=a("00:00"))
    fvg = zone("fvg", "1H", "bull", "4165.00", "4160.00", a("02:00"), [("touch", a("04:38"), {})], formed=a("01:00"))
    h4 = zone("fvg", "4H", "bull", "4170.00", "4158.00", a("00:00"), [("touch", a("04:38"), {})], formed=e1_at("00:00")
              - timedelta(hours=8))
    return ob, fvg, h4


def test_d2_static_primary_is_4h_then_newer_formed_then_id_and_independent_of_t():
    ob, fvg, h4 = _poi_pair()
    sc = e1().but(facts=[ob, fvg])
    h = fx.history(sc)
    for t in (e1_at("04:39"), e1_at("05:30"), e1_at("06:00")):
        groups = poi_groups_static(h.at(t))
        assert [[z.id for z in g] for g in groups] == [[fvg.id, ob.id]]  # newer formed_at first
    sc4 = e1().but(facts=[ob, fvg, h4])
    assert [z.id for z in poi_groups_static(fx.history(sc4).at(e1_at("04:39")))[0]] == [h4.id, fvg.id, ob.id]


def test_d2_one_candidate_per_group_and_the_rank_is_only_reported():
    """The sr-0.2 primary follows the confluence count at t; under sr-0.3 the key never changes and the group's
    current lq-0.1 §1.8 rank is recorded as `sr.reported_poi`."""
    ob, fvg, _ = _poi_pair()
    sc = e1().but(facts=[ob, fvg, fact("liq.level", "1H", "buy_side", "4184.60", e1_at("03:00"))])
    e3, _, _ = fx.run(sc, e1_at("04:30"), e1_at("05:30"), mods=V03())
    pois = [c for c in e3.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "context_confirmed"]
    assert len(pois) == 1 and pois[0].anchors == (fvg.id,) and pois[0].secondary_anchors == (ob.id,)
    rep = [x for x in pois[0].evidence if x.code == "sr.reported_poi"]
    assert rep and rep[-1].inputs["identity"] == fvg.id
    assert set(rep[-1].inputs["rank_order"].split(",")) == {fvg.id, ob.id}


# ---- real data (development, short windows) --------------------------------------------------------------------

LEDGER = pl.RESEARCH / pl.LEDGER_RUN / "ledger.jsonl"
real = pytest.mark.skipif(not LEDGER.exists(), reason="the authoritative ledger / gated cache is not on this machine")


@pytest.fixture(scope="module")
def replay_env():
    from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
    from bots.tradegenome_sentinel.research import replay
    market = cx.CoinDcxXau()
    return market, replay.history(market)


def _window(env, mods, frm, to):
    from bots.tradegenome_sentinel.research import replay
    market, hist = env
    e = replay.engine(market, hist, Ledger(None), mods)
    for t in replay.instants(hist, market.calendar, utc(frm), utc(to)):
        e.evaluate(hist.at(t))
    return e


def _sr(e, direction, anchor):
    return fx.of(e, "sweep_reclaim", direction, anchor=anchor)


@real
def test_real_d1_stage4_237ad_held_past_the_window(replay_env):
    """2026-03-09: stage 4 window ends 02:15 while held. sr-0.2 keeps proposing ltf_break (held 02:18 … 03:15, as the
    authoritative ledger); sr-0.3 ends SETUP_EXPIRED at 02:18."""
    e2 = _window(replay_env, V02(), "2026-03-08T22:00", "2026-03-09T03:30")
    e3 = _window(replay_env, V03(), "2026-03-08T22:00", "2026-03-09T03:30")
    c2, c3 = _sr(e2, "long", "237ad7623f12e98c"), _sr(e3, "long", "237ad7623f12e98c")
    held2 = [r["t"][11:16] for r in e2.ledger.records if r["type"] == "held" and r["candidate"] == c2.id]
    assert "02:18" in held2 and "03:15" in held2
    assert any(h.phase == "ltf_break" and h.at.strftime("%H:%M") == "03:18" for h in c2.history)
    assert path(c3)[-1] == ("02:18", "htf_confirmed", "EXPIRED", "sr.SETUP_EXPIRED")


@real
def test_real_d1_stage3_63cb25_held_past_the_window(replay_env):
    e2 = _window(replay_env, V02(), "2026-03-11T22:00", "2026-03-12T01:30")
    e3 = _window(replay_env, V03(), "2026-03-11T22:00", "2026-03-12T01:30")
    c2, c3 = _sr(e2, "long", "63cb25f3133a9c23"), _sr(e3, "long", "63cb25f3133a9c23")
    held2 = [r["t"][11:16] for r in e2.ledger.records if r["type"] == "held" and r["candidate"] == c2.id]
    assert {"01:00", "01:03", "01:12"} <= set(held2)
    assert path(c2)[-1] == ("01:15", "context_confirmed", "EXPIRED", "sr.CONFIRMATION_EXPIRED")  # as the ledger
    assert path(c3)[-1] == ("01:03", "context_confirmed", "EXPIRED", "sr.CONFIRMATION_EXPIRED")


@real
@pytest.mark.parametrize("frm, to, members, primary", [
    ("2026-05-04T08:00", "2026-05-04T10:30", ("2ce9d259cf03b929", "6de565adeee06b61"), "2ce9d259cf03b929"),
    ("2026-05-11T11:00", "2026-05-11T13:45", ("ae0fb2a2d0183d7b", "eff2baaa1bf5abc7"), "ae0fb2a2d0183d7b")])
def test_real_d2_poi_group_gives_one_candidate(replay_env, frm, to, members, primary):
    e2 = _window(replay_env, V02(), frm, to)
    e3 = _window(replay_env, V03(), frm, to)
    in_group = lambda e: [c for c in e.candidates() if c.module_id == "sweep_reclaim"  # noqa: E731
                          and c.anchors[0] in members]
    assert sorted(c.anchors[0] for c in in_group(e2)) == sorted(members)  # sr-0.2: the defect, two candidates
    one = in_group(e3)
    assert [c.anchors[0] for c in one] == [primary] and one[0].last_reason == "sr.CONTEXT_INVALIDATED"
    refused = [r for r in e3.ledger.records if r["type"] == "seed_refused" and r["anchors"][0] in members]
    assert all(r["anchors"] == [primary] for r in refused)
