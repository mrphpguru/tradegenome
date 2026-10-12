"""Experiment runs and their reproducible reports (research only; docs/AiBot/STRATEGY_EXPERIMENTS.md).

    python -m bots.xau_screenshot.backtest.experiment_cli baseline   # Phase 1: freeze the v1.0 baseline
    python -m bots.xau_screenshot.backtest.experiment_cli screen     # Phase 2: Batch 1 on the development period
    python -m bots.xau_screenshot.backtest.experiment_cli batch2     # plan v2: Batch 2 (structural-stop focus)
    python -m bots.xau_screenshot.backtest.experiment_cli plan3      # plan v3: 0.01% fee recalculation + exits
    python -m bots.xau_screenshot.backtest.experiment_cli plan4      # plan v4: combined RRR candidate + ablations
    python -m bots.xau_screenshot.backtest.experiment_cli plan5      # plan v5: exit changes on c_ladder
    python -m bots.xau_screenshot.backtest.experiment_cli structure-lag --case <coindcx.json>
                                                                     # exploratory diagnostic, not a candidate
    python -m bots.xau_screenshot.backtest.experiment_cli rule5-room --case <history.json>
                                                                     # exploratory diagnostic, not a candidate
    python -m bots.xau_screenshot.backtest.experiment_cli timeframe  # exploratory diagnostic, not a candidate

Nothing here can evaluate the sealed holdout. Every attempted run is appended to the registry, including failures.
"""
from __future__ import annotations

import argparse
import csv
import json
import traceback
from collections.abc import Sequence
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P
from bots.xau_screenshot.backtest.history import BACKTEST_DIR, load_cache
from bots.xau_screenshot.backtest.ladder_analysis import data_quality
from bots.xau_screenshot.backtest.ladder_backtest import END_CLOSED
from bots.xau_screenshot.backtest.ladder_report import write_version_snapshot
from bots.xau_screenshot.rulebook.store import BUILTIN

ZERO = Decimal(0)


def _pct(x: float | None) -> str:
    return "n/a" if x is None else f"{x * 100:.1f}%"


def _d(x: Decimal | None, places: int = 2) -> str:
    return "n/a" if x is None else f"{x:+,.{places}f}"


def _ci(ci: tuple[float, float]) -> str:
    return f"{ci[0] * 100:.1f}–{ci[1] * 100:.1f}%"


def metrics_dict(m: X.Metrics) -> dict:
    return {"experiment": m.experiment, "config_hash": m.config_hash, "rule_hash": m.rule_hash, "period": m.period,
            "signals": m.signals, "filtered": m.filtered, "skipped_open": m.skipped_open, "refused": m.refused,
            "trades": m.trades, "closed": m.closed, "incomplete": m.incomplete, "still_open": m.still_open,
            "wins": m.wins, "win_rate": m.win_rate, "ci95": m.ci95, "ci_adjusted": m.ci_adjusted,
            "gross": str(m.gross), "milestones": m.milestones,
            "costs": [{k: (str(v) if isinstance(v, Decimal) else v) for k, v in vars(c).items()} for c in m.costs],
            "sides": [{k: (str(v) if isinstance(v, Decimal) else v) for k, v in vars(s).items()} for s in m.sides],
            "subperiods": [[n, c, w, None if e is None else str(e)] for n, c, w, e in m.subperiods]}


