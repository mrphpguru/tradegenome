"""Plan v2 / Batch 2: the plan is a new immutable version (Batch 1's plan hash is unchanged), each candidate changes
only its documented variables, every promotion criterion is enforced exactly as written, Batch 1's records are
verified before and after (append-only registry, byte-identical files), and a frozen baseline is never rewritten."""
import json
from datetime import datetime, timedelta
from decimal import Decimal as D
from types import SimpleNamespace

import pytest

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_batch2 as B
from bots.xau_screenshot.backtest import experiment_cli as C
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest.experiment_criteria import assess
from bots.xau_screenshot.backtest.ladder import STRUCTURAL, TRAIL
from bots.xau_screenshot.config import CHART_TZ

from test_xau_experiment import ALL, cache, pool  # noqa: F401
from test_xau_ladder_backtest import world  # noqa: F401


# --- the plan --------------------------------------------------------------------------------------------------------


def test_plan_v2_is_a_new_version_and_batch_1_plan_is_untouched():
    assert P1.plan_hash() == P2.BATCH_1_PLAN == "8c59eba8b6d7"
    assert P2.plan_hash() == P2.plan_hash() != P1.plan_hash()
    assert P2.DEVELOPMENT is P1.DEVELOPMENT and P2.COSTS is P1.COSTS and P2.DATASET == "fc03190649f0"
    assert P2.CRITERIA.conservative_cost == "cost B" and P2.HOLDOUT.sealed


def test_each_candidate_changes_only_its_documented_variables():
    control = P2.CONTROL
    assert (control.policy, control.tp2, control.overrides, control.entry_filter) == (STRUCTURAL, "close_all", (), "")
    assert control.config_hash == next(e for e in P1.BATCH_1 if e.id == "structural").config_hash
    for exp in P2.BATCH_2[1:]:
        assert exp.policy == STRUCTURAL
        changed = {k for k, _ in exp.overrides} | ({"entry_filter"} if exp.entry_filter else set()) | (
            {"tp2"} if exp.tp2 != control.tp2 else set())
        assert len(changed) >= 1
        base = control.rules().to_dict()
        assert {k for k, v in exp.rules().to_dict().items() if base[k] != v} == {k for k, _ in exp.overrides}
    s_trail = next(e for e in P2.TARGETS if e.id == "s_trail")
    assert s_trail.tp2 == TRAIL and not s_trail.overrides
    m1 = next(e for e in P2.TARGETS if e.id == "s_m1_be").rules()
    assert (m1.m1_stop, m1.m2_stop, m1.m1_points) == (D("0.00"), D("5.00"), D("5.00"))


def test_d_combines_exactly_the_chosen_target_with_the_ema_filter():
    tight = next(e for e in P2.TARGETS if e.id == "s_tight")
    d = P2.combined(tight)
    assert (d.id, d.overrides, d.policy, d.tp2, d.entry_filter) == ("s_ema_tight", tight.overrides, STRUCTURAL,
                                                                     "close_all", "ema_retest")
    assert P2.combined(next(e for e in P2.TARGETS if e.id == "s_trail")).tp2 == TRAIL


# --- the criteria ----------------------------------------------------------------------------------------------------

T0 = datetime(2026, 1, 15, tzinfo=CHART_TZ)


def _trade(i, gross, when):
    events = (SimpleNamespace(kind="fill", qty=D("0.30"), price=D("1000")),
              SimpleNamespace(kind="stop", qty=D("0.30"), price=D("1000")))
    return SimpleNamespace(end="closed", signal_open=when, exit_at=when + timedelta(minutes=30),
                           final=SimpleNamespace(realized=D(gross), events=events),
                           rules=SimpleNamespace(contract_size=D("1.0")))


def _run(exp_id, values, start=T0, days=150):
    n = len(values)
    trades = [_trade(i, v, start + timedelta(days=days * i / n)) for i, v in enumerate(values)]
    return SimpleNamespace(experiment=SimpleNamespace(id=exp_id), result=SimpleNamespace(trades=trades))


