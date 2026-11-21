"""P4 acceptance (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §10 P4; 13_… §14 ST-1…ST-12; 14_… §14 BT-1…BT-12).

- The replay context equals the P2 reference context, method by method (synthetic and real data).
- sr-0.1 E1–E10 and bo-0.1 B0–B9 as fixtures with exact times, levels and codes (tests/p4_fixtures.py).
- Purity (T5), no instrument literal (T6), zero core edits (BT-12), determinism, truncation invariance (T1) and
  forming-bar perturbation (T3) on the real gated data, and mutual exclusion on shared take groups (ST-10).
Synthetic tests need no data; real-data tests skip without the gated cache and the lq-0.5 snapshot.
"""
from __future__ import annotations

import ast
import hashlib
import re
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.context import snapshot as snap_mod
from bots.tradegenome_sentinel.context.market_context import PROVIDERS, MarketHistory
from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.bars import UTC, Bar
from bots.tradegenome_sentinel.engine.contracts import ACTIONABLE, TERMINAL
from bots.tradegenome_sentinel.engine.ledger import Ledger
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.instrument.risk import RiskPolicy
from bots.tradegenome_sentinel.modules import common as cm
from bots.tradegenome_sentinel.modules.breakout_retest import module as bo_mod
from bots.tradegenome_sentinel.modules.sweep_reclaim import module as sr_mod
from bots.tradegenome_sentinel.research import replay as rp
from bots.tradegenome_sentinel.research.replay_context import ReplayHistory
from bots.tradegenome_sentinel.state.structure import BEARISH, Event as SEvent, Timeline
from bots.tradegenome_sentinel.tests import engine_scenario as es
from bots.tradegenome_sentinel.tests import p4_fixtures as fx
from bots.tradegenome_sentinel.tests.p4_fixtures import D, b0, b0_at, e1, e1_at, fact, of, path, taken, zone

PKG = Path(__file__).resolve().parents[1]
REPO = PKG.parents[1]
S = "bots.tradegenome_sentinel."
P3_FREEZE = "b5d51c9"  # the commit that froze the P3 core (12_… §16)
# eng-0.2 (12_… §20, owner-approved) was the first core edit since the freeze (engine.py, pin kept for the record).
# eng-0.3 (12_… §23, CTO-approved 2026-10-17) is the second: the four files below are pinned byte for byte
# (LF-normalised), every other core file must still equal the freeze, so any further core change fails until it is
# approved and re-pinned.
ENG02_ENGINE_PY = "ae93ce4cb1c1b13cbbbe1d635a664ed79fb148b2a632384b2c6d325042989d10"
ENG03_CORE = {
    "bots/tradegenome_sentinel/engine/engine.py": "9bf9991c9fc1e54504ad99158c104691130acea897bbb33e48b6ff3f1291b814",
    "bots/tradegenome_sentinel/engine/contracts.py": "b3f2c88c0a7fdd66cf4be7a1663869330a7dda8ffdca986aa6ddd2e4c9ac8391",
    "bots/tradegenome_sentinel/engine/lifecycle.py": "af5390423291a3abb8e2468d0cde6cb505804d324ac7ba706020e54363e385ab",
    "bots/tradegenome_sentinel/engine/rank.py": "5b3bdbb5bd7b5c79563478853b3e2609f512c9212178172eb9a67e7b3e2fcc0b",
}
REAL = gate.CACHE_1M.exists() and rp.SNAPSHOT.exists()
TFS = ("1M", "3M", "5M", "15M", "1H", "4H")


# ---- the replay context equals the reference context -----------------------------------------------------------

def same(ref, fast, t, tfs=TFS, provider_tfs=("3M", "5M", "15M", "1H", "4H")):
    a, b = ref.at(t), fast.at(t)
    for tf in tfs:
        assert tuple(a.entries(tf)) == tuple(b.entries(tf)), (t, tf)
        assert a.bars(tf) == b.bars(tf), (t, tf)
    assert a.facts() == b.facts(), t
    for kinds in ({"liq.level", "liq.pool"}, {"fvg", "ob"}, {"liq.pdh"}):
        assert a.facts(kinds) == b.facts(kinds), (t, kinds)
    for fid in list(ref._by_id)[:200]:
        assert a.fact(fid) == b.fact(fid), (t, fid)
    for tf in provider_tfs:
        assert a.atr(tf) == b.atr(tf), (t, tf)
        assert a.ema5(tf) == b.ema5(tf), (t, tf)
        assert a.structure_state(tf) == b.structure_state(tf), (t, tf)
        assert tuple(a.structure_events(tf)) == tuple(b.structure_events(tf)), (t, tf)
        assert tuple(a.fvgs(tf)) == tuple(b.fvgs(tf)), (t, tf)
        assert tuple(a.order_blocks(tf)) == tuple(b.order_blocks(tf)), (t, tf)
    for tf in ("15M", "1H"):
        assert a.regime(tf) == b.regime(tf)


