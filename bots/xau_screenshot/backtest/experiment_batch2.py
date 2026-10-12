"""Batch 2 (plan v2): the structural-stop focus. Research only; development period only (screening, not proof).

Order: verify that Batch 1 is preserved (stop if not) → reproduce v1.0 and the Batch 1 structural result → run A, B,
C → decide D by the plan's rule and run it → assess every run against the plan v2 criteria → write a new report
folder and append to the registry → verify Batch 1 is still byte-identical. Validation and the holdout are not run.
"""
from __future__ import annotations

import csv
import hashlib
import json
from dataclasses import asdict
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest.experiment_cli import (
    _ci,
    _d,
    _dataset,
    _pct,
    metrics_dict,
    metrics_lines,
    write_version_snapshot,
)
from bots.xau_screenshot.backtest.experiment_criteria import Assessment, assess, closed_trades, per_lot
from bots.xau_screenshot.backtest.history import BACKTEST_DIR
from bots.xau_screenshot.backtest.ladder_analysis import data_quality
from bots.xau_screenshot.rulebook.store import BUILTIN

V1_HASH = "4f12017437a9"


class PreservationError(RuntimeError):
    pass


def _sha(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def preservation(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> dict:
    """Fingerprints of every Batch 1 record plus the identity checks; `ok` False means: do not run Batch 2."""
    problems = []
    registry = out_root / "registry.jsonl"
    files = sorted([*out_root.glob("batch1_*/*"), *out_root.glob("baseline_*/*")])
    if not registry.exists():
        problems.append("registry.jsonl is missing")
    rows = [json.loads(x) for x in registry.read_text(encoding="utf-8").splitlines()] if registry.exists() else []
    b1 = [r for r in rows if r.get("batch") == "batch1"]
    if not b1:
        problems.append("the registry holds no Batch 1 entries")
    if any(r.get("dataset") != P2.DATASET for r in b1):
        problems.append("a Batch 1 registry entry has another dataset")
    report = out_root / P2.BATCH_1_RUN
    for name in ("screening.txt", "screening.csv", "configs.json"):
        if not (report / name).exists():
            problems.append(f"{P2.BATCH_1_RUN}/{name} is missing")
    if (report / "configs.json").exists() and \
            json.loads((report / "configs.json").read_text(encoding="utf-8"))["plan_hash"] != P2.BATCH_1_PLAN:
        problems.append("the Batch 1 report is not plan " + P2.BATCH_1_PLAN)
    if P1.plan_hash() != P2.BATCH_1_PLAN:
        problems.append(f"the Batch 1 plan was edited (hash {P1.plan_hash()}, frozen {P2.BATCH_1_PLAN})")
    if BUILTIN.hash != V1_HASH:
        problems.append(f"rulebook v1.0 changed (hash {BUILTIN.hash}, expected {V1_HASH})")
    found = X.dataset_id(cache_dir)
    if found != P2.DATASET:
        problems.append(f"dataset {found}, the plans were frozen on {P2.DATASET}")
    return {"ok": not problems, "problems": problems, "registry_lines": len(rows),
            "registry_sha256": _sha(registry) if registry.exists() else None,
            "batch1_registry_entries": len(b1), "files": {f.relative_to(out_root).as_posix(): _sha(f) for f in files},
            "rule_set": f"{BUILTIN.id} · {BUILTIN.hash}", "batch1_plan": P1.plan_hash(), "dataset": found}


def unchanged_since(before: dict, out_root: Path) -> list[str]:
    """Every Batch 1 file byte-identical and the registry's first lines untouched (only appended to)."""
    problems = []
    for rel, sha in before["files"].items():
        path = out_root / rel
        if not path.exists() or _sha(path) != sha:
            problems.append(f"{rel} changed or disappeared")
    if before["registry_sha256"] is None:  # there was no registry before (never the case once Batch 1 exists)
        return problems
    lines = (out_root / "registry.jsonl").read_bytes().splitlines(keepends=True)
    prefix = b"".join(lines[: before["registry_lines"]])
    if hashlib.sha256(prefix).hexdigest() != before["registry_sha256"]:
        problems.append("the registry's earlier entries changed")
    return problems


def batch1_row(out_root: Path, exp_id: str) -> dict:
    with (out_root / P2.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        return next(r for r in csv.DictReader(f) if r["experiment"] == exp_id)


def _same_as_batch1(m: X.Metrics, row: dict) -> bool:
    return (str(m.closed) == row["closed"] and m.config_hash == row["config_hash"] and str(m.gross) == row["gross"]
            and str(m.cost(P1.COST_A.name).net) == row["cost A:net"])


def run_batch2(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR, now: datetime | None = None,
               expected: str | None = P2.DATASET, require_batch1: bool = True) -> Path:
    before = preservation(out_root, cache_dir)
    if require_batch1 and not before["ok"]:
        raise PreservationError("Batch 1 preservation could not be verified: " + "; ".join(before["problems"]))
    dataset = _dataset(cache_dir, expected)
    stamp = (now or datetime.now()).strftime("%Y%m%d_%H%M%S")
    folder = out_root / f"batch2_{stamp}"
    folder.mkdir(parents=True)
    registry = out_root / "registry.jsonl"
    c, thirds, costs = P2.CRITERIA, P2.DEV_THIRDS, P2.COSTS
    plan = P2.plan_hash()
    tests = len(P2.BATCH_2) + 1

    def entry(exp, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": "batch2", "plan_version": 2,
                            "plan_hash": plan, "dataset": dataset["id"], "experiment": exp.to_dict(),
                            "period": P2.DEVELOPMENT.label, **extra})

    reference = X.run(P1.BASE, pool, P2.DEVELOPMENT)  # v1.0, recomputed in memory for the comparison
    ref_m = X.metrics(reference, costs, thirds, tests, primary=P1.PRIMARY)
    runs: dict[str, X.ExperimentRun] = {}
    results: dict[str, X.Metrics] = {}
    failures: list[tuple[str, str]] = []

    def attempt(exp):
        try:
            er = X.run(exp, pool, P2.DEVELOPMENT)
            m = X.metrics(er, costs, thirds, tests, primary=P1.PRIMARY)
            X.write_snapshot(exp, folder)
            runs[exp.id], results[exp.id] = er, m
            return er
        except Exception as e:  # recorded, never hidden
            failures.append((exp.id, f"{type(e).__name__}: {e}"))
            entry(exp, status="failed", error=f"{type(e).__name__}: {e}")
            return None

    for exp in P2.BATCH_2:
        attempt(exp)
    control = runs.get(P2.CONTROL_ID)
    if control is None:
        raise RuntimeError("the structural control failed — nothing can be assessed")
    checks = {"v1.0 equals Batch 1 base": _same_as_batch1(ref_m, batch1_row(out_root, "base")) if require_batch1
              else None,
              "control equals Batch 1 structural": _same_as_batch1(results[P2.CONTROL_ID], batch1_row(
                  out_root, "structural")) if require_batch1 else None}
    if require_batch1 and not all(checks.values()):
        raise PreservationError(f"reproduction failed: {checks}")

    gains = {e.id: per_lot(closed_trades(runs[e.id])) - per_lot(closed_trades(control))
             for e in P2.TARGETS if e.id in runs}
    qualifying = [e for e in P2.TARGETS if e.id in gains and gains[e.id] >= float(c.min_gain_per_lot)]
    best = max(qualifying, key=lambda e: gains[e.id]) if qualifying else None
    d_note = (f"D = EMA retest + {best.id} (gross gain {gains[best.id]:+.3f} points per lot)" if best else
              f"D not run: no C configuration improved gross by ≥ {c.min_gain_per_lot} points per lot over the control "
              f"({', '.join(f'{k} {v:+.3f}' for k, v in gains.items())})")
    if best is not None:
        attempt(P2.combined(best))
    else:
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": "batch2", "plan_version": 2,
                            "plan_hash": plan, "dataset": dataset["id"], "experiment": {"id": "D"},
                            "status": "not run", "reason": d_note})

    assessments: dict[str, Assessment] = {}
    for exp_id, er in runs.items():
        a = assess(er, control, thirds, costs, c)
        assessments[exp_id] = a
        m = results[exp_id]
        entry(er.experiment, status="ok", config_hash=m.config_hash, rule_hash=m.rule_hash, closed=m.closed,
              win_rate=m.win_rate, gross=str(m.gross), promoted=a.promoted,
              failed_criteria=[x.number for x in a.failed])

    write_report(folder, out_root, dataset, plan, before, checks, ref_m, results, assessments, failures, d_note, runs,
                 gains, require_batch1)
    after = unchanged_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps(
        {"before": before, "after_problems": after, "reproduction": checks}, indent=2), encoding="utf-8")
    if after:
        raise PreservationError("Batch 1 records changed during Batch 2: " + "; ".join(after))
    return folder


