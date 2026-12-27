"""Orders through Kotak Neo (doc 115; owner 27 Dec 2026: Kotak first). THE only code in this repo that can send an order
to Kotak, and it is off unless KOTAK_ORDERS_ENABLED=true in the sidecar's own .env.

Sentinel decides, sizes and follows every order (auto/legs.py); this only checks the shape, sends once and reads back:
  · place   limit (L) or resting stop with a limit (SL). Never a market order: not permitted for algos.
  · cancel  one order by its number.
  · read    the day's orders and the net positions (carried forward included), in our own words.
Three answers, never mixed up: done, Refused (Kotak said no: nothing is at the exchange) and Unknown (no clear answer:
the order may exist, so the caller must read the order book and never send again).
"""
from __future__ import annotations

import logging
import threading
from typing import Any

import neo_client
from config import config
from neo_client import _num, _pick

logger = logging.getLogger("kotak-sidecar")

SEGMENTS = ("nse_fo", "bse_fo", "mcx_fo")
PRODUCTS = ("NRML", "MIS")
TYPES = ("L", "SL")
SIDES = {"buy": "B", "sell": "S"}
WORDS = {"100008": "Kotak refuses orders from this internet address: register the fixed address in Kotak Neo › Trade API",
         "1037": "Kotak wants the login and the order from the same registered address: log in again from here"}
FILLED = ("complete", "completed", "traded", "filled")
_sent_tags: set[str] = set()
_tag_lock = threading.Lock()


class Refused(RuntimeError):
    """A clear no: nothing was sent, or Kotak rejected it."""


class Unknown(RuntimeError):
    """No clear answer: the order may be at the exchange."""


def _enabled() -> None:
    if not config.ORDERS_ENABLED:
        raise Refused("orders are switched off on the Kotak sidecar (KOTAK_ORDERS_ENABLED)")


def check(o: dict) -> dict:
    """The SDK's own fields for a valid order, else Refused."""
    seg, side, kind = o.get("segment"), o.get("side"), o.get("type")
    if seg not in SEGMENTS or side not in SIDES or kind not in TYPES or o.get("product") not in PRODUCTS:
        raise Refused("unknown segment, side, order type or product")
    if not o.get("symbol") or not o.get("tag"):
        raise Refused("an order needs its trading symbol and its tag")
    qty, top = o.get("quantity"), o.get("max_quantity")
    if type(qty) is not int or type(top) is not int or not 0 < qty <= top:
        raise Refused(f"quantity {qty} must be a whole number from 1 to {top}")
    price, trig = _num(o.get("price")), _num(o.get("trigger"))
    if price <= 0:
        raise Refused("a limit price above 0 is needed: market orders are never sent")
    if kind == "SL" and (trig <= 0 or (side == "buy" and price < trig) or (side == "sell" and price > trig)):
        raise Refused("a resting stop needs a trigger, with its limit on the far side of it")
    return {"exchange_segment": seg, "product": o["product"], "price": _plain(price), "order_type": kind, "quantity": str(qty),
            "validity": "DAY", "trading_symbol": str(o["symbol"]), "transaction_type": SIDES[side], "amo": "NO",
            "disclosed_quantity": "0", "market_protection": "0", "pf": "N",
            "trigger_price": _plain(trig) if kind == "SL" else "0", "tag": str(o["tag"])}


def _plain(v: float) -> str:
    return f"{v:.4f}".rstrip("0").rstrip(".")


def _why(resp: Any) -> str:
    if not isinstance(resp, dict):
        return str(resp)[:200]
    errs = resp.get("error") or resp.get("Error") or resp.get("Error Message")
    if isinstance(errs, list) and errs:
        errs = errs[0]
    if isinstance(errs, dict):
        errs = errs.get("message") or errs.get("description") or errs
    code = str(_pick(resp, "stCode", "code", default="") or "")
    text = str(_pick(resp, "errMsg", "emsg", "message", default="") or errs or resp)
    for k, words in WORDS.items():
        if code == k or k in text:
            return f"{words} ({k})"
    return f"{text} ({code})"[:240] if code else text[:240]


def _order_no(resp: Any) -> str | None:
    if not isinstance(resp, dict):
        return None
    rows = resp.get("data")
    for r in (resp, rows if isinstance(rows, dict) else (rows[0] if isinstance(rows, list) and rows and isinstance(rows[0], dict) else {})):
        if no := _pick(r, "nOrdNo", "orderId"):
            return str(no)
    return None


def place(o: dict) -> dict:
    """{"order_id"}; a tag is sent once in this process's life (Sentinel's own record holds across restarts)."""
    _enabled()
    fields = check(o)
    with _tag_lock:
        if fields["tag"] in _sent_tags:
            raise Unknown("this tag was already sent: read the order book")
        client = _session()
        _sent_tags.add(fields["tag"])
    try:
        resp = client.place_order(**fields)
    except Exception as exc:
        logger.exception("place_order gave no answer")
        raise Unknown(f"no clear answer: {type(exc).__name__}") from exc
    if no := _order_no(resp):
        return {"order_id": no}
    _swallowed(resp)
    if isinstance(resp, dict) and (str(resp.get("stat", "")).lower().startswith("not") or any(k in resp for k in ("error", "Error", "Error Message", "errMsg", "emsg", "code"))):
        raise Refused(_why(resp))
    raise Unknown(f"the answer had no order number: {_why(resp)}")


