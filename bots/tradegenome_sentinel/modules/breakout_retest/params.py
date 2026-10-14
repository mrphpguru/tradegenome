"""`breakout_retest` bo-0.1 parameters (14_MODULE_BREAKOUT_RETEST_BO_0_1.md §10.1), hashed into `params_hash`.

The approved values of O-B1, O-B3, O-B4 and O-B6. The only price values are BO-3's tolerance and BO-8's 0.20 floor;
10.00 and 1.5 belong to the risk policy.
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import ParamSpec

SCHEMA = (
    ParamSpec("retest_tolerance", "price", Decimal("0.00"), "D"),  # BO-3 (O-B1)
    ParamSpec("hold_window", "bars", 10, "D"),  # BO-6 (O-B3): session 3M entries from the retest's 3M bucket
    ParamSpec("lifetime_minutes", "minutes", 240, "D"),  # BO-7 (O-B4): open-market minutes from the take
    ParamSpec("stop_buffer_atr", "atr", Decimal("0.10"), "D"),  # BO-8, × ATR(5M)
    ParamSpec("stop_buffer_floor", "price", Decimal("0.20"), "D"),  # BO-8
)

# lq-0.2 §3.3 requirements (§3.3 of the spec): timeframe → (entries closed by L, code)
LTF_REQUIREMENTS = {"5M": (16, "ATR_WARMUP_5M"), "15M": (16, "ATR_WARMUP_15M")}
HTF_COMPLETE_BARS = 137
