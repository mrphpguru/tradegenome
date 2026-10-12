"""The frozen experiment plan (docs/AiBot/STRATEGY_EXPERIMENTS.md): periods, assumed costs and Batch 1. Fixed before
any experiment ran; a change here is a new plan, recorded in the registry with its own hash."""
from __future__ import annotations

import hashlib
import json
from datetime import datetime
from decimal import Decimal as D

from bots.xau_screenshot.backtest.experiment import CostModel, Experiment, Period
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, STRUCTURAL, TRAIL
from bots.xau_screenshot.config import CHART_TZ


def _at(text: str) -> datetime:
    return datetime.fromisoformat(text).replace(tzinfo=CHART_TZ)


DATASET = "fc03190649f0"  # the backtest cache the plan was frozen on (experiment.dataset_id)
DEVELOPMENT = Period("development", None, _at("2026-06-24"))
VALIDATION = Period("validation", _at("2026-06-24"), _at("2026-08-17"))
HOLDOUT = Period("holdout", _at("2026-08-17"), None, sealed=True)
FULL = Period("full", None, None)  # the already-viewed Phase 0 baseline only
DEV_THIRDS = (Period("dev 1/3", None, _at("2026-03-08")), Period("dev 2/3", _at("2026-03-08"), _at("2026-04-30")),
              Period("dev 3/3", _at("2026-04-30"), _at("2026-06-24")))

GROSS = CostModel("gross", D("0"), D("0"))
COST_A = CostModel("cost A", D("0.02"), D("0.10"))
COST_B = CostModel("cost B", D("0.05"), D("0.25"))
COSTS = (GROSS, COST_A, COST_B)
PRIMARY = COST_A.name

BASE = Experiment("base", "—", "v1.0 unchanged")
BATCH_1 = (
    BASE,
    Experiment("room15", "A · room", "Rule 5 room 15.00", (("min_room", "15.00"),)),
    Experiment("room20", "A · room", "Rule 5 room 20.00", (("min_room", "20.00"),)),
    Experiment("struct_strict", "A · structure", "HH/HL or LH/LL only (no transition)", entry_filter="strict_structure"),
    Experiment("ema_retest", "A · EMA", "EMA retest or continuation reached", entry_filter="ema_retest"),
    Experiment("range_filter", "A · range", "skip range markets (ER(20) < 0.30)", entry_filter="not_range",
               filter_params=(("length", "20"), ("below", "0.30"))),
    Experiment("e1_only", "B · exposure", "E1 only (0.30)", (("e2_qty", "0"), ("e3_qty", "0"))),
    Experiment("ladder_half", "B · exposure", "E1 0.30 · E2 0.15 · E3 0.15", (("e2_qty", "0.15"), ("e3_qty", "0.15"))),
    Experiment("stop8", "C · stop", "Fixed 8.00", (("initial_stop", "8.00"),)),
    Experiment("stop12", "C · stop", "Fixed 12.00", (("initial_stop", "12.00"),)),
    Experiment("structural", "C · stop", "Structural stop policy", policy=STRUCTURAL),
    Experiment("targets_tight", "D · targets", "+4 / +8 / +12",
               (("m1_points", "4.00"), ("m2_points", "8.00"), ("m3_points", "12.00"))),
    Experiment("targets_wide", "D · targets", "+6 / +12 / +18",
               (("m1_points", "6.00"), ("m2_points", "12.00"), ("m3_points", "18.00"))),
    Experiment("book_heavy", "D · booking", "book 50% at +5, 25% at TP1",
               (("m1_book_pct", "50"), ("m2_book_pct", "25"))),
    Experiment("trail", "D · TP2", "Trail at TP2", tp2=TRAIL),
)
assert all(e.policy in (FIXED, STRUCTURAL) and e.tp2 in (CLOSE_ALL, TRAIL) for e in BATCH_1)


def plan_hash(batch=BATCH_1) -> str:
    body = {"periods": [(p.name, str(p.start), str(p.end), p.sealed) for p in (DEVELOPMENT, VALIDATION, HOLDOUT)],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS],
            "experiments": [e.to_dict() for e in batch]}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]
