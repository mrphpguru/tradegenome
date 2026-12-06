"""NSE index option charges per order — the one owner (SC-1). Rates live in config/option_charges.json (dated versions;
the newest applies; source = the owner's Kotak Neo order screen, 6 Dec 2026). Every NIFTY option calculation reads them:
paper fills and cards (alerts/rsi5232.py), the backtest baseline and trade stories (strategies/tracker.py, rsi5232.story).
Slippage is not a charge: a strategy's own backtest assumption.
"""
from __future__ import annotations

import json
from functools import lru_cache
from pathlib import Path

CONFIG = Path(__file__).resolve().parents[3] / "config" / "option_charges.json"


@lru_cache(maxsize=1)
def versions() -> tuple[dict, ...]:
    return tuple(json.loads(CONFIG.read_text(encoding="utf-8"))["versions"])


def current() -> dict:
    """The newest version (today's rates, applied to every trade: 'what it costs to trade it now')."""
    return max(versions(), key=lambda v: v["from"])


def order_inr(price: float, qty: int, sell: bool, v: dict | None = None) -> dict:
    """One order's charges in rupees, item by item, and their total."""
    v = v or current()
    turnover = price * qty
    out = {"brokerage": v["brokerage_per_order"],
           "exchange": v["exchange_txn_pct"] / 100 * turnover,
           "stt": (v["stt_sell_pct"] if sell else v["stt_buy_pct"]) / 100 * turnover,
           "sebi": v["sebi_pct"] / 100 * turnover,
           "stamp": (v["stamp_sell_pct"] if sell else v["stamp_buy_pct"]) / 100 * turnover}
    out["gst"] = v["gst_pct"] / 100 * sum(out[k] for k in v["gst_on"])
    out["total"] = sum(out.values())
    out["version"] = v["id"]
    return out


def order_pts(price: float, qty: int, sell: bool, v: dict | None = None) -> float:
    """One order's charges in index points per unit (₹ total ÷ quantity)."""
    return order_inr(price, qty, sell, v)["total"] / qty