def test_replay_context_answers_exactly_as_the_reference_context_on_synthetic_data():
    m1 = es.wave(3 * 24 * 60)
    end = es.T0 + timedelta(days=3)
    series = cx.CoinDcxCalendar().build_series(m1, end, start=es.T0)
    snap = es.snapshot(list(es.facts().values()))
    ref, fast = MarketHistory(series, m1, snap, PROVIDERS), ReplayHistory(series, m1, snap, PROVIDERS)
    t = es.T0 + timedelta(minutes=3)
    checked = 0
    while t <= end:
        same(ref, fast, t)
        checked += 1
        t += timedelta(minutes=3 * 17)
    assert checked > 80


@pytest.fixture(scope="module")
def real():
    if not REAL:
        pytest.skip("gated cache or lq-0.5 snapshot not present")
    market = cx.CoinDcxXau()
    src = market.gated_source()
    m1 = src.all_m1()
    series = market.calendar.build_series(m1, src.data_end)
    snap = snap_mod.load(rp.SNAPSHOT)
    return {"market": market, "m1": m1, "end": src.data_end, "series": series, "snap": snap,
            "fast": ReplayHistory(series, m1, snap, PROVIDERS)}


def test_replay_context_answers_exactly_as_the_reference_context_on_real_data(real):
    ref = MarketHistory(real["series"], real["m1"], real["snap"], PROVIDERS)
    for t in (datetime(2026, 2, 19, 6, 0, tzinfo=UTC), datetime(2026, 3, 9, 13, 30, tzinfo=UTC),
              datetime(2026, 4, 16, 2, 15, tzinfo=UTC), datetime(2026, 6, 9, 17, 3, tzinfo=UTC)):
        same(ref, real["fast"], t, tfs=("1M", "3M", "15M", "4H"), provider_tfs=("3M", "5M", "15M", "4H"))


# ---- sr-0.1 §13: E1 (golden), E2, E3, E4, E6, E10 ------------------------------------------------------------

@pytest.fixture(scope="module")
def e1_run():
    return fx.run(e1(), e1_at("04:00"), e1_at("06:30"))


def test_e1_golden_sweep_reclaim_reaches_a_setup_with_the_spec_levels(e1_run):
    e, out, _ = e1_run
    sr = of(e, "sweep_reclaim", "long", anchor=next(c.anchors[0] for c in e.candidates()
                                                    if c.module_id == "sweep_reclaim" and c.history[0].phase == "take"))
    assert path(sr) == [
        ("04:39", "take", "DETECTED", "sr.TAKE_UNDECIDED"),
        ("04:45", "context_confirmed", "DEVELOPING", ""),
        ("05:00", "htf_confirmed", "DEVELOPING", ""),
        ("05:06", "ltf_break", "DEVELOPING", ""),
        ("05:06", "zone_set", "AWAITING_CONFIRMATION", ""),  # C3: two phases in one instant
        ("05:15", "zone_retest", "ACTIONABLE", "")]
    lv = sr.levels
    assert (lv.entry_ref, lv.stop, lv.targets[0].price, lv.entry_zone) == (
        D("4166.00"), D("4155.35"), D("4184.60"), (D("4163.70"), D("4161.90")))
    a = out[e1_at("05:15")]
    assert a.decision == "SETUP" and a.best == sr.id
    risk = a.risk[sr.id]
    assert (risk.room, risk.stop_distance, risk.rr_gross_display) == (D("18.60"), D("10.65"), "1.74")  # ST-12
    assert a.available_at == e1_at("05:15") + timedelta(seconds=20)
    assert out[e1_at("04:45")].reasons == ("sr.EMA_AGAINST",)  # O-3: the sweep bar is window entry 1
    assert out[e1_at("05:06")].decision == "WATCH"


def test_e1_confluence_absorbs_the_poi_and_breakout_retest_ends_swept(e1_run):
    e, out, _ = e1_run
    poi = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase != "take")
    assert path(poi) == [("04:39", "context_confirmed", "DEVELOPING", "sr.CONTEXT_CONFIRMED"),
                         ("04:45", "context_confirmed", "INVALIDATED", "sr.CONFLUENCE_ABSORBED")]
    bo = of(e, "breakout_retest")
    assert path(bo) == [("04:39", "break", "DETECTED", "bo.RUN_UNDECIDED"),
                        ("04:45", "break", "INVALIDATED", "bo.SWEPT_NOT_RUN")]
    first = out[e1_at("04:39")]
    assert any(c.kind == "direction" and c.shared_anchor and not c.blocking for c in first.conflicts)
    assert first.decision == "WAIT"


