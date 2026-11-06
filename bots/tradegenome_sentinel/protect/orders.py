"""The ONE order Sentinel can place on CoinDCX (61_PLACE_SL.md): a position's own stop loss, stop market, which can only
close that position (CoinDCX create_tpsl; a plain stop order has no reduce-only option, so it is never used).

Separate key (COINDCX_TRADE_KEY / COINDCX_TRADE_SECRET in the gitignored bots/tradegenome_sentinel/.env, no withdrawal
permission, bound to the home machine's IP). account/client.py stays read-only. Only TPSL_PATH can be called, and the
body is built here from a position id and a stop price: no take profit, no side, no quantity can be passed in.
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.request

from bots.tradegenome_sentinel.account.client import BASE, sign
from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env

TPSL_PATH = "/exchange/v1/derivatives/futures/positions/create_tpsl"
ALLOWED = frozenset({TPSL_PATH})


class OrderError(RuntimeError):
    pass


def credentials() -> tuple[str, str]:
    env = _read_env(SENTINEL_ENV)
    return env.get("COINDCX_TRADE_KEY", ""), env.get("COINDCX_TRADE_SECRET", "")


def body(position_id: str, stop: str) -> dict:
    if not position_id or not stop:
        raise OrderError("refused: no position or no stop price")
    return {"id": str(position_id), "stop_loss": {"stop_price": str(stop), "order_type": "stop_market"}}


def _post(path: str, params: dict, opener, creds) -> dict:
    if path not in ALLOWED:
        raise OrderError(f"refused: {path} is not the position stop loss endpoint")
    key, secret = creds or credentials()
    if not key or not secret:
        raise OrderError("no trade key: COINDCX_TRADE_KEY / COINDCX_TRADE_SECRET are not set in bots/tradegenome_sentinel/.env")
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
