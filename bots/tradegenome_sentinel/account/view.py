"""What the chart shows of the CoinDCX account (36_COINDCX_ACCOUNT_SYNC.md P1), from the raw read-only rows. Pure
functions; the viewer fetches (account/client.py) and caches.

  position  this market's open position: side, size, average entry, liquidation, take-profit / stop-loss triggers
  orders    this market's open orders: side, type, price / trigger, remaining quantity
  fills     this market's fills merged per order (one order can fill in many pieces): side, quantity, average price,
            summed fee, time of the first piece

Display only: nothing here is written to the journal (that is P2). P&L is shown in points (price move), so no
currency assumption is made (the account is INR-margined; the fee currency is checked in P2).
"""
from __future__ import annotations

from decimal import Decimal


def _d(v) -> Decimal | None:
    try:
        return None if v in (None, "") else Decimal(str(v))
    except ArithmeticError:
        return None


def _s(v: Decimal | None) -> str | None:
    return None if v is None else format(v.normalize(), "f")


def position(rows: list[dict], pair: str) -> dict | None:
    """The open position of `pair` or None. CoinDCX: `active_pos` > 0 long, < 0 short (sign checked against the
    first real open position)."""
    for r in rows:
        q = _d(r.get("active_pos"))
        if r.get("pair") != pair or not q:
            continue
        return {"side": "long" if q > 0 else "short", "qty": _s(abs(q)), "entry": _s(_d(r.get("avg_price"))),
                "liquidation": _s(_d(r.get("liquidation_price"))), "mark": _s(_d(r.get("mark_price"))),
                "take_profit": _s(_d(r.get("take_profit_trigger"))), "stop_loss": _s(_d(r.get("stop_loss_trigger"))),
                "leverage": r.get("leverage"), "margin": r.get("margin_currency_short_name"), "updated_ms": r.get("updated_at")}
    return None


ORDER_NAMES = {"stop_market": "Stop loss", "stop_limit": "Stop loss (limit)", "take_profit_market": "Take profit",
               "take_profit_limit": "Take profit (limit)", "limit_order": "Limit", "market_order": "Market"}
TRIGGERED = ("stop_market", "stop_limit", "take_profit_market", "take_profit_limit")


def orders(rows: list[dict], pair: str) -> list[dict]:
    """Open orders. A stop / take-profit order's level is its trigger (stop_price); a limit order's is its price.
    A position TP / SL (order_category complete_tpsl, quantity 0) closes the whole position."""
    out = []
    for r in rows:
        if r.get("pair") != pair:
            continue
        kind = str(r.get("order_type") or "")
        price, stop = _d(r.get("price")), _d(r.get("stop_price"))
        level = stop if kind in TRIGGERED and stop else price
        qty = _d(r.get("remaining_quantity")) or _d(r.get("total_quantity"))
        out.append({"id": r.get("id"), "side": r.get("side"), "kind": kind, "name": ORDER_NAMES.get(kind, kind.replace("_", " ")),
                    "status": r.get("status"), "level": _s(level) if level else None,
                    "qty": _s(qty) if qty else None, "whole_position": r.get("order_category") == "complete_tpsl" or not qty,
                    "created_ms": r.get("created_at")})
    return out


def fills(rows: list[dict], pair: str) -> list[dict]:
    """Fills merged per order: an order filled in 19 pieces is one fill of the summed quantity at the
    quantity-weighted price, with the summed fee, at its first piece's time."""
    by: dict[str, dict] = {}
    for r in sorted(rows, key=lambda r: float(r.get("timestamp") or 0)):
        if r.get("pair") != pair:
            continue
        q, p, f = _d(r.get("quantity")) or Decimal(0), _d(r.get("price")) or Decimal(0), _d(r.get("fee_amount")) or Decimal(0)
        k = r.get("order_id") or r.get("fill_id")
        m = by.setdefault(k, {"order_id": k, "side": r.get("side"), "qty": Decimal(0), "value": Decimal(0), "fee": Decimal(0),
                              "at_ms": int(float(r.get("timestamp") or 0)), "pieces": 0, "maker": bool(r.get("is_maker"))})
        m["qty"] += q
        m["value"] += q * p
        m["fee"] += f
        m["pieces"] += 1
    out = []
    for m in by.values():
        if m["qty"] <= 0:
            continue
        out.append({"order_id": m["order_id"], "side": m["side"], "qty": _s(m["qty"]), "price": _s(m["value"] / m["qty"]),
                    "fee": _s(m["fee"]), "at_ms": m["at_ms"], "pieces": m["pieces"], "maker": m["maker"]})
    return sorted(out, key=lambda f: f["at_ms"])