def _thirds():
    return (X.Period("1", None, T0 + timedelta(days=50)), X.Period("2", T0 + timedelta(days=50), T0 + timedelta(days=100)),
            X.Period("3", T0 + timedelta(days=100), None))


# cost B on these stubs: 2 fills × 0.30 × (1000 × 0.0005 + 0.25) = 0.45 per trade
GOOD = (["6", "-2", "5", "-1", "4"] * 60)  # 300 trades, +2.40 gross per trade, no long losing streak
CONTROL_RUN = ["2", "-3"] * 150


def _assess(values, control=CONTROL_RUN, exp_id="cand", **kw):
    return assess(_run(exp_id, values, **kw), _run(P2.CONTROL_ID, control), _thirds(), P2.COSTS, P2.CRITERIA)


def test_a_clearly_better_candidate_passes_every_criterion():
    a = _assess(GOOD)
    assert a.promoted, [x.detail for x in a.failed]
    assert [x.number for x in a.checks] == [1, 2, 3, 4, 5, 6, 7]


def test_the_control_can_never_promote_itself():
    a = _assess(CONTROL_RUN, exp_id=P2.CONTROL_ID)
    assert not a.promoted and any(x.number == 4 and x.detail == "this is the control" for x in a.failed)


def test_each_criterion_fails_on_its_own_condition():
    few = _assess(GOOD[:150])  # 150 closed < 200
    assert [x.number for x in few.failed] == [6]
    costly = _assess(["0.60", "0.20"] * 150, control=["-1", "-1.5"] * 150)  # gross +0.40, net B -0.05
    assert 3 in {x.number for x in costly.failed} and 2 not in {x.number for x in costly.failed}
    streak = _assess(["30"] + ["-0.5"] * 11 + ["6", "-2", "5", "-1", "4"] * 58)
    assert 5 in {x.number for x in streak.failed}
    outlier = _assess(["400"] * 5 + ["-1"] * 295)  # positive only because of five trades
    assert 7 in {x.number for x in outlier.failed}
    noise = _assess(GOOD, control=["2.5", "1.9"] * 150)  # better than zero, not meaningfully better than control
    assert 4 in {x.number for x in noise.failed}
    one_third = _assess(["-1"] * 200 + ["6", "-2", "5", "-1", "4"] * 20)  # only the last third is positive
    assert 1 in {x.number for x in one_third.failed}


def test_one_month_cannot_carry_the_result():
    values = ["-0.2"] * 270 + ["40"] * 30  # the last month holds everything
    a = _assess(values)
    assert 7 in {x.number for x in a.failed}


# --- preservation ----------------------------------------------------------------------------------------------------


def _batch1(root):
    rep = root / P2.BATCH_1_RUN
    rep.mkdir(parents=True)
    for name in ("screening.txt", "screening.csv"):
        (rep / name).write_text(name, encoding="utf-8")
    (rep / "configs.json").write_text(json.dumps({"plan_hash": P2.BATCH_1_PLAN}), encoding="utf-8")
    (root / "baseline_v1.0_x").mkdir()
    (root / "baseline_v1.0_x" / "trades.jsonl").write_text("t\n", encoding="utf-8")
    (root / "registry.jsonl").write_text(json.dumps({"batch": "batch1", "dataset": P2.DATASET}) + "\n",
                                         encoding="utf-8")


def test_preservation_detects_any_change_and_allows_appends(tmp_path, monkeypatch):
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P2.DATASET)
    _batch1(tmp_path)
    before = B.preservation(tmp_path)
    assert before["ok"] and len(before["files"]) == 4
    X.record(tmp_path / "registry.jsonl", {"batch": "batch2"})
    assert B.unchanged_since(before, tmp_path) == []  # appending is allowed
    (tmp_path / P2.BATCH_1_RUN / "screening.txt").write_text("edited", encoding="utf-8")
    assert B.unchanged_since(before, tmp_path) == [f"{P2.BATCH_1_RUN}/screening.txt changed or disappeared"]
    (tmp_path / "registry.jsonl").write_text("{}\n", encoding="utf-8")
    assert "the registry's earlier entries changed" in B.unchanged_since(before, tmp_path)


