"""Plan v3 runs (research only; development period only — screening, not proof).

Order: verify every prior record (all report folders byte-for-byte, the registry only appended to, plans v1/v2 and
rulebook v1.0 unchanged, the dataset) → register every exit candidate's rules in the registry → Phase 1: re-run each
Batch 1 / Batch 2 configuration exactly as defined, require its closed-trade count and gross P&L to equal the stored
report, and apply the plan v3 cost models → Phase 2: run the exit candidates → write a new folder → verify again.
"""
from __future__ import annotations

import csv
import hashlib
import json
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest.experiment_cli import _d, _dataset, _pct, metrics_dict, metrics_lines
from bots.xau_screenshot.backtest.experiment_criteria import closed_trades
from bots.xau_screenshot.backtest.history import BACKTEST_DIR
from bots.xau_screenshot.backtest.ladder_report import write_version_snapshot
from bots.xau_screenshot.rulebook.store import BUILTIN

V1_HASH = "4f12017437a9"
ZERO = Decimal(0)


class PreservationError(RuntimeError):
    pass


def _sha(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def fingerprint(out_root: Path) -> dict:
    registry = out_root / "registry.jsonl"
    files = sorted(p for p in out_root.rglob("*") if p.is_file() and p != registry)
    return {"files": {p.relative_to(out_root).as_posix(): _sha(p) for p in files},
            "registry_lines": len(registry.read_bytes().splitlines()) if registry.exists() else 0,
            "registry_sha256": _sha(registry) if registry.exists() else None}


def changed_since(before: dict, out_root: Path) -> list[str]:
    problems = [f"{rel} changed or disappeared" for rel, sha in before["files"].items()
                if not (out_root / rel).exists() or _sha(out_root / rel) != sha]
    if before["registry_sha256"] is not None:
        lines = (out_root / "registry.jsonl").read_bytes().splitlines(keepends=True)
        if hashlib.sha256(b"".join(lines[: before["registry_lines"]])).hexdigest() != before["registry_sha256"]:
            problems.append("the registry's earlier entries changed")
    return problems


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = []
    if P1.plan_hash() != P3.BATCH_1_PLAN:
        problems.append(f"plan v1 changed ({P1.plan_hash()})")
    if P2.plan_hash() != P3.BATCH_2_PLAN:
        problems.append(f"plan v2 changed ({P2.plan_hash()})")
    if BUILTIN.hash != V1_HASH:
        problems.append(f"rulebook v1.0 changed ({BUILTIN.hash})")
    if X.dataset_id(cache_dir) != P3.DATASET:
        problems.append("the dataset is not " + P3.DATASET)
    for run, name in ((P3.BATCH_1_RUN, "screening.csv"), (P3.BATCH_2_RUN, "comparison.csv")):
        if not (out_root / run / name).exists():
            problems.append(f"{run}/{name} is missing")
    registry = out_root / "registry.jsonl"
    batches = {json.loads(x).get("batch") for x in registry.read_text(encoding="utf-8").splitlines()} \
        if registry.exists() else set()
    for b in ("batch1", "batch2"):
        if b not in batches:
            problems.append(f"the registry has no {b} entries")
    return problems


def stored_rows(out_root: Path) -> dict[str, dict]:
    rows = {}
    with (out_root / P3.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        rows |= {f"batch1:{r['experiment']}": r for r in csv.DictReader(f)}
    with (out_root / P3.BATCH_2_RUN / "comparison.csv").open(encoding="utf-8") as f:
        rows |= {f"batch2:{r['experiment']}": r for r in csv.DictReader(f)}
    return rows


def fees(er: X.ExperimentRun, cost: X.CostModel) -> tuple[Decimal, Decimal]:
    trades = closed_trades(er)
    return sum((cost.fee(t) for t in trades), ZERO), sum((cost.slip(t) for t in trades), ZERO)


def run_plan3(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR, now: datetime | None = None,
              expected: str | None = P3.DATASET, require_prior: bool = True) -> Path:
    problems = preflight(out_root, cache_dir) if require_prior else []
    if problems:
        raise PreservationError("prior records could not be verified: " + "; ".join(problems))
    before = fingerprint(out_root)
    dataset = _dataset(cache_dir, expected)
    folder = out_root / f"plan3_{(now or datetime.now()):%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True)
    registry = out_root / "registry.jsonl"
    plan = P3.plan_hash()

    def record(batch, exp: dict, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": batch, "plan_version": 3,
                            "plan_hash": plan, "dataset": dataset["id"], "experiment": exp,
                            "period": P3.DEVELOPMENT.label, **extra})

    for exp in P3.EXITS:  # registered before any run
        record("plan3_exits", exp.to_dict(), status="registered", config_hash=exp.config_hash,
               rule_hash=exp.rules().hash)
    for exp_id, why in P3.NOT_EXPRESSIBLE.items():
        record("plan3_exits", {"id": exp_id}, status="not run", reason=why)
    (folder / "plan.json").write_text(json.dumps(
        {"plan_version": 3, "plan_hash": plan, "dataset": dataset, "primary": P3.PRIMARY,
         "costs": [{"name": c.name, "fee_pct": str(c.fee_pct), "slippage": str(c.slippage)} for c in P3.COSTS],
         "exits": [e.to_dict() | {"config_hash": e.config_hash, "rule_hash": e.rules().hash} for e in P3.EXITS],
         "not_expressible": P3.NOT_EXPRESSIBLE, "recost": [k for k, _ in P3.recost_configs()]}, indent=2),
        encoding="utf-8")

    stored = stored_rows(out_root) if require_prior else {}
    recost: list[tuple[str, X.ExperimentRun, X.Metrics, bool | None]] = []
    for label, exp in P3.recost_configs():
        try:
            er = X.run(exp, pool, P3.DEVELOPMENT)
            m = X.metrics(er, P3.COSTS, P3.DEV_THIRDS, primary=P3.PRIMARY)
        except Exception as e:
            record("plan3_recost", exp.to_dict(), status="failed", source=label, error=f"{type(e).__name__}: {e}")
            continue
        row = stored.get(label)
        same = None if row is None else (str(m.closed) == row["closed"] and str(m.gross) == row["gross"])
        if require_prior and same is not True:
            raise PreservationError(f"{label}: gross or trade count differs from the stored report — not recosted")
        recost.append((label, er, m, same))
        record("plan3_recost", exp.to_dict(), status="ok", source=label, closed=m.closed, gross=str(m.gross),
               reproduced=same, net_primary=str(m.cost(P3.PRIMARY).net))

    exits: list[tuple[X.ExperimentRun, X.Metrics]] = []
    for exp in P3.EXITS:
        try:
            er = X.run(exp, pool, P3.DEVELOPMENT)
            m = X.metrics(er, P3.COSTS, P3.DEV_THIRDS, len(P3.EXITS), primary=P3.PRIMARY)
            X.write_snapshot(exp, folder) if er.result.version is not BUILTIN else write_version_snapshot(BUILTIN,
                                                                                                           folder)
        except Exception as e:
            record("plan3_exits", exp.to_dict(), status="failed", error=f"{type(e).__name__}: {e}")
            continue
        exits.append((er, m))
        record("plan3_exits", exp.to_dict(), status="ok", config_hash=m.config_hash, rule_hash=m.rule_hash,
               closed=m.closed, gross=str(m.gross), net_primary=str(m.cost(P3.PRIMARY).net))

    write_reports(folder, plan, dataset, recost, exits)
    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during plan v3: " + "; ".join(after))
    return folder


HEAD = ["config", "closed", "gross_win_rate", "gross", "fees_0.01", "net_0.01", "net_per_trade", "net_win_rate",
        "avg_win_net", "avg_loss_net", "pf_net", "max_dd_net", "losing_streak_net", "net_per_trade_0.0118",
        *[f"net_per_trade_{c.name.split('slip ')[1]}_slip" for c in P3.SLIPPAGE], "slippage_cost_0.10"]


def _csv_row(label: str, er: X.ExperimentRun, m: X.Metrics) -> list:
    f = m.cost(P3.PRIMARY)
    fee_total, _ = fees(er, P3.FEE)
    _, slip10 = fees(er, P3.SLIPPAGE[1])
    return [label, m.closed, m.win_rate, m.gross, fee_total, f.net, f.expectancy, f.win_rate, f.avg_win, f.avg_loss,
            f.profit_factor, f.max_drawdown, f.losing_streak, m.cost(P3.FEE_LISTED.name).expectancy,
            *[m.cost(c.name).expectancy for c in P3.SLIPPAGE], slip10]


def _line(label: str, er: X.ExperimentRun, m: X.Metrics, width: int = 24) -> str:
    f = m.cost(P3.PRIMARY)
    fee_total, _ = fees(er, P3.FEE)
    pf = "n/a" if f.profit_factor is None else f"{f.profit_factor:.2f}"
    return (f"{label:<{width}} {m.closed:>6} {_pct(m.win_rate):>6} {_d(m.gross):>9} {_d(-fee_total):>8} "
            f"{_d(f.net):>9} {_d(f.expectancy, 3):>8} {_pct(f.win_rate):>6} {_d(f.avg_win):>7} {_d(f.avg_loss):>7} "
            f"{pf:>5} {_d(f.max_drawdown):>9} {f.losing_streak:>5} {_d(m.cost(P3.FEE_LISTED.name).expectancy, 3):>8} "
            + " ".join(f"{_d(m.cost(c.name).expectancy, 3):>7}" for c in P3.SLIPPAGE))


def _head(width: int = 24) -> str:
    return (f"{'':<{width}} {'closed':>6} {'win':>6} {'gross':>9} {'fees':>8} {'net':>9} {'net/tr':>8} "
            f"{'netwin':>6} {'avg win':>7} {'avg los':>7} {'PF':>5} {'max DD':>9} {'strk':>5} {'0.0118%':>8} "
            + " ".join(f"{'+' + c.name.split('slip ')[1]:>7}" for c in P3.SLIPPAGE))


NOTES = [
    "Confirmed: fee 0.01% per fill (stated by the trader) on every entry, partial booking and exit fill. CoinDCX's",
    "public instrument record for B-XAU_USDT (read 2026-10-11): unit_contract_value 1.0, quanto multiplier 1.0, not",
    "inverse (linear, USDT-settled) → 1 lot = 1 troy oz, notional = price × lots × 1.0 USDT, P&L in point-lots = USDT;",
    "maker_fee = taker_fee = 0.0118 (%). Not confirmed: that 0.0118% is 0.01% + 18% GST (shown as a second column);",
    "any slippage (the +0.05/+0.10/+0.25 columns: net per trade with 0.01% plus that many points per lot per fill);",
    "funding (every 4 h on CoinDCX) is not modelled. Net figures (columns fees … strk) use the 0.01% fee only.",
    "Gross figures are the engine's realized P&L, unchanged; no INR is claimed (the USDT→INR rate is illustrative).",
]


def write_reports(folder: Path, plan: str, dataset: dict, recost, exits) -> None:
    with (folder / "recost.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow([*HEAD, "reproduced_stored_gross"])
        for label, er, m, same in recost:
            w.writerow([*_csv_row(label, er, m), same])
    with (folder / "exits.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow([*HEAD, "touched_+1st", "booked_+1st", "touched_TP1", "booked_TP1", "touched_TP2", "booked_TP2"])
        for er, m in exits:
            ms = m.milestones
            w.writerow([*_csv_row(er.experiment.id, er, m), ms["t1"], ms["m1"], ms["t2"], ms["m2"], ms["t3"],
                        ms["m3"]])
    title = (f"PLAN v3 {plan} · dataset {dataset['id']} · {P3.DEVELOPMENT.label} · SCREENING RESULTS (development "
             "period only; not proof of profitability). Validation and holdout were not run.")
    lines = [title, *NOTES, "", "PHASE 1 — Batch 1 and Batch 2 recalculated with the 0.01% fee (strategy unchanged; "
             "closed trades and gross P&L equal the stored reports):", _head()]
    lines += [_line(label, er, m) + ("" if same is not False else "  (DIFFERS)") for label, er, m, same in recost]
    lines += ["  Batch 2's D was not run (plan v2 rule) and has nothing to recalculate.", "",
              "PHASE 2 — exit management on identical entries (v1.0 signals, Fixed 10.00 stop):"]
    lines += [f"  {e.id}: {e.title}" for e in P3.EXITS]
    lines += [f"  {k}: NOT RUN — {v}" for k, v in P3.NOT_EXPRESSIBLE.items()]
    lines += [_head(), *[_line(er.experiment.id, er, m) for er, m in exits], "",
              "Milestones (touched by price / booked):"]
    for er, m in exits:
        ms = m.milestones
        lines.append(f"  {er.experiment.id:<16} +1st {ms['t1']}/{ms['m1']} · TP1 {ms['t2']}/{ms['m2']} · TP2 "
                     f"{ms['t3']}/{ms['m3']} · never reached the first {ms['never']} · back to the milestone 1 stop "
                     f"{ms['m1_stop1']} · back to the milestone 2 stop {ms['m2_stop2']} · TP2 trail exits "
                     f"{ms['m3_trail']} / trail stops {ms['m3_stop']}")
    lines += ["", "DETAILS (net rows: gross, fee 0.01%, fee 0.0118%, slippage sensitivity):"]
    for er, m in exits:
        lines += metrics_lines(m) + [""]
    (folder / "report.txt").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (folder / "metrics.json").write_text(json.dumps(
        {"recost": {label: metrics_dict(m) for label, _, m, _ in recost},
         "exits": {er.experiment.id: metrics_dict(m) for er, m in exits}}, indent=2, default=str), encoding="utf-8")
