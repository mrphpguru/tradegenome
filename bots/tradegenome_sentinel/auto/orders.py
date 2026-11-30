"""The entry orders the auto job may send (99_AUTO_TRADE_EXECUTION.md §6): the ONLY code that opens a position.

Owner 30 Nov 2026: One-click "Place (PIN)" on the strategy's own card, the PIN is the approval (also while master is
DRY); EMA5 and FVG together. Two things can be sent from here, nothing else:
- an entry: `orders/create` with ONE body builder: side, pair, market_order (at once) or limit_order good_till_cancel
  (FVG's resting limit at the strategy's price), a quantity > 0 and ≤ the max quantity the decision was sized with,
  the pair's own leverage (read from CoinDCX, never set here), the cell's wallet;
- cancelling that entry while it rests unfilled (`orders/cancel` with its own order id).
The SL, the target and the exit after a refused SL reuse protect/orders.py unchanged (the same trade key, doc 99 §6).
"""
from __future__ import annotations

import urllib.request
from decimal import Decimal, InvalidOperation

from bots.tradegenome_sentinel.protect import orders as protect_orders
from bots.tradegenome_sentinel.protect.orders import CANCEL_PATH, ORDER_PATH, OrderError

SIDES = ("buy", "sell")
TYPES = ("market_order", "limit_order")


def _dec(v, what: str) -> Decimal:
    try:
        d = Decimal(str(v))
    except (InvalidOperation, ValueError):
        raise OrderError(f"refused: {what} {v!r} is not a number") from None
    if d <= 0:
        raise OrderError(f"refused: {what} must be above 0")
    return d


def entry_body(order: dict, max_qty, leverage) -> dict:
    """The entry exactly as the dry run built it (auto/gates.body), checked again here before anything is signed."""
    o = dict(order)
    if o.get("side") not in SIDES or o.get("order_type") not in TYPES or not o.get("pair"):
        raise OrderError("refused: unknown side, order type or pair")
    if o.get("margin_currency_short_name") not in ("INR", "USDT"):
        raise OrderError("refused: unknown wallet")
    qty = _dec(o.get("total_quantity"), "quantity")
    if qty > _dec(max_qty, "max quantity"):
        raise OrderError(f"refused: quantity {qty} is above the max quantity {max_qty}")
    lev = _dec(leverage, "leverage")
    body = {"side": o["side"], "pair": o["pair"], "order_type": o["order_type"], "total_quantity": float(qty),
            "leverage": float(lev), "notification": "no_notification", "margin_currency_short_name": o["margin_currency_short_name"]}
    if o["order_type"] == "limit_order":
        body["price"] = float(_dec(o.get("price"), "price"))
        if o.get("time_in_force") not in ("good_till_cancel", "immediate_or_cancel"):
            raise OrderError("refused: a limit entry needs good_till_cancel or immediate_or_cancel")
        body["time_in_force"] = o["time_in_force"]
    return {"order": body}


def send_entry(order: dict, max_qty, leverage, opener=urllib.request.urlopen, creds=None):
    return protect_orders._post(ORDER_PATH, entry_body(order, max_qty, leverage), opener, creds)


def cancel_entry(order_id: str, opener=urllib.request.urlopen, creds=None):
    if not order_id:
        raise OrderError("refused: no order id")
    return protect_orders._post(CANCEL_PATH, {"id": str(order_id)}, opener, creds)


def order_id(reply) -> str | None:
    """The new order's id from CoinDCX's answer (a list of orders, or one order)."""
    rows = reply if isinstance(reply, list) else (reply or {}).get("orders") or [reply]
    for r in rows:
        if isinstance(r, dict) and r.get("id"):
            return str(r["id"])
    return None
