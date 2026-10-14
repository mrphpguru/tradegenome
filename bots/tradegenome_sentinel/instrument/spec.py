"""Instrument identity: who and what is traded, and its price grid. No calibration, no session rules, no costs."""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal


@dataclass(frozen=True)
class InstrumentSpec:
    instrument_id: str  # "<venue>:<symbol>"
    venue: str
    symbol: str
    quote_ccy: str
    tick_size: Decimal
    price_scale: int  # decimal places the store holds exactly
    contract_multiplier: Decimal | None
    multiplier_verified: bool  # False → results only in price points and R, never currency
    spec_version: str
