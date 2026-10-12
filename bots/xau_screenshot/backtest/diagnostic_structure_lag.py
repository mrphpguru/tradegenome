"""Exploratory diagnostic — structure-confirmation lag (research only; NOT a strategy candidate, never promoted).

Question (owner, 2026-10-12): on 12 October the trader read a bearish progression from 08:00 while the structure
engine said TRANSITION until 09:15. How long is that lag, how often does it happen, and would a faster confirmation
have improved net results after fees? Measured only — no rule is changed, no threshold is tuned, nothing is activated.

Everything is read with the engine's own functions (swings, structure, levels, the six rules). The two variants are
fixed in this module before they run and are evaluated once, on the development period:

  A  early read: when the engine's structure has no direction (TRANSITION/unclear), an early read gives it one.
  B  swing confirmation 1: swings are confirmed by 1 candle on each side instead of 2 (structure and levels).

Order: verify every prior record → register the diagnostic → re-run the unchanged engine and require it to reproduce
the stored Batch 1 base → run A and B → measure the lag → write a new folder → verify again.
"""
from __future__ import annotations

import csv
import hashlib
import json
import shutil
from dataclasses import asdict, dataclass, replace
from datetime import date, datetime, time
from decimal import Decimal
from pathlib import Path
from statistics import median

from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan_v5 as P5
from bots.xau_screenshot.backtest.experiment_cli import _dataset
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError, changed_since, fingerprint
from bots.xau_screenshot.backtest.experiment_plan5_run import preflight as preflight_v5
from bots.xau_screenshot.backtest.history import BACKTEST_DIR
from bots.xau_screenshot.backtest.ladder_backtest import LadderConfig, LadderData, run_points
from bots.xau_screenshot.backtest.replay import WINDOW, Point, evaluate_window
from bots.xau_screenshot.config import EMA_LENGTH, SWING_CONFIRM_BARS
from bots.xau_screenshot.market_data.candles import Candle, ema, parse_candles
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.market_data.facts_builder import _level_status
from bots.xau_screenshot.market_data.structure import (
    Swing,
    market_structure,
    support_resistance,
    swing_highs,
    swing_lows,
)
from bots.xau_screenshot.models import Levels, RuleEvaluation, Structure, StructureState, TransitionDirection
from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.store import BUILTIN
from bots.xau_screenshot.rules import evaluate, structure_direction

DIAG_ID = "diag_structure_lag"
DIAG_VERSION = 1
KIND = "exploratory_diagnostic"
DATASET = P5.DATASET
DEVELOPMENT, DEV_THIRDS = P5.DEVELOPMENT, P5.DEV_THIRDS
COSTS, PRIMARY, CONSERVATIVE = P5.COSTS, P5.PRIMARY, P5.CONSERVATIVE.name
PLAN_5_RUN = "plan5_20261012_094541"
CASE_DAY, CASE_FROM = date(2026, 10, 12), time(8, 0)

