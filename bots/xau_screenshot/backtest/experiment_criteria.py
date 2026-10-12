"""Plan v2 promotion criteria, evaluated on one experiment run against the structural-stop control. Pure: reads the
runs' closed trades (the engine's realized P&L) and the explicit cost overlay; nothing is simulated here."""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
from math import sqrt

from bots.xau_screenshot.backtest.experiment import CostModel, ExperimentRun, Period, filled_lots
from bots.xau_screenshot.backtest.ladder_backtest import END_CLOSED

ZERO = Decimal(0)


@dataclass(frozen=True)
class Check:
    number: int
    name: str
    passed: bool
    detail: str


@dataclass(frozen=True)
class Assessment:
    experiment: str
    checks: tuple[Check, ...]

    @property
    def promoted(self) -> bool:
        return all(c.passed for c in self.checks)

    @property
    def failed(self) -> tuple[Check, ...]:
        return tuple(c for c in self.checks if not c.passed)


def closed_trades(er: ExperimentRun) -> list:
    return sorted((t for t in er.result.trades if t.end == END_CLOSED), key=lambda t: (t.exit_at, t.signal_open))


def mean_sd(values: list[Decimal]) -> tuple[float, float]:
    n = len(values)
    if not n:
        return 0.0, 0.0
    m = float(sum(values, ZERO)) / n
    var = sum((float(v) - m) ** 2 for v in values) / (n - 1) if n > 1 else 0.0
    return m, sqrt(var)


def per_lot(trades: list, cost: CostModel | None = None) -> float | None:
    lots = sum((filled_lots(t) for t in trades), ZERO)
    if not lots:
        return None
    total = sum((t.final.realized - (cost.cost(t) if cost else ZERO) for t in trades), ZERO)
    return float(total / lots)


def drawdown_streak(nets: list[Decimal]) -> tuple[Decimal, int]:
    cum = peak = dd = ZERO
    streak = worst = 0
    for x in nets:
        cum += x
        peak = max(peak, cum)
        dd = min(dd, cum - peak)
        streak = streak + 1 if x <= 0 else 0
        worst = max(worst, streak)
    return dd, worst


def assess(er: ExperimentRun, control: ExperimentRun, thirds: tuple[Period, ...], costs: tuple[CostModel, ...],
           c) -> Assessment:
    trades = closed_trades(er)
    gross = [t.final.realized for t in trades]
    n = len(gross)
    total = sum(gross, ZERO)
    conservative = next(m for m in costs if m.name == c.conservative_cost)
    checks = []

    # 6 (counts first: every later statistic needs enough trades)
    per_third = [[t for t in trades if p.holds(t.signal_open)] for p in thirds]
    counts = [len(x) for x in per_third]
    m, sd = mean_sd(gross)
    lower = m - float(c.expectancy_z) * sd / sqrt(n) if n > 1 else float("-inf")
    ok6 = n >= c.min_closed and min(counts) >= c.min_closed_per_third and lower > 0
    checks.append(Check(6, "trade count and statistical uncertainty", ok6,
                        f"{n} closed (need ≥ {c.min_closed}); per third {counts} (need ≥ {c.min_closed_per_third} "
                        f"each); gross expectancy {m:+.3f} per trade, lower bound (z {c.expectancy_z}) {lower:+.3f} "
                        "(need > 0)"))
    # 1
    third_means = [mean_sd([t.final.realized for t in x])[0] if x else None for x in per_third]
    positive = sum(1 for x in third_means if x is not None and x > 0)
    checks.append(Check(1, "positive gross expectancy in subperiods", positive >= c.min_positive_thirds,
                        f"{positive} of 3 positive ({', '.join('n/a' if x is None else f'{x:+.3f}' for x in third_means)}"
                        f"; need ≥ {c.min_positive_thirds})"))
    # 2
    checks.append(Check(2, "positive aggregate gross expectancy", n > 0 and total > 0,
                        f"gross {total:+.2f} point-lots over {n} trades ({m:+.3f} per trade)"))
    # 3
    nets = [t.final.realized - conservative.cost(t) for t in trades]
    net_mean = float(sum(nets, ZERO)) / n if n else 0.0
    checks.append(Check(3, f"positive net expectancy ({conservative.name}, conservative)", n > 0 and net_mean > 0,
                        f"net {net_mean:+.3f} per trade under {conservative.name} (fee {conservative.fee_pct}% + "
                        f"{conservative.slippage} points per lot per fill)"))
    # 4
    base = closed_trades(control)
    gain_lot = (per_lot(trades) or 0.0) - (per_lot(base) or 0.0)
    bm, bsd = mean_sd([t.final.realized for t in base])
    se = sqrt(sd * sd / n + bsd * bsd / len(base)) if n and base else float("inf")
    z = (m - bm) / se if se else 0.0
    if er.experiment.id == control.experiment.id:
        checks.append(Check(4, "meaningful gross improvement over the structural control", False, "this is the control"))
    else:
        checks.append(Check(4, "meaningful gross improvement over the structural control",
                            gain_lot >= float(c.min_gain_per_lot) and z >= float(c.min_gain_z),
                            f"{gain_lot:+.3f} points per lot (need ≥ +{c.min_gain_per_lot}); per trade "
                            f"{m - bm:+.3f}, z {z:+.2f} (need ≥ {c.min_gain_z})"))
    # 5
    dd, streak = drawdown_streak(nets)
    net_total = sum(nets, ZERO)
    recovery = float(net_total / -dd) if dd < 0 else (float("inf") if net_total > 0 else 0.0)
    checks.append(Check(5, "risk limits (conservative cost)", streak <= c.max_losing_streak
                        and recovery >= float(c.min_recovery),
                        f"losing streak {streak} (limit {c.max_losing_streak}); net {net_total:+.2f} / max drawdown "
                        f"{dd:+.2f} = recovery {recovery:.2f} (need ≥ {c.min_recovery})"))
    # 7
    k = max(c.trim_min, int(n * float(c.trim_share)))
    trimmed = total - sum(sorted(gross, reverse=True)[:k], ZERO)
    months: dict[str, Decimal] = {}
    for t in trades:
        key = f"{t.signal_open:%Y-%m}"
        months[key] = months.get(key, ZERO) + t.final.realized
    top_month, top_value = max(months.items(), key=lambda kv: kv[1]) if months else ("n/a", ZERO)
    share = float(top_value / total) if total > 0 else float("inf")
    checks.append(Check(7, "no dependence on outliers or one month", trimmed > 0 and share <= float(c.max_month_share),
                        f"gross without the best {k} trades {trimmed:+.2f} (need > 0); best month {top_month} "
                        f"{top_value:+.2f} = {'n/a' if total <= 0 else f'{share:.0%}'} of the total (limit "
                        f"{float(c.max_month_share):.0%})"))
    return Assessment(er.experiment.id, tuple(sorted(checks, key=lambda x: x.number)))