def metrics_lines(m: X.Metrics) -> list[str]:
    ms = m.milestones
    out = [f"{m.experiment} · {m.period} · rules {m.rule_hash} · config {m.config_hash}",
           f"  Signals {m.signals:,} · filtered {m.filtered:,} · skipped while a trade was open {m.skipped_open:,} · "
           f"stop policy refused {m.refused:,} · trades {m.trades:,} (closed {m.closed:,}, incomplete — data gap "
           f"{m.incomplete}, still open {m.still_open})",
           f"  Win rate (gross realized > 0) {_pct(m.win_rate)} ({m.wins:,}/{m.closed:,}) · 95% {_ci(m.ci95)} · "
           f"adjusted for the tests run {_ci(m.ci_adjusted)}",
           f"  {'Costs':<8} {'net':>11} {'per trade':>10} {'per lot':>8} {'net win':>8} {'PF':>6} {'max DD':>10} "
           f"{'streak':>6} {'avg win':>8} {'avg loss':>9}"]
    for c in m.costs:
        out.append(f"  {c.cost:<8} {_d(c.net):>11} {_d(c.expectancy, 3):>10} {_d(c.per_lot, 3):>8} "
                   f"{_pct(c.win_rate):>8} {'n/a' if c.profit_factor is None else f'{c.profit_factor:.2f}':>6} "
                   f"{_d(c.max_drawdown):>10} {c.losing_streak:>6} {_d(c.avg_win):>8} {_d(c.avg_loss):>9}")
    out.append("  " + " · ".join(f"{s.side} {s.closed:,} closed, {_pct(s.wins / s.closed if s.closed else None)} win, "
                                 f"gross {_d(s.gross)}, net {_d(s.net)}" for s in m.sides))
    out.append(f"  Milestones touched/booked: +1st {ms['t1']}/{ms['m1']} · TP1 {ms['t2']}/{ms['m2']} · TP2 "
               f"{ms['t3']}/{ms['m3']} · never reached the first {ms['never']} · back to milestone 1 stop "
               f"{ms['m1_stop1']} · back to milestone 2 stop {ms['m2_stop2']}")
    out.append(f"  Ambiguous 1-minute candles (adverse-first applied): {m.ambiguous_minutes} in {m.ambiguous_trades} "
               f"trades · stop gap fills at a 1-minute open: {m.gap_fills}")
    if m.subperiods:
        out.append("  Subperiods: " + " · ".join(f"{n} {c} closed, {_pct(w)} win, net/trade {_d(e, 3)}"
                                                for n, c, w, e in m.subperiods))
    return out


def size_breakdown(er: X.ExperimentRun) -> list[str]:
    groups: dict[Decimal, list] = {}
    for t in er.result.trades:
        if t.end == END_CLOSED:
            groups.setdefault(X.filled_lots(t), []).append(t)
    lines = []
    for lots in sorted(groups):
        ts = groups[lots]
        wins = sum(1 for t in ts if t.final.realized > 0)
        lines.append(f"  {lots} lots filled: {len(ts):,} closed, {wins * 100 / len(ts):.1f}% win, gross "
                     f"{_d(sum((t.final.realized for t in ts), ZERO))}, net ({P.PRIMARY}) "
                     f"{_d(sum((t.final.realized - P.COST_A.cost(t) for t in ts), ZERO))}")
    return lines


def trade_record(t, costs: Sequence[X.CostModel]) -> dict:
    return {"signal_candle": t.signal_open.isoformat(), "side": t.side, "entry_at": t.entry_at.isoformat(),
            "entry_price": str(t.input.entry_price), "end": t.end, "exit_reason": t.exit_reason,
            "exit_at": t.exit_at.isoformat() if t.exit_at else None, "filled_lots": str(X.filled_lots(t)),
            "realized": str(t.final.realized), "unrealized": str(t.final.unrealized),
            "costs": {c.name: str(c.cost(t)) for c in costs},
            "events": [{"at": e.at.isoformat(), "kind": e.kind, "text": e.text,
                        **{k: str(getattr(e, k)) for k in ("price", "qty", "level", "milestone")
                           if getattr(e, k, None) is not None},
                        **({"touched": list(e.touched)} if getattr(e, "touched", ()) else {})}
                       for e in t.final.events]}


class DatasetMismatch(RuntimeError):
    pass


def _dataset(cache_dir: Path, expected: str | None = P.DATASET) -> dict:
    _, _, meta = load_cache(cache_dir)
    found = X.dataset_id(cache_dir)
    if expected is not None and found != expected:
        raise DatasetMismatch(f"the plan was frozen on dataset {expected}; this cache is {found} — a different "
                              "dataset needs a new plan")
    return {"id": found, "files": meta}