BASE, EARLY, FAST = "base", "A_early_read", "B_swing_confirm_1"
FAST_CONFIRM = 1
VARIANTS = {
    BASE: "v1.0 unchanged (the engine as it is)",
    EARLY: "A: when the engine's structure has no direction, an early read gives it one; every other rule unchanged",
    FAST: f"B: swings confirmed by {FAST_CONFIRM} candle each side instead of {SWING_CONFIRM_BARS} (structure, levels "
          "and the structural stop all follow); every other rule unchanged",
}
EARLY_READ = (
    "Bearish early read at a completed candle (no later candle used): (1) the engine's latest confirmed swing high is "
    "lower than the one before it; (2) the close is below EMA5 and EMA5 is lower than one candle earlier; (3) the "
    "candle's high and low are both lower than the previous candle's. Bullish is the mirror image (higher swing low, "
    "close above a rising EMA5, higher high and higher low)."
)
LAG = (
    "For each change of the engine's structure direction into BEARISH (BULLISH) that follows a stretch of candles with "
    "no direction, lag = candles from the first bearish (bullish) early read inside that stretch to the engine's "
    "confirmation. A stretch that holds an early read and then turns the other way is a false start. Evaluable "
    "candles only; a data gap ends a stretch."
)
CAVEATS = (
    "Exploratory diagnostic, not a strategy candidate: nothing is promoted, activated or carried to validation.",
    "Development period only; validation and the sealed holdout are not read.",
    "One question, two variants fixed before the run; the early-read definition was written after looking at "
    "12 October, so the case day itself is not evidence for it.",
    "Net results use the plan v3+ cost models (primary: fee 0.01% per fill, confirmed by the trader); slippage "
    "figures are assumed.",
    "Results are the canonical sequential Ladder Backtest (a signal while a trade is open is skipped), Fixed stop, "
    "TP2 Close All, closed trades only.",
    "The 12 October case uses a live CoinDCX fetch (12:59, 299 completed 15m candles), not the dataset; candles "
    "early in that fetch have a shorter history behind them than the 299-candle replay window.",
)


