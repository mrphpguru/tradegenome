"""The orders Sentinel can send to CoinDCX. Each one can only take risk off a position, never open, add or reverse:
- a position's own stop loss, stop market (create_tpsl, 61_PLACE_SL.md);
- a position's own target, take profit market (create_tpsl, 63_CLOSE_FROM_TELEGRAM.md);
- a full exit of a position (positions/exit, 63): CoinDCX takes only the position id, no size;
- cancelling a position's TARGET order (orders/cancel, 63): only an untriggered take-profit order of that pair;
- booking part of a position (orders/create, 64 "book 50% at target"): a market order on the OPPOSITE side of the
  position for at most half of it. CoinDCX nets it into the position (tested live 07-11-2026: buy 0.002 on a 0.004
  short left a 0.002 short, the same position and its SL). This reverses doc 61's "no plain orders" for this one use
  only (owner 07-11-2026); the caller re-reads the position just before and exits at once if it ever flipped.
CoinDCX moves an existing SL or target in place when create_tpsl is sent again (tested live 07-11-2026).

Separate key (COINDCX_TRADE_KEY / COINDCX_TRADE_SECRET in the gitignored bots/tradegenome_sentinel/.env, no withdrawal
permission, bound to the home machine's IP). account/client.py stays read-only. Only the paths in ALLOWED can be called, and
every body is built here: a position id, a price, or a part of at most half the position on its opposite side.
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.request

from bots.tradegenome_sentinel.account.client import BASE, sign

TPSL_PATH = "/exchange/v1/derivatives/futures/positions/create_tpsl"
EXIT_PATH = "/exchange/v1/derivatives/futures/positions/exit"
CANCEL_PATH = "/exchange/v1/derivatives/futures/orders/cancel"
ORDER_PATH = "/exchange/v1/derivatives/futures/orders/create"
ALLOWED = frozenset({TPSL_PATH, EXIT_PATH, CANCEL_PATH, ORDER_PATH})
MIN_ORDER_INR = 612  # CoinDCX refused 0.001 gold (≈416 INR) with "Minimum order value should be 612.0 INR" (07-11-2026)
TP_TYPES = frozenset({"take_profit_market", "take_profit_limit"})


class OrderError(RuntimeError):
    pass


def credentials() -> tuple[str, str]:
    """The trade key: TradeGenome's Connections page, else .env (account/credentials.py, docs/api-work/19)."""
    from bots.tradegenome_sentinel.account import credentials as keys  # noqa: PLC0415
    return keys.get("coindcx_trade")


def body(position_id: str, stop: str) -> dict:
    if not position_id or not stop:
        raise OrderError("refused: no position or no stop price")
    return {"id": str(position_id), "stop_loss": {"stop_price": str(stop), "order_type": "stop_market"}}


def _post(path: str, params: dict, opener, creds) -> dict:
    if path not in ALLOWED:
        raise OrderError(f"refused: {path} is not one of the position stop loss, target, exit, cancel or book endpoints")
    key, secret = creds or credentials()
    if not key or not secret:
        raise OrderError("no trade key: save it on TradeGenome → Connections (or COINDCX_TRADE_KEY / SECRET in bots/tradegenome_sentinel/.env)")
    payload, sig = sign({**params, "timestamp": int(time.time() * 1000)}, secret)
    req = urllib.request.Request(BASE + path, data=payload, method="POST",
                                 headers={"Content-Type": "application/json", "X-AUTH-APIKEY": key,
                                          "X-AUTH-SIGNATURE": sig, "User-Agent": "tradegenome-sentinel-protect/1"})
    try:
        with opener(req, timeout=20) as r:
            return json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:  # never echo headers: they hold the key
        try:
            msg = e.read().decode("utf-8")[:300]
        except OSError:
            msg = ""
        raise OrderError(f"CoinDCX refused: HTTP {e.code} {msg}") from None
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        raise OrderError(f"CoinDCX not reachable: {type(e).__name__}") from None


def place_stop(position_id: str, stop: str, opener=urllib.request.urlopen, creds: tuple[str, str] | None = None) -> dict:
    return _post(TPSL_PATH, body(position_id, stop), opener, creds)


def exit_body(position_id: str) -> dict:
    if not position_id:
        raise OrderError("refused: no position")
    return {"id": str(position_id)}


def exit_position(position_id: str, opener=urllib.request.urlopen, creds: tuple[str, str] | None = None) -> dict:
    return _post(EXIT_PATH, exit_body(position_id), opener, creds)


def target_body(position_id: str, price: str) -> dict:
    if not position_id or not price:
        raise OrderError("refused: no position or no target price")
    return {"id": str(position_id), "take_profit": {"stop_price": str(price), "order_type": "take_profit_market"}}


def place_target(position_id: str, price: str, opener=urllib.request.urlopen, creds: tuple[str, str] | None = None) -> dict:
    return _post(TPSL_PATH, target_body(position_id, price), opener, creds)


def cancel_target(order: dict, pair: str, opener=urllib.request.urlopen, creds: tuple[str, str] | None = None) -> dict:
    """Cancels a position's target, and nothing else: the order must be an untriggered take profit of this pair."""
    if (not order.get("id") or order.get("pair") != pair or order.get("order_type") not in TP_TYPES
            or order.get("status") != "untriggered"):
        raise OrderError("refused: only an untriggered target (take profit) order of this position can be cancelled")
    return _post(CANCEL_PATH, {"id": str(order["id"])}, opener, creds)


def book_body(pair: str, position_side: str, qty, position_size, leverage, margin: str) -> dict:
    """The opposite-side market order for part of a position: never more than half of it, never zero."""
    from decimal import Decimal
    q, size = Decimal(str(qty)), abs(Decimal(str(position_size)))
    if q <= 0 or size <= 0 or q * 2 > size:
        raise OrderError(f"refused: {qty} is not a part of at most half of the position {position_size}")
    if position_side not in ("long", "short"):
        raise OrderError("refused: unknown position side")
    return {"order": {"side": "sell" if position_side == "long" else "buy", "pair": pair, "order_type": "market_order",
                      "total_quantity": float(q), "leverage": float(leverage), "notification": "no_notification",
                      "margin_currency_short_name": margin}}


def book_part(pair: str, position_side: str, qty, position_size, leverage, margin: str, opener=urllib.request.urlopen,
              creds: tuple[str, str] | None = None):
    return _post(ORDER_PATH, book_body(pair, position_side, qty, position_size, leverage, margin), opener, creds)
