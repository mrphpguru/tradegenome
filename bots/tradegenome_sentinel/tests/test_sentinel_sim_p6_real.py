"""P6 sim-0.1 on the authoritative run p4_fbb36b5102a1 (15_P6_SIMULATION_SPEC_SIM_0_1.md §14): the independent
oracle (SIM-OR-1), reconciliation, the seal, repeatability, frozen artefacts and the plan hash. Skipped when the
gitignored ledger is not built on this machine. Reads only bars of the development period (≤ 45 SETUPs × 3 h each).
"""
from __future__ import annotations

from datetime import datetime
from decimal import Decimal as D

import pytest

from bots.tradegenome_sentinel.research import p6
from bots.tradegenome_sentinel.research import plan as pl
from bots.tradegenome_sentinel.research.simulate import VARIANTS, SealedPeriod
from bots.tradegenome_sentinel.tests import p6_oracle

LEDGER = pl.RESEARCH / pl.LEDGER_RUN / "ledger.jsonl"
pytestmark = pytest.mark.skipif(not LEDGER.exists(), reason="the authoritative P4 ledger is not built here")


@pytest.fixture(scope="module")
def run():
    before = p6.hash_files(p6.frozen_files())
    inputs = p6.load_inputs()
    plan, records, body = p6.compute(inputs)
    m1 = {t: b for t, b in inputs["market"].gated_source().all_m1().items() if t < p6.DEV_TO}
    return {"before": before, "inputs": inputs, "plan": plan, "records": records, "body": body, "m1": m1}


def recs(run, variant, book):
    return [r for r in run["records"] if r["variant"] == variant and r["book"] == book]


def test_real_sim_el_1_and_2_the_45_setups(run):
    s = run["inputs"]["setups"]
    assert len(s) == 45 and run["body"]["setups"]["by_module"] == {"sweep_reclaim": 7, "breakout_retest": 38}
    assert run["inputs"]["excluded"] == []
    p6.check_risk_at_c(s, run["inputs"]["atr15"], run["inputs"]["market"].risk_policy)  # EL-5, ATR included


def _sim_key(r):
    k = r["kind"]
    if k in ("excluded", "blocked", "cancelled"):
        return k, r["codes"][0]
    if k == "unresolved":
        return k, r["reason"], r["exit"]["known_at"]
    rows = {(x["fee_model"], D(x["slippage_per_fill"])): (D(x["net_points"]), D(x["net_r"])) for x in r["rows"]}
    return k, r["exit"]["reason"], D(r["exit"]["price"]), r["exit"]["known_at"], D(r["gross"]["points"]), rows


def _oracle_key(o):
    k = o["kind"]
    if k in ("excluded", "blocked", "cancelled"):
        return k, o["code"]
    if k == "unresolved":
        return k, o["reason"], None if o["known"] is None else o["known"].isoformat()
    return k, o["reason"], o["price"], o["known"].isoformat(), o["gross"], o["rows"]


@pytest.mark.parametrize("variant", [v.id for v in VARIANTS])
def test_real_sim_or_1_independent_oracle_record_for_record(run, variant):
    v = next(x for x in VARIANTS if x.id == variant)
    setups = p6_oracle.load_setups(LEDGER)
    ora = p6_oracle.Oracle(run["m1"], p6.DEV_TO, v.max_hold_bars, v.trade_through, v.limits)
    books = {"book:sweep_reclaim": [s for s in setups if s["module"] == "sweep_reclaim"],
             "book:breakout_retest": [s for s in setups if s["module"] == "breakout_retest"], "book:combined": setups}
    compared = 0
    for book, ss in books.items():
        got = ora.book(ss)
        mine = {r["candidate"]: r for r in recs(run, variant, book)}
        assert set(mine) == set(got)
        for cid, o in got.items():
            assert _sim_key(mine[cid]) == _oracle_key(o), (variant, book, cid)
            compared += 1
        if book != "book:combined":
            mirror = ora.mirror(got)
            mine_m = {r["candidate"]: r for r in recs(run, variant, f"baseline:mirror:{book.split(':')[1]}")}
            assert set(mine_m) == set(mirror)
            for cid, o in mirror.items():
                assert _sim_key(mine_m[cid]) == _oracle_key(o), (variant, "mirror", cid)
                compared += 1
    assert compared >= 90 + 38  # 45 × 2 book records plus at least the triggered mirrors


