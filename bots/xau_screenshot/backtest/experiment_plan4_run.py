"""Plan v4 run (research only; development period only — screening, not proof).

Order: verify every prior record (report folders byte-for-byte, registry only appended to, plans v1–v3 and rulebook
v1.0 unchanged, the dataset) → register every plan v4 configuration → re-run the structural control and require it to
equal its stored gross → run the candidate and ablations → assess each against the plan v4 criteria → write a new
folder → verify again.
"""
from __future__ import annotations

import csv
import json
from datetime import datetime
from pathlib import Path

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan_v4 as P4
from bots.xau_screenshot.backtest.experiment_cli import _dataset, metrics_dict, metrics_lines
from bots.xau_screenshot.backtest.experiment_criteria import assess
from bots.xau_screenshot.backtest.experiment_plan3_run import (HEAD, PreservationError, _csv_row, _head, _line,
                                                                changed_since, fingerprint)
from bots.xau_screenshot.backtest.experiment_plan3_run import preflight as preflight_v3
from bots.xau_screenshot.backtest.history import BACKTEST_DIR


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = preflight_v3(out_root, cache_dir)
    if P3.plan_hash() != P4.PLAN_3:
        problems.append(f"plan v3 changed ({P3.plan_hash()})")
    if not (out_root / P4.PLAN_3_RUN / "recost.csv").exists():
        problems.append(f"{P4.PLAN_3_RUN}/recost.csv is missing")
    return problems


def stored_control(out_root: Path) -> dict | None:
    with (out_root / P4.PLAN_3_RUN / "recost.csv").open(encoding="utf-8") as f:
        return next((r for r in csv.DictReader(f) if r["config"] == f"batch2:{P4.CONTROL.id}"), None)


def run_plan4(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR, now: datetime | None = None,
              expected: str | None = P4.DATASET, require_prior: bool = True) -> Path:
    problems = preflight(out_root, cache_dir) if require_prior else []
    if problems:
        raise PreservationError("prior records could not be verified: " + "; ".join(problems))
    before = fingerprint(out_root)
    dataset = _dataset(cache_dir, expected)
    folder = out_root / f"plan4_{(now or datetime.now()):%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True)
    registry = out_root / "registry.jsonl"
    plan = P4.plan_hash()

    def record(exp: dict, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": "plan4", "plan_version": 4,
                            "plan_hash": plan, "dataset": dataset["id"], "experiment": exp,
                            "period": P4.DEVELOPMENT.label, **extra})

    for exp in P4.PLAN_4:  # registered before any run
        record(exp.to_dict(), status="registered", config_hash=exp.config_hash, rule_hash=exp.rules().hash)
    (folder / "plan.json").write_text(json.dumps(
        {"plan_version": 4, "plan_hash": plan, "dataset": dataset, "primary": P4.PRIMARY,
         "conservative": P4.CONSERVATIVE.name, "criteria": {k: str(v) for k, v in vars(P4.CRITERIA).items()},
         "costs": [{"name": c.name, "fee_pct": str(c.fee_pct), "slippage": str(c.slippage)} for c in P4.COSTS],
         "control": P4.CONTROL.to_dict(),
         "experiments": [e.to_dict() | {"config_hash": e.config_hash, "rule_hash": e.rules().hash}
                         for e in P4.PLAN_4]}, indent=2), encoding="utf-8")

    control = X.run(P4.CONTROL, pool, P4.DEVELOPMENT)
    control_m = X.metrics(control, P4.COSTS, P4.DEV_THIRDS, primary=P4.PRIMARY)
    row = stored_control(out_root) if require_prior else None
    if require_prior and (row is None or (str(control_m.closed), str(control_m.gross)) != (row["closed"],
                                                                                          row["gross"])):
        raise PreservationError("the structural control does not reproduce its stored gross — nothing was run")

    results: list[tuple[X.ExperimentRun, X.Metrics]] = []
    assessments = {}
    for exp in P4.PLAN_4:
        try:
            er = X.run(exp, pool, P4.DEVELOPMENT)
            m = X.metrics(er, P4.COSTS, P4.DEV_THIRDS, len(P4.PLAN_4), primary=P4.PRIMARY)
            X.write_snapshot(exp, folder)
        except Exception as e:
            record(exp.to_dict(), status="failed", error=f"{type(e).__name__}: {e}")
            continue
        a = assess(er, control, P4.DEV_THIRDS, P4.COSTS, P4.CRITERIA)
        results.append((er, m))
        assessments[exp.id] = a
        record(exp.to_dict(), status="ok", config_hash=m.config_hash, rule_hash=m.rule_hash, closed=m.closed,
               gross=str(m.gross), net_primary=str(m.cost(P4.PRIMARY).net), promoted=a.promoted,
               failed=[c.number for c in a.failed])

    write_reports(folder, plan, dataset, (control, control_m), results, assessments)
    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during plan v4: " + "; ".join(after))
    return folder


def write_reports(folder: Path, plan: str, dataset: dict, control, results, assessments, *, version: int = 4,
                  configs=P4.PLAN_4, references=()) -> None:
    """`references`: extra (run, metrics) rows shown after the control (plan v5: its base, re-run)."""
    rows = [control, *references, *results]
    with (folder / "comparison.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow([*HEAD, "gross_per_lot", "net_per_lot", "promoted", "failed_criteria"])
        for er, m in rows:
            a = assessments.get(er.experiment.id)
            w.writerow([*_csv_row(er.experiment.id, er, m), m.cost("gross").per_lot, m.cost(P4.PRIMARY).per_lot,
                        "" if a is None else a.promoted, "" if a is None else " ".join(str(c.number)
                                                                                       for c in a.failed)])
    lines = [f"PLAN v{version} {plan} · dataset {dataset['id']} · {P4.DEVELOPMENT.label} · SCREENING RESULTS (development "
             "period only; not proof of profitability). Validation and holdout were not run.",
             "Fee 0.01% confirmed; 0.0118% = CoinDCX listed fee (0.01% + 18% GST, not confirmed); slippage assumed; "
             "funding not modelled. No INR is claimed.", "",
             f"Control: {P4.CONTROL.id} — {P4.CONTROL.title}"]
    lines += [f"  {er.experiment.id}: {er.experiment.title} (reference, re-run)" for er, _ in references]
    lines += [f"  {e.id}: {e.title}" for e in configs]
    lines += ["", _head(), *[_line(er.experiment.id, er, m) for er, m in rows], "",
              "Per lot (price points per lot filled): " + " · ".join(
                  f"{er.experiment.id} gross {m.cost('gross').per_lot:+.3f} / net {m.cost(P4.PRIMARY).per_lot:+.3f}"
                  for er, m in rows if m.cost("gross").per_lot is not None), "",
              f"PROMOTION (plan v2 criteria; conservative cost {P4.CONSERVATIVE.name}; control {P4.CONTROL.id}):"]
    for er, _ in results:
        a = assessments[er.experiment.id]
        lines.append(f"  {er.experiment.id}: {'PROMOTED' if a.promoted else 'not promoted'}")
        lines += [f"    {'✓' if c.passed else '✗'} {c.number} {c.name}: {c.detail}" for c in a.checks]
    lines += ["", "DETAILS:"]
    for er, m in rows:
        lines += metrics_lines(m) + [""]
    (folder / "report.txt").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (folder / "metrics.json").write_text(json.dumps(
        {er.experiment.id: metrics_dict(m) for er, m in rows}, indent=2, default=str), encoding="utf-8")
