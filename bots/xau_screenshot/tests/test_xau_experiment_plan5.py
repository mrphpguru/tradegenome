"""Plan v5: each configuration is c_ladder with only its stated exit values changed, the earlier plans are unchanged,
every configuration is registered before it runs, and a missing prior record stops the run before anything runs."""
import json
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan_v4 as P4
from bots.xau_screenshot.backtest import experiment_plan_v5 as P5
from bots.xau_screenshot.backtest import experiment_plan5_run as R

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401


def test_plan_v5_is_new_and_plan_v4_is_unchanged():
    assert P4.plan_hash() == P5.PLAN_4 != P5.plan_hash()
    assert P5.CRITERIA is P4.CRITERIA and P5.BASE is P4.ABLATIONS[0]


def test_each_configuration_changes_only_its_exit_values():
    base = P5.BASE.rules().to_dict()
    expected = {"d_runner": {"m1_book_pct"}, "d_net_be": {"m1_stop"}, "d_both": {"m1_book_pct", "m1_stop"}}
    for e in P5.PLAN_5:
        changed = {k for k, v in e.rules().to_dict().items() if base[k] != v}
        assert changed == expected[e.id], e.id
        assert (e.policy, e.tp2, e.entry_filter) == (P5.BASE.policy, P5.BASE.tp2, P5.BASE.entry_filter)
    r = P5.PLAN_5[2].rules()
    assert (r.m1_book_pct, r.m1_stop) == (D("15"), D("-2.14"))
    assert -r.m1_stop * (100 - D("30")) <= r.m1_points * D("30")  # -2.14 never gives back more than the 30% booking


def test_plan5_end_to_end_registers_before_running(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P5, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    out.mkdir()
    folder = R.run_plan5(out, pool, cache_dir=cache, expected=None, require_prior=False)
    rows = [json.loads(x) for x in (out / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    registered = [i for i, r in enumerate(rows) if r["status"] == "registered"]
    ran = [i for i, r in enumerate(rows) if r["status"] == "ok"]
    assert len(registered) == len(ran) == len(P5.PLAN_5) and max(registered) < min(ran)
    text = (folder / "report.txt").read_text(encoding="utf-8")
    assert text.startswith("PLAN v5") and "c_ladder" in text and "d_both" in text and "not proof" in text
    assert json.loads((folder / "plan.json").read_text(encoding="utf-8"))["plan_hash"] == P5.plan_hash()


def test_plan5_refuses_without_the_prior_records(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P5.DATASET)
    with pytest.raises(R.PreservationError, match="missing"):
        R.run_plan5(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob("plan5_*"))
