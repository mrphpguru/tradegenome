"""Strategy experiments on the canonical Ladder Backtest — research only (docs/AiBot/STRATEGY_EXPERIMENTS.md).

An Experiment is an immutable description: rule-value overrides of v1.0, the stop policy, the TP2 choice and an
optional entry-quality filter. Running one goes through the existing engine (`ladder_backtest.run_points`); the
experimental rule set lives only in memory (`exp-<id>`) and is never written to the rulebook store, so it can never
become the live coach's rules. Costs are an explicit overlay on the engine's recorded fills. Filters only remove
signals the six-rule engine produced, reading the signal's own window (no later candle).
"""
from __future__ import annotations

import hashlib
import json
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field, replace
from datetime import datetime
from decimal import Decimal
from math import sqrt
from pathlib import Path
from statistics import NormalDist

from bots.xau_screenshot.backtest import ladder_journey as J
from bots.xau_screenshot.backtest.history import BACKTEST_DIR, CACHE_FILES
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    END_INCOMPLETE,
    LadderConfig,
    LadderData,
    LadderResult,
    LadderTrade,
    prepare_cache,
    run_points,
)
from bots.xau_screenshot.backtest.replay import WINDOW, Point, evaluate_window
from bots.xau_screenshot.market_data.ema_phases import phase_timeline
from bots.xau_screenshot.models import Direction, Signal, StructureState
from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.model import FIELD, RuleSet, parse_value, validate
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

EXPERIMENT_DIR = BACKTEST_DIR / "experiments"
ZERO = Decimal(0)
EXIT_KINDS = ("book", "stop", "close_all", "ema_exit")


class SealedPeriod(RuntimeError):
    pass


class ExperimentError(ValueError):
    pass


# --- periods, costs -------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Period:
    name: str
    start: datetime | None  # signal candle open in chart time, inclusive (None = from the start of the data)
    end: datetime | None  # exclusive (None = to the end of the data)
    sealed: bool = False

    def holds(self, t: datetime) -> bool:
        return (self.start is None or t >= self.start) and (self.end is None or t < self.end)

    @property
    def label(self) -> str:
        a = f"{self.start:%Y-%m-%d}" if self.start else "start"
        b = f"{self.end:%Y-%m-%d}" if self.end else "end of data"
        return f"{self.name} {a} → {b}"


@dataclass(frozen=True)
class CostModel:
    """A cost model applied to every recorded fill (entries, partial bookings, exits), in USDT = point-lots:
    fee = price × qty × contract size × fee_pct / 100 (linear USDT contract: notional in USDT) and
    slippage = qty × contract size × slippage points. Which values are confirmed is stated by each plan."""

    name: str
    fee_pct: Decimal
    slippage: Decimal  # price points per lot per fill

    def fee(self, trade: LadderTrade) -> Decimal:
        size = trade.rules.contract_size
        return sum((e.price * e.qty * size * self.fee_pct / 100 for e in fills(trade)), ZERO)

    def slip(self, trade: LadderTrade) -> Decimal:
        size = trade.rules.contract_size
        return sum((e.qty * size * self.slippage for e in fills(trade)), ZERO)

    def cost(self, trade: LadderTrade) -> Decimal:
        return self.fee(trade) + self.slip(trade)


def fills(trade: LadderTrade) -> list:
    """Every executed fill the engine recorded: entries and every (partial) exit, with a price and a quantity."""
    return [e for e in trade.final.events if e.kind in ("fill", *EXIT_KINDS) and e.qty and e.price is not None]


def filled_lots(trade: LadderTrade) -> Decimal:
    return sum((e.qty for e in trade.final.events if e.kind == "fill" and e.qty), ZERO)


# --- entry-quality filters (decision-time data only) ----------------------------------------------------------------


def _window(data: LadderData, p: Point) -> list:
    return data.context(p.candle.opened_at, WINDOW - 1)


def strict_structure(data: LadderData, p: Point, params: dict) -> bool:
    evaluation, _ = evaluate_window(_window(data, p), p.entry_price, data.rules.min_room)
    if evaluation.signal is not p.signal:
        raise ExperimentError(f"re-evaluation of {p.candle.opened_at} disagrees with the replay")
    want = StructureState.HH_HL if p.signal is Signal.BUY else StructureState.LH_LL
    return evaluation.structure is want


def ema_retest(data: LadderData, p: Point, params: dict) -> bool:
    _, seq = phase_timeline(_window(data, p))
    want = Direction.BULLISH if p.signal is Signal.BUY else Direction.BEARISH
    return seq is not None and seq.direction is want and seq.e2 is not None