def test_real_sim_me_9_reconciliation_and_independent_recompute(run):
    assert run["body"]["reconciliation"] == {"failures": [], "passed": True}
    for v in VARIANTS:
        for book in pl.BOOKS:
            rs = recs(run, v.id, book)
            closed = [r for r in rs if r["kind"] == "trade"]
            m = run["body"]["results"][v.id][book]
            assert m["funnel"]["setups"] == len(rs) and m["funnel"]["closed"] == len(closed)
            for row in m["rows"]:
                nets = [D(x["net_r"]) for r in closed for x in r["rows"]
                        if x["fee_model"] == row["fee_model"] and x["slippage_per_fill"] == row["slippage_per_fill"]]
                want = None if not nets else str(sum(nets, D(0)) / len(nets))
                assert row["expectancy_r"] == want and row["n"] == len(nets)
                assert row["wins"] == sum(1 for x in nets if x > 0)


def test_real_sim_me_10_vocabulary_and_status(run):
    assert run["body"]["vocabulary_guard"]["passed"] and run["body"]["status"] == pl.STATUS
    assert run["body"]["results"]["base"]["book:sweep_reclaim"]["rows"][0]["bootstrap_expectancy_r"]["B"] == 10000


def test_real_sim_bk_3_and_4(run):
    base = {r["candidate"]: r for r in recs(run, "base", "book:breakout_retest")}
    first, second = base["2ba8090bdbdc7547"], base["38703d2d3e493c8b"]
    assert first["rank_position_at_C"] < second["rank_position_at_C"]
    if first["kind"] == "trade":
        assert second["codes"] == ["POSITION_OPEN"] and second["blocking_trade"] == "2ba8090bdbdc7547"
    else:
        assert (second["kind"], second["codes"]) == (first["kind"], first["codes"])
    combined = recs(run, "base", "book:combined")
    for prefix in ("845d5fe9", "a76fc5ba"):  # eligible opens 14:28 and 15:52 New York (§4.3)
        r = next(r for r in combined if r["candidate"].startswith(prefix))
        assert (r["kind"], r["codes"][0]) == ("blocked", "SESSION_END_NEAR")


def test_real_sim_in_3_and_px_8_the_seal(run):
    m = run["inputs"]["minutes"]
    assert m.series.entries[-1].opened_at < p6.DEV_TO and m.limit_reason == "PERIOD_END"
    with pytest.raises(SealedPeriod):
        m.index_of(p6.DEV_TO)
    assert all(datetime.fromisoformat(r["reads_until"]) <= p6.DEV_TO for r in run["records"])
    assert max(run["m1"]) < p6.DEV_TO


def test_real_sim_dt_1_repeatability(run):
    again = p6.compute(run["inputs"])
    assert p6.render(*again) == p6.render(run["plan"], run["records"], run["body"])


def test_real_sim_in_2_plan_hash(run):
    plan = run["plan"]
    assert pl.plan_hash(plan) == pl.plan_hash(dict(reversed(list(plan.items()))))
    changed = {**plan, "costs": {**plan["costs"], "slippage_rows": ["0.00", "0.10", "0.25", "0.75"]}}
    assert pl.plan_hash(changed) != pl.plan_hash(plan)
    assert plan["inputs"]["ledger_sha256"] == pl.LEDGER_SHA256 and plan["inputs"]["dataset_id"] == "0c6c9a4616ea"
    assert plan["inputs"]["gated_cache_identity"]["periods_id"] == pl.PERIODS_ID


def test_real_sim_dt_5_frozen_artefacts_unchanged(run):
    after = p6.hash_files(p6.frozen_files())
    assert after == run["before"] and len(after) >= 90 + 7
    assert pl.sha256_file(LEDGER) == pl.LEDGER_SHA256


def test_real_sim_or_1_the_oracle_detects_a_one_rule_difference(run):
    """Sensitivity: an oracle with max hold 179 bars (one bar off) must disagree with the base records somewhere."""
    setups = [s for s in p6_oracle.load_setups(LEDGER) if s["module"] == "breakout_retest"]
    got = p6_oracle.Oracle(run["m1"], p6.DEV_TO, 179).book(setups)
    mine = {r["candidate"]: r for r in recs(run, "base", "book:breakout_retest")}
    assert any(_sim_key(mine[c]) != _oracle_key(o) for c, o in got.items())
