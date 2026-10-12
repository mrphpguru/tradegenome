"""Plan v4: the combined candidate is exactly E1 only + EMA5 retest + structural stop + Trail, each ablation removes
exactly one of those components, the earlier plans are unchanged, every configuration is registered before it runs,
and a missing prior record stops the run before anything is written."""
import json

import pytest

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan_v4 as P4
from bots.xau_screenshot.backtest import experiment_plan4_run as R
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, STRUCTURAL, TRAIL

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401


def _parts(e):
    return {"e1_only": e.rules().e2_qty == 0 and e.rules().e3_qty == 0, "ema": e.entry_filter == "ema_retest",
            "structural": e.policy == STRUCTURAL, "trail": e.tp2 == TRAIL}


def test_plan_v4_is_new_and_the_earlier_plans_are_unchanged():
    assert P3.plan_hash() == P4.PLAN_3 and P2.plan_hash() == P4.BATCH_2_PLAN
    assert P4.plan_hash() not in (P4.BATCH_1_PLAN, P4.BATCH_2_PLAN, P4.PLAN_3)
    assert P4.CRITERIA.conservative_cost == "0.01% + slip 0.10" in {c.name for c in P4.COSTS}
    assert P4.CONTROL is P2.CONTROL and P4.PRIMARY == "fee 0.01%"


def test_the_candidate_and_each_ablation_drop_exactly_one_component():
    assert all(_parts(P4.CANDIDATE).values())
    dropped = {e.id: {k for k, v in _parts(e).items() if not v} for e in P4.ABLATIONS}
    assert dropped == {"c_ladder": {"e1_only"}, "c_no_ema": {"ema"}, "c_no_trail": {"trail"}}
    assert P4.ABLATIONS[2].tp2 == CLOSE_ALL
    for e in P4.PLAN_4:  # nothing else differs from v1.0
        changed = {k for k, v in e.rules().to_dict().items() if P3.EXIT_BASE.rules().to_dict()[k] != v}
        assert changed <= {"e2_qty", "e3_qty"}, e.id


def test_plan4_end_to_end_registers_before_running(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P4, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    out.mkdir()
    folder = R.run_plan4(out, pool, cache_dir=cache, expected=None, require_prior=False)
    rows = [json.loads(x) for x in (out / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    registered = [i for i, r in enumerate(rows) if r["status"] == "registered"]
    ran = [i for i, r in enumerate(rows) if r["status"] == "ok"]
    assert len(registered) == len(ran) == len(P4.PLAN_4) and max(registered) < min(ran)
    assert all("promoted" in rows[i] for i in ran)
    text = (folder / "report.txt").read_text(encoding="utf-8")
    assert "not proof of profitability" in text and "PROMOTION" in text and "c_combo" in text
    assert (folder / "experiment_c_combo.json").exists()
    plan = json.loads((folder / "plan.json").read_text(encoding="utf-8"))
    assert plan["plan_hash"] == P4.plan_hash() and plan["conservative"] == "0.01% + slip 0.10"


def test_plan4_refuses_without_the_prior_records(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P4.DATASET)
    with pytest.raises(R.PreservationError, match="missing"):
        R.run_plan4(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob("plan4_*"))