def efficiency_ratio(closes: Sequence[Decimal]) -> Decimal:
    moves = sum((abs(b - a) for a, b in zip(closes, closes[1:])), ZERO)
    return abs(closes[-1] - closes[0]) / moves if moves else ZERO


def not_range(data: LadderData, p: Point, params: dict) -> bool:
    """Keep the signal unless the market is a range: efficiency ratio of the last `length` changes below `below`."""
    length, below = int(params["length"]), Decimal(params["below"])
    closes = [c.close for c in _window(data, p)[-(length + 1):]]
    return len(closes) == length + 1 and efficiency_ratio(closes) >= below


FILTERS: dict[str, Callable[[LadderData, Point, dict], bool]] = {
    "strict_structure": strict_structure, "ema_retest": ema_retest, "not_range": not_range}
FILTER_PARAMS = {"strict_structure": (), "ema_retest": (), "not_range": ("length", "below")}


# --- experiments ----------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Experiment:
    id: str
    factor: str
    title: str
    overrides: tuple[tuple[str, str], ...] = ()  # rulebook field -> value (text, parsed by the rulebook)
    policy: str = FIXED
    tp2: str = CLOSE_ALL
    entry_filter: str = ""  # a FILTERS key
    filter_params: tuple[tuple[str, str], ...] = ()  # the filter's values, fixed in the plan

    def rules(self, base: RuleSet = V1) -> RuleSet:
        rs = base.with_values(**{k: parse_value(k, v) for k, v in self.overrides})
        errors = validate(rs)
        zero_ok = {f"{FIELD[k].label}: must be greater than 0" for k in ("e2_qty", "e3_qty") if getattr(rs, k) == 0}
        errors = [e for e in errors if e not in zero_ok]  # E2/E3 quantity 0 = not placed (experiment-only)
        if errors:
            raise ExperimentError(f"{self.id}: " + "; ".join(errors))
        if self.entry_filter and self.entry_filter not in FILTERS:
            raise ExperimentError(f"{self.id}: unknown filter {self.entry_filter!r}")
        if {k for k, _ in self.filter_params} != set(FILTER_PARAMS.get(self.entry_filter, ())):
            raise ExperimentError(f"{self.id}: filter {self.entry_filter!r} takes exactly "
                                  f"{FILTER_PARAMS.get(self.entry_filter, ())}")
        return rs

    def version(self) -> Version:
        """v1.0 itself when no rule value changes and no filter is added (policy / TP2 are run choices of v1.0);
        otherwise an in-memory experimental version that is never saved."""
        if not self.overrides and not self.entry_filter:
            return BUILTIN
        return Version(f"exp-{self.id}", self.rules(), None, f"experiment — {self.title}", BUILTIN.id, "experiment")

    def to_dict(self) -> dict:
        return {"id": self.id, "factor": self.factor, "title": self.title, "overrides": dict(self.overrides),
                "policy": self.policy, "tp2": self.tp2, "entry_filter": self.entry_filter,
                "filter_params": dict(self.filter_params)}

    @property
    def config_hash(self) -> str:
        body = {k: v for k, v in self.to_dict().items() if k not in ("id", "title", "factor")}
        body["rules"] = self.rules().hash
        return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]


def dataset_id(cache_dir: Path = BACKTEST_DIR) -> str:
    h = hashlib.sha256()
    for name in sorted(CACHE_FILES.values()):
        h.update((cache_dir / name).read_bytes())
    return h.hexdigest()[:12]


class DataPool:
    """Prepared data per Rule 5 room (the only rule the signal replay depends on), prepared once each."""

    def __init__(self, loader: Callable[[Version], LadderData] | None = None) -> None:
        self.loader = loader or (lambda version: prepare_cache(version=version))
        self._by_room: dict[Decimal, LadderData] = {}

    def get(self, rules: RuleSet) -> LadderData:
        room = rules.min_room
        if room not in self._by_room:
            version = BUILTIN if room == V1.min_room else Version(
                f"exp-room{room}", V1.with_values(min_room=room), None, "signal replay room", BUILTIN.id, "experiment")
            self._by_room[room] = self.loader(version)
        return self._by_room[room]


@dataclass
class ExperimentRun:
    experiment: Experiment
    period: Period
    result: LadderResult
    filtered: dict[str, int] = field(default_factory=dict)