def baseline(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR,
             expected: str | None = P.DATASET) -> Path:
    dataset = _dataset(cache_dir, expected)
    full = X.run(P.BASE, pool, P.FULL)
    dev = X.run(P.BASE, pool, P.DEVELOPMENT)
    version = full.result.version
    folder = out_root / f"baseline_{version.id}_{version.hash}_{dataset['id']}"
    if folder.exists():  # a frozen baseline is never rewritten: re-running verifies it instead
        return verify_baseline(folder, full)
    folder.mkdir(parents=True)
    write_version_snapshot(version, folder)
    m_full = X.metrics(full, P.COSTS, primary=P.PRIMARY)
    m_dev = X.metrics(dev, P.COSTS, P.DEV_THIRDS, primary=P.PRIMARY)
    with (folder / "trades.jsonl").open("w", encoding="utf-8") as f:
        for t in sorted(full.result.trades, key=lambda t: t.signal_open):
            f.write(json.dumps(trade_record(t, P.COSTS), sort_keys=True) + "\n")
    incomplete = [t for t in full.result.trades if t.end != END_CLOSED]
    manifest = {"kind": "baseline", "rule_set": version.id, "rule_hash": version.hash, "dataset": dataset,
                "plan_hash": P.plan_hash(), "configuration": full.result.label,
                "costs": [vars(c) | {"fee_pct": str(c.fee_pct), "slippage": str(c.slippage)} for c in P.COSTS],
                "full": metrics_dict(m_full), "development": metrics_dict(m_dev),
                "data_quality": data_quality(full.result),
                "not_closed": [trade_record(t, ()) | {"events": None} for t in incomplete]}
    (folder / "manifest.json").write_text(json.dumps(manifest, indent=2, default=str), encoding="utf-8")
    lines = [f"BASELINE FREEZE — rulebook {version.id} · {version.hash} · {full.result.label}",
             f"Dataset {dataset['id']} · " + " · ".join(f"{k}m {v['from']} → {v['to']}" for k, v in
                                                       dataset["files"].items()),
             "Historical simulation; point-lots = price points × lots. Costs are assumed, not verified "
             "(see STRATEGY_EXPERIMENTS.md); no INR is claimed.", "",
             "Full period (already viewed in Phase 0; includes the holdout dates — the benchmark only):",
             *metrics_lines(m_full), "  Position size:", *size_breakdown(full), "",
             "Development period (the screening benchmark):", *metrics_lines(m_dev), "  Position size:",
             *size_breakdown(dev), "", "Not closed (never counted as results):",
             *[f"  {t.signal_open:%Y-%m-%d %H:%M} {t.side} · {t.end} · realized {_d(t.final.realized)} · mark "
               f"{_d(t.final.unrealized)}" for t in incomplete], "", "Data quality and exclusions:",
             *[f"  {x}" for x in data_quality(full.result)]]
    (folder / "baseline.txt").write_text("\n".join(lines) + "\n", encoding="utf-8")
    return folder


class BaselineChanged(RuntimeError):
    pass


def _comparable(record: dict) -> dict:
    # Costs are compared by value: the baseline was frozen while contract_size was D("1"); it is now D("1.0"),
    # which adds a trailing zero to every cost string ("0.0000" → "0.00000") without changing any amount.
    return record | {"costs": {k: Decimal(v) for k, v in record["costs"].items()}}


def verify_baseline(folder: Path, full: X.ExperimentRun) -> Path:
    expected = [_comparable(json.loads(json.dumps(trade_record(t, P.COSTS))))
                for t in sorted(full.result.trades, key=lambda t: t.signal_open)]
    try:
        frozen = [_comparable(json.loads(line))
                  for line in (folder / "trades.jsonl").read_text(encoding="utf-8").splitlines()]
    except (ValueError, KeyError, TypeError, AttributeError, ArithmeticError):
        frozen = None
    if frozen != expected:
        raise BaselineChanged(f"{folder.name}: the frozen trades differ from a fresh run — not overwritten")
    return folder


