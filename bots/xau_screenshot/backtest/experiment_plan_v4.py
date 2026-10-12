"""Experiment plan v4 — the combined RRR candidate (owner request 2026-10-12): E1 only (no averaging down) + EMA5
retest entry + structural stop + Trail after TP2, with one ablation per component so each one's contribution is
visible. Fixed before running; plans v1 (8c59eba8b6d7), v2 (f008ac0d0e7b) and v3 (6607dcc6f8a1) are not edited.
Development period only. See docs/AiBot/STRATEGY_EXPERIMENTS.md, "Plan v4".

Promotion criteria: plan v2's seven criteria with their values unchanged, against plan v2's structural control, except
the conservative cost, fixed here before running: the confirmed 0.01% fee + 0.10 points per lot per fill of assumed
slippage (plan v3's model). Plan v2's original 0.05% + 0.25 model is still reported.
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import asdict, replace

from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest import experiment_plan_v3 as P3
from bots.xau_screenshot.backtest.experiment import Experiment
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, STRUCTURAL, TRAIL

PLAN_VERSION = 4
BATCH_1_PLAN, BATCH_2_PLAN, PLAN_3 = P3.BATCH_1_PLAN, P3.BATCH_2_PLAN, "6607dcc6f8a1"
PLAN_3_RUN = "plan3_20261011_232951"
DATASET = P1.DATASET
DEVELOPMENT, VALIDATION, HOLDOUT, DEV_THIRDS = P1.DEVELOPMENT, P1.VALIDATION, P1.HOLDOUT, P1.DEV_THIRDS

CONSERVATIVE = P3.SLIPPAGE[1]  # 0.01% + slip 0.10
COSTS = (*P3.COSTS, P1.COST_B)
PRIMARY = P3.PRIMARY
CRITERIA = replace(P2.CRITERIA, conservative_cost=CONSERVATIVE.name)
CONTROL = P2.CONTROL  # structural stop, canonical +5/+10/+15 — the plan v2 control, re-run and compared

_E1 = (("e2_qty", "0"), ("e3_qty", "0"))
CANDIDATE = Experiment("c_combo", "candidate", "E1 only + EMA5 retest + structural stop + Trail after TP2",
                       _E1, STRUCTURAL, TRAIL, "ema_retest")
ABLATIONS = (
    Experiment("c_ladder", "ablation", "c_combo with E2/E3 averaging restored", (), STRUCTURAL, TRAIL, "ema_retest"),
    Experiment("c_no_ema", "ablation", "c_combo without the EMA5 retest filter", _E1, STRUCTURAL, TRAIL),
    Experiment("c_no_trail", "ablation", "c_combo with Close All at TP2 instead of Trail", _E1, STRUCTURAL, CLOSE_ALL,
               "ema_retest"),
)
PLAN_4 = (CANDIDATE, *ABLATIONS)


def plan_hash() -> str:
    body = {"version": PLAN_VERSION, "prior": [BATCH_1_PLAN, BATCH_2_PLAN, PLAN_3], "dataset": DATASET,
            "periods": [(p.name, str(p.start), str(p.end), p.sealed) for p in (DEVELOPMENT, VALIDATION, HOLDOUT)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "criteria": asdict(CRITERIA),
            "control": CONTROL.to_dict(), "experiments": [e.to_dict() for e in PLAN_4]}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]