def run(experiment: Experiment, pool: DataPool, period: Period, *, unseal: str | None = None) -> ExperimentRun:
    if period.sealed and unseal != f"finalist:{experiment.id}":
        raise SealedPeriod(f"{period.name} is sealed; it is evaluated once, for one finalist, with "
                           f"unseal='finalist:<id>'")
    version = experiment.version()
    base = pool.get(version.rules)
    keep = FILTERS.get(experiment.entry_filter)
    params = dict(experiment.filter_params)
    filtered = {"BUY": 0, "SELL": 0}
    points = []
    for p in base.points:
        if not period.holds(p.candle.opened_at):
            continue
        if keep and p.signal in (Signal.BUY, Signal.SELL) and not keep(base, p, params):
            filtered[p.signal.value] += 1
            p = replace(p, signal=Signal.WAIT)
        points.append(p)
    data = replace(base, points=points, version=version)
    result = run_points(data, LadderConfig(experiment.policy, experiment.tp2))
    return ExperimentRun(experiment, period, result, filtered)


# --- metrics --------------------------------------------------------------------------------------------------------


def wilson(k: int, n: int, z: float = 1.96) -> tuple[float, float]:
    if not n:
        return 0.0, 0.0
    p = k / n
    centre = (p + z * z / (2 * n)) / (1 + z * z / n)
    half = z * sqrt(p * (1 - p) / n + z * z / (4 * n * n)) / (1 + z * z / n)
    return max(0.0, centre - half), min(1.0, centre + half)


def bonferroni_z(tests: int, alpha: float = 0.05) -> float:
    return NormalDist().inv_cdf(1 - alpha / (2 * max(1, tests)))


@dataclass(frozen=True)
class CostMetrics:
    cost: str
    net: Decimal
    expectancy: Decimal | None
    per_lot: Decimal | None  # net point-lots per lot filled = net price points per lot
    win_rate: float | None  # net > 0
    profit_factor: Decimal | None
    max_drawdown: Decimal
    losing_streak: int
    avg_win: Decimal | None
    avg_loss: Decimal | None


def _cost_metrics(trades: list[LadderTrade], cost: CostModel) -> CostMetrics:
    ordered = sorted(trades, key=lambda t: (t.exit_at, t.signal_open))
    nets = [t.final.realized - cost.cost(t) for t in ordered]
    lots = sum((filled_lots(t) for t in ordered), ZERO)
    wins = [x for x in nets if x > 0]
    losses = [x for x in nets if x <= 0]
    cum = peak = dd = ZERO
    streak = worst = 0
    for x in nets:
        cum += x
        peak = max(peak, cum)
        dd = min(dd, cum - peak)
        streak = streak + 1 if x <= 0 else 0
        worst = max(worst, streak)
    gain, loss = sum(wins, ZERO), -sum(losses, ZERO)
    n = len(nets)
    return CostMetrics(cost.name, sum(nets, ZERO), sum(nets, ZERO) / n if n else None,
                       sum(nets, ZERO) / lots if lots else None, len(wins) / n if n else None,
                       gain / loss if loss else None, dd, worst, gain / len(wins) if wins else None,
                       -loss / len(losses) if losses else None)


@dataclass(frozen=True)
class SideMetrics:
    side: str
    closed: int
    wins: int
    gross: Decimal
    net: Decimal  # primary cost


@dataclass(frozen=True)
class Metrics:
    experiment: str
    config_hash: str
    rule_hash: str
    period: str
    signals: int
    filtered: int
    skipped_open: int
    refused: int
    trades: int
    closed: int
    incomplete: int
    still_open: int
    wins: int  # gross realized > 0
    win_rate: float | None
    ci95: tuple[float, float]
    ci_adjusted: tuple[float, float]
    gross: Decimal
    costs: tuple[CostMetrics, ...]
    sides: tuple[SideMetrics, ...]
    milestones: dict
    subperiods: tuple[tuple[str, int, float | None, Decimal | None], ...]  # name, closed, win rate, net expectancy
    ambiguous_trades: int = 0  # trades with a 1-minute candle whose intrabar order is unknown (adverse-first applied)
    ambiguous_minutes: int = 0
    gap_fills: int = 0  # stops filled at a 1-minute open beyond the stop

    def cost(self, name: str) -> CostMetrics:
        return next(c for c in self.costs if c.cost == name)


MILESTONE_KEYS = ("t1", "m1", "t2", "m2", "t3", "m3", "never", "m1_stop1", "m1_init", "m2_stop2", "m3_close",
                  "m3_trail", "m3_stop")


