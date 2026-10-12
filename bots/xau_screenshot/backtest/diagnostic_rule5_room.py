"""Exploratory diagnostic — Rule 5 room to opposing structure (research only; NOT a strategy candidate).

Phase A: every development candle where Rules 1–4 and 6 pass but Rule 5 alone blocks (the engine says WAIT, the same
facts with Rule 5 lifted give BUY/SELL), each run through the canonical one-minute ladder engine on its own.
Phase B: three Rule 5 hypotheses, defined here before they run and registered before anything is evaluated.
Phase C: each hypothesis through the canonical sequential Ladder Backtest on identical data; only Rule 5's opposing
level changes. Plus the 12 October case on recorded CoinDCX 15m + 1m history.

Level attributes (decision-time data only — candles up to and including the decision candle):
  reaction    how far price moved away from the level after it formed, before a later candle closed through it
              (support: highest high after the swing low − the low; resistance: the high − lowest low after it)
  significant reaction ≥ the rulebook's own Rule 5 room (rules.min_room, 10.00 in v1.0) — no new threshold
  broken      a later candle closed through it (support: close below; resistance: close above) — the engine's own
              definition of a break (a TRANSITION direction is a close beyond the recent swing)

Hypotheses (each changes only which opposing level Rule 5 measures to; room ≥ rules.min_room unchanged):
  H1 the nearest opposing level counts only if it is significant; a minor nearest level does not block
  H2 room is measured to the nearest significant opposing level (minor levels are skipped)
  H3 room is measured to the nearest unbroken opposing level (broken levels are skipped)
  When no level qualifies within the engine's lookback, the level is "none in lookback" — exactly the engine's own
  breakout / breakdown case.
"""
from __future__ import annotations

import bisect
import csv
import hashlib
import json
from collections.abc import Sequence
from dataclasses import asdict, dataclass, replace
from datetime import datetime, time, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest import diagnostic_structure_lag as S
from bots.xau_screenshot.backtest import experiment as X
from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest import experiment_plan_v5 as P5
from bots.xau_screenshot.backtest.experiment_cli import _dataset
from bots.xau_screenshot.backtest.experiment_plan3_run import PreservationError, changed_since, fingerprint
from bots.xau_screenshot.backtest.history import BACKTEST_DIR, fetch_rows
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, horizon
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    LadderConfig,
    LadderData,
    LadderTrade,
    classify,
    prepare,
    run_points,
)
from bots.xau_screenshot.backtest.ladder_inputs import run_signal
from bots.xau_screenshot.backtest.replay import WINDOW, Point, evaluate_window
from bots.xau_screenshot.config import CHART_TZ, LEVEL_LOOKBACK_BARS
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.market_data.facts_builder import _level_status
from bots.xau_screenshot.market_data.structure import Swing, swing_highs, swing_lows
from bots.xau_screenshot.models import LevelStatus, Levels, RuleEvaluation, Signal
from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.model import RuleSet
from bots.xau_screenshot.rulebook.store import BUILTIN
from bots.xau_screenshot.rules import evaluate

DIAG_ID = "diag_rule5_room"
DIAG_VERSION = 1
KIND = S.KIND
DATASET = P5.DATASET
DEVELOPMENT, DEV_THIRDS = P5.DEVELOPMENT, P5.DEV_THIRDS
COSTS, PRIMARY = P5.COSTS, P5.PRIMARY
PRIOR_RUN = "diag_structure_lag_20261012_133922"
CASE_DAY = S.CASE_DAY

