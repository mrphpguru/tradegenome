"""Experiment plan v3 — (1) every Batch 1 and Batch 2 configuration recalculated with the confirmed 0.01% fee, and
(2) a controlled exit-management batch on v1.0's entries. Fixed before running; plans v1 (8c59eba8b6d7) and v2
(f008ac0d0e7b) are not edited. See docs/AiBot/STRATEGY_EXPERIMENTS.md, "Plan v3".

Fee facts (2026-10-11): the trader confirmed a 0.01% transaction fee. CoinDCX's public instrument record for
B-XAU_USDT lists maker_fee = taker_fee = 0.0118 (percent) — consistent with 0.01% plus 18% GST on the fee (an
interpretation, not confirmed), so it is reported as a second fee model. Slippage is not confirmed: sensitivity only.
"""
from __future__ import annotations

import hashlib
import json
from decimal import Decimal as D

from bots.xau_screenshot.backtest import experiment_plan as P1
from bots.xau_screenshot.backtest import experiment_plan_v2 as P2
from bots.xau_screenshot.backtest.experiment import CostModel, Experiment
from bots.xau_screenshot.backtest.ladder import TRAIL

PLAN_VERSION = 3
BATCH_1_PLAN, BATCH_2_PLAN = "8c59eba8b6d7", "f008ac0d0e7b"
BATCH_1_RUN, BATCH_2_RUN = P2.BATCH_1_RUN, "batch2_20261011_225710"
DATASET = P1.DATASET
DEVELOPMENT, VALIDATION, HOLDOUT, DEV_THIRDS = P1.DEVELOPMENT, P1.VALIDATION, P1.HOLDOUT, P1.DEV_THIRDS

GROSS = P1.GROSS
FEE = CostModel("fee 0.01%", D("0.01"), D("0"))  # confirmed by the trader: the primary net figure
FEE_LISTED = CostModel("fee 0.0118%", D("0.0118"), D("0"))  # CoinDCX instrument API maker/taker fee
SLIPPAGE = tuple(CostModel(f"0.01% + slip {s}", D("0.01"), D(s)) for s in ("0.05", "0.10", "0.25"))  # assumed only
COSTS = (GROSS, FEE, FEE_LISTED, *SLIPPAGE)
PRIMARY = FEE.name

# Phase 2: identical entries and data (v1.0 signals, Fixed 10.00 initial stop); only the exit rules below change.
# Semantics are the engine's: milestones from the frozen weighted-average filled entry; bookings are % of the original
# filled quantity rounded down to the lot step; after +m1 the stop moves to reference + m1_stop, after TP1 to
# reference + m2_stop, never loosening (D1); at TP2 Close All exits the rest, Trail keeps it until a completed
# 15-minute close across EMA5 against the trade or the active stop.
EXIT_BASE = Experiment("x_base", "exit · control", "v1.0: +5 books 30% (stop −5) · +10 books 30% (stop +5) · +15 close")
EXITS = (
    EXIT_BASE,
    Experiment("x_be5", "exit · stop", "stop moved to the entry (0.00) after +5.00; bookings unchanged",
               (("m1_stop", "0.00"),)),
    Experiment("x_book5_be", "exit · booking", "+5 books 50% with the stop to the entry (0.00); +10 books 25% (stop "
               "+5); +15 closes the last 25%", (("m1_book_pct", "50"), ("m1_stop", "0.00"), ("m2_book_pct", "25"))),
    Experiment("x_book10", "exit · booking", "+10 books 50% instead of 30%; +15 closes the last 20%",
               (("m2_book_pct", "50"),)),
    Experiment("x_runner_trail", "exit · runner", "bookings at +5 and +10 unchanged; the last 40% runs past +15 until "
               "a completed 15-minute close across EMA5 or the +5 stop (Trail)", tp2=TRAIL),
)
# A runner that exits on a completed-candle EMA5 cross BEFORE +15.00 cannot be expressed: the canonical engine checks
# EMA5 only while trailing after TP2. It is registered as not run instead of adding a second exit engine.
NOT_EXPRESSIBLE = {"x_runner_ema_pre15": "runner exits at +15.00 or earlier on a completed 15-minute close across "
                                         "EMA5 — the engine's EMA5 exit exists only after TP2 (Trail)"}


def recost_configs() -> tuple[tuple[str, Experiment], ...]:
    """Every configuration Batch 1 and Batch 2 ran, exactly as defined there (Batch 2's D was not run)."""
    return (*((f"batch1:{e.id}", e) for e in P1.BATCH_1), *((f"batch2:{e.id}", e) for e in P2.BATCH_2))


def plan_hash() -> str:
    body = {"version": PLAN_VERSION, "plans": [BATCH_1_PLAN, BATCH_2_PLAN], "dataset": DATASET,
            "period": [str(DEVELOPMENT.start), str(DEVELOPMENT.end)],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "primary": PRIMARY,
            "exits": [e.to_dict() for e in EXITS], "not_expressible": NOT_EXPRESSIBLE,
            "recost": [k for k, _ in recost_configs()]}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]
