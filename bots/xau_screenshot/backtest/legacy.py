"""LEGACY — the retired Phase 1 pip strategy (rule set "v0 · legacy pip strategy"). Not the current rules.

Kept only so the stored Phase 1 reports stay reproducible and readable: one 100% position, 1 pip = 0.01, a −100 pip
(1.00) stop, +5 / +15 pip (0.05 / 0.15) bookings and a 1-minute EMA5 exit, with signals replayed under the old
100-pip (1.00) room. The current, canonical rules are the rulebook (`rulebook/`, price points) and the ladder engine.
Nothing outside the legacy Phase 1 Backtest may import these values.
"""
from __future__ import annotations

from decimal import Decimal

LEGACY_ID = "v0 · legacy pip strategy"
LEGACY_PIP = Decimal("0.01")  # the retired pip definition (world XAUUSD convention is 0.10)
LEGACY_MIN_ROOM = Decimal("1.00")  # 100 legacy pips
LEGACY_LABEL = ("LEGACY Phase 1 pip strategy (v0) — not the current rules. 1 pip = 0.01 here, so its −100 pip stop "
                "is 1.00 and its +5/+15 pip targets are 0.05/0.15. Current rules: the Trading Rulebook (price points) "
                "and the Ladder Backtest.")