BASE, R5_OFF, H1, H2, H3 = "base", "R5_off", "H1_significant_nearest", "H2_next_significant", "H3_unbroken"
VARIANTS = {
    BASE: "v1.0 unchanged (the engine as it is)",
    R5_OFF: "reference only, not a hypothesis: Rule 5 lifted (every opposing level ignored)",
    H1: "H1: the nearest opposing level blocks only if it is significant; a minor nearest level does not block",
    H2: "H2: room is measured to the nearest significant opposing level; minor levels are skipped",
    H3: "H3: room is measured to the nearest unbroken opposing level; broken levels are skipped",
}
LEVEL_RULES = {
    "reaction": "support: highest high after the swing low (until a later candle closes below it) minus the low; "
                "resistance: the high minus the lowest low after it (until a later candle closes above it); "
                "candles up to and including the decision candle only",
    "significant": "reaction >= rules.min_room (the rulebook's Rule 5 room; 10.00 in v1.0)",
    "broken": "a later candle up to the decision candle closed through the level",
    "candidates": "the engine's own: confirmed swings (SWING_CONFIRM_BARS) within LEVEL_LOOKBACK_BARS, on the "
                  "opposing side of the completed close; nearest first",
    "none": "no qualifying level -> 'none in lookback' (the engine's breakout / breakdown case)",
}
FALSE_ENTRY = "closed at the initial stop without reaching milestone 1 (+5.00)"
CAVEATS = (
    "Exploratory diagnostic, not a strategy candidate: nothing is promoted, activated or carried to validation.",
    "Development period only; validation and the sealed holdout are not read.",
    "Phase A runs each blocked setup on its own (setups overlap in time); Phase C is the sequential backtest.",
    "Hypotheses and the significance threshold were fixed before running, but after the owner's 12 October "
    "observation and the earlier Rule 5 count, so that day is not evidence for them.",
    "Net uses the confirmed 0.01% fee per fill; slippage rows are assumptions and are reported separately.",
    "MFE/MAE use verified one-minute bars from entry to exit (or to the replay limit for an open trade).",
)