def _row(name: str, m: X.Metrics | None, csvrow: dict | None = None, verdict: str = "") -> str:
    if m is not None:
        g, b = m.cost("gross"), m.cost(P1.COST_B.name)
        a = m.cost(P1.COST_A.name)
        return (f"{name:<16} {m.closed:>6} {_pct(m.win_rate):>6} {_ci(m.ci95):>12} {_d(m.gross):>9} "
                f"{_d(g.expectancy, 3):>8} {'n/a' if g.profit_factor is None else f'{g.profit_factor:.2f}':>5} "
                f"{_d(a.expectancy, 3):>8} {_d(b.expectancy, 3):>8} {_d(g.avg_win):>7} {_d(g.avg_loss):>7} "
                f"{_d(b.max_drawdown):>10} {b.losing_streak:>6}  {verdict}")
    r = csvrow
    return (f"{name:<16} {r['closed']:>6} {float(r['win_rate']) * 100:>5.1f}% "
            f"{float(r['ci95_low']) * 100:.1f}–{float(r['ci95_high']) * 100:.1f}% {_d(Decimal(r['gross'])):>9} "
            f"{_d(Decimal(r['gross:expectancy']), 3):>8} {float(r['gross:profit_factor']):>5.2f} "
            f"{_d(Decimal(r['cost A:expectancy']), 3):>8} {_d(Decimal(r['cost B:expectancy']), 3):>8} {'':>7} "
            f"{'':>7} {_d(Decimal(r['cost B:max_drawdown'])):>10} {r['cost B:losing_streak']:>6}  {verdict}")