def screen(out_root: Path, pool: X.DataPool, batch: Sequence[X.Experiment] = P.BATCH_1,
           cache_dir: Path = BACKTEST_DIR, name: str = "batch1", now: datetime | None = None,
           expected: str | None = P.DATASET) -> Path:
    dataset = _dataset(cache_dir, expected)
    stamp = (now or datetime.now()).strftime("%Y%m%d_%H%M%S")
    folder = out_root / f"{name}_{stamp}"
    folder.mkdir(parents=True, exist_ok=True)
    registry = out_root / "registry.jsonl"
    tests = len(batch)
    results: list[X.Metrics] = []
    failures: list[tuple[str, str]] = []
    for exp in batch:
        entry = {"at": datetime.now().isoformat(timespec="seconds"), "batch": name, "plan_hash": P.plan_hash(batch),
                 "dataset": dataset["id"], "experiment": exp.to_dict(), "period": P.DEVELOPMENT.label}
        try:
            er = X.run(exp, pool, P.DEVELOPMENT)
            m = X.metrics(er, P.COSTS, P.DEV_THIRDS, tests, primary=P.PRIMARY)
            if er.result.version is BUILTIN:
                write_version_snapshot(BUILTIN, folder)
            else:
                X.write_snapshot(exp, folder)
            results.append(m)
            entry |= {"status": "ok", "config_hash": m.config_hash, "rule_hash": m.rule_hash, "closed": m.closed,
                      "win_rate": m.win_rate, "net_per_lot_" + P.PRIMARY: str(m.cost(P.PRIMARY).per_lot)}
        except Exception as e:  # recorded, never hidden: a failed attempt is part of the search
            failures.append((exp.id, f"{type(e).__name__}: {e}"))
            entry |= {"status": "failed", "error": f"{type(e).__name__}: {e}", "trace": traceback.format_exc()}
        X.record(registry, entry)
    base = next((m for m in results if m.experiment == P.BASE.id), None)
    verdicts = {m.experiment: X.promising(m, base, P.PRIMARY) if base else (False, "no baseline") for m in results}
    write_screening(folder, results, verdicts, failures, dataset, tests, batch)
    return folder


