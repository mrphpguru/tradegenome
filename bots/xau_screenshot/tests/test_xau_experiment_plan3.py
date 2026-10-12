"""Plan v3: the 0.01% fee is applied to every recorded fill on notional = price × lots × contract size, the
recalculation changes no strategy value, exit candidates change only their exit rules, every candidate is registered
before it runs, and no prior record can change (the run refuses or fails loudly)."""
import json
from decimal import Decimal as D
from types import SimpleNamespace

import pytest

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan3_run as R
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, TRAIL

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401

EXIT_FIELDS = {"m1_book_pct", "m1_stop", "m2_book_pct", "m2_stop", "m1_points", "m2_points", "m3_points"}


def test_plan_v3_is_new_and_the_earlier_plans_are_unchanged():
    assert P1.plan_hash() == P3.BATCH_1_PLAN and P2.plan_hash() == P3.BATCH_2_PLAN
    assert P3.plan_hash() == P3.plan_hash() not in (P3.BATCH_1_PLAN, P3.BATCH_2_PLAN)
    assert (P3.FEE.fee_pct, P3.FEE.slippage, P3.PRIMARY) == (D("0.01"), D("0"), "fee 0.01%")
    assert P3.FEE_LISTED.fee_pct == D("0.0118") and all(c.fee_pct == D("0.01") for c in P3.SLIPPAGE)


def test_recalculation_covers_every_configuration_exactly_as_defined():
    configs = dict(P3.recost_configs())
    assert len(configs) == len(P1.BATCH_1) + len(P2.BATCH_2)
    for e in P1.BATCH_1:
        assert configs[f"batch1:{e.id}"] is e
    for e in P2.BATCH_2:
        assert configs[f"batch2:{e.id}"] is e


def test_exit_candidates_keep_the_entries_and_change_only_exit_rules():
    base = P3.EXIT_BASE.rules().to_dict()
    assert P3.EXIT_BASE.rules() == P1.BASE.rules() and (P3.EXIT_BASE.policy, P3.EXIT_BASE.tp2) == (FIXED, CLOSE_ALL)
    for e in P3.EXITS:
        assert e.policy == FIXED and not e.entry_filter
        changed = {k for k, v in e.rules().to_dict().items() if base[k] != v}
        assert changed <= EXIT_FIELDS and changed == {k for k, _ in e.overrides}, e.id
    by = {e.id: e for e in P3.EXITS}
    assert by["x_be5"].rules().m1_stop == D("0.00")
    r = by["x_book5_be"].rules()
    assert (r.m1_book_pct, r.m1_stop, r.m2_book_pct, r.m2_stop) == (D("50"), D("0.00"), D("25"), D("5.00"))
    assert by["x_book10"].rules().m2_book_pct == D("50") and by["x_runner_trail"].tp2 == TRAIL
    assert "x_runner_ema_pre15" in P3.NOT_EXPRESSIBLE


def test_the_fee_is_exact_on_every_recorded_fill():
    from test_xau_ladder_analysis import crafted

    trade, _, _ = crafted("BUY", [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 5.2, -5, -5)])  # entry, +5 booking, stop
    notional = D("4000.00") * D("0.30") + D("4005.00") * D("0.09") + D("3995.00") * D("0.21")
    assert P3.FEE.fee(trade) == notional * D("0.0001") == D("0.239940")
    assert P3.FEE.slip(trade) == 0 and P3.FEE.cost(trade) == P3.FEE.fee(trade)
    assert P3.FEE_LISTED.fee(trade) == notional * D("0.000118")
    assert P3.SLIPPAGE[1].slip(trade) == D("0.10") * D("0.60")  # 0.30 in + 0.30 out


def test_the_contract_size_scales_notional_and_slippage():
    events = (SimpleNamespace(kind="fill", qty=D("1"), price=D("1000"), at=None),
              SimpleNamespace(kind="stop", qty=D("1"), price=D("990"), at=None))
    one = SimpleNamespace(final=SimpleNamespace(events=events), rules=SimpleNamespace(contract_size=D("1.0")))
    two = SimpleNamespace(final=SimpleNamespace(events=events), rules=SimpleNamespace(contract_size=D("2.0")))
    assert P3.FEE.fee(one) == D("0.199") and P3.FEE.fee(two) == 2 * P3.FEE.fee(one)
    assert P3.SLIPPAGE[0].slip(two) == 2 * P3.SLIPPAGE[0].slip(one) == D("0.20")


def test_exit_candidates_see_identical_signals(pool):  # noqa: F811
    counts = {e.id: X.run(e, pool, ALL).result.signals for e in P3.EXITS}
    assert len({tuple(sorted(c.items())) for c in counts.values()}) == 1


def test_plan3_end_to_end_registers_before_running(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P3, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    out.mkdir()
    folder = R.run_plan3(out, pool, cache_dir=cache, expected=None, require_prior=False)
    rows = [json.loads(x) for x in (out / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    exits = [r for r in rows if r["batch"] == "plan3_exits"]
    registered = [i for i, r in enumerate(exits) if r["status"] == "registered"]
    ran = [i for i, r in enumerate(exits) if r["status"] == "ok"]
    assert len(registered) == len(ran) == len(P3.EXITS) and max(registered) < min(ran)
    assert any(r["status"] == "not run" and r["experiment"]["id"] == "x_runner_ema_pre15" for r in exits)
    assert len([r for r in rows if r["batch"] == "plan3_recost"]) == len(P3.recost_configs())
    text = (folder / "report.txt").read_text(encoding="utf-8")
    assert "PHASE 1" in text and "PHASE 2" in text and "not proof of profitability" in text
    assert "Not confirmed: that 0.0118% is 0.01% + 18% GST" in text
    assert (folder / "rules_v1.0.json").exists() and (folder / "experiment_x_be5.json").exists()
    plan = json.loads((folder / "plan.json").read_text(encoding="utf-8"))
    assert plan["plan_hash"] == P3.plan_hash() and plan["primary"] == "fee 0.01%"


def test_plan3_refuses_without_the_prior_records(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P3.DATASET)
    with pytest.raises(R.PreservationError, match="screening.csv is missing"):
        R.run_plan3(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob("plan3_*"))


def test_any_change_to_a_prior_file_is_detected(tmp_path):
    (tmp_path / "a").mkdir()
    (tmp_path / "a" / "x.txt").write_text("x", encoding="utf-8")
    (tmp_path / "registry.jsonl").write_text("{}\n", encoding="utf-8")
    before = R.fingerprint(tmp_path)
    X.record(tmp_path / "registry.jsonl", {"batch": "new"})
    assert R.changed_since(before, tmp_path) == []
    (tmp_path / "a" / "x.txt").write_text("y", encoding="utf-8")
    assert R.changed_since(before, tmp_path) == ["a/x.txt changed or disappeared"]