def test_batch2_refuses_to_run_without_verified_batch_1(tmp_path, pool, monkeypatch):  # noqa: F811
    monkeypatch.setattr(X, "dataset_id", lambda cache_dir=None: P2.DATASET)
    with pytest.raises(B.PreservationError, match="registry.jsonl is missing"):
        B.run_batch2(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob("batch2_*"))
    _batch1(tmp_path)
    (tmp_path / P2.BATCH_1_RUN / "screening.csv").unlink()
    with pytest.raises(B.PreservationError, match="screening.csv is missing"):
        B.run_batch2(tmp_path, pool, cache_dir=tmp_path)
    assert not list(tmp_path.glob("batch2_*"))


def test_a_frozen_baseline_is_verified_never_rewritten(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P1, "DEVELOPMENT", ALL)
    folder = C.baseline(tmp_path, pool, cache, expected=None)
    stamp = {p.name: p.stat().st_mtime_ns for p in folder.iterdir()}
    assert C.baseline(tmp_path, pool, cache, expected=None) == folder
    assert {p.name: p.stat().st_mtime_ns for p in folder.iterdir()} == stamp
    (folder / "trades.jsonl").write_text("tampered\n", encoding="utf-8")
    with pytest.raises(C.BaselineChanged):
        C.baseline(tmp_path, pool, cache, expected=None)
    assert (folder / "trades.jsonl").read_text(encoding="utf-8") == "tampered\n"


def test_baseline_costs_are_verified_by_value_not_by_text(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P1, "DEVELOPMENT", ALL)
    folder = C.baseline(tmp_path, pool, cache, expected=None)
    trades = folder / "trades.jsonl"
    records = [json.loads(line) for line in trades.read_text(encoding="utf-8").splitlines()]
    assert records

    def rewrite(transform):
        trades.write_text("".join(json.dumps({**r, "costs": {k: transform(v) for k, v in r["costs"].items()}},
                                             sort_keys=True) + "\n" for r in records), encoding="utf-8")

    rewrite(lambda v: v + ("0" if "." in v else ".0"))  # same amounts, one more trailing zero
    assert C.baseline(tmp_path, pool, cache, expected=None) == folder
    rewrite(lambda v: str(D(v) + D("0.0001")))  # a real change in an amount
    with pytest.raises(C.BaselineChanged):
        C.baseline(tmp_path, pool, cache, expected=None)


def test_batch2_end_to_end_on_synthetic_data(cache, pool, tmp_path, monkeypatch):  # noqa: F811
    monkeypatch.setattr(P2, "DEVELOPMENT", ALL)
    monkeypatch.setattr(P1, "DEVELOPMENT", ALL)
    out = tmp_path / "out"
    out.mkdir()
    folder = B.run_batch2(out, pool, cache_dir=cache, expected=None, require_batch1=False)
    text = (folder / "report.txt").read_text(encoding="utf-8")
    assert "SCREENING RESULTS (development period only; not proof of profitability)" in text
    assert "BATCH 1 REFERENCE" in text and "D decision (rule fixed in plan v2)" in text
    for exp in P2.BATCH_2:
        assert f"\n{exp.id}: " in text and (folder / f"experiment_{exp.id}.json").exists()
    registry = [json.loads(x) for x in (out / "registry.jsonl").read_text(encoding="utf-8").splitlines()]
    assert {r["plan_hash"] for r in registry} == {P2.plan_hash()} and all(r["batch"] == "batch2" for r in registry)
    ids = [r["experiment"]["id"] for r in registry]
    assert set(ids) >= {e.id for e in P2.BATCH_2} and ("D" in ids or any(i.startswith("s_ema_") for i in ids))
    plan = json.loads((folder / "plan.json").read_text(encoding="utf-8"))
    assert plan["criteria"]["min_gain_per_lot"] == "0.50" and plan["plan_hash"] == P2.plan_hash()
    assert not list(folder.glob("rules_exp*")) and (folder / "rules_v1.0.json").exists()
