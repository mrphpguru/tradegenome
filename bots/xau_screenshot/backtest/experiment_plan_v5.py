"""Experiment plan v5 — exit changes on plan v4's best gross configuration `c_ladder` (EMA5 retest + structural stop +
Trail, E1/E2/E3 ladder), one change each (owner request 2026-10-12). Fixed before running; plans v1–v4 are not
edited. Development period only. See docs/AiBot/STRATEGY_EXPERIMENTS.md, "Plan v5".

The hypotheses come from c_ladder's exit breakdown, not from session / side / weekday slices (those were not used):
Trail EMA5 exits average +15.8 gross per lot, so book less at +5 (`d_runner`); trades stopped after +5 average −2.9,
so cap that loss at the +5 booking (`d_net_be`, stop = reference − 5.00 × 30 / 70 = −2.14). Criteria and costs are
plan v4's, unchanged; c_ladder is re-run and must equal its stored plan v4 gross.
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import asdict, replace

from bots.xau_screenshot.backtest import experiment_plan_v4 as P4

PLAN_VERSION = 5
PLAN_4, PLAN_4_RUN = "289e22428735", "plan4_20261012_092445"
DATASET = P4.DATASET
DEVELOPMENT, VALIDATION, HOLDOUT, DEV_THIRDS = P4.DEVELOPMENT, P4.VALIDATION, P4.HOLDOUT, P4.DEV_THIRDS
COSTS, PRIMARY, CONSERVATIVE, CRITERIA, CONTROL = P4.COSTS, P4.PRIMARY, P4.CONSERVATIVE, P4.CRITERIA, P4.CONTROL
BASE = P4.ABLATIONS[0]  # c_ladder
assert BASE.id == "c_ladder"

_RUNNER = (("m1_book_pct", "15"),)
_NET_BE = (("m1_stop", "-2.14"),)
PLAN_5 = (
    replace(BASE, id="d_runner", factor="exit · booking", title="c_ladder, +5 books 15% instead of 30%",
            overrides=_RUNNER),
    replace(BASE, id="d_net_be", factor="exit · stop", title="c_ladder, stop after +5 = reference − 2.14",
            overrides=_NET_BE),
    replace(BASE, id="d_both", factor="exit · both", title="c_ladder, +5 books 15% and stop after +5 = reference "
            "− 2.14", overrides=_RUNNER + _NET_BE),
)


def plan_hash() -> str:
    body = {"version": PLAN_VERSION, "prior": PLAN_4, "dataset": DATASET,
            "periods": [(p.name, str(p.start), str(p.end), p.sealed) for p in (DEVELOPMENT, VALIDATION, HOLDOUT)],
            "thirds": [(p.name, str(p.start), str(p.end)) for p in DEV_THIRDS],
            "costs": [(c.name, str(c.fee_pct), str(c.slippage)) for c in COSTS], "criteria": asdict(CRITERIA),
            "control": CONTROL.to_dict(), "base": BASE.to_dict(), "experiments": [e.to_dict() for e in PLAN_5]}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]
