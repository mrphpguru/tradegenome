"""Orders through Fyers (doc 115 §7; owner 27 Dec 2026: Kotak first, then Fyers). THE only code that can send an order to
Fyers, off unless FYERS_ORDERS_ENABLED=true. The same doors, words and three answers as sidecar/orders.py (Kotak), so
Sentinel uses one client: done, Refused (nothing is at the exchange), Unknown (read the order book, never send again).

Status and field names: fyers.in/api-docs/v3 (order book, positions), read 27 Dec 2026.
"""
from __future__ import annotations

import os
import re

TYPES = {"L": 1, "SL": 4}
SIDES = {"buy": 1, "sell": -1}
STATES = {1: "cancelled", 2: "filled", 4: "open", 5: "rejected", 6: "open", 7: "expired"}
PRODUCTS = ("MARGIN", "INTRADAY")


class Refused(RuntimeError):
    """A clear no: nothing was sent, or Fyers rejected it."""


class Unknown(RuntimeError):
    """No clear answer: the order may be at the exchange."""


def enabled() -> bool:
    return os.environ.get("FYERS_ORDERS_ENABLED", "").strip().lower() == "true"


def check(o: dict) -> dict:
    """The fields Fyers wants for a valid order, else Refused."""
    kind, side = o.get("type"), o.get("side")
    if kind not in TYPES or side not in SIDES or o.get("product") not in PRODUCTS or not re.match(r"^(NSE|BSE|MCX):\S+$", o.get("symbol") or ""):
        raise Refused("unknown symbol, side, order type or product")
    if not re.match(r"^[A-Za-z0-9]{1,30}$", o.get("tag") or ""):
        raise Refused("the tag must be 1 to 30 letters and digits")
    qty, top = o.get("quantity"), o.get("max_quantity")
    if type(qty) is not int or type(top) is not int or not 0 < qty <= top:
        raise Refused(f"quantity {qty} must be a whole number from 1 to {top}")
    price, trig = float(o.get("price") or 0), float(o.get("trigger") or 0)
    if price <= 0:
        raise Refused("a limit price above 0 is needed: market orders are never sent")
    if kind == "SL" and (trig <= 0 or (side == "buy" and price < trig) or (side == "sell" and price > trig)):
        raise Refused("a resting stop needs a trigger, with its limit on the far side of it")
    return {"symbol": o["symbol"], "qty": qty, "type": TYPES[kind], "side": SIDES[side], "productType": o["product"], "limitPrice": price,
            "stopPrice": trig if kind == "SL" else 0, "validity": "DAY", "disclosedQty": 0, "offlineOrder": False, "stopLoss": 0, "takeProfit": 0, "orderTag": o["tag"]}


def _answer(resp, what: str) -> dict:
    """The SDK never raises: a lost connection comes back as code -99 or an HTTP code without a message of Fyers' own."""
    if not isinstance(resp, dict):
        raise Unknown(f"{what}: no clear answer")
    if resp.get("s") == "ok" and resp.get("id"):
        return {"order_id": str(resp["id"])}
    code, why = resp.get("code"), str(resp.get("message") or "")
    if resp.get("s") == "error" and why and isinstance(code, int) and code < 0 and code != -99:
        raise Refused(f"{why} ({code})"[:240])
    raise Unknown(f"{what}: no clear answer ({code} {why})"[:240])


def place(client, o: dict) -> dict:
    if not enabled():
        raise Refused("orders are switched off on the Fyers sidecar (FYERS_ORDERS_ENABLED)")
    data = check(o)
    try:
        resp = client.place_order(data=data)
    except Exception as exc:
        raise Unknown(f"no clear answer: {type(exc).__name__}") from exc
    return _answer(resp, "place")


def cancel(client, order_id: str) -> dict:
    """Asks for the cancel. The caller reads the order book for what really happened: it may have filled first."""
    if not enabled():
        raise Refused("orders are switched off on the Fyers sidecar (FYERS_ORDERS_ENABLED)")
    if not order_id:
        raise Refused("no order number")
    try:
        resp = client.cancel_order(data={"id": str(order_id)})
    except Exception as exc:
        raise Unknown(f"no clear answer: {type(exc).__name__}") from exc
    return _answer({"id": str(order_id), **resp} if isinstance(resp, dict) else resp, "cancel")


def _rows(resp, key: str) -> list[dict]:
    """An error is never read as an empty book."""
    if isinstance(resp, dict) and resp.get("s") == "ok" and isinstance(resp.get(key), list):
        return resp[key]
    raise RuntimeError(str((resp or {}).get("message") or (resp or {}).get("code") or "no answer") if isinstance(resp, dict) else "no answer")


def orders(client) -> list[dict]:
    out = []
    for r in _rows(client.orderbook(), "orderBook"):
        qty, filled = int(r.get("qty") or 0), int(r.get("filledQty") or 0)
        state = STATES.get(r.get("status"), "unknown")
        if state == "filled" and filled < qty:
            state = "unknown"
        elif state == "open" and filled:
            state = "part"
        out.append({"order_id": str(r.get("id") or ""), "token": str(r.get("fyToken") or r.get("fytoken") or ""), "symbol": str(r.get("symbol") or ""),
                    "side": {1: "buy", -1: "sell"}.get(r.get("side")), "type": {1: "L", 4: "SL"}.get(r.get("type"), str(r.get("type"))), "price": float(r.get("limitPrice") or 0),
                    "trigger": float(r.get("stopPrice") or 0), "quantity": qty, "filled": filled, "avg": float(r.get("tradedPrice") or 0), "state": state,
                    "state_words": str(r.get("status")), "why": r.get("message") or None, "tag": re.sub(r"^\d:", "", str(r.get("orderTag") or ""))})
    return out


def net_positions(client) -> list[dict]:
    out = []
    for r in _rows(client.positions(), "netPositions"):
        n = int(r.get("netQty") or 0)
        out.append({"token": str(r.get("fyToken") or r.get("fytoken") or ""), "symbol": str(r.get("symbol") or ""), "product": str(r.get("productType") or ""),
                    "net": -abs(n) if n < 0 or r.get("side") == -1 else n})
    return out


def funds(client) -> dict:
    """The money free for new trades, equity and commodity apart. No figure = an error, never zero or a guess."""
    row = next((r for r in _rows(client.funds(), "fund_limit") if str(r.get("title", "")).strip().lower() == "available balance"), None)
    if row is None or row.get("equityAmount") is None:
        raise RuntimeError("Fyers gave no available balance")
    return {"available_inr": {"nse": float(row["equityAmount"]), "mcx": float(row.get("commodityAmount") or 0)}}
