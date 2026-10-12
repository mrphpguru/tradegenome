"""Experiment plan v2 — Batch 2 (structural-stop focus) and its promotion criteria. Fixed before Batch 2 ran; the
Batch 1 plan (`experiment_plan.py`, hash 8c59eba8b6d7) is not edited. Periods, the dataset and the cost models are
Batch 1's own objects, reused unchanged. See docs/AiBot/STRATEGY_EXPERIMENTS.md, "Plan v2".
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import asdict, dataclass
from decimal import Decimal as D

from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest.experiment import Experiment
from bots.xau_screenshot.backtest.ladder import STRUCTURAL, TRAIL

PLAN_VERSION = 2
BATCH_1_PLAN = "8c59eba8b6d7"
BATCH_1_RUN = "batch1_20261011_215557"  # the Batch 1 screening report referenced (never regenerated)
DATASET = P1.DATASET
DEVELOPMENT, VALIDATION, HOLDOUT, DEV_THIRDS = P1.DEVELOPMENT, P1.VALIDATION, P1.HOLDOUT, P1.DEV_THIRDS
COSTS, GROSS, COST_A, COST_B = P1.COSTS, P1.GROSS, P1.COST_A, P1.COST_B
CONSERVATIVE = COST_B.name


@dataclass(frozen=True)
class Criteria:
    """Every promotion criterion, with its value. Justifications: STRATEGY_EXPERIMENTS.md, "Plan v2"."""

    min_closed: int = 200  # development closed trades
    min_closed_per_third: int = 50
    min_positive_thirds: int = 2  # of 3, positive gross expectancy per trade
    conservative_cost: str = CONSERVATIVE  # net expectancy per trade must be > 0 under this model
    min_gain_per_lot: str = "0.50"  # gross price points per lot over the structural control
    min_gain_z: str = "1.96"  # the gain per trade, in standard errors (independent-sample, conservative)
    max_losing_streak: int = 10  # under the conservative cost
    min_recovery: str = "1.0"  # conservative net P&L / |conservative max drawdown|
    expectancy_z: str = "1.96"  # lower bound of gross expectancy per trade must be > 0
    trim_share: str = "0.01"  # gross P&L must stay > 0 without the best 1% of trades …
    trim_min: int = 5  # … and at least the best 5
    max_month_share: str = "0.50"  # no calendar month above half of the total gross P&L


CRITERIA = Criteria()
CONTROL_ID = "s_control"

_S = {"policy": STRUCTURAL}
CONTROL = Experiment(CONTROL_ID, "A · control", "Structural stop, canonical +5/+10/+15 (= Batch 1 structural)", **_S)
EMA = Experiment("s_ema", "B · EMA", "Structural + EMA retest or continuation", entry_filter="ema_retest", **_S)
TARGETS = (
    Experiment("s_tight", "C · targets", "Structural + milestones +4 / +8 / +12",
               (("m1_points", "4.00"), ("m2_points", "8.00"), ("m3_points", "12.00")), **_S),
    Experiment("s_wide", "C · targets", "Structural + milestones +6 / +12 / +18",
               (("m1_points", "6.00"), ("m2_points", "12.00"), ("m3_points", "18.00")), **_S),
    Experiment("s_book_heavy", "C · booking", "Structural + book 50% at +5, 25% at TP1",
               (("m1_book_pct", "50"), ("m2_book_pct", "25")), **_S),
    Experiment("s_m1_be", "C · stop move", "Structural + stop to the reference entry (0.00) after +5",
               (("m1_stop", "0.00"),), **_S),
    Experiment("s_trail", "C · exit", "Structural + Trail at TP2", policy=STRUCTURAL, tp2=TRAIL),
)
BATCH_2 = (CONTROL, EMA, *TARGETS)  # D (s_ema_best) is decided by the rule in combined(), then run


def combined(target: Experiment) -> Experiment:
    """D: structural + EMA retest + the chosen target configuration (its exact values, nothing else)."""
    return Experiment(f"s_ema_{target.id[2:]}", "D · combined", f"Structural + EMA retest + {target.title[13:]}",
                      target.overrides, STRUCTURAL, target.tp2, "ema_retest")


def plan_hash() -> str:
    body = {"version": PLAN_VERSION, "batch_1_plan": BATCH_1_PLAN, "dataset": DATASET,
            "periods": [(p.name, str(p.start), str(p.end), p.sealed) for p in (DEVELOPMENT, VALIDATION, HOLDOUT)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "criteria": asdict(CRITERIA),
            "experiments": [e.to_dict() for e in BATCH_2], "d_rule": "best C by gross per lot, gain >= min_gain_per_lot"}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]


assert D(CRITERIA.min_gain_per_lot) > 0 and CRITERIA.conservative_cost in {c.name for c in COSTS}