def test_e3_rr_too_low_is_not_consumption_and_the_trigger_timeout_closes_at_the_tenth_3m_entry():
    e, out, _ = fx.run(e1(target="4179.35"), e1_at("04:00"), e1_at("06:00"))
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    assert path(sr)[-2:] == [("05:06", "zone_set", "AWAITING_CONFIRMATION", ""),
                             ("05:36", "zone_set", "EXPIRED", "sr.TRIGGER_EXPIRED")]  # O-19: 11:06 IST
    a = out[e1_at("05:15")]
    assert a.decision == "WATCH" and a.reasons == ("RISK.RR_TOO_LOW",)
    risk = a.risk[sr.id]
    assert risk.room == D("13.35") and not D("13.35") >= D("1.5") * risk.stop_distance  # 13.35 < 15.975


def test_e2_a_run_invalidates_sweep_reclaim_and_advances_breakout_retest():
    a = e1_at
    sc = e1()
    lvl = fact("liq.level", "1H", "sell_side", "4158.06", a("03:00"), [taken(a("04:38"), "4155.70"),
                                                                      ("run", a("05:15"), {})])
    sc = sc.but(facts=[lvl] + sc.facts[2:], fvgs={})
    e, _, _ = fx.run(sc, a("04:00"), a("05:30"))
    assert path(of(e, "sweep_reclaim"))[-1] == ("05:15", "take", "INVALIDATED", "sr.LIQUIDITY_RUN")
    assert path(of(e, "breakout_retest"))[1] == ("05:15", "run_confirmed", "DEVELOPING", "")


def test_e4_countertrend_needs_the_15m_break_and_a_poi_alone_needs_a_sweep():
    a = e1_at
    e, out, _ = fx.run(e1(h4=BEARISH), a("04:00"), a("05:00"))
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    assert sr.phase == "context_confirmed" and sr.last_reason == "sr.COUNTERTREND_NEEDS_15M_BREAK"
    up = SEvent(a("05:00"), "up", frozenset({BEARISH}), a("04:00"))
    e, _, _ = fx.run(e1(h4=BEARISH, structure={**e1().structure, "15M": [up]}), a("04:00"), a("05:00"))
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    assert sr.phase == "htf_confirmed"
    sc = e1(h4=BEARISH)
    e, _, _ = fx.run(sc.but(facts=sc.facts[1:]), a("04:00"), a("05:00"))  # no liquidity take: a POI-only context
    assert of(e, "sweep_reclaim").last_reason == "sr.COUNTERTREND_NEEDS_SWEEP"


def test_e6_the_stage3_window_is_eight_session_15m_entries_from_the_sweep_bar():
    a = e1_at
    e, _, _ = fx.run(e1(ema={}), a("04:00"), a("07:00"))  # every close stays below EMA5 4170
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    assert path(sr)[-1] == ("06:30", "context_confirmed", "EXPIRED", "sr.CONFIRMATION_EXPIRED")  # 12:00 IST


def test_e10_a_missing_open_market_minute_ends_open_candidates_unevaluable_and_stops_seeding():
    a = e1_at
    e, out, _ = fx.run(e1(missing=(a("04:51"),)), a("04:00"), a("05:30"))
    sr = next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")
    assert path(sr)[-1] == ("04:54", "context_confirmed", "UNEVALUABLE", "sr.DATA_GAP")
    assert cm.evaluability(fx.history(e1(missing=(a("04:51"),))).at(a("05:30")), sr_mod.LTF_REQUIREMENTS, 137,
                           True)[0][-1] == "AFTER_DATA_GAP_RESET"
    assert {c.id for c in e.candidates() if c.detected_at > a("04:54")} == set()