def definition() -> dict:
    return {"id": DIAG_ID, "version": DIAG_VERSION, "kind": KIND, "dataset": DATASET, "rule_set": BUILTIN.id,
            "rule_hash": BUILTIN.hash, "period": [DEVELOPMENT.name, str(DEVELOPMENT.start), str(DEVELOPMENT.end)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "primary": PRIMARY,
            "conservative": CONSERVATIVE, "ladder": [P1.BASE.policy, P1.BASE.tp2], "variants": VARIANTS,
            "early_read": EARLY_READ, "lag": LAG, "swing_confirm": [SWING_CONFIRM_BARS, FAST_CONFIRM]}


def definition_hash() -> str:
    return hashlib.sha256(json.dumps(definition(), sort_keys=True).encode()).hexdigest()[:12]


# --- reading one candle ----------------------------------------------------------------------------------------------


def early_read(candles: list[Candle], highs: list[Swing], lows: list[Swing]) -> str | None:
    if len(candles) < EMA_LENGTH + 2 or len(highs) < 2 or len(lows) < 2:
        return None
    e = ema([c.close for c in candles])
    c, p = candles[-1], candles[-2]
    if (highs[-1].price < highs[-2].price and c.close < e[-1] < e[-2]
            and c.high < p.high and c.low < p.low):
        return "BEAR"
    if (lows[-1].price > lows[-2].price and c.close > e[-1] > e[-2]
            and c.high > p.high and c.low > p.low):
        return "BULL"
    return None


def _f(v: Decimal | None) -> float | None:
    return None if v is None else float(v)


def _structure(reading, state: StructureState | None = None, direction: TransitionDirection | None = None):
    return Structure(state=state or reading.state, transition_direction=direction or reading.transition_direction,
                     recent_swing_high=_f(reading.recent_swing_high), recent_swing_low=_f(reading.recent_swing_low))


@dataclass(frozen=True)
class Reading:
    early: str | None
    swings: dict  # the swings the engine used: highs[-2], highs[-1], lows[-2], lows[-1] as (price, index)
    evaluations: dict[str, RuleEvaluation]
    completed_ema: Decimal | None


def direction(ev: RuleEvaluation) -> str:
    d = structure_direction(ev.structure, ev.transition_direction)
    return d.name if d else "NONE"


def read(window: list[Candle], next_open: Decimal, min_room: Decimal = V1.min_room) -> Reading:
    """The engine's evaluation (unchanged) and both variants for the last candle of `window`."""
    base, snap = evaluate_window(window, next_open, min_room)
    highs, lows = swing_highs(window), swing_lows(window)
    flag = early_read(window, highs, lows)

    facts_a = snap.facts
    st = market_structure(window, highs, lows)
    if flag and structure_direction(st.state, st.transition_direction) is None:
        to = TransitionDirection.BEARISH if flag == "BEAR" else TransitionDirection.BULLISH
        facts_a = snap.facts.model_copy(update={"structure": _structure(st, StructureState.TRANSITION, to)})

    h1, l1 = swing_highs(window, FAST_CONFIRM), swing_lows(window, FAST_CONFIRM)
    support, resistance = support_resistance(window, h1, l1)
    facts_b = snap.facts.model_copy(update={
        "structure": _structure(market_structure(window, h1, l1)),
        "levels": Levels(nearest_support=_f(support), support_status=_level_status(support, len(window)),
                         nearest_resistance=_f(resistance), resistance_status=_level_status(resistance, len(window)))})

    pick = lambda xs, k: (xs[k].price, xs[k].index) if len(xs) >= -k else None  # noqa: E731
    return Reading(flag, {"high_2": pick(highs, -2), "high_1": pick(highs, -1), "low_2": pick(lows, -2),
                          "low_1": pick(lows, -1)},
                   {BASE: base, EARLY: evaluate(facts_a, min_room, snap.expected_candle),
                    FAST: evaluate(facts_b, min_room, snap.expected_candle)}, snap.completed_ema)


# --- the development replay -------------------------------------------------------------------------------------------


def replay_variants(data: LadderData, period: X.Period) -> tuple[list[dict | None], dict[str, list[Point]]]:
    """Per-candle rows (None = not evaluable, which ends a stretch) and each variant's points, in time order."""
    idx = {c.opened_at: i for i, c in enumerate(data.candles)}
    rows: list[dict | None] = []
    points: dict[str, list[Point]] = {k: [] for k in VARIANTS}
    for p in sorted(data.points, key=lambda p: p.candle.opened_at):
        if not period.holds(p.candle.opened_at):
            continue
        if p.signal is None:
            rows.append(None)
            for k in VARIANTS:
                points[k].append(p)
            continue
        i = idx[p.candle.opened_at]
        r = read(data.candles[i - WINDOW + 1: i + 1], p.entry_price, data.rules.min_room)
        row = {"t": p.candle.opened_at.isoformat(), "early": r.early}
        for k, ev in r.evaluations.items():
            row[k] = direction(ev)
            row[f"{k}_signal"] = ev.signal.value
            points[k].append(Point(p.candle, ev.signal, p.entry_price, r.completed_ema, ev.structural_sl))
        rows.append(row)
    return rows, points


def lag_stats(rows: list[dict | None]) -> dict:
    segments, seg = [], []
    for r in rows:
        if r is None:
            segments, seg = segments + ([seg] if seg else []), []
        else:
            seg.append(r)
    if seg:
        segments.append(seg)
    out = {}
    for side, other, flag in (("BEARISH", "BULLISH", "BEAR"), ("BULLISH", "BEARISH", "BULL")):
        lags, onsets, unled, direct, false_starts, with_early = [], 0, 0, 0, 0, 0
        for seg in segments:
            direct += sum(1 for a, b in zip(seg, seg[1:]) if a[BASE] == other and b[BASE] == side)
            i = 0
            while i < len(seg):
                if seg[i][BASE] != "NONE":
                    i += 1
                    continue
                j = i
                while j < len(seg) and seg[j][BASE] == "NONE":
                    j += 1
                first = next((k for k in range(i, j) if seg[k]["early"] == flag), None)
                with_early += first is not None
                if j < len(seg) and seg[j][BASE] == side:
                    onsets += 1
                    if first is None:
                        unled += 1
                    else:
                        lags.append(j - first)
                elif j < len(seg) and first is not None:
                    false_starts += 1
                i = j
        hist = {str(n): sum(1 for x in lags if x == n) for n in range(1, 9)} | {"9+": sum(1 for x in lags if x >= 9)}
        out[side] = {"onsets_after_no_direction": onsets, "direct_flips_from_" + other.lower(): direct,
                     "led_by_early_read": len(lags), "confirmed_without_early_read": unled,
                     "lag_histogram": hist, "lag_median": median(lags) if lags else None,
                     "lag_mean": round(sum(lags) / len(lags), 2) if lags else None,
                     "stretches_with_early_read": with_early, "false_starts": false_starts}
    return out


@dataclass(frozen=True)
class _Config:  # what X.metrics reads from an experiment
    id: str
    config_hash: str


def variant_run(data: LadderData, points: list[Point], name: str) -> X.ExperimentRun:
    result = run_points(replace(data, points=points), LadderConfig(P1.BASE.policy, P1.BASE.tp2))
    return X.ExperimentRun(_Config(name, f"{definition_hash()}:{name}"), DEVELOPMENT, result)  # type: ignore[arg-type]


# --- the 12 October case ---------------------------------------------------------------------------------------------


def case_rows(response: CandleResponse, day: date = CASE_DAY, start: time = time(6, 30)) -> list[dict]:
    """Every completed candle of `day` from `start`, read exactly as the replay reads a candle (the next candle's
    open is the forming price). The swings shown are the ones the engine used."""
    candles = [c for c in parse_candles(response.payload) if c.closes_at <= response.fetched_at]
    out = []
    for i in range(len(candles) - 1):
        c = candles[i]
        if c.opened_at.date() != day or c.opened_at.time() < start:
            continue
        r = read(candles[: i + 1], candles[i + 1].open)
        base = r.evaluations[BASE]
        sw = {k: None if v is None else f"{v[0]}@{candles[v[1]].opened_at:%H:%M}" for k, v in r.swings.items()}
        out.append({"candle": f"{c.opened_at:%H:%M}", "open": str(c.open), "high": str(c.high), "low": str(c.low),
                    "close": str(c.close), "ema5": str(round(r.completed_ema, 2)) if r.completed_ema else None,
                    **sw, "state": base.structure.value, "transition": base.transition_direction.value,
                    "early_read": r.early or "", "control": base.control.value, "close_vs_ema": base.close_vs_ema.value,
                    "room": base.room.value, "room_points": str(base.room_points) if base.room_points else "",
                    **{f"{k}_direction": direction(ev) for k, ev in r.evaluations.items()},
                    **{f"{k}_signal": ev.signal.value for k, ev in r.evaluations.items()}})
    return out


def case_summary(rows: list[dict], start: time = CASE_FROM) -> dict:
    after = [r for r in rows if r["candle"] >= f"{start:%H:%M}"]
    first_early = next((r["candle"] for r in after if r["early_read"] == "BEAR"), None)
    engine = next((r["candle"] for r in after if r[BASE + "_direction"] == "BEARISH"), None)
    lag = None if not (first_early and engine) else \
        [r["candle"] for r in after].index(engine) - [r["candle"] for r in after].index(first_early)
    blocked = [r["candle"] for r in after if r[EARLY + "_direction"] == "BEARISH" and r["control"] == "SELLERS"
               and r["close_vs_ema"] == "BELOW" and r[EARLY + "_signal"] == "WAIT" and r["room"] != "YES"]
    return {"first_bearish_early_read": first_early, "engine_bearish_confirmation": engine, "lag_candles": lag,
            "signals": {k: [r["candle"] for r in after if r[k + "_signal"] != "WAIT"] for k in VARIANTS},
            "variant_a_bearish_candles_blocked_by_rule_5": blocked}


# --- the run ---------------------------------------------------------------------------------------------------------


def stored_base(out_root: Path) -> dict | None:
    with (out_root / P3.BATCH_1_RUN / "screening.csv").open(encoding="utf-8") as f:
        return next((r for r in csv.DictReader(f) if r["experiment"] == P1.BASE.id), None)


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = preflight_v5(out_root, cache_dir)
    if P5.plan_hash() != "edb5754ad7e7":
        problems.append(f"plan v5 changed ({P5.plan_hash()})")
    if not (out_root / PLAN_5_RUN / "comparison.csv").exists():
        problems.append(f"{PLAN_5_RUN}/comparison.csv is missing")
    return problems


def _row(name: str, m: X.Metrics) -> dict:
    p, c = m.cost(PRIMARY), m.cost(CONSERVATIVE)
    return {"variant": name, "signals": m.signals, "skipped_open": m.skipped_open, "closed": m.closed,
            "win_rate": round(m.win_rate, 4) if m.win_rate is not None else None, "gross": str(m.gross),
            "net_primary": str(p.net),
            "expectancy_primary": str(round(p.expectancy, 4)) if p.expectancy is not None else None,
            "net_conservative": str(c.net), "max_drawdown_primary": str(p.max_drawdown),
            "thirds_net_expectancy": [(n, k, str(round(e, 4)) if e is not None else None)
                                      for n, k, _, e in m.subperiods]}


def run_diagnostic(out_root: Path, pool: X.DataPool, cache_dir: Path = BACKTEST_DIR, case: Path | None = None,
                   now: datetime | None = None, expected: str | None = DATASET, require_prior: bool = True) -> Path:
    problems = preflight(out_root, cache_dir) if require_prior else []
    if problems:
        raise PreservationError("prior records could not be verified: " + "; ".join(problems))
    before = fingerprint(out_root)
    dataset = _dataset(cache_dir, expected)
    folder = out_root / f"{DIAG_ID}_{(now or datetime.now()):%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True)
    registry, dhash = out_root / "registry.jsonl", definition_hash()

    def record(variant: str, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": DIAG_ID, "kind": KIND,
                            "candidate": False, "promoted": False, "diagnostic_version": DIAG_VERSION,
                            "definition_hash": dhash, "dataset": dataset["id"], "rule_set": BUILTIN.id,
                            "rule_hash": BUILTIN.hash, "period": DEVELOPMENT.label, "variant": variant, **extra})

    for name, title in VARIANTS.items():  # registered before anything runs
        record(name, status="registered", title=title)
    (folder / "definition.json").write_text(json.dumps(definition() | {"definition_hash": dhash, "dataset": dataset},
                                                       indent=2), encoding="utf-8")

    data = pool.get(V1)
    rows, points = replay_variants(data, DEVELOPMENT)
    runs = {k: variant_run(data, pts, k) for k, pts in points.items()}
    metrics = {k: X.metrics(er, COSTS, DEV_THIRDS, len(VARIANTS) - 1, primary=PRIMARY) for k, er in runs.items()}
    reference = X.metrics(X.run(P1.BASE, pool, DEVELOPMENT), COSTS, DEV_THIRDS, primary=PRIMARY)
    if (metrics[BASE].closed, metrics[BASE].gross) != (reference.closed, reference.gross):
        raise PreservationError("the unchanged engine does not reproduce the experiment framework's base run")
    stored = stored_base(out_root) if require_prior else None
    if require_prior and (stored is None or (str(reference.closed), str(reference.gross))
                          != (stored["closed"], stored["gross"])):
        raise PreservationError(f"base does not reproduce its stored {P3.BATCH_1_RUN} gross — nothing recorded")

    lag = lag_stats(rows)
    table = {k: _row(k, m) for k, m in metrics.items()}
    for k in VARIANTS:
        record(k, status="ok", **{x: table[k][x] for x in ("signals", "closed", "win_rate", "gross", "net_primary",
                                                            "net_conservative")})
    record("lag_measurement", status="ok", lag=lag)

    case_summary_ = None
    if case is not None:
        shutil.copyfile(case, folder / f"case_{CASE_DAY:%Y%m%d}_coindcx.json")
        crow = case_rows(CandleResponse.from_file(case))
        with (folder / f"case_{CASE_DAY:%Y%m%d}.csv").open("w", newline="", encoding="utf-8") as f:
            w = csv.DictWriter(f, fieldnames=list(crow[0]))
            w.writeheader()
            w.writerows(crow)
        case_summary_ = case_summary(crow)
        record(f"case_{CASE_DAY:%Y-%m-%d}", status="ok", case=case_summary_, source=case.name)

    with (folder / "per_candle.jsonl").open("w", encoding="utf-8") as f:
        for r in rows:
            f.write(json.dumps(r, sort_keys=True) + "\n")
    with (folder / "variants.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=[k for k in table[BASE] if k != "thirds_net_expectancy"])
        w.writeheader()
        w.writerows({k: v for k, v in r.items() if k != "thirds_net_expectancy"} for r in table.values())
    (folder / "results.json").write_text(json.dumps({"variants": table, "lag": lag, "case": case_summary_,
                                                     "metrics": {k: asdict(m) for k, m in metrics.items()}},
                                                    indent=2, default=str), encoding="utf-8")
    (folder / "report.txt").write_text(report(dataset, dhash, table, lag, case_summary_), encoding="utf-8")

    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during the diagnostic: " + "; ".join(after))
    return folder


def report(dataset: dict, dhash: str, table: dict, lag: dict, case: dict | None) -> str:
    lines = [f"EXPLORATORY DIAGNOSTIC — structure-confirmation lag · {DIAG_ID} v{DIAG_VERSION} · definition {dhash}",
             "Not a strategy candidate: nothing is promoted, activated or carried to validation.",
             f"Dataset {dataset['id']} · rulebook {BUILTIN.id} · {BUILTIN.hash} · {DEVELOPMENT.label} · "
             f"{P1.BASE.policy} stop · TP2 {P1.BASE.tp2}", "", "Variants:",
             *[f"  {k}: {v}" for k, v in VARIANTS.items()], "", "Early read:", f"  {EARLY_READ}", "",
             f"Results (closed trades; net = {PRIMARY} per fill; conservative = {CONSERVATIVE}):",
             f"  {'variant':20} {'closed':>6} {'win':>6} {'gross':>10} {'net':>11} {'net/trade':>9} {'conservative':>13}"]
    per_trade = lambda r: Decimal(r["expectancy_primary"] or 0)  # noqa: E731
    for k, r in table.items():
        lines.append(f"  {k:20} {r['closed']:>6} {(r['win_rate'] or 0) * 100:>5.1f}% {Decimal(r['gross']):>10.2f} "
                     f"{Decimal(r['net_primary']):>11.2f} {per_trade(r):>9.3f} {Decimal(r['net_conservative']):>13.2f}")
    better = [k for k in (EARLY, FAST) if per_trade(table[k]) > per_trade(table[BASE])
              and Decimal(table[k]["net_primary"]) > Decimal(table[BASE]["net_primary"])]
    lines += ["", "Neither faster-confirmation variant improved net results after fees (net and net per trade)."
              if not better else f"Improved on both net and net per trade: {', '.join(better)} (still exploratory).",
              "", "Lag (development period):"]
    for side, s in lag.items():
        lines.append(f"  {side}: {s['onsets_after_no_direction']} confirmations after a no-direction stretch; "
                     f"{s['led_by_early_read']} led by an early read · median lag {s['lag_median']} · mean "
                     f"{s['lag_mean']} · histogram {s['lag_histogram']} · false starts {s['false_starts']} of "
                     f"{s['stretches_with_early_read']} stretches with an early read")
    if case:
        lines += ["", f"Case {CASE_DAY}:", f"  first bearish early read {case['first_bearish_early_read']} · engine "
                  f"bearish {case['engine_bearish_confirmation']} · lag {case['lag_candles']} candles",
                  f"  signals from {CASE_FROM:%H:%M}: {case['signals']}",
                  f"  variant A bearish candles with sellers in control and close below EMA5, blocked by Rule 5: "
                  f"{case['variant_a_bearish_candles_blocked_by_rule_5']}"]
    lines += ["", "Caveats:", *[f"  - {c}" for c in CAVEATS]]
    return "\n".join(lines) + "\n"