def definition() -> dict:
    return {"id": DIAG_ID, "version": DIAG_VERSION, "kind": KIND, "dataset": DATASET, "rule_set": BUILTIN.id,
            "rule_hash": BUILTIN.hash, "min_room": str(V1.min_room), "lookback": LEVEL_LOOKBACK_BARS,
            "period": [DEVELOPMENT.name, str(DEVELOPMENT.start), str(DEVELOPMENT.end)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "primary": PRIMARY,
            "ladder": [FIXED, CLOSE_ALL], "variants": VARIANTS, "levels": LEVEL_RULES, "false_entry": FALSE_ENTRY,
            "blocked": "engine signal WAIT and the same facts with both levels 'none in lookback' give BUY/SELL"}


def definition_hash() -> str:
    return hashlib.sha256(json.dumps(definition(), sort_keys=True).encode()).hexdigest()[:12]


# --- opposing levels -------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Level:
    price: Decimal
    index: int
    age: int  # candles from the swing candle to the decision candle
    reaction: Decimal
    broken: bool
    significant: bool


def opposing_levels(window: Sequence[Candle], swings: Sequence[Swing], support: bool, min_room: Decimal,
                    lookback: int = LEVEL_LOOKBACK_BARS) -> list[Level]:
    """The engine's candidate levels (support_resistance) with their attributes, nearest to the close first."""
    last = len(window) - 1
    close = window[-1].close
    out = []
    for s in swings:
        if s.index < len(window) - lookback or not (s.price < close if support else s.price > close):
            continue
        after = window[s.index + 1: last + 1]
        cut = next((i for i, c in enumerate(after) if (c.close < s.price if support else c.close > s.price)),
                   len(after))
        before_break = after[:cut]
        if support:
            reaction = max((c.high for c in before_break), default=s.price) - s.price
        else:
            reaction = s.price - min((c.low for c in before_break), default=s.price)
        out.append(Level(s.price, s.index, last - s.index, reaction, cut < len(after), reaction >= min_room))
    return sorted(out, key=lambda lv: -lv.price if support else lv.price)


def choose(levels: list[Level], variant: str) -> Level | None:
    if variant == R5_OFF or not levels:
        return None
    if variant == H1:
        return levels[0] if levels[0].significant else None
    if variant == H2:
        return next((lv for lv in levels if lv.significant), None)
    if variant == H3:
        return next((lv for lv in levels if not lv.broken), None)
    return levels[0]


def _levels_model(support: Level | None, resistance: Level | None, completed: int, off: bool = False) -> Levels:
    f = lambda lv: None if lv is None else float(lv.price)  # noqa: E731
    status = (lambda lv: LevelStatus.NONE_IN_LOOKBACK) if off else (
        lambda lv: _level_status(None if lv is None else lv.price, completed))
    return Levels(nearest_support=f(support), support_status=status(support),
                  nearest_resistance=f(resistance), resistance_status=status(resistance))


@dataclass(frozen=True)
class Reading:
    supports: list[Level]
    resistances: list[Level]
    evaluations: dict[str, RuleEvaluation]
    lifted: RuleEvaluation  # Rule 5 lifted: BUY/SELL iff Rules 1-4 and 6 pass
    completed_ema: Decimal | None


def read(window: list[Candle], next_open: Decimal, rules: RuleSet = V1) -> Reading:
    base, snap = evaluate_window(window, next_open, rules.min_room)
    highs, lows = swing_highs(window), swing_lows(window)
    supports = opposing_levels(window, lows, True, rules.min_room)
    resistances = opposing_levels(window, highs, False, rules.min_room)
    evs = {BASE: base}
    for v in (R5_OFF, H1, H2, H3):
        levels = _levels_model(choose(supports, v), choose(resistances, v), len(window), off=v == R5_OFF)
        evs[v] = evaluate(snap.facts.model_copy(update={"levels": levels}), rules.min_room, snap.expected_candle)
    return Reading(supports, resistances, evs, evs[R5_OFF], snap.completed_ema)


def blocked_side(r: Reading) -> str | None:
    """BUY/SELL when Rule 5 alone blocks this candle."""
    if r.evaluations[BASE].signal is Signal.WAIT and r.lifted.signal is not Signal.WAIT:
        return r.lifted.signal.value
    return None


# --- outcomes ---------------------------------------------------------------------------------------------------------


class Minutes:
    def __init__(self, minutes: dict) -> None:
        self.times = sorted(minutes)
        self.bars = [minutes[t] for t in self.times]

    def between(self, start: datetime, end: datetime) -> list:
        return self.bars[bisect.bisect_left(self.times, start): bisect.bisect_left(self.times, end)]


def trade_end(t: LadderTrade) -> datetime:
    if t.end == END_CLOSED and t.exit_at is not None:
        return t.exit_at
    return t.final.events[-1].at if t.final.events else t.entry_at + horizon(t.rules)


def excursion(minutes: Minutes, side: str, entry: Decimal, start: datetime, end: datetime) -> tuple:
    bars = minutes.between(start, end)
    if not bars:
        return None, None, None, None
    low, high = min(b.low for b in bars), max(b.high for b in bars)
    return (entry - low, high - entry, low, high) if side == "SELL" else (high - entry, entry - low, low, high)


def false_entry(t: LadderTrade) -> bool:
    return t.end == END_CLOSED and t.exit_reason == "Initial stop" and not t.final.milestones[0].done


def simulate(data: LadderData, p: Point, side: str) -> LadderTrade | None:
    inp = data.signal_input(replace(p, signal=Signal(side)))
    try:
        final = run_signal(inp, CLOSE_ALL, FIXED, rules=data.rules)[-1]
    except Exception:  # noqa: BLE001 — a refused stop is recorded as no trade, as the backtest does
        return None
    end, reason, exit_at, gap = classify(final)
    return LadderTrade(inp, LadderConfig(FIXED, CLOSE_ALL), final, final.index, p.entry_at, end, reason, exit_at,
                       gap, data.rules)


def _s(v) -> str | None:
    return None if v is None else str(v)


def _level_dict(lv: Level | None, window: Sequence[Candle], close: Decimal, support: bool) -> dict | None:
    if lv is None:
        return None
    return {"price": str(lv.price), "formed_at": window[lv.index].opened_at.isoformat(), "age_candles": lv.age,
            "reaction": str(lv.reaction), "significant": lv.significant, "broken": lv.broken,
            "room": str(close - lv.price if support else lv.price - close)}


def setup_record(data: LadderData, minutes: Minutes, window: list[Candle], p: Point, r: Reading, side: str) -> dict:
    support = side == "SELL"
    levels = r.supports if support else r.resistances
    close = window[-1].close
    base = r.evaluations[BASE]
    rec = {"t": p.candle.opened_at.isoformat(), "side": side, "entry_at": p.entry_at.isoformat(),
           "entry_price": str(p.entry_price), "close": str(close), "room_status": base.room.value,
           "room_points": _s(base.room_points), "levels_in_lookback": len(levels),
           "nearest": _level_dict(choose(levels, BASE), window, close, support),
           "next_significant": _level_dict(choose(levels, H2), window, close, support),
           "nearest_unbroken": _level_dict(choose(levels, H3), window, close, support),
           **{f"passes_{v}": r.evaluations[v].signal.value == side for v in (H1, H2, H3)}}
    t = simulate(data, p, side)
    if t is None:
        return rec | {"outcome": "refused"}
    end = trade_end(t)
    mfe, mae, low, high = excursion(minutes, side, t.input.entry_price, t.entry_at, end)
    nearest = choose(levels, BASE)
    touched = None if nearest is None or low is None else (low <= nearest.price if support else high >= nearest.price)
    fee = next(c for c in COSTS if c.name == PRIMARY)
    return rec | {"outcome": t.end, "exit_reason": t.exit_reason, "exit_at": _s(t.exit_at and t.exit_at.isoformat()),
                  "milestones": [m.done for m in t.final.milestones], "false_entry": false_entry(t),
                  "gross": str(t.final.realized), "unrealized": str(t.final.unrealized),
                  "fee": str(fee.cost(t)), "net": str(t.final.realized - fee.cost(t)),
                  "mfe": _s(mfe), "mae": _s(mae), "nearest_level_touched": touched,
                  "ambiguous_minutes": t.final.ambiguous}


# --- replay ------------------------------------------------------------------------------------------------------------


def replay_room_variants(data: LadderData, period: X.Period, with_setups: bool = True):
    """Each variant's points, and the Phase A record of every Rule-5-blocked setup, in time order."""
    idx = {c.opened_at: i for i, c in enumerate(data.candles)}
    minutes = Minutes(data.minutes)
    points: dict[str, list[Point]] = {v: [] for v in VARIANTS}
    setups, evaluated = [], 0
    for p in sorted(data.points, key=lambda p: p.candle.opened_at):
        if not period.holds(p.candle.opened_at):
            continue
        if p.signal is None:
            for v in VARIANTS:
                points[v].append(p)
            continue
        evaluated += 1
        i = idx[p.candle.opened_at]
        window = data.candles[i - WINDOW + 1: i + 1]
        r = read(window, p.entry_price, data.rules)
        for v, ev in r.evaluations.items():
            points[v].append(Point(p.candle, ev.signal, p.entry_price, r.completed_ema, ev.structural_sl))
        side = blocked_side(r)
        if side and with_setups:
            setups.append(setup_record(data, minutes, window, p, r, side))
    return points, setups, evaluated


def phase_a_summary(setups: list[dict]) -> dict:
    def stats(rs: list[dict]) -> dict:
        done = [r for r in rs if r.get("outcome") == END_CLOSED]
        n = len(done)
        if not n:
            return {"setups": len(rs), "closed": 0}
        d = lambda k: [Decimal(r[k]) for r in done if r.get(k) is not None]  # noqa: E731
        mean = lambda xs: str(round(sum(xs) / len(xs), 4)) if xs else None  # noqa: E731
        ms = [r["milestones"] for r in done]
        return {"setups": len(rs), "closed": n, "refused": sum(1 for r in rs if r.get("outcome") == "refused"),
                "gross_win_rate": round(sum(1 for x in d("gross") if x > 0) / n, 4),
                "reached_+5": round(sum(1 for m in ms if m[0]) / n, 4),
                "reached_+10": round(sum(1 for m in ms if len(m) > 1 and m[1]) / n, 4),
                "reached_+15": round(sum(1 for m in ms if len(m) > 2 and m[2]) / n, 4),
                "initial_stop": round(sum(1 for r in done if r["exit_reason"] == "Initial stop") / n, 4),
                "false_entry": round(sum(1 for r in done if r["false_entry"]) / n, 4),
                "level_touched": round(sum(1 for r in done if r.get("nearest_level_touched")) / n, 4),
                "mean_gross": mean(d("gross")), "mean_net": mean(d("net")), "total_net": str(sum(d("net"))),
                "mean_mfe": mean(d("mfe")), "mean_mae": mean(d("mae"))}

    out = {}
    for side in ("ALL", "BUY", "SELL"):
        rs = [r for r in setups if side == "ALL" or r["side"] == side]
        nearest = lambda r: r.get("nearest") or {}  # noqa: E731
        out[side] = {
            "all": stats(rs),
            "room_unclear": stats([r for r in rs if r["room_status"] == "UNCLEAR"]),
            "nearest_significant": stats([r for r in rs if nearest(r).get("significant") is True]),
            "nearest_minor": stats([r for r in rs if nearest(r).get("significant") is False]),
            "nearest_broken": stats([r for r in rs if nearest(r).get("broken") is True]),
            "nearest_unbroken": stats([r for r in rs if nearest(r).get("broken") is False]),
            **{f"passes_{v}": stats([r for r in rs if r[f"passes_{v}"]]) for v in (H1, H2, H3)},
            **{f"still_blocked_{v}": stats([r for r in rs if not r[f"passes_{v}"]]) for v in (H1, H2, H3)},
        }
    return out


def variant_metrics(data: LadderData, points: list[Point], name: str) -> tuple[X.Metrics, dict]:
    result = run_points(replace(data, points=points), LadderConfig(FIXED, CLOSE_ALL))
    er = X.ExperimentRun(S._Config(name, f"{definition_hash()}:{name}"), DEVELOPMENT, result)  # type: ignore[arg-type]
    m = X.metrics(er, COSTS, DEV_THIRDS, 3, primary=PRIMARY)
    minutes = Minutes(data.minutes)
    closed = [t for t in result.trades if t.end == END_CLOSED]
    maes = [excursion(minutes, t.side, t.input.entry_price, t.entry_at, trade_end(t))[1] for t in closed]
    maes = [x for x in maes if x is not None]
    extra = {"false_entries": sum(1 for t in closed if false_entry(t)),
             "mean_mae": str(round(sum(maes) / len(maes), 4)) if maes else None,
             "trades": [{"signal": t.signal_open.isoformat(), "side": t.side, "entry": str(t.input.entry_price),
                         "exit_at": _s(t.exit_at and t.exit_at.isoformat()), "end": t.end, "reason": t.exit_reason,
                         "gross": str(t.final.realized), "false_entry": false_entry(t)} for t in result.trades]}
    return m, extra


def table_row(name: str, m: X.Metrics, extra: dict) -> dict:
    row = {"variant": name, "signals": m.signals, "skipped_open": m.skipped_open, "closed": m.closed,
           "gross_win_rate": round(m.win_rate, 4) if m.win_rate is not None else None, "gross": str(m.gross),
           "false_entries": extra["false_entries"], "mean_mae": extra["mean_mae"]}
    for c in m.costs:
        row[f"{c.cost}:net"] = str(c.net)
        row[f"{c.cost}:expectancy"] = _s(c.expectancy and round(c.expectancy, 4))
        row[f"{c.cost}:profit_factor"] = _s(c.profit_factor and round(c.profit_factor, 4))
        row[f"{c.cost}:max_drawdown"] = str(c.max_drawdown)
        row[f"{c.cost}:win_rate"] = None if c.win_rate is None else round(c.win_rate, 4)
    row["thirds_net_expectancy"] = json.dumps([(n, k, _s(e and round(e, 4))) for n, k, _, e in m.subperiods])
    return row


# --- the 12 October case ---------------------------------------------------------------------------------------------


def fetch_case_history(path: Path, start: datetime, end: datetime) -> Path:
    """Read-only CoinDCX 15m + 1m history for the case, saved to `path` (never into the backtest cache)."""
    payload = {"fetched_at": end.isoformat(), "from": start.isoformat(), "to": end.isoformat(),
               "rows15": fetch_rows("15", start, end), "rows1": fetch_rows("1", start, end)}
    path.write_text(json.dumps(payload), encoding="utf-8")
    return path


def case_study(path: Path) -> dict:
    h = json.loads(path.read_text(encoding="utf-8"))
    data = prepare(h["rows15"], h["rows1"], as_of=datetime.fromisoformat(h["to"]), source=path.name,
                   version=BUILTIN)
    day = X.Period("case", datetime.combine(CASE_DAY, time(0, 0), CHART_TZ),
                   datetime.combine(CASE_DAY + timedelta(days=1), time(0, 0), CHART_TZ))
    points, setups, evaluated = replay_room_variants(data, day)
    day_points = [p for p in points[BASE]]
    out = {"source": path.name, "as_of": h["to"], "candles_in_day": len(day_points), "evaluable": evaluated,
           "not_evaluable": sum(1 for p in day_points if p.signal is None), "blocked_setups": setups,
           "sequential": {}}
    for v, pts in points.items():
        res = run_points(replace(data, points=pts), LadderConfig(FIXED, CLOSE_ALL))
        out["sequential"][v] = [{"signal": t.signal_open.strftime("%H:%M"), "side": t.side,
                                 "entry": str(t.input.entry_price), "end": t.end, "reason": t.exit_reason,
                                 "exit_at": t.exit_at.strftime("%Y-%m-%d %H:%M") if t.exit_at else None,
                                 "gross": str(t.final.realized), "unrealized": str(t.final.unrealized)}
                                for t in res.trades]
    return out


# --- the run ---------------------------------------------------------------------------------------------------------


def preflight(out_root: Path, cache_dir: Path = BACKTEST_DIR) -> list[str]:
    problems = S.preflight(out_root, cache_dir)
    if not (out_root / PRIOR_RUN / "report.txt").exists():
        problems.append(f"{PRIOR_RUN}/report.txt is missing")
    return problems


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

    for name, title in VARIANTS.items():  # every hypothesis registered before anything is evaluated
        record(name, status="registered", title=title)
    (folder / "definition.json").write_text(json.dumps(definition() | {"definition_hash": dhash, "dataset": dataset},
                                                       indent=2), encoding="utf-8")

    data = pool.get(V1)
    points, setups, evaluated = replay_room_variants(data, DEVELOPMENT)
    results = {v: variant_metrics(data, pts, v) for v, pts in points.items()}
    m_base = results[BASE][0]
    reference = X.metrics(X.run(P1.BASE, pool, DEVELOPMENT), COSTS, DEV_THIRDS, primary=PRIMARY)
    if (m_base.closed, m_base.gross) != (reference.closed, reference.gross):
        raise PreservationError("the unchanged engine does not reproduce the experiment framework's base run")
    stored = S.stored_base(out_root) if require_prior else None
    if require_prior and (stored is None or (str(m_base.closed), str(m_base.gross))
                          != (stored["closed"], stored["gross"])):
        raise PreservationError(f"base does not reproduce its stored {P3.BATCH_1_RUN} gross — nothing recorded")

    summary = phase_a_summary(setups)
    table = {v: table_row(v, m, extra) for v, (m, extra) in results.items()}
    for v in VARIANTS:
        row = table[v]
        record(v, status="ok", **{k: row[k] for k in ("signals", "closed", "gross_win_rate", "gross",
                                                       "false_entries")},
               net_primary=row[f"{PRIMARY}:net"], expectancy_primary=row[f"{PRIMARY}:expectancy"],
               profit_factor_primary=row[f"{PRIMARY}:profit_factor"])
    record("phase_a_blocked_setups", status="ok", evaluated=evaluated, setups=len(setups),
           summary={side: s["all"] for side, s in summary.items()})

    case_result = None
    if case is not None:
        (folder / "case_20261012_history.json").write_bytes(case.read_bytes())
        case_result = case_study(folder / "case_20261012_history.json")
        (folder / "case_20261012.json").write_text(json.dumps(case_result, indent=2), encoding="utf-8")
        record("case_2026-10-12", status="ok", source=case.name,
               case={"evaluable": case_result["evaluable"], "blocked": len(case_result["blocked_setups"]),
                     "trades": {v: len(t) for v, t in case_result["sequential"].items()}})

    with (folder / "setups.jsonl").open("w", encoding="utf-8") as f:
        for r in setups:
            f.write(json.dumps(r, sort_keys=True) + "\n")
    with (folder / "variants.csv").open("w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=list(table[BASE]))
        w.writeheader()
        w.writerows(table.values())
    (folder / "phase_a_summary.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    (folder / "results.json").write_text(json.dumps(
        {"variants": table, "phase_a": summary, "evaluated": evaluated,
         "metrics": {v: asdict(m) for v, (m, _) in results.items()},
         "trades": {v: extra["trades"] for v, (_, extra) in results.items()}}, indent=2, default=str),
        encoding="utf-8")
    (folder / "report.txt").write_text(report(dataset, dhash, table, summary, evaluated, len(setups), case_result),
                                       encoding="utf-8")

    after = changed_since(before, out_root)
    (folder / "preservation.json").write_text(json.dumps({"before": before, "after_problems": after}, indent=2),
                                              encoding="utf-8")
    if after:
        raise PreservationError("prior records changed during the diagnostic: " + "; ".join(after))
    return folder


def report(dataset: dict, dhash: str, table: dict, summary: dict, evaluated: int, n_setups: int,
           case: dict | None) -> str:
    fee = PRIMARY
    lines = [f"EXPLORATORY DIAGNOSTIC — Rule 5 room to opposing structure · {DIAG_ID} v{DIAG_VERSION} · "
             f"definition {dhash}",
             "Not a strategy candidate: nothing is promoted, activated or carried to validation.",
             f"Dataset {dataset['id']} · rulebook {BUILTIN.id} · {BUILTIN.hash} · {DEVELOPMENT.label} · "
             f"{FIXED} stop · TP2 {CLOSE_ALL} · room {V1.min_room}", "", "Level rules:",
             *[f"  {k}: {v}" for k, v in LEVEL_RULES.items()], "", "Variants:",
             *[f"  {k}: {v}" for k, v in VARIANTS.items()], "",
             f"PHASE A — {n_setups} setups where Rule 5 alone blocks, of {evaluated} evaluable candles "
             "(each run on its own through the one-minute ladder engine; closed trades):"]
    keys = ("setups", "closed", "gross_win_rate", "reached_+5", "reached_+10", "reached_+15", "false_entry",
            "level_touched", "mean_gross", "mean_net", "total_net", "mean_mfe", "mean_mae")
    lines.append("  " + " | ".join(("group",) + keys))
    for side, groups in summary.items():
        for g, s in groups.items():
            lines.append(f"  {side} {g} | " + " | ".join(str(s.get(k, "")) for k in keys))
    lines += ["", f"PHASE C — sequential Ladder Backtest (closed trades; net = {fee}; slippage rows assumed):"]
    cols = ("signals", "closed", "gross_win_rate", "gross", f"{fee}:net", f"{fee}:expectancy",
            f"{fee}:profit_factor", f"{fee}:max_drawdown", "false_entries", "mean_mae")
    lines.append("  " + " | ".join(("variant",) + cols))
    for v, r in table.items():
        lines.append(f"  {v} | " + " | ".join(str(r[c]) for c in cols))
    slips = [c.name for c in COSTS if "slip" in c.name]
    lines.append("  slippage (assumed) net: " + "; ".join(
        f"{v}: " + ", ".join(f"{s} {r[f'{s}:net']}" for s in slips) for v, r in table.items()))
    base_net = Decimal(table[BASE][f"{fee}:net"])
    base_exp = Decimal(table[BASE][f"{fee}:expectancy"] or 0)
    better = [v for v in (H1, H2, H3) if Decimal(table[v][f"{fee}:net"]) > base_net
              and Decimal(table[v][f"{fee}:expectancy"] or 0) > base_exp]
    lines += ["", "No hypothesis improved both net and net per trade after the 0.01% fee." if not better else
              f"Improved both net and net per trade after the 0.01% fee: {', '.join(better)} (screening only)."]
    if case:
        lines += ["", f"CASE {CASE_DAY} (recorded CoinDCX history, as of {case['as_of']}; canonical sequential "
                  f"one-minute engine): {case['evaluable']} evaluable candles, {case['not_evaluable']} not",
                  "  blocked by Rule 5 alone: " + ", ".join(
                      f"{r['t'][11:16]} {r['side']} room {r['room_points'] or r['room_status']}"
                      for r in case["blocked_setups"])]
        for v, trades in case["sequential"].items():
            lines.append(f"  {v}: " + ("; ".join(f"{t['signal']} {t['side']} @{t['entry']} → {t['reason'] or t['end']}"
                                                 f" {t['exit_at'] or ''} gross {t['gross']}" for t in trades)
                                       or "no trade"))
    lines += ["", "Caveats:", *[f"  - {c}" for c in CAVEATS]]
    return "\n".join(lines) + "\n"