def write_screening(folder: Path, results: list[X.Metrics], verdicts: dict, failures: list, dataset: dict,
                    tests: int, batch: Sequence[X.Experiment]) -> None:
    titles = {e.id: e for e in batch}
    head = ["experiment", "factor", "title", "config_hash", "rule_hash", "closed", "filtered", "refused", "win_rate",
            "ci95_low", "ci95_high", "ciadj_low", "ciadj_high", "gross"]
    for c in P.COSTS:
        head += [f"{c.name}:{k}" for k in ("net", "expectancy", "per_lot", "win_rate", "profit_factor",
                                           "max_drawdown", "losing_streak")]
    head += ["verdict", "reason"]
    with (folder / "screening.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(head)
        for m in results:
            e = titles[m.experiment]
            row = [m.experiment, e.factor, e.title, m.config_hash, m.rule_hash, m.closed, m.filtered, m.refused,
                   m.win_rate, *m.ci95, *m.ci_adjusted, m.gross]
            for c in m.costs:
                row += [c.net, c.expectancy, c.per_lot, c.win_rate, c.profit_factor, c.max_drawdown, c.losing_streak]
            row += ["promising" if verdicts[m.experiment][0] else "not promoted", verdicts[m.experiment][1]]
            w.writerow(row)
    (folder / "configs.json").write_text(json.dumps(
        {"plan_hash": P.plan_hash(batch), "dataset": dataset, "period": P.DEVELOPMENT.label,
         "costs": [{"name": c.name, "fee_pct": str(c.fee_pct), "slippage": str(c.slippage)} for c in P.COSTS],
         "experiments": [e.to_dict() for e in batch]}, indent=2), encoding="utf-8")
    a = P.PRIMARY
    lines = [f"SCREENING — {folder.name} · plan {P.plan_hash(batch)} · dataset {dataset['id']} · {P.DEVELOPMENT.label}",
             f"{tests} configurations, one factor changed at a time from v1.0 · Fixed 10.00 · Close All. Validation and "
             "holdout were not run. Costs are assumed, not verified; no INR is claimed.",
             f"Promotion rule (fixed before running): ≥100 closed · net points per lot ({a}) above the baseline · "
             f"max drawdown ({a}) no worse than 1.25 × the baseline.", "",
             f"{'id':<14} {'closed':>6} {'win':>6} {'95% CI':>12} {'adj. CI':>12} {'gross':>9} {'net/lot A':>9} "
             f"{'net/lot B':>9} {'net A':>9} {'PF A':>5} {'maxDD A':>9} {'streak':>6}  verdict"]
    for m in results:
        ca, cb = m.cost(a), m.cost(P.COST_B.name)
        ok, why = verdicts[m.experiment]
        lines.append(f"{m.experiment:<14} {m.closed:>6} {_pct(m.win_rate):>6} {_ci(m.ci95):>12} "
                     f"{_ci(m.ci_adjusted):>12} {_d(m.gross):>9} {_d(ca.per_lot, 3):>9} {_d(cb.per_lot, 3):>9} "
                     f"{_d(ca.net):>9} {'n/a' if ca.profit_factor is None else f'{ca.profit_factor:.2f}':>5} "
                     f"{_d(ca.max_drawdown):>9} {ca.losing_streak:>6}  {'PROMISING' if ok else '—'} ({why})")
    for exp_id, error in failures:
        lines.append(f"{exp_id:<14} FAILED — {error}")
    lines += ["", "Details:"]
    for m in results:
        lines += metrics_lines(m) + [""]
    (folder / "screening.txt").write_text("\n".join(lines) + "\n", encoding="utf-8")


def main(argv: Sequence[str] | None = None) -> int:
    ap = argparse.ArgumentParser(prog="experiment_cli", description=__doc__.split("\n\n")[0])
    ap.add_argument("command", choices=("baseline", "screen", "batch2", "plan3", "plan4", "plan5", "structure-lag", "rule5-room", "timeframe"))
    ap.add_argument("--out", type=Path, default=X.EXPERIMENT_DIR)
    ap.add_argument("--case", type=Path, help="structure-lag: a recorded CoinDCX candle response; rule5-room: recorded 15m+1m history")
    args = ap.parse_args(argv)
    pool = X.DataPool()
    if args.command == "structure-lag":
        from bots.xau_screenshot.backtest.diagnostic_structure_lag import run_diagnostic

        folder = run_diagnostic(args.out, pool, case=args.case)
    elif args.command == "timeframe":
        from bots.xau_screenshot.backtest.diagnostic_timeframe import run_diagnostic as run_timeframe

        folder = run_timeframe(args.out, pool, progress=lambda cid: print(f"running {cid}", flush=True))
    elif args.command == "rule5-room":
        from bots.xau_screenshot.backtest.diagnostic_rule5_room import run_diagnostic as run_rule5

        folder = run_rule5(args.out, pool, case=args.case)
    elif args.command == "batch2":
        from bots.xau_screenshot.backtest.experiment_batch2 import run_batch2

        folder = run_batch2(args.out, pool)
    elif args.command == "plan3":
        from bots.xau_screenshot.backtest.experiment_plan3_run import run_plan3

        folder = run_plan3(args.out, pool)
    elif args.command == "plan4":
        from bots.xau_screenshot.backtest.experiment_plan4_run import run_plan4

        folder = run_plan4(args.out, pool)
    elif args.command == "plan5":
        from bots.xau_screenshot.backtest.experiment_plan5_run import run_plan5

        folder = run_plan5(args.out, pool)
    else:
        folder = baseline(args.out, pool) if args.command == "baseline" else screen(args.out, pool)
    print(folder)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
