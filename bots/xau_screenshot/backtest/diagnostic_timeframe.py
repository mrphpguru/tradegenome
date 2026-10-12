"""Exploratory diagnostic — the v1.0 signal family on other timeframes (research only; NOT a strategy candidate).

Question (owner, 2026-10-12): does the same strategy behave differently on 3m, 5m, 1h or 4h candles? Two variants per
timeframe, fixed here before anything runs: v1.0 distances unchanged, and v1.0 distances scaled by √(timeframe / 15).

No production code changes. Each timeframe's candles are built from the pinned dataset's verified one-minute bars, then
the time axis is rescaled linearly onto the 15-minute grid the canonical pipeline expects
(synthetic = origin + (real − origin) × 15 / timeframe), with 15 sub-bars per candle for the one-minute fill engine.
`prepare` → six-rule replay → ladder engine → metrics then run unchanged. Everything the engine counts in candles stays
in candles (EMA5, swing confirmation, the 96-candle level lookback, the 299-candle window and the replay limit of
14 × 96 = 1,344 candles); prices, fees and slippage are untouched. At 15 minutes the mapping is the identity and must
reproduce the stored Batch 1 base exactly — otherwise nothing is recorded.

Sub-bars (what the fill engine steps through inside one candle):
  ≥ 15 min   15 equal sub-bars, each the OHLC of timeframe/15 real minutes (4 for 1h, 16 for 4h) — coarser intrabar
             order than the 15m baseline, so more adverse-first ambiguity
  < 15 min   the timeframe's real minutes first, then flat bars at the candle's close to make 15; an order that becomes
             active in the candle's last real minute can fill at that close instead of the next minute's open
"""
from __future__ import annotations

import csv
import hashlib
import json
from collections import defaultdict
from dataclasses import asdict, dataclass, replace
from datetime import datetime, timedelta
from decimal import ROUND_HALF_UP, Decimal
from pathlib import Path
from statistics import median

from bots.xau_screenshot.backtest import diagnostic_structure_lag as S
from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan_v5 as P5
from bots.xau_screenshot.backtest.experiment_cli import _dataset
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError, changed_since, fingerprint
from bots.xau_screenshot.backtest.history import BACKTEST_DIR, load_cache, validate
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED
from bots.xau_screenshot.backtest.ladder_backtest import END_CLOSED, LadderConfig, LadderData, prepare, run_points
from bots.xau_screenshot.backtest.ladder_inputs import verified_minutes
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.model import RuleSet, validate as validate_rules
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

DIAG_ID = "diag_timeframe"
DIAG_VERSION = 1
KIND = S.KIND
DATASET = P5.DATASET
DEVELOPMENT, DEV_THIRDS = P5.DEVELOPMENT, P5.DEV_THIRDS
COSTS, PRIMARY = P5.COSTS, P5.PRIMARY
PRIOR_RUN = "diag_rule5_room_20261012_142332"
BASE_TF = 15
TIMEFRAMES = (3, 5, 15, 60, 240)
UNSCALED, SCALED = "v1.0", "sqrt_scaled"
DISTANCE_FIELDS = ("min_room", "e2_offset", "e3_offset", "initial_stop", "m1_points", "m1_stop", "m2_points",
                   "m2_stop", "m3_points")
SCALE_RULE = ("every price-point distance in the rulebook (" + ", ".join(DISTANCE_FIELDS) + ") multiplied by "
              "sqrt(timeframe / 15), rounded half-up to 0.01; quantities, bookings and locked fields unchanged")
CAVEATS = (
    "Exploratory diagnostic, not a strategy candidate: nothing is promoted, activated or carried to validation.",
    "Development period only; validation and the sealed holdout are not read.",
    "Lookbacks are counted in candles, as the engine does, so on 4h the 96-candle level lookback is 16 days and the "
    "replay limit is 224 days; on 3m they are 4.8 hours and 2.8 days.",
    "1h and 4h fills step through 4- and 16-minute sub-bars (more adverse-first ambiguity than the 15m baseline); "
    "3m and 5m pad each candle with flat bars at its close (an order activated in the last real minute can fill at "
    "that close rather than the next minute's open).",
    "1-minute candles are not run: there is no finer data for the fill engine.",
    "The square-root-of-time scaling is a textbook assumption, fixed before the run; the observed candle-range ratios "
    "are reported for information and were not used to choose it.",
    "Net uses the confirmed 0.01% fee per fill; slippage rows are assumptions, reported separately.",
)


