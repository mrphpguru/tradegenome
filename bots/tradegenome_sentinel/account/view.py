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


def _price(row: dict, prices: dict | None) -> tuple[Decimal | None, Decimal | None]:
    """(last, mark) of the row's pair from the live public prices; the positions row's own mark_price (a snapshot
    that can be a day old) only when there are none."""
    p = (prices or {}).get(row.get("pair")) or {}
    mark = _d(p.get("mark")) or _d(row.get("mark_price"))
    return _d(p.get("last")) or mark, mark


def position(rows: list[dict], pair: str, prices: dict | None = None) -> dict | None:
    """The open position of `pair` or None (the INR wallet's when both are open). CoinDCX: `active_pos` > 0 long, < 0
    short (sign checked against the first real open position). `last` is the price P&L is valued at (as in CoinDCX's
    app)."""
    ps = positions(rows, pair, prices)
    return ps[0] if ps else None


def positions(rows: list[dict], pair: str, prices: dict | None = None) -> list[dict]:
    """Every open position of `pair`, one per wallet, INR first (65_TWO_WALLETS.md: they never net)."""
    out = []
    for r in rows:
        q = _d(r.get("active_pos"))
        if r.get("pair") != pair or not q:
            continue
        last, mark = _price(r, prices)
        out.append({"side": "long" if q > 0 else "short", "qty": _s(abs(q)), "entry": _s(_d(r.get("avg_price"))),
                "liquidation": _s(_d(r.get("liquidation_price"))), "mark": _s(mark), "last": _s(last),
                "margin_usdt": _s(_d(r.get("locked_margin"))),
                "take_profit": _s(_d(r.get("take_profit_trigger"))), "stop_loss": _s(_d(r.get("stop_loss_trigger"))),
                "leverage": r.get("leverage"), "margin": r.get("margin_currency_short_name"), "updated_ms": r.get("updated_at")})
    out.sort(key=lambda p: p.get("margin") != "INR")
    return out


def _book(row: dict) -> str:
    from bots.tradegenome_sentinel.account import wallets
    return wallets.book(str(row.get("pair") or ""), wallets.wallet(row))


def market(pair: str) -> str:
    """B-NATGAS_USDT → NATGAS."""
    return pair.removeprefix("B-").split("_")[0]


Q = Decimal("0.0001")


def lot_rows(lv: dict | None, last: Decimal | None, rate: Decimal | None) -> list[dict]:
    """The account-sync job's open lots of one pair (38_COINDCX_LOTS.md) with live P&L and what each makes at its own
    SL / TP: the lot's CoinDCX order, else the level typed on the page (`manual`), else the position's own SL / TP
    (`position`: CoinDCX's position-level trigger, which closes the whole position — as /trades reads it)."""
    out = []
    pos_sl, pos_tp = (list((lv or {}).get("position_tpsl") or []) + [None, None])[:2]

    def money(v: Decimal | None, cur: Decimal | None = Decimal(1)) -> str | None:
        return _s((v * cur).quantize(Q, "ROUND_DOWN")) if v is not None and cur else None
    for r in (lv or {}).get("lots") or []:
        q, entry = _d(r.get("qty")), _d(r.get("entry"))
        if not q or entry is None:
            continue
        sq = q if r.get("side") == "long" else -q
        man = r.get("manual") or {}
        sl = _d((r.get("sl") or {}).get("level")) or _d(man.get("stop")) or _d(pos_sl)
        tp = _d((r.get("tp") or {}).get("level")) or _d(man.get("target")) or _d(pos_tp)
        pnl = (last - entry) * sq if last is not None else None
        at_sl, at_tp = ((sl - entry) * sq if sl else None), ((tp - entry) * sq if tp else None)
        out.append({**r, "stop_loss": _s(sl), "take_profit": _s(tp),
                    "sl_source": "order" if r.get("sl") else "manual" if man.get("stop") else "position" if sl else None,
                    "tp_source": "order" if r.get("tp") else "manual" if man.get("target") else "position" if tp else None,
                    "pnl_usdt": money(pnl), "pnl_inr": money(pnl, rate), "at_sl_usdt": money(at_sl), "at_sl_inr": money(at_sl, rate),
                    "at_tp_usdt": money(at_tp), "at_tp_inr": money(at_tp, rate)})
    return out