def _swallowed(resp: Any) -> None:
    """The SDK catches its own exceptions and returns {"Error": the exception} (read in 2.0.0 on the T40, 27 Dec 2026):
    a lost connection looks like a normal answer. Only its own check before sending (ValueError) is a clear no."""
    err = resp.get("Error") if isinstance(resp, dict) else None
    if isinstance(err, Exception):
        raise (Refused if type(err) is ValueError else Unknown)(f"{type(err).__name__}: {err}"[:200]) from err


def _session() -> Any:
    try:
        return neo_client._client()
    except RuntimeError as exc:
        raise Refused(str(exc)) from exc


def cancel(order_id: str) -> dict:
    """Asks for the cancel. The caller reads the order book for what really happened: it may have filled first."""
    _enabled()
    if not order_id:
        raise Refused("no order number")
    client = _session()
    try:
        resp = client.cancel_order(order_id=str(order_id))
    except Exception as exc:
        raise Unknown(f"no clear answer: {type(exc).__name__}") from exc
    _swallowed(resp)
    if isinstance(resp, dict) and str(resp.get("stat", "")).lower() == "ok":
        return {"order_id": str(order_id)}
    raise Refused(_why(resp))


def _rows(resp: Any) -> list[dict]:
    """The rows of a report. An error is never read as an empty book: "no orders" must be Kotak's own words."""
    if isinstance(resp, list):
        return resp
    if isinstance(resp, dict):
        if isinstance(resp.get("data"), list):
            return resp["data"]
        if "no data" in _why(resp).lower() or str(resp.get("stCode")) == "5203":
            return []
    raise RuntimeError(_why(resp))


def state(raw: Any, qty: int, filled: int) -> str:
    """open | part | filled | cancelled | rejected | unknown, from Kotak's status words."""
    s = str(raw or "").strip().lower()
    if s in FILLED:
        return "filled" if qty and filled >= qty else "unknown"
    if s.startswith("reject"):
        return "rejected"
    if s in ("cancelled", "canceled", "cancelled after market order"):
        return "cancelled"
    if "open" in s or "pending" in s or "req received" in s or s in ("modified", "not modified", "not cancelled", "partially filled"):
        return "part" if filled else "open"
    return "unknown"


def _order(r: dict) -> dict:
    qty, filled = int(_num(_pick(r, "qty", "quantity"))), int(_num(_pick(r, "fldQty")))
    raw = _pick(r, "ordSt", "stat")
    return {"order_id": str(_pick(r, "nOrdNo", default="")), "token": str(_pick(r, "tok", default="")), "symbol": str(_pick(r, "trdSym", default="")),
            "segment": str(_pick(r, "exSeg", default="")), "side": {"B": "buy", "S": "sell"}.get(str(_pick(r, "trnsTp", default="")).upper()),
            "type": str(_pick(r, "prcTp", default="")).upper(), "price": _num(_pick(r, "prc")), "trigger": _num(_pick(r, "trgPrc")),
            "quantity": qty, "filled": filled, "avg": _num(_pick(r, "avgPrc")), "state": state(raw, qty, filled),
            "state_words": str(raw or ""), "why": _pick(r, "rejRsn")}


def orders() -> list[dict]:
    return [_order(r) for r in _rows(neo_client._client().order_report())]


def net_positions() -> list[dict]:
    """Net quantity per contract, carried-forward and today's fills together (an NRML leg held overnight counts)."""
    out = []
    for r in _rows(neo_client._client().positions()):
        n = lambda k: int(_num(r.get(k)))  # noqa: E731
        out.append({"token": str(_pick(r, "tok", default="")), "symbol": str(_pick(r, "trdSym", default="")),
                    "segment": str(_pick(r, "exSeg", default="")), "product": str(_pick(r, "prod", default="")),
                    "net": n("cfBuyQty") + n("flBuyQty") - n("cfSellQty") - n("flSellQty")})
    return out


def funds() -> dict:
    """The money free for new trades. No figure = an error, never zero or a guess."""
    resp = neo_client._client().limits(segment="ALL", exchange="ALL", product="ALL")
    net = _pick(resp, "Net", "net") if isinstance(resp, dict) else None
    if net is None:
        raise RuntimeError(_why(resp))
    return {"available_inr": {"nse": _num(net), "mcx": _num(net)}}  # one pool at Kotak


def margin(segment: str, token: str, price: float, quantity: int, side: str = "buy") -> dict:
    """What Kotak would block for this order. It asks only: nothing is sent to the exchange, so it needs no switch."""
    if segment not in SEGMENTS or side not in SIDES or quantity <= 0 or price <= 0:
        raise Refused("unknown segment or side, or no price or quantity")
    resp = neo_client._client().margin_required(exchange_segment=segment, price=_plain(price), order_type="L", product="NRML",
                                                quantity=str(quantity), instrument_token=str(token), transaction_type=SIDES[side])
    rows = resp.get("data") if isinstance(resp, dict) else None
    row = rows if isinstance(rows, dict) else rows[0] if isinstance(rows, list) and rows else {}
    need = _pick(row, "ordMrgn", "reqdMrgn")
    if need is None:
        raise RuntimeError(_why(row or resp))
    return {"order_margin_inr": _num(need), "answer": {k: row[k] for k in ("ordMrgn", "reqdMrgn", "rmsVldtd", "stat", "stCode") if k in row}}
