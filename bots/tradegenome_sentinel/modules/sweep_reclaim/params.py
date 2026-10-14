"""`sweep_reclaim` sr-0.1 parameters (13_MODULE_SWEEP_RECLAIM_SR_0_1.md §10.1), hashed into `params_hash`.

Every value is inherited from lq-0.1 / lq-0.2 unchanged (tag F). The only price values are SR-14's 0.20 floor and
the lq-0.1 P4 floor used by the recorded POI confluence count; 10.00 and 1.5 belong to the risk policy.
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import ParamSpec

SCHEMA = (
    ParamSpec("confluence_window_minutes", "minutes", 60, "F"),  # SR-3
    ParamSpec("context_lifetime_minutes", "minutes", 240, "F"),  # SR-4 (open-market minutes from context start)
    ParamSpec("stage3_window", "bars", 8, "F"),  # SR-5 (session 15M entries)
    ParamSpec("stage4_window", "bars", 12, "F"),  # SR-8 (session 5M entries after the stage-3 pass)
    ParamSpec("trigger_timeout", "bars", 10, "F"),  # SR-13 (session 3M entries after the 5M break)
    ParamSpec("stop_buffer_atr", "atr", Decimal("0.10"), "F"),  # SR-14, × ATR(5M)
    ParamSpec("stop_buffer_floor", "price", Decimal("0.20"), "F"),  # SR-14
    ParamSpec("poi_level_tolerance_atr", "atr", Decimal("0.10"), "F"),  # lq-0.1 §1.8 confluence "within T" (P4)
    ParamSpec("poi_level_tolerance_floor", "price", Decimal("0.20"), "F"),  # lq-0.1 P4
)

# lq-0.2 §3.3 requirements: timeframe → (entries closed by L, code); the HTF fact sets need 137 entries closed by t
LTF_REQUIREMENTS = {"3M": (16, "ATR_WARMUP_3M"), "5M": (16, "ATR_WARMUP_5M"), "15M": (50, "EMA_WARMUP_15M")}
HTF_COMPLETE_BARS = 137