def metrics(er: ExperimentRun, costs: Sequence[CostModel], subperiods: Sequence[Period] = (), tests: int = 1,
            primary: str | None = None) -> Metrics:
    r = er.result
    closed = [t for t in r.trades if t.end == END_CLOSED]
    wins = sum(1 for t in closed if t.final.realized > 0)
    n = len(closed)
    primary_cost = next((c for c in costs if c.name == primary), costs[-1])
    rows = {row.key: row.count for row in next(s for s in J.journey_report(r).sides if s.side == J.ALL).rows}
    sides = []
    for side in ("BUY", "SELL"):
        mine = [t for t in closed if t.side == side]
        sides.append(SideMetrics(side, len(mine), sum(1 for t in mine if t.final.realized > 0),
                                 sum((t.final.realized for t in mine), ZERO),
                                 sum((t.final.realized - primary_cost.cost(t) for t in mine), ZERO)))
    subs = []
    for sp in subperiods:
        mine = [t for t in closed if sp.holds(t.signal_open)]
        net = [t.final.realized - primary_cost.cost(t) for t in mine]
        subs.append((sp.name, len(mine), sum(1 for t in mine if t.final.realized > 0) / len(mine) if mine else None,
                     sum(net, ZERO) / len(net) if net else None))
    return Metrics(
        er.experiment.id, er.experiment.config_hash, r.data.rules.hash, er.period.label, sum(r.signals.values()),
        sum(er.filtered.values()), sum(r.skipped_open.values()), sum(r.refused.values()), len(r.trades), n,
        sum(1 for t in r.trades if t.end == END_INCOMPLETE),
        sum(1 for t in r.trades if t.end not in (END_CLOSED, END_INCOMPLETE)), wins, wins / n if n else None,
        wilson(wins, n), wilson(wins, n, bonferroni_z(tests)), sum((t.final.realized for t in closed), ZERO),
        tuple(_cost_metrics(closed, c) for c in costs), tuple(sides), {k: rows.get(k, 0) for k in MILESTONE_KEYS},
        tuple(subs), sum(1 for t in r.trades if t.final.ambiguous), sum(t.final.ambiguous for t in r.trades),
        sum(1 for t in r.trades if t.gap_fill))


def promising(m: Metrics, base: Metrics, cost: str, *, min_closed: int = 100,
              max_dd_ratio: Decimal = Decimal("1.25")) -> tuple[bool, str]:
    """The promotion rule fixed in docs/AiBot/STRATEGY_EXPERIMENTS.md, with the reason."""
    if m.experiment == base.experiment:
        return False, "baseline"
    c, b = m.cost(cost), base.cost(cost)
    if m.closed < min_closed:
        return False, f"too few closed trades ({m.closed} < {min_closed})"
    if c.per_lot is None or b.per_lot is None or c.per_lot <= b.per_lot:
        return False, "net points per lot not better than the baseline"
    if c.max_drawdown < b.max_drawdown * max_dd_ratio:
        return False, f"drawdown worse than {max_dd_ratio} × the baseline"
    return True, "promising"


SNAPSHOT_FORMAT = "xau-experiment-config"  # deliberately not the rulebook's format: never importable or activatable


def write_snapshot(experiment: Experiment, folder: Path) -> Path:
    """The experiment's full configuration and rule values, verified after writing. Not a rulebook file: the rulebook
    importer refuses it, so an experimental rule set cannot become a saved or active version by accident."""
    rules = experiment.rules()
    doc = {"format": SNAPSHOT_FORMAT, "note": "Research experiment — not a rulebook version; it cannot be imported "
           "or activated.", "parent": BUILTIN.id, "experiment": experiment.to_dict(),
           "config_hash": experiment.config_hash, "rule_hash": rules.hash, "rules": rules.to_dict()}
    path = folder / f"experiment_{experiment.id}.json"
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(doc, indent=2, ensure_ascii=False), encoding="utf-8")
    back = json.loads(path.read_text(encoding="utf-8"))
    if back["rules"] != rules.to_dict() or back["config_hash"] != experiment.config_hash:
        raise ExperimentError(f"{path.name} does not match {experiment.id}")
    return path


def record(path: Path, entry: dict) -> None:
    """Append one attempted run (successful or not) to the registry — never rewritten."""
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a", encoding="utf-8") as f:
        f.write(json.dumps(entry, sort_keys=True, default=str) + "\n")
