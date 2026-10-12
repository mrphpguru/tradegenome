"""Rulebook v1.0 — the canonical default (approved 2026-10-11, Trading Rulebook and Bot Settings Dashboard).
Built into the code, so it is always available and never changes; a different rule set is a new saved version."""
from __future__ import annotations

from decimal import Decimal as D

from bots.xau_screenshot.rulebook.model import RuleSet

BUILTIN_ID = "v1.0"
BUILTIN_NOTE = "Canonical default — Trading Rulebook and Bot Settings Dashboard (approved 2026-10-11, D1–D4)"

V1 = RuleSet(
    min_room=D("10.00"),
    ema_length=5,
    ema_retest_tolerance=D("0.20"),
    ema_retest_window=6,
    e1_qty=D("0.30"),
    e2_qty=D("0.30"),
    e3_qty=D("0.30"),
    e2_offset=D("3.00"),
    e3_offset=D("6.00"),
    initial_stop=D("10.00"),
    stop_policy="fixed",
    m1_points=D("5.00"),
    m1_book_pct=D("30"),
    m1_stop=D("-5.00"),
    m2_points=D("10.00"),
    m2_book_pct=D("30"),
    m2_stop=D("5.00"),
    m3_points=D("15.00"),
    tp2_mode="close_all",
    stops_never_loosen=True,
    lot_step=D("0.01"),
    replay_days=14,
    price_tick=D("0.01"),
    contract_size=D("1.0"),
    usdt_inr=D("102"),
    price_decimals=2,
)