def factor(tf: int) -> Decimal:
    return (Decimal(tf) / Decimal(BASE_TF)).sqrt()


def scaled_rules(tf: int, rules: RuleSet = V1) -> RuleSet:
    if tf == BASE_TF:
        return rules
    f = factor(tf)
    scaled = rules.with_values(**{k: (getattr(rules, k) * f).quantize(Decimal("0.01"), ROUND_HALF_UP)
                                  for k in DISTANCE_FIELDS})
    errors = validate_rules(scaled)
    if errors:
        raise ValueError(f"scaled rules for {tf}m do not validate: {errors}")
    return scaled


def configs() -> list[tuple[str, int, str]]:
    out = []
    for tf in TIMEFRAMES:
        out.append((f"tf{tf}_{UNSCALED}", tf, UNSCALED))
        if tf != BASE_TF:
            out.append((f"tf{tf}_{SCALED}", tf, SCALED))
    return out


def rules_for(tf: int, scale: str) -> RuleSet:
    return scaled_rules(tf) if scale == SCALED else V1


def definition() -> dict:
    return {"id": DIAG_ID, "version": DIAG_VERSION, "kind": KIND, "dataset": DATASET, "rule_set": BUILTIN.id,
            "rule_hash": BUILTIN.hash, "timeframes": list(TIMEFRAMES), "base_timeframe": BASE_TF,
            "period": [DEVELOPMENT.name, str(DEVELOPMENT.start), str(DEVELOPMENT.end)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "primary": PRIMARY,
            "ladder": [FIXED, CLOSE_ALL], "scale_rule": SCALE_RULE,
            "configs": [{"id": cid, "timeframe": tf, "distances": scale,
                         "rules": {k: str(getattr(rules_for(tf, scale), k)) for k in DISTANCE_FIELDS}}
                        for cid, tf, scale in configs()],
            "time_mapping": "synthetic = origin + (real - origin) * 15 / timeframe; origin = local midnight before "
                            "the first verified minute; candles aligned to local midnight",
            "sub_bars": ">=15m: 15 equal sub-bars of timeframe/15 real minutes; <15m: real minutes then flat bars "
                        "at the close"}


def definition_hash() -> str:
    return hashlib.sha256(json.dumps(definition(), sort_keys=True).encode()).hexdigest()[:12]


# --- building a timeframe ---------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Mapping:
    origin: datetime
    tf: int

    def to_synthetic(self, t: datetime) -> datetime:
        return self.origin + (t - self.origin) * BASE_TF / self.tf

    def to_real(self, t: datetime) -> datetime:
        return self.origin + (t - self.origin) * self.tf / BASE_TF


def _ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def _row(t: datetime, o, h, lo, c) -> dict:
    return {"time": _ms(t), "open": str(o), "high": str(h), "low": str(lo), "close": str(c)}


@dataclass
class Built:
    tf: int
    mapping: Mapping
    rows15: list[dict]
    rows1: list[dict]
    candles: int
    incomplete: int
    ranges: list[Decimal]  # high - low of each candle in the development period (descriptive)


def build(tf: int, minutes: dict, origin: datetime) -> Built:
    """`minutes`: the dataset's verified one-minute bars. One candle per complete, midnight-aligned bucket."""
    buckets: dict[datetime, list] = defaultdict(list)
    for t, bar in minutes.items():
        since = (t - t.replace(hour=0, minute=0)).seconds // 60
        buckets[t - timedelta(minutes=since % tf)].append(bar)
    m = Mapping(origin, tf)
    rows15, rows1, ranges, incomplete = [], [], [], 0
    for start in sorted(buckets):
        bars = sorted(buckets[start], key=lambda b: b.opened_at)
        if len(bars) != tf:
            incomplete += 1
            continue
        o, h, lo, c = bars[0].open, max(b.high for b in bars), min(b.low for b in bars), bars[-1].close
        syn = m.to_synthetic(start)
        rows15.append(_row(syn, o, h, lo, c))
        if DEVELOPMENT.holds(start):
            ranges.append(h - lo)
        if tf >= BASE_TF:
            per = tf // BASE_TF
            for j in range(BASE_TF):
                g = bars[j * per:(j + 1) * per]
                rows1.append(_row(syn + timedelta(minutes=j), g[0].open, max(b.high for b in g),
                                  min(b.low for b in g), g[-1].close))
        else:
            for j in range(BASE_TF):
                if j < tf:
                    b = bars[j]
                    rows1.append(_row(syn + timedelta(minutes=j), b.open, b.high, b.low, b.close))
                else:
                    rows1.append(_row(syn + timedelta(minutes=j), c, c, c, c))
    return Built(tf, m, rows15, rows1, len(rows15), incomplete, ranges)


def dataset_minutes(cache_dir: Path = BACKTEST_DIR) -> tuple[dict, datetime, datetime]:
    rows15, rows1, meta = load_cache(cache_dir)
    as_of = min(datetime.fromisoformat(meta[r]["to"]) for r in ("15", "1"))
    v, _, minutes = validate(rows15, rows1, as_of)
    verified = verified_minutes(minutes, v.valid)
    first = min(verified)
    return verified, first.replace(hour=0, minute=0, second=0, microsecond=0), as_of


def prepare_tf(built: Built, rules: RuleSet, as_of: datetime, label: str) -> LadderData:
    version = BUILTIN if rules == V1 else Version(f"exp-{label}", rules, None, f"timeframe diagnostic {label}",
                                                   BUILTIN.id, "experiment")
    return prepare(built.rows15, built.rows1, as_of=built.mapping.to_synthetic(as_of), source=label, version=version)


def synthetic_period(p: X.Period, m: Mapping) -> X.Period:
    conv = lambda t: None if t is None else m.to_synthetic(t)  # noqa: E731
    return X.Period(p.name, conv(p.start), conv(p.end), p.sealed)


@dataclass(frozen=True)
class Result:
    config: str
    metrics: X.Metrics
    trades: list[dict]
    limit_ends: int


def run_config(cid: str, data: LadderData, m: Mapping) -> Result:
    period = synthetic_period(DEVELOPMENT, m)
    points = [p for p in data.points if period.holds(p.candle.opened_at)]
    result = run_points(replace(data, points=points), LadderConfig(FIXED, CLOSE_ALL))
    er = X.ExperimentRun(S._Config(cid, f"{definition_hash()}:{cid}"), period, result)  # type: ignore[arg-type]
    metrics = X.metrics(er, COSTS, [synthetic_period(t, m) for t in DEV_THIRDS], len(configs()) - 1, primary=PRIMARY)
    real = lambda t: None if t is None else m.to_real(t).isoformat()  # noqa: E731
    trades = [{"signal": real(t.signal_open), "side": t.side, "entry": str(t.input.entry_price), "end": t.end,
               "reason": t.exit_reason, "exit_at": real(t.exit_at), "gross": str(t.final.realized)}
              for t in result.trades]
    return Result(cid, metrics, trades, sum(1 for t in result.trades if t.end not in (END_CLOSED, "incomplete")))


def table_row(cid: str, tf: int, scale: str, r: Result) -> dict:
    m = r.metrics
    row = {"config": cid, "timeframe": tf, "distances": scale, "room": str(rules_for(tf, scale).min_room),
           "stop": str(rules_for(tf, scale).initial_stop), "target": str(rules_for(tf, scale).m3_points),
           "signals": m.signals, "closed": m.closed, "not_closed": m.trades - m.closed,
           "gross_win_rate": round(m.win_rate, 4) if m.win_rate is not None else None, "gross": str(m.gross),
           "gross_per_trade": str(round(m.gross / m.closed, 4)) if m.closed else None,
           "ambiguous_trades": m.ambiguous_trades, "replay_limit_or_open": r.limit_ends}
    for c in m.costs:
        row[f"{c.cost}:net"] = str(c.net)
        row[f"{c.cost}:expectancy"] = None if c.expectancy is None else str(round(c.expectancy, 4))
        row[f"{c.cost}:profit_factor"] = None if c.profit_factor is None else str(round(c.profit_factor, 4))
        row[f"{c.cost}:max_drawdown"] = str(c.max_drawdown)
    row["thirds_net_expectancy"] = json.dumps([(n, k, None if e is None else str(round(e, 4)))
                                               for n, k, _, e in m.subperiods])
    return row


# --- the run ---------------------------------------------------------------------------------------------------------


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = S.preflight(out_root, cache_dir)
    if not (out_root / PRIOR_RUN / "report.txt").exists():
        problems.append(f"{PRIOR_RUN}/report.txt is missing")
    return problems


def run_diagnostic(out_root: Path, pool: X.DataPool | None = None, cache_dir: Path = BACKTEST_DIR,
                   now: datetime | None = None, expected: str | None = DATASET, require_prior: bool = True,
                   timeframes: tuple[int, ...] = TIMEFRAMES, source=None, progress=None) -> Path:
    """`pool`: the canonical data for the 15-minute identity check; `source()`: (verified minutes, origin, as_of) —
    both default to the pinned dataset."""
    problems = preflight(out_root, cache_dir) if require_prior else []
    if problems:
        raise PreservationError("prior records could not be verified: " + "; ".join(problems))
    before = fingerprint(out_root)
    dataset = _dataset(cache_dir, expected)
    folder = out_root / f"{DIAG_ID}_{(now or datetime.now()):%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True)
    registry, dhash = out_root / "registry.jsonl", definition_hash()

    def record(config: str, **extra):
        X.record(registry, {"at": datetime.now().isoformat(timespec="seconds"), "batch": DIAG_ID, "kind": KIND,
                            "candidate": False, "promoted": False, "diagnostic_version": DIAG_VERSION,
                            "definition_hash": dhash, "dataset": dataset["id"], "rule_set": BUILTIN.id,
                            "rule_hash": BUILTIN.hash, "period": DEVELOPMENT.label, "variant": config, **extra})

    todo = [c for c in configs() if c[1] in timeframes]
    for cid, tf, scale in todo:  # registered before anything is built or run
        record(cid, status="registered", timeframe=tf, distances=scale,
               rules={k: str(getattr(rules_for(tf, scale), k)) for k in DISTANCE_FIELDS})
    (folder / "definition.json").write_text(json.dumps(definition() | {"definition_hash": dhash, "dataset": dataset},
                                                       indent=2), encoding="utf-8")

    minutes, origin, as_of = source() if source else dataset_minutes(cache_dir)
    pool = pool or X.DataPool()
    rows, results, quality = {}, {}, {}
    for tf in sorted({tf for _, tf, _ in todo}):
        built = build(tf, minutes, origin)
        quality[tf] = {"candles": built.candles, "incomplete_buckets": built.incomplete,
                       "median_range_development": str(median(built.ranges)) if built.ranges else None}
        for cid, ctf, scale in todo:
            if ctf != tf:
                continue
            if progress:
                progress(cid)
            try:
                data = prepare_tf(built, rules_for(tf, scale), as_of, cid)
                results[cid] = run_config(cid, data, built.mapping)
            except Exception as e:  # noqa: BLE001 — every failure is recorded, then the run stops
                record(cid, status="failed", error=f"{type(e).__name__}: {e}")
                raise
            if tf == BASE_TF:
                identity_check(out_root, pool, results[cid], require_prior, record, cid)
            rows[cid] = table_row(cid, tf, scale, results[cid])
            r = rows[cid]
            record(cid, status="ok", timeframe=tf, distances=scale, signals=r["signals"], closed=r["closed"],
                   gross=r["gross"], net_primary=r[f"{PRIMARY}:net"], expectancy_primary=r[f"{PRIMARY}:expectancy"],
                   profit_factor_primary=r[f"{PRIMARY}:profit_factor"])

    base_range = Decimal(quality[BASE_TF]["median_range_development"]) if BASE_TF in quality else None
    for tf, q in quality.items():
        q["sqrt_factor"] = str(round(factor(tf), 4))
        q["observed_range_ratio"] = None if not (base_range and q["median_range_development"]) else \
            str(round(Decimal(q["median_range_development"]) / base_range, 4))
    record("timeframe_quality", status="ok", quality=quality)

    with (folder / "variants.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(next(iter(rows.values()))))
        w.writeheader()
        w.writerows(rows.values())
    (folder / "results.json").write_text(json.dumps(
        {"variants": rows, "quality": quality,
         "metrics": {cid: asdict(r.metrics) for cid, r in results.items()},
         "trades": {cid: r.trades for cid, r in results.items()}}, indent=2, default=str), encoding="utf-8")
    (folder / "report.txt").write_text(report(dataset, dhash, rows, quality), encoding="utf-8")

    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during the diagnostic: " + "; ".join(after))
    return folder


def identity_check(out_root: Path, pool: X.DataPool, result: Result, require_prior: bool, record, cid: str) -> None:
    """At 15 minutes the rebuilt, rescaled pipeline must be the canonical one."""
    m = result.metrics
    reference = X.metrics(X.run(P1.BASE, pool, DEVELOPMENT), COSTS, primary=PRIMARY)
    problems = []
    if (m.closed, m.gross) != (reference.closed, reference.gross):
        problems.append(f"15m rebuild gives {m.closed} closed / {m.gross} gross, the canonical base "
                        f"{reference.closed} / {reference.gross}")
    stored = S.stored_base(out_root) if require_prior else None
    if require_prior and (stored is None or (str(m.closed), str(m.gross)) != (stored["closed"], stored["gross"])):
        problems.append(f"15m rebuild does not reproduce the stored {P3.BATCH_1_RUN} base")
    if problems:
        record(cid, status="failed", error="; ".join(problems))
        raise PreservationError("; ".join(problems))


def report(dataset: dict, dhash: str, rows: dict, quality: dict) -> str:
    fee = PRIMARY
    lines = [f"EXPLORATORY DIAGNOSTIC — v1.0 on other timeframes · {DIAG_ID} v{DIAG_VERSION} · definition {dhash}",
             "Not a strategy candidate: nothing is promoted, activated or carried to validation.",
             f"Dataset {dataset['id']} · rulebook {BUILTIN.id} · {BUILTIN.hash} · {DEVELOPMENT.label} · "
             f"{FIXED} stop · TP2 {CLOSE_ALL}", f"Scaled distances: {SCALE_RULE}", "",
             "Timeframes built from verified one-minute bars:"]
    for tf, q in sorted(quality.items()):
        lines.append(f"  {tf}m: {q['candles']} candles, {q['incomplete_buckets']} incomplete buckets dropped, median "
                     f"development range {q['median_range_development']} · sqrt factor {q['sqrt_factor']} · "
                     f"observed range ratio {q['observed_range_ratio']}")
    cols = ("room", "stop", "target", "signals", "closed", "not_closed", "gross_win_rate", "gross", "gross_per_trade",
            f"{fee}:net", f"{fee}:expectancy", f"{fee}:profit_factor", f"{fee}:max_drawdown", "ambiguous_trades")
    lines += ["", f"Results (closed trades; net = {fee}; slippage rows assumed, see variants.csv):",
              "  " + " | ".join(("config",) + cols)]
    for cid, r in rows.items():
        lines.append(f"  {cid} | " + " | ".join(str(r[c]) for c in cols))
    positive = [cid for cid, r in rows.items() if Decimal(r[f"{fee}:net"]) > 0]
    lines += ["", ("Net positive after the 0.01% fee: " + ", ".join(positive) + " (screening only — needs a "
                   "pre-registered validation test)") if positive else
              "No configuration is net positive after the 0.01% fee."]
    lines += ["", "Caveats:", *[f"  - {c}" for c in CAVEATS]]
    return "\n".join(lines) + "\n"
