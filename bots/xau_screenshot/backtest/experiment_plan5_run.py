"""Plan v5 run (research only; development period only — screening, not proof).

Order: verify every prior record (plan v4's checks plus plan v4 unchanged and its run present) → register every
plan v5 configuration → re-run the structural control and c_ladder, each required to equal its stored gross → run the
exit changes → assess each against the plan v4 criteria → write a new folder → verify again.
"""
from __future__ import annotations

import csv
import json
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan_v4 as P4
from bots.xau_screenshot.backtest import experiment_plan_v5 as P5
from bots.xau_screenshot.backtest.experiment_cli import _dataset
from bots.xau_screenshot.backtest.experiment_criteria import assess
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError, changed_since, fingerprint
from bots.xau_screenshot.backtest.experiment_plan4_run import preflight as preflight_v4
from bots.xau_screenshot.backtest.experiment_plan4_run import write_reports
from bots.xau_screenshot.backtest.history import BACKTEST_DIR


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = preflight_v4(out_root, cache_dir)
    if P4.plan_hash() != P5.PLAN_4:
        problems.append(f"plan v4 changed ({P4.plan_hash()})")
    if not (out_root / P5.PLAN_4_RUN / "comparison.csv").exists():
        problems.append(f"{P5.PLAN_4_RUN}/comparison.csv is missing")
    return problems


def stored(out_root: Path) -> dict[str, dict]:
    with (out_root / P5.PLAN_4_RUN / "comparison.csv").open(encoding="utf-8") as f:
        return {r["config"]: r for r in csv.DictReader(f)}


def run_plan5(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR, now: datetime | None = None,
              expected: str | None = P5.DATASET, require_prior: bool = True) -> Path:
    problems = preflight(out_root, cache_dir) if require_prior else []
    if problems:
        raise PreservationError("prior records could not be verified: " + "; ".join(problems))
    before = fingerprint(out_root)
    dataset = _dataset(cache_dir, expected)
    folder = out_root / f"plan5_{(now or datetime.now()):%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True)
    registry = out_root / "registry.jsonl"
    plan = P5.plan_hash()

    def record(exp: dict, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": "plan5", "plan_version": 5,
                            "plan_hash": plan, "dataset": dataset["id"], "experiment": exp,
                            "period": P5.DEVELOPMENT.label, **extra})

    for exp in P5.PLAN_5:  # registered before any run
        record(exp.to_dict(), status="registered", config_hash=exp.config_hash, rule_hash=exp.rules().hash)
    (folder / "plan.json").write_text(json.dumps(
        {"plan_version": 5, "plan_hash": plan, "dataset": dataset, "primary": P5.PRIMARY,
         "conservative": P5.CONSERVATIVE.name, "criteria": {k: str(v) for k, v in vars(P5.CRITERIA).items()},
         "control": P5.CONTROL.to_dict(), "base": P5.BASE.to_dict(),
         "experiments": [e.to_dict() | {"config_hash": e.config_hash, "rule_hash": e.rules().hash}
                         for e in P5.PLAN_5]}, indent=2), encoding="utf-8")

    prior = stored(out_root) if require_prior else {}
    refs = []
    for exp, tests in ((P5.CONTROL, 1), (P5.BASE, len(P4.PLAN_4))):
        er = X.run(exp, pool, P5.DEVELOPMENT)
        m = X.metrics(er, P5.COSTS, P5.DEV_THIRDS, tests, primary=P5.PRIMARY)
        row = prior.get(exp.id)
        if require_prior and (row is None or (str(m.closed), str(m.gross)) != (row["closed"], row["gross"])):
            raise PreservationError(f"{exp.id} does not reproduce its stored plan v4 gross — nothing was run")
        refs.append((er, m))
    (control, control_m), base = refs

    results, assessments = [], {}
    for exp in (P5.BASE, *P5.PLAN_5):
        if exp is not P5.BASE:
            try:
                er = X.run(exp, pool, P5.DEVELOPMENT)
                m = X.metrics(er, P5.COSTS, P5.DEV_THIRDS, len(P5.PLAN_5), primary=P5.PRIMARY)
                X.write_snapshot(exp, folder)
            except Exception as e:
                record(exp.to_dict(), status="failed", error=f"{type(e).__name__}: {e}")
                continue
            results.append((er, m))
        else:
            er, m = base
        a = assess(er, control, P5.DEV_THIRDS, P5.COSTS, P5.CRITERIA)
        assessments[exp.id] = a
        if exp is not P5.BASE:
            record(exp.to_dict(), status="ok", config_hash=m.config_hash, rule_hash=m.rule_hash, closed=m.closed,
                   gross=str(m.gross), net_primary=str(m.cost(P5.PRIMARY).net), promoted=a.promoted,
                   failed=[c.number for c in a.failed])

    write_reports(folder, plan, dataset, (control, control_m), results, assessments, version=5, configs=P5.PLAN_5,
                  references=(base,))
    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during plan v5: " + "; ".join(after))
    return folder