def test_o2b_a_take_group_is_one_candidate_with_the_4h_level_primary():
    a = e1_at
    sc = e1()
    twin = fact("liq.level", "4H", "sell_side", "4158.06", a("02:00"),
                [taken(a("04:38"), "4155.70"), ("sweep", a("04:45"), {"sweep_extreme": "4155.70", "depth": "2.36"})])
    e, _, _ = fx.run(sc.but(facts=sc.facts + [twin]), a("04:00"), a("04:45"))
    takes = [c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take"]
    assert len(takes) == 1 and takes[0].anchors == (twin.id,) and takes[0].secondary_anchors == (sc.facts[0].id,)
    assert of(e, "breakout_retest").anchors == (twin.id,)  # bo-0.1 B5: the same group, the same primary


def _sr_take(e):
    return next(c for c in e.candidates() if c.module_id == "sweep_reclaim" and c.history[0].phase == "take")


def test_sr_stage_codes_are_reported_at_their_instants(e1_run):
    a = e1_at
    _, out, _ = e1_run
    assert out[a("05:03")].reasons == ("sr.NO_5M_BREAK",)
    assert out[a("05:09")].reasons == ("sr.NO_RETEST",)
    e, _, _ = e1_run
    assert _sr_take(e).last_reason == "sr.ENTRY_PENDING"  # ACTIONABLE until P6's entry path
    _, out, _ = fx.run(fx.with_bars(e1(), {a("05:14"): ("4165.00", "4165.10", "4163.20", "4163.50")}),
                       a("04:00"), a("05:15"))
    assert out[a("05:15")].reasons == ("sr.NO_CONFIRMING_CANDLE",)
    e, out, _ = fx.run(e1(fvgs={}), a("04:00"), a("06:03"))
    assert out[a("05:06")].reasons == ("sr.NO_DISPLACEMENT",)
    assert path(_sr_take(e))[-1] == ("06:00", "htf_confirmed", "EXPIRED", "sr.SETUP_EXPIRED")  # 12 × 5M from 05:00
    fvg5 = zone("fvg", "5M", "bull", "4162.00", "4160.50", a("04:55"), formed=a("04:45"))
    e, out, _ = fx.run(e1(fvgs={"5M": [fvg5]}), a("04:00"), a("05:36"))
    assert out[a("05:06")].reasons == ("sr.NO_3M_ZONE",)
    assert path(_sr_take(e))[-1] == ("05:36", "ltf_break", "EXPIRED", "sr.TRIGGER_EXPIRED")
    sc = e1()
    _, out, _ = fx.run(sc.but(facts=sc.facts[:2]), a("04:00"), a("04:45"))  # no buy-side liquidity above
    assert out[a("04:45")].reasons == ("sr.NO_TARGET",)


def test_sr_invalidations_and_the_context_lifetime():
    a = e1_at
    sc = e1()
    failed = fact("liq.level", "1H", "sell_side", "4158.06", a("03:00"), [
        taken(a("04:38"), "4155.70"), ("sweep", a("04:45"), {"sweep_extreme": "4155.70", "depth": "2.36"}),
        ("sweep_failed", a("05:30"), {})])
    e, _, _ = fx.run(sc.but(facts=[failed] + sc.facts[1:]), a("04:00"), a("05:30"))
    assert path(_sr_take(e))[-1] == ("05:30", "zone_retest", "INVALIDATED", "sr.CONTEXT_INVALIDATED")  # until TRIGGERED
    e, _, _ = fx.run(fx.with_bars(e1(), {a("05:08"): ("4163.00", "4163.20", "4160.80", "4161.00")}),
                     a("04:00"), a("05:09"))
    assert path(_sr_take(e))[-1] == ("05:09", "zone_set", "INVALIDATED", "sr.ZONE_INVALIDATED")
    poi = zone("fvg", "4H", "bull", "4156.90", "4150.40", a("00:00"), [("touch", a("04:38"), {}),
                                                                       ("invalid", a("04:50"), {})])
    e, _, _ = fx.run(sc.but(facts=[poi, sc.facts[2]]), a("04:00"), a("04:51"))
    assert path(of(e, "sweep_reclaim"))[-1] == ("04:51", "context_confirmed", "INVALIDATED", "sr.POI_INVALIDATED")
    undecided = fact("liq.level", "1H", "sell_side", "4158.06", a("03:00"), [taken(a("04:38"), "4155.70")])
    e, _, _ = fx.run(sc.but(facts=[undecided, sc.facts[2]], fvgs={}), a("04:00"), a("08:45"))
    assert path(_sr_take(e))[-1] == ("08:39", "take", "EXPIRED", "sr.CONTEXT_EXPIRED")  # 240 min from 04:38
    assert path(of(e, "breakout_retest"))[-1] == ("08:39", "break", "EXPIRED", "bo.LIFETIME_EXPIRED")


def test_bo_waits_without_a_target_and_ends_unevaluable_on_a_data_gap():
    sc = b0()
    _, out, _ = fx.run(sc.but(facts=sc.facts[:1]), b0_at("14:00"), b0_at("15:21"))
    assert out[b0_at("15:21")].reasons == ("bo.NO_TARGET",)
    e, _, _ = fx.run(b0(missing=(b0_at("15:00"),)), b0_at("14:00"), b0_at("15:06"))
    assert path(of(e, "breakout_retest"))[-1] == ("15:03", "run_confirmed", "UNEVALUABLE", "bo.DATA_GAP")


# ---- bo-0.1 §13: B0 (golden), B2, B3, B6, B7, B8, B9 ------------------------------------------------------------

@pytest.fixture(scope="module")
def b0_run():
    return fx.run(b0(), b0_at("14:00"), b0_at("15:30"))


def test_b0_golden_breakout_retest_reaches_a_setup_with_the_spec_levels(b0_run):
    e, out, _ = b0_run
    bo = of(e, "breakout_retest")
    assert path(bo) == [("14:09", "break", "DETECTED", "bo.RUN_UNDECIDED"),
                        ("14:45", "run_confirmed", "DEVELOPING", ""),
                        ("15:21", "retest", "AWAITING_CONFIRMATION", ""),
                        ("15:24", "hold", "ACTIONABLE", "")]
    assert of(e, "breakout_retest").last_reason == "bo.ENTRY_PENDING"
    assert path(of(e, "sweep_reclaim")) == [("14:09", "take", "DETECTED", "sr.TAKE_UNDECIDED"),
                                            ("14:45", "take", "INVALIDATED", "sr.LIQUIDITY_RUN")]
    watch = out[b0_at("15:21")]
    assert watch.decision == "WATCH" and watch.reasons == ("bo.NO_HOLD_CANDLE",)
    lv21 = next(r for r in e.ledger.records if r["type"] == "transition" and r["t"].startswith("2026-04-15T15:21")
                and r["to"][1] == "retest")["levels"]
    assert tuple(D(x) for x in (lv21["entry_ref"], lv21["stop"], lv21["targets"][0]["price"])) == (
        D("4232.30"), D("4231.20"), D("4247.00"))
    lv = bo.levels
    assert (lv.entry_ref, lv.stop, lv.targets[0].price) == (D("4233.60"), D("4229.90"), D("4247.00"))
    setup = out[b0_at("15:24")]
    risk = setup.risk[bo.id]
    assert setup.decision == "SETUP" and (risk.stop_distance, risk.room, risk.rr_gross_display) == (
        D("3.70"), D("13.40"), "3.62")


def test_b2_a_15m_close_at_the_level_after_the_run_invalidates():
    sc = fx.with_bars(b0(), {b0_at("15:14"): ("4232.00", "4232.30", "4231.30", "4231.40")})
    e, _, _ = fx.run(sc, b0_at("14:00"), b0_at("15:30"))
    assert path(of(e, "breakout_retest"))[-1] == ("15:15", "run_confirmed", "INVALIDATED", "bo.CLOSE_BACK_INSIDE")


def test_b3_a_hold_close_exactly_at_the_level_is_not_a_hold_candle():
    sc = fx.with_bars(b0(), {b0_at("15:23"): ("4232.70", "4233.70", "4231.30", "4231.40")})
    e, out, _ = fx.run(sc, b0_at("14:00"), b0_at("15:24"))
    assert of(e, "breakout_retest").phase == "retest" and out[b0_at("15:24")].reasons == ("bo.NO_HOLD_CANDLE",)


def test_b6_no_hold_candle_by_the_tenth_3m_entry_expires_the_hold_window():
    bars, t = {}, b0_at("15:21")
    while t < b0_at("16:00"):  # every 3M bar after the retest bucket opens high and closes lower: never a hold
        bars[t] = ("4233.00", "4233.10", "4232.40", "4232.60") if t.minute % 3 == 0 else             ("4232.60", "4232.70", "4232.30", "4232.40")
        t += timedelta(minutes=1)
    e, _, _ = fx.run(fx.with_bars(b0(), bars), b0_at("14:00"), b0_at("15:51"))
    assert path(of(e, "breakout_retest"))[-1] == ("15:48", "retest", "EXPIRED", "bo.HOLD_EXPIRED")  # #10 of 15:18


def test_b7_the_lifetime_runs_240_open_market_minutes_from_the_take():
    sc = fx.without(b0(), b0_at("15:20"), b0_at("15:21"), b0_at("15:22"), b0_at("15:23"), b0_at("15:24"))
    e, out, _ = fx.run(sc, b0_at("14:00"), b0_at("18:12"))
    bo = of(e, "breakout_retest")
    assert path(bo)[-1] == ("18:09", "run_confirmed", "EXPIRED", "bo.LIFETIME_EXPIRED")
    assert out[b0_at("18:06")].reasons == ("bo.NO_RETEST",)


def test_b8_a_take_at_the_daily_close_is_seeded_at_the_first_open_3m_close_after_the_reopen():
    a = b0_at
    lvl = fact("liq.level", "1H", "buy_side", "4240.00", a("12:00"), [taken(a("21:00"), "4240.10")])
    sc = b0().but(facts=[lvl, b0().facts[1]], bars={a("20:59"): ("4239.50", "4240.10", "4239.40", "4239.90")},
                  price_fn=lambda t: D("4239.00"))
    e, out, _ = fx.run(sc, a("20:30"), a("22:12"))
    assert a("21:00") not in out and a("22:00") not in out  # 21:00 UTC is a closed instant (17:00 New York, EDT)
    assert {c.detected_at for c in e.candidates()} == {a("22:03")}


def test_b9_a_nearer_target_is_never_skipped_and_too_little_room_waits():
    e, out, _ = fx.run(b0(target="4240.00"), b0_at("14:00"), b0_at("15:24"))
    bo = of(e, "breakout_retest")
    assert bo.phase == "retest" and out[b0_at("15:24")].reasons == ("RISK.TARGET_TOO_CLOSE",)


def test_e8_opposite_sr_contexts_are_held_with_the_conflict_code_until_one_ends():
    """13_… §13 E8 under eng-0.2 (12_… §20): a buy-side 1H level swept at 04:45 opens a short context while E1's long
    is at phase 2. Both report sr.CONFLICT_CONTEXT, no stage passes, and the long resumes once the short ends."""
    a = e1_at
    short_level = fact("liq.level", "1H", "buy_side", "4168.00", a("03:00"),
                       [taken(a("04:41"), "4168.50"), ("sweep", a("04:45"), {"sweep_extreme": "4168.50", "depth": "0.50"}),
                        ("sweep_failed", a("05:15"), {})])
    sc = e1()
    e, out, _ = fx.run(sc.but(facts=[*sc.facts, short_level]), a("04:00"), a("05:30"))
    long = of(e, "sweep_reclaim", "long", anchor=sc.facts[0].id)
    short = of(e, "sweep_reclaim", "short")
    rec = [(r["t"][11:16], r["type"], "long" if r["candidate"] == long.id else "short", r.get("reason") or r["code"])
           for r in e.ledger.records if r["type"] in ("stay", "held") and r["candidate"] in (long.id, short.id)]
    assert rec == [  # the long steps first at 04:45, before the short reaches phase 2, so its own code is reported
        ("04:45", "stay", "long", "sr.EMA_AGAINST"), ("04:45", "stay", "short", "sr.CONFLICT_CONTEXT"),
        ("04:48", "stay", "long", "sr.CONFLICT_CONTEXT"),
        *[(hm, "held", "long", "sr.CONFLICT_CONTEXT") for hm in ("05:00", "05:03", "05:06", "05:09", "05:12")],
        ("05:18", "stay", "long", "sr.EMA_AGAINST")]  # E1's stage-3 pass (05:00) is proposed and held, never taken
    assert path(long)[-1][:2] == ("04:45", "context_confirmed")  # no phase advanced while held
    assert path(short)[-1] == ("05:15", "context_confirmed", "INVALIDATED", "sr.CONTEXT_INVALIDATED")
    assert all(a_.decision != "SETUP" for t, a_ in out.items() if t <= a("05:15"))


# ---- reason-code reachability (ST-2 / BT-2) -----------------------------------------------------------------------

UNREACHED = {  # codes no fixture reaches, with the reason
    "sr.POI_EXPIRED": "unreachable while the lifetime (240) is shorter than the POI usable window (480) — 13_… §5.2",
    "sr.PARITY_EXCLUDED": "the lq-0.2 gate excludes no window; a module cannot see gate windows",
    "bo.PARITY_EXCLUDED": "the lq-0.2 gate excludes no window; a module cannot see gate windows",
    "sr.NO_CONTEXT": "an engine-level absence (reported as NO_CANDIDATE), never a candidate code",
}


def test_every_declared_reason_code_is_reached_somewhere_or_documented():
    declared = {r.code for m in (sr_mod.MANIFEST, bo_mod.MANIFEST) for r in m.reason_codes
                if r.kind != "SEED_REFUSED"}
    assert set(UNREACHED) <= declared
    assert declared - set(UNREACHED)  # the rest are asserted reachable by name in this file or below
    src = Path(__file__).read_text(encoding="utf-8")
    missing = sorted(c for c in declared - set(UNREACHED) if f'"{c}"' not in src and c not in COVERED_ELSEWHERE)
    assert not missing, missing


COVERED_ELSEWHERE = {  # reached through the evaluability function tests below or the real replay summary
    "sr.ATR_WARMUP_3M", "sr.ATR_WARMUP_5M", "sr.EMA_WARMUP_15M", "sr.HTF_FACTS_INCOMPLETE_1H",
    "sr.HTF_FACTS_INCOMPLETE_4H", "sr.PREVIOUS_DAY_INCOMPLETE", "sr.HTF_STATE_UNKNOWN_4H", "sr.AFTER_DATA_GAP_RESET",
    "sr.FLAT_DATA", "bo.ATR_WARMUP_5M", "bo.ATR_WARMUP_15M", "bo.HTF_FACTS_INCOMPLETE_1H", "bo.HTF_FACTS_INCOMPLETE_4H",
    "bo.PREVIOUS_DAY_INCOMPLETE", "bo.AFTER_DATA_GAP_RESET", "bo.FLAT_DATA",
}


def test_evaluability_codes_follow_lq02_3_3():
    a = e1_at
    start = fx.E1_DAY - timedelta(days=fx.HISTORY_DAYS)  # Friday 2026-01-23 00:00 UTC
    early = fx.history(e1()).at(start + timedelta(days=3, hours=6))  # Monday: under 137 1H/4H entries
    codes, _ = cm.evaluability(early, sr_mod.LTF_REQUIREMENTS, 137, True)
    assert {"HTF_FACTS_INCOMPLETE_1H", "HTF_FACTS_INCOMPLETE_4H", "PREVIOUS_DAY_INCOMPLETE"} <= set(codes)
    codes, _ = cm.evaluability(early, bo_mod.LTF_REQUIREMENTS, 137, False)
    assert "HTF_STATE_UNKNOWN_4H" not in codes
    first = fx.history(e1()).at(start + timedelta(minutes=30))
    codes, _ = cm.evaluability(first, sr_mod.LTF_REQUIREMENTS, 137, True)
    assert {"ATR_WARMUP_3M", "ATR_WARMUP_5M", "EMA_WARMUP_15M"} <= set(codes)
    codes, _ = cm.evaluability(first, bo_mod.LTF_REQUIREMENTS, 137, False)
    assert {"ATR_WARMUP_5M", "ATR_WARMUP_15M"} <= set(codes)
    ok, _ = cm.evaluability(fx.history(e1()).at(a("05:00")), sr_mod.LTF_REQUIREMENTS, 137, True)
    assert ok == ()
    unknown = fx.history(e1())
    unknown._full[("structure", "4H")] = (Timeline([]).freeze(), [])
    assert "HTF_STATE_UNKNOWN_4H" in cm.evaluability(unknown.at(a("05:00")), sr_mod.LTF_REQUIREMENTS, 137, True)[0]
    flat = {a("04:30") + timedelta(minutes=k): ("4166.00", "4166.00", "4166.00", "4166.00") for k in range(15)}
    h = fx.history(fx.with_bars(e1(), flat))
    assert "FLAT_DATA" in cm.evaluability(h.at(a("04:45")), sr_mod.LTF_REQUIREMENTS, 137, True)[0]


# ---- purity, literals, isolation, zero core edits (T5, T6, BT-12) ------------------------------------------------

def _imports(p: Path) -> set[str]:
    out = set()
    for node in ast.walk(ast.parse(p.read_text(encoding="utf-8"))):
        if isinstance(node, ast.Import):
            out.update(a.name for a in node.names)
        elif isinstance(node, ast.ImportFrom) and node.module:
            out.add(node.module)
    return out


def test_modules_import_only_the_contract_the_shared_helpers_and_their_own_params():
    for f in (PKG / "modules").rglob("*.py"):
        own = {S + "engine.contracts", S + "modules", S + "modules.common"}
        if f.parent.name in ("sweep_reclaim", "breakout_retest"):
            own.add(f"{S}modules.{f.parent.name}.params")
        bad = {m for m in _imports(f) if m.startswith(S) and m not in own}
        assert not bad, (str(f), bad)
    common = {m for m in _imports(PKG / "modules" / "common.py") if m.startswith(S)}
    assert common == {S + "engine.contracts"}


def test_no_price_or_market_literal_in_module_code_outside_params():
    market = re.compile(r"XAU|USDT|coindcx|NIFTY|MCX", re.I)
    for f in (PKG / "modules").rglob("*.py"):
        if f.name == "params.py":
            continue
        tree = ast.parse(f.read_text(encoding="utf-8"))
        for node in ast.walk(tree):
            if isinstance(node, ast.Call) and getattr(node.func, "id", None) == "Decimal" and node.args:
                a0 = node.args[0]
                assert not (isinstance(a0, ast.Constant) and re.search(r"\d", str(a0.value))), (f.name, ast.unparse(node))
            assert not (isinstance(node, ast.Constant) and isinstance(node.value, float)), (f.name, node.value)
            if isinstance(node, ast.Constant) and isinstance(node.value, str) and market.search(node.value):
                raise AssertionError((f.name, node.value))


def test_the_modules_are_pure_two_runs_give_byte_identical_ledgers(tmp_path):
    fx.run(e1(), e1_at("04:00"), e1_at("05:30"), ledger_path=tmp_path / "a.jsonl")
    fx.run(e1(), e1_at("04:00"), e1_at("05:30"), ledger_path=tmp_path / "b.jsonl")
    assert (tmp_path / "a.jsonl").read_bytes() == (tmp_path / "b.jsonl").read_bytes()


def test_zero_core_edits_since_the_p3_freeze_except_the_pinned_eng_0_3_files():
    git = shutil.which("git")
    if git is None or not (REPO / ".git").exists():
        pytest.skip("git not available")
    core = ["bots/tradegenome_sentinel/engine", "bots/tradegenome_sentinel/context",
            "bots/tradegenome_sentinel/instrument"]
    if subprocess.run([git, "cat-file", "-e", P3_FREEZE], cwd=REPO, capture_output=True).returncode:
        pytest.skip("the P3 freeze commit is not in this clone")
    rest = [*core, *(f":(exclude){p}" for p in ENG03_CORE)]
    # edits and deletions of files that existed at the freeze; modules added later by approved work (doc 31
    # instrument profiles and pipeline, doc 72 trader view) are new files, not core edits
    diff = subprocess.run([git, "diff", "--stat", "--diff-filter=MDR", P3_FREEZE, "--", *rest], cwd=REPO,
                          capture_output=True, text=True)
    status = subprocess.run([git, "status", "--porcelain", "--untracked-files=no", "--", *rest], cwd=REPO,
                            capture_output=True, text=True)
    assert diff.returncode == 0 and status.returncode == 0, diff.stderr + status.stderr
    assert diff.stdout.strip() == "" and status.stdout.strip() == "", diff.stdout + status.stdout
    for path, want in ENG03_CORE.items():
        pinned = hashlib.sha256((REPO / path).read_bytes().replace(b"\r\n", b"\n")).hexdigest()
        assert pinned == want, f"{path} differs from the approved eng-0.3 core (12_… §23)"


# ---- real data: zero defects, determinism, mutual exclusion, causality (T1, T3) ------------------------------------

REAL_FROM, REAL_CUT, REAL_TO = (datetime(2026, 3, 3, 0, 0, tzinfo=UTC), datetime(2026, 3, 4, 9, 0, tzinfo=UTC),
                                datetime(2026, 3, 5, 0, 0, tzinfo=UTC))


def _transitions(ledger: Ledger, until: datetime) -> list:
    return [r for r in ledger.records if r["type"] in ("candidate", "transition", "stay", "seed_refused", "held",
                                                        "module_defect", "assessment")
            and datetime.fromisoformat(r["t"]) <= until]


def _run(hist, market, frm, to, path=None):
    ledger = Ledger(path)
    e = rp.engine(market, hist, ledger)
    for t in rp.instants(hist, market.calendar, frm, to):
        e.evaluate(hist.at(t))
    return e, ledger


def test_real_replay_has_no_defect_is_deterministic_and_never_lets_both_modules_past_a_shared_take(real, tmp_path):
    e, ledger = _run(real["fast"], real["market"], REAL_FROM, REAL_TO, tmp_path / "a.jsonl")
    assert not [r for r in ledger.records if r["type"] == "module_defect"]
    assert rp.mutual_exclusion(e.candidates())["both_past_phase_1"] == []
    assert len(e.candidates()) > 10
    _run(ReplayHistory(real["series"], real["m1"], real["snap"], PROVIDERS), real["market"], REAL_FROM, REAL_TO,
         tmp_path / "b.jsonl")
    assert (tmp_path / "a.jsonl").read_bytes() == (tmp_path / "b.jsonl").read_bytes()


def test_t1_truncation_and_t3_perturbation_change_nothing_before_the_cut(real):
    market = real["market"]
    _, full = _run(real["fast"], market, REAL_FROM, REAL_CUT)
    m1 = {t: b for t, b in real["m1"].items() if t < REAL_CUT}
    cut = ReplayHistory(market.calendar.build_series(m1, REAL_CUT), m1, real["snap"], PROVIDERS)
    _, truncated = _run(cut, market, REAL_FROM, REAL_CUT)
    assert _transitions(truncated, REAL_CUT) == _transitions(full, REAL_CUT)
    shift = Decimal("37.00")
    noisy = {t: (b if t < REAL_CUT else Bar(b.tf, t, b.open + shift, b.high + 2 * shift, b.low, b.close - shift,
                                            b.volume)) for t, b in real["m1"].items() if t < REAL_TO + timedelta(days=2)}
    perturbed = ReplayHistory(market.calendar.build_series(noisy, REAL_TO + timedelta(days=2)), noisy, real["snap"],
                              PROVIDERS)
    _, moved = _run(perturbed, market, REAL_FROM, REAL_CUT)
    assert _transitions(moved, REAL_CUT) == _transitions(full, REAL_CUT)


def test_a_setup_transition_always_passed_the_risk_policy(real):
    e, ledger = _run(real["fast"], real["market"], REAL_FROM, REAL_TO)
    for r in ledger.records:
        if r["type"] == "assessment" and r["decision"] == "SETUP":
            best = r["best"]
            checks = r["risk"][best]["checks"]
            assert all(c["passed"] for c in checks), (r["t"], checks)
    assert all(c.state in TERMINAL or c.state != ACTIONABLE or c.levels is not None for c in e.candidates())


def test_risk_policy_values_are_the_plan_values_not_module_constants():
    assert cx.RISK_POLICY == RiskPolicy("xau-lq01-1", Decimal("10.00"), Decimal("1.5"), ("15M", Decimal("0.25")), 4,
                                        Decimal("-3"), timedelta(hours=3))
