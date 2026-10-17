"""sr-0.4 (13_… §20; CTO decision 2026-10-17): sr-0.3's window expiry (D1) with the POI-group primary ranked once, by
the full lq-0.1 §1.8 rank as of the group's seed instant (D2 option (b)). Proves: the primary is frozen while the
current rank changes, a group never proposes a second candidate, the governing zone never changes, the as-of rank
inputs equal a real context at the seed instant, and the 2026-05-11 group keeps the OB through 13:30. Real-data tests
use short windows of the development period and skip when the gated cache or the authoritative ledger is absent.
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta, timezone

import pytest

from bots.tradegenome_sentinel.engine.contracts import params_hash
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.modules import common as cm
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest02
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as srm
from bots.tradegenome_sentinel.modules.sweep_reclaim.module import (
    MANIFEST, MANIFEST_03, MANIFEST_04, AsOf, SweepReclaim03, SweepReclaim04, poi_confluence, poi_groups,
    poi_groups_at_seed)
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.tests.p4_fixtures import e1, e1_at, fact, path, utc, zone

V02 = lambda: (srm.SweepReclaim02(), BreakoutRetest02())  # noqa: E731
V03 = lambda: (SweepReclaim03(), BreakoutRetest02())  # noqa: E731
V04 = lambda: (SweepReclaim04(), BreakoutRetest02())  # noqa: E731
PARAMS = {p.name: p.default for p in MANIFEST.params_schema}


# ---- versions --------------------------------------------------------------------------------------------------

def test_sr04_is_a_new_version_and_only_the_grouping_hook_differs_from_sr03():
    assert (MANIFEST_03.version, MANIFEST_04.version) == ("sr-0.3", "sr-0.4")
    assert MANIFEST_04 == MANIFEST_03.__class__(**{**MANIFEST_03.__dict__, "version": "sr-0.4"})
    assert params_hash("sweep_reclaim", "sr-0.4", PARAMS) != params_hash("sweep_reclaim", "sr-0.3", PARAMS)
    own = {k for k, v in vars(SweepReclaim04).items() if callable(v) or isinstance(v, staticmethod)}
    assert own == {"_poi_groups"}
    assert SweepReclaim04.ranger is SweepReclaim03.ranger is cm.reference_range
    assert SweepReclaim03()._poi_groups.__func__ is SweepReclaim03._poi_groups  # sr-0.3 keeps its static keys


# ---- D2 option (b), synthetic: the rank at the seed instant, frozen --------------------------------------------

def _flip():
    """Two 1H bull POIs touched in the same minute (seed instant 04:39). An active 1H sell-side level inside the older
    OB gives the OB one more confluence item at 04:39, so the seed-instant rank puts the OB first. The level expires at
    04:50; from then on the current rank ties on confluence and puts the newer FVG first (the sr-0.2 re-rank)."""
    a = e1_at
    ob = zone("ob", "1H", "bull", "4160.00", "4150.00", a("02:00"), [("touch", a("04:38"), {})], formed=a("00:00"))
    fvg = zone("fvg", "1H", "bull", "4165.00", "4160.00", a("02:00"), [("touch", a("04:38"), {})], formed=a("01:00"))
    lvl = fact("liq.level", "1H", "sell_side", "4155.00", a("03:00"), [("expired", a("04:50"), {})])
    return e1().but(facts=[ob, fvg, lvl]), ob, fvg


def test_d2b_primary_is_the_seed_instant_rank_and_stays_frozen_when_the_current_rank_changes():
    sc, ob, fvg = _flip()
    h = fx.history(sc)
    ids = lambda gs: [[z.id for z in g] for g in gs]  # noqa: E731
    assert ids(poi_groups(h.at(e1_at("04:39")), PARAMS, ranger=cm.reference_range)) == [[ob.id, fvg.id]]
    for hm in ("04:51", "05:00", "05:30"):
        ctx = h.at(e1_at(hm))
        assert ids(poi_groups(ctx, PARAMS, ranger=cm.reference_range)) == [[fvg.id, ob.id]]  # the current rank flips
        assert ids(poi_groups_at_seed(ctx, PARAMS)) == [[ob.id, fvg.id]]  # the identity does not
    assert ids(poi_groups_at_seed(h.at(e1_at("04:39")), PARAMS)) == [[ob.id, fvg.id]]  # at s the two agree


def test_d2b_the_group_proposes_one_key_at_every_instant_and_never_a_second_candidate():
    sc, ob, fvg = _flip()
    h = fx.history(sc)
    m = SweepReclaim04()
    for hm in ("04:39", "04:51", "05:00", "05:30"):
        pois = [s for s in m.seed(h.at(e1_at(hm)), PARAMS) if s.phase == "context_confirmed"]
        assert [(s.anchors, s.secondary_anchors) for s in pois] == [((ob.id,), (fvg.id,))], hm
    e2, _, _ = fx.run(sc, e1_at("04:30"), e1_at("05:30"), mods=V02())
    e4, _, _ = fx.run(sc, e1_at("04:30"), e1_at("05:30"), mods=V04())
    group = lambda e: [c for c in e.candidates() if c.module_id == "sweep_reclaim"  # noqa: E731
                       and c.history[0].phase == "context_confirmed"]
    assert sorted(c.anchors[0] for c in group(e2)) == sorted([ob.id, fvg.id])  # sr-0.2: the duplicate
    one = group(e4)
    assert [(c.anchors, c.secondary_anchors) for c in one] == [((ob.id,), (fvg.id,))]
    assert not [r for r in e4.ledger.records if r["type"] in ("candidate", "seed_refused")
                and fvg.id in (r.get("anchors") or (r.get("candidate") or {}).get("anchors") or [])
                and (r.get("anchors") or r["candidate"]["anchors"])[0] == fvg.id]


def test_d2b_the_governing_zone_is_the_frozen_primary_at_every_step():
    sc, ob, fvg = _flip()
    e4, _, _ = fx.run(sc, e1_at("04:30"), e1_at("05:30"), mods=V04())
    c = fx.of(e4, "sweep_reclaim", "long", anchor=ob.id)
    recs = [r for r in e4.ledger.records if r.get("candidate") in (c.id, {"id": c.id}) or
            (r["type"] == "candidate" and r["candidate"]["id"] == c.id)]
    assert recs and c.anchors == (ob.id,)
    touches = [e for r in recs for e in (r.get("evidence") or []) if e["code"] == "sr.poi_touch"]
    assert all(e["fact_ids"] == [ob.id] for e in touches)
    reported = [e for r in recs for e in (r.get("evidence") or []) if e["code"] == "sr.reported_poi"]
    assert reported and all(e["inputs"]["identity"] == ob.id for e in reported)  # identity fixed, rank only reported
    # a stay is written only when its reason changes, so the latest rank is read from the candidate's current evidence
    now = [e.inputs for e in c.evidence if e.code == "sr.reported_poi"]
    assert now == [{**now[0], "identity": ob.id, "reported": fvg.id}]  # the current rank has moved to the FVG


def test_d2b_seed_instant_inputs_equal_a_context_built_at_that_instant():
    """AsOf(ctx at t, s) reports the facts, their states and the structure events of the context at s (the stub's ATR
    is a constant table, so ATR parity is proved on real data below)."""
    sc, ob, fvg = _flip()
    h = fx.history(sc)
    s = e1_at("04:39")
    at_s = h.at(s)
    for hm in ("04:51", "05:30"):
        view = AsOf(h.at(e1_at(hm)), s)
        assert [(f.id, f.state, f.events) for f in view.facts()] == [(f.id, f.state, f.events) for f in at_s.facts()]
        assert view.structure_events("4H") == tuple(e for e in at_s.structure_events("4H") if e.at <= s)
        assert [poi_confluence(view, z, PARAMS, cm.reference_range) for z in (ob, fvg)] == \
               [poi_confluence(at_s, z, PARAMS, cm.reference_range) for z in (ob, fvg)]


def test_d2b_fact_state_replica_equals_the_fact_model_for_every_event_kind():
    a = e1_at
    kinds = ["taken", "sweep", "run", "expired", "gap", "sweep_failed", "sweep_unresolved", "touch", "invalid",
             "mitigated", "ce", "fill", "pooled"]
    f = fact("liq.level", "1H", "sell_side", "4155.00", a("01:00"),
             [(k, a("01:00") + timedelta(minutes=10 * (i + 1)), {}) for i, k in enumerate(kinds)])
    view = fx.history(e1().but(facts=[f])).at(a("06:00")).fact(f.id)
    for m in range(0, 160, 5):
        s = a("00:55") + timedelta(minutes=m)
        assert srm._state_at(view, s) == f.state_at(s), s


# ---- D1 is sr-0.3's -------------------------------------------------------------------------------------------

def test_d1_expiry_is_inherited_unchanged_from_sr03():
    from bots.tradegenome_sentinel.tests.test_sentinel_sr03 import _held_across_window_end
    sc = _held_across_window_end()
    e3, _, _ = fx.run(sc, e1_at("04:00"), e1_at("07:00"), mods=V03())
    e4, _, _ = fx.run(sc, e1_at("04:00"), e1_at("07:00"), mods=V04())
    l3 = fx.of(e3, "sweep_reclaim", "long", anchor=sc.facts[0].id)
    l4 = fx.of(e4, "sweep_reclaim", "long", anchor=sc.facts[0].id)
    assert path(l3) == path(l4) and path(l4)[-1][3] == "sr.CONFIRMATION_EXPIRED"


# ---- real data (development, short windows) --------------------------------------------------------------------

LEDGER = pl.RESEARCH / pl.LEDGER_RUN / "ledger.jsonl"
real = pytest.mark.skipif(not LEDGER.exists(), reason="the authoritative ledger / gated cache is not on this machine")
UTC = timezone.utc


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


def _sr02_groups():
    """The 12 multi-member development POI groups: sr-0.2's first candidate (seeded at the group's seed instant)."""
    out = {}
    for line in LEDGER.read_text(encoding="utf-8").splitlines():
        if '"type":"candidate"' not in line:
            continue
        r = json.loads(line)
        c = r["candidate"]
        if c["module_id"] == "sweep_reclaim" and r["reason"] == "sr.CONTEXT_CONFIRMED" and c["secondary_anchors"]:
            key = (c["direction"], tuple(sorted(c["anchors"] + c["secondary_anchors"])))
            out.setdefault(key, (datetime.fromisoformat(c["detected_at"]), c["anchors"][0]))
    return out


@real
def test_real_d2b_seed_instant_rank_equals_the_real_context_at_s_for_every_development_group(replay_env):
    """For all 12 groups and t up to 3 h after the seed instant s: the as-of inputs (facts and states, ATR, 4H
    structure events) and every member's confluence equal the real context at s, and the frozen primary is sr-0.2's
    seed-time primary."""
    _, hist = replay_env
    groups = _sr02_groups()
    assert len(groups) == 12
    for (direction, members), (s, primary) in groups.items():
        at_s = hist.at(s)
        zs = [at_s.fact(fid) for fid in members]
        want = [poi_confluence(at_s, z, PARAMS, cm.reference_range) for z in zs]
        for dt in (0, 30, 90, 180):
            t = s + timedelta(minutes=dt)
            ctx = hist.at(t)
            view = AsOf(ctx, s)
            assert [poi_confluence(view, z, PARAMS, cm.reference_range) for z in zs] == want, (s, dt)
            for tf in ("1H", "4H"):
                assert view.atr(tf) == at_s.atr(tf), (s, dt, tf)
            assert view.structure_events("4H") == tuple(e for e in at_s.structure_events("4H") if e.at <= s)
            got = [g for g in poi_groups_at_seed(ctx, PARAMS) if sorted(z.id for z in g) == sorted(members)]
            assert len(got) == 1 and got[0][0].id == primary, (s, dt)


@real
def test_real_d2b_2026_05_11_keeps_the_ob_through_13_30_without_a_duplicate(replay_env):
    ob, fvg = "eff2baaa1bf5abc7", "ae0fb2a2d0183d7b"
    e2 = _window(replay_env, V02(), "2026-05-11T11:00", "2026-05-11T13:45")
    e4 = _window(replay_env, V04(), "2026-05-11T11:00", "2026-05-11T13:45")
    in_group = lambda e: [c for c in e.candidates() if c.module_id == "sweep_reclaim"  # noqa: E731
                          and c.anchors[0] in (ob, fvg)]
    assert sorted(c.anchors[0] for c in in_group(e2)) == sorted([ob, fvg])  # sr-0.2: OB, then the 13:21 duplicate
    one = in_group(e4)
    assert [(c.anchors, c.secondary_anchors) for c in one] == [((ob,), (fvg,))]
    c = one[0]
    assert [(h.at.strftime("%H:%M"), h.state, h.phase, h.reason) for h in c.history] == [
        ("13:03", "DEVELOPING", "context_confirmed", "sr.CONTEXT_CONFIRMED"),
        ("13:30", "INVALIDATED", "context_confirmed", "sr.CONTEXT_INVALIDATED")]
    c2 = fx.of(e2, "sweep_reclaim", "short", anchor=ob)
    assert path(c2) == path(c)  # the sr-0.2 OB candidate's lifecycle, without the duplicate
    assert not [r for r in e4.ledger.records if r["type"] == "candidate" and r["candidate"]["anchors"] == [fvg]]


@real
@pytest.mark.parametrize("frm, to, members, primary, end", [
    ("2026-05-04T08:00", "2026-05-04T10:30", ("2ce9d259cf03b929", "6de565adeee06b61"), "6de565adeee06b61",
     ("10:15", "sr.CONTEXT_INVALIDATED")),
    ("2026-04-23T12:00", "2026-04-23T16:15", ("06e2532f07e49826", "43c85e37bb35cced"), "43c85e37bb35cced",
     ("16:00", "sr.CONFIRMATION_EXPIRED")),
    ("2026-06-04T01:00", "2026-06-04T05:00", ("ce3c616a8df11904", "ce5b7364e3d8711b"), "ce5b7364e3d8711b",
     ("04:45", "sr.SETUP_EXPIRED"))])
def test_real_d2b_other_reviewed_groups_keep_their_seed_instant_primary(replay_env, frm, to, members, primary, end):
    e4 = _window(replay_env, V04(), frm, to)
    one = [c for c in e4.candidates() if c.module_id == "sweep_reclaim" and c.anchors[0] in members]
    assert [c.anchors[0] for c in one] == [primary]
    assert (one[0].history[-1].at.strftime("%H:%M"), one[0].last_reason) == end