def portfolio(rows: list[dict], rate: str | None, prices: dict | None = None, lot_views: dict | None = None) -> dict:
    """Every open position on the account, whatever the instrument, with its open P&L as CoinDCX's app shows it:
    quantity × (last price − entry), before fees and funding, in USDT and, at CoinDCX's USDT → INR rate, in INR;
    ROE = P&L / locked margin; what the position makes if its stop-loss or take-profit trigger is hit (quantity × (level −
    entry), before fees, funding and slippage: a triggered stop fills at market); plus the totals. Amounts are truncated
    to 4 dp; ROE is rounded to 2 dp as the app shows it."""
    r = _d(rate)
    out, total, complete = [], Decimal(0), True
    at = {"sl": [Decimal(0), True], "tp": [Decimal(0), True]}  # sum, every position has that level

    def money(v: Decimal | None, cur: Decimal | None = Decimal(1)) -> str | None:
        return _s((v * cur).quantize(Q, "ROUND_DOWN")) if v is not None and cur else None
    for row in rows:
        q, entry = _d(row.get("active_pos")), _d(row.get("avg_price"))
        if not q:
            continue
        last, mark = _price(row, prices)
        margin = _d(row.get("locked_margin"))
        pnl = (last - entry) * q if last is not None and entry is not None else None
        if pnl is None:
            complete = False
        else:
            total += pnl
        sl, tp = _d(row.get("stop_loss_trigger")) or None, _d(row.get("take_profit_trigger")) or None
        lv = {"sl": (sl - entry) * q if sl and entry is not None else None, "tp": (tp - entry) * q if tp and entry is not None else None}
        for k, v in lv.items():
            if v is None:
                at[k][1] = False
            else:
                at[k][0] += v
        out.append({"pair": row.get("pair"), "market": market(str(row.get("pair") or "")), "side": "long" if q > 0 else "short",
                    "qty": _s(abs(q)), "entry": _s(entry), "last": _s(last), "mark": _s(mark), "margin_usdt": _s(margin),
                    "pnl_usdt": _s(pnl.quantize(Q, "ROUND_DOWN")) if pnl is not None else None,
                    "pnl_inr": _s((pnl * r).quantize(Q, "ROUND_DOWN")) if pnl is not None and r else None,
                    "roe_pct": _s((pnl / margin * 100).quantize(Decimal("0.01"), "ROUND_HALF_UP")) if pnl is not None and margin else None,
                    "stop_loss": _s(sl), "take_profit": _s(tp),
                    "at_sl_usdt": money(lv["sl"]), "at_sl_inr": money(lv["sl"], r),
                    "at_tp_usdt": money(lv["tp"]), "at_tp_inr": money(lv["tp"], r),
                    "liquidation": _s(_d(row.get("liquidation_price"))), "margin": row.get("margin_currency_short_name"),
                    "updated_ms": row.get("updated_at"),
                    "lots": lot_rows((lot_views or {}).get(_book(row)), last, r),
                    "warnings": ((lot_views or {}).get(_book(row)) or {}).get("warnings") or []})
    out.sort(key=lambda p: (p["market"], p.get("margin") != "INR"))
    return {"positions": out, "rate": _s(r), "complete": complete,
            "total_usdt": _s(total.quantize(Q, "ROUND_DOWN")),
            "total_inr": _s((total * r).quantize(Q, "ROUND_DOWN")) if r else None,
            **{f"total_at_{k}_{c}": money(v[0], cur) for k, v in at.items() for c, cur in (("usdt", Decimal(1)), ("inr", r))},
            "all_have_sl": at["sl"][1], "all_have_tp": at["tp"][1]}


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