def write_report(folder, out_root, dataset, plan, before, checks, ref_m, results, assessments, failures, d_note,
                 runs, gains, require_batch1) -> None:
    c = P2.CRITERIA
    (folder / "plan.json").write_text(json.dumps(
        {"plan_version": 2, "plan_hash": plan, "batch_1_plan": P2.BATCH_1_PLAN, "batch_1_reference": P2.BATCH_1_RUN,
         "dataset": dataset, "criteria": asdict(c), "control": P2.CONTROL_ID,
         "costs": [{"name": m.name, "fee_pct": str(m.fee_pct), "slippage": str(m.slippage)} for m in P2.COSTS],
         "experiments": [e.to_dict() for e in P2.BATCH_2], "d_decision": d_note}, indent=2), encoding="utf-8")
    write_version_snapshot(BUILTIN, folder)
    with (folder / "comparison.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["experiment", "config_hash", "rule_hash", "closed", "win_rate", "ci95_low", "ci95_high", "gross",
                    *[f"{m.name}:{k}" for m in P2.COSTS for k in ("net", "expectancy", "per_lot", "profit_factor",
                                                                  "max_drawdown", "losing_streak", "avg_win",
                                                                  "avg_loss")], "promoted", "failed_criteria"])
        for exp_id, m in [("v1.0 (reference)", ref_m), *results.items()]:
            a = assessments.get(exp_id)
            w.writerow([exp_id, m.config_hash, m.rule_hash, m.closed, m.win_rate, *m.ci95, m.gross,
                        *[getattr(m.cost(cm.name), k) for cm in P2.COSTS for k in (
                            "net", "expectancy", "per_lot", "profit_factor", "max_drawdown", "losing_streak",
                            "avg_win", "avg_loss")], "" if a is None else a.promoted,
                        "" if a is None else " ".join(str(x.number) for x in a.failed)])
    head = (f"{'':<16} {'closed':>6} {'win':>6} {'95% CI':>12} {'gross':>9} {'g/trade':>8} {'PF':>5} "
            f"{'A/trade':>8} {'B/trade':>8} {'avg win':>7} {'avg los':>7} {'maxDD B':>10} {'strk B':>6}")
    lines = [
        f"BATCH 2 — SCREENING RESULTS (development period only; not proof of profitability) · {folder.name}",
        f"Plan v2 {plan} · dataset {dataset['id']} · {P2.DEVELOPMENT.label} · rulebook reference "
        f"{BUILTIN.id} · {BUILTIN.hash}. Validation and holdout were not run.",
        "Historical simulation; point-lots = price points × lots. Costs are assumed, not verified; no INR is claimed.",
        "", "BATCH 1 REFERENCE (preserved, not regenerated):",
        f"  Report {P2.BATCH_1_RUN} · plan {P2.BATCH_1_PLAN} · {before['batch1_registry_entries']} Batch 1 registry "
        f"entries · {len(before['files'])} Batch 1 / baseline files fingerprinted · checks: "
        + ("all passed" if before["ok"] else "; ".join(before["problems"])),
        "  Reproduction: " + ", ".join(f"{k}: {'yes' if v else ('not checked' if v is None else 'NO')}"
                                      for k, v in checks.items()), "",
        "COMPARISON (gross unless labelled; A/B = net expectancy per trade under cost A / cost B):", head,
        _row("v1.0", ref_m, verdict="original canonical (reference)")]
    if require_batch1:
        lines.append(_row("B1 structural", None, batch1_row(out_root, "structural"), "Batch 1 candidate (from its report)"))
    for exp_id, m in results.items():
        a = assessments[exp_id]
        lines.append(_row(exp_id, m, verdict="PROMOTED to validation" if a.promoted else
                          "not promoted — fails " + ", ".join(str(x.number) for x in a.failed)))
    for exp_id, error in failures:
        lines.append(f"{exp_id:<16} FAILED — {error}")
    lines += ["", f"D decision (rule fixed in plan v2): {d_note}",
              "Gross gain per lot over the control: " + ", ".join(f"{k} {v:+.3f}" for k, v in gains.items()), ""]
    if "s_ema" in runs and any(k.startswith("s_ema_") for k in runs):
        d_id = next(k for k in runs if k.startswith("s_ema_"))
        target = "s_" + d_id[len("s_ema_"):]
        base_g = per_lot(closed_trades(runs[P2.CONTROL_ID]))
        parts = {k: per_lot(closed_trades(runs[k])) - base_g for k in ("s_ema", target, d_id)}
        lines.append(f"Interaction: {d_id} {parts[d_id]:+.3f} per lot vs the sum of the single effects "
                     f"{parts['s_ema'] + parts[target]:+.3f} → interaction {parts[d_id] - parts['s_ema'] - parts[target]:+.3f}")
    lines += ["", "PROMOTION CRITERIA (plan v2, fixed before running) — every candidate:"]
    for exp_id, a in assessments.items():
        lines.append(f"{exp_id}: {'PROMOTED' if a.promoted else 'not promoted'}")
        lines += [f"  {'✓' if x.passed else '✗'} {x.number}. {x.name}: {x.detail}" for x in a.checks]
    lines += ["", "DETAILS:"]
    for exp_id, m in [("v1.0 (reference)", ref_m), *results.items()]:
        lines += metrics_lines(m) + [""]
    lines += ["Data quality and exclusions (the same verified data for every run):",
              *[f"  {x}" for x in data_quality(runs[P2.CONTROL_ID].result)]]
    (folder / "report.txt").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (folder / "metrics.json").write_text(json.dumps({k: metrics_dict(m) for k, m in
                                                     [("v1.0", ref_m), *results.items()]}, indent=2, default=str),
                                         encoding="utf-8")
