"""Fyers market-data sidecar — a thin FastAPI wrapper over the Fyers SDK.

Sibling of the Kotak sidecar, fully isolated: own venv, own port (8766), own shared secret. Every
endpoint requires the X-Sidecar-Key header (FYERS_SIDECAR_SECRET). It exposes the internal shape
Laravel already expects from a broker sidecar — /session/status, /quotes, /optionchain, /history —
so the app side can treat Fyers like any other provider.

Run: uvicorn main:app --host 127.0.0.1 --port 8766
"""
import time

import requests
import urllib3.util.connection
from fastapi import FastAPI, Header, HTTPException, Query
from fyers_apiv3 import fyersModel
from pydantic import BaseModel, Field

import auto_login
import config
import orders
import token_manager

# Orders are taken only from the registered address, the T40's IPv4: never leave over its changing IPv6 (doc 115 §7;
# CoinDCX refused exactly that on 22 Dec 2026).
urllib3.util.connection.HAS_IPV6 = False

app = FastAPI(title="TradeGenome Fyers Sidecar")


def _auth(key: str | None) -> None:
    if not config.SECRET or key != config.SECRET:
        raise HTTPException(status_code=401, detail="bad or missing X-Sidecar-Key")


def _client() -> fyersModel.FyersModel:
    return fyersModel.FyersModel(client_id=config.CLIENT_ID, token=token_manager.access_token(), is_async=False)


# The Laravel side checks the session before every history call; asking Fyers for the profile each time doubled our
# Fyers requests (23 Nov, doc 17 Z2). The answer is kept 60 s; a failed check is never kept.
_STATUS_TTL_S = 60
_status_cache: dict = {"at": 0.0, "connected": False}


@app.get("/session/status")
def session_status(x_sidecar_key: str | None = Header(default=None)):
    _auth(x_sidecar_key)
    st = token_manager.status()
    connected = False
    if st["has_token"]:
        now = time.monotonic()
        if _status_cache["connected"] and now - _status_cache["at"] < _STATUS_TTL_S:
            connected = True
        else:
            try:
                connected = _client().get_profile().get("s") == "ok"
            except Exception:
                connected = False
            _status_cache.update(at=now, connected=connected)
    return {"connected": connected, **st}


@app.get("/quotes")
def quotes(symbols: str = Query(...), x_sidecar_key: str | None = Header(default=None)):
    """symbols: comma-separated Fyers symbols, e.g. NSE:NIFTY50-INDEX,NSE:NIFTY2572424800CE"""
    _auth(x_sidecar_key)
    try:
        return _client().quotes({"symbols": symbols})
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers quotes failed: {e}")


@app.get("/optionchain")
def optionchain(
    symbol: str = Query(...),
    strikecount: int = Query(default=25),
    timestamp: str = Query(default=""),
    x_sidecar_key: str | None = Header(default=None),
):
    """Native Fyers option chain — one request returns the whole chain with OI per strike."""
    _auth(x_sidecar_key)
    try:
        return _client().optionchain({"symbol": symbol, "strikecount": strikecount, "timestamp": timestamp})
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers optionchain failed: {e}")


@app.get("/history")
def history(
    symbol: str = Query(...),
    resolution: str = Query(default="5"),
    range_from: str = Query(...),
    range_to: str = Query(...),
    x_sidecar_key: str | None = Header(default=None),
):
    """Historical candles — the gap Kotak has none of and SmartAPI key-gates."""
    _auth(x_sidecar_key)
    try:
        return _client().history({
            "symbol": symbol, "resolution": resolution, "date_format": "1",
            "range_from": range_from, "range_to": range_to, "cont_flag": "1",
        })
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers history failed: {e}")


@app.get("/market-status")
def market_status(x_sidecar_key: str | None = Header(default=None)):
    """Fyers' own word on which exchange segments are open now (OPEN / CLOSE / POSTCLOSE ...). The Feed Guard keeps the
    trading calendar from it: an exchange that says closed on a weekday it should trade is a holiday (owner 24 Nov 2026)."""
    _auth(x_sidecar_key)
    try:
        return _client().market_status()
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers market_status failed: {e}")


class MarginOrder(BaseModel):
    symbol: str
    qty: int = Field(gt=0)
    side: int
    type: int = 2
    productType: str = "MARGIN"
    limitPrice: float = 0.0
    stopLoss: float = 0.0


class MarginBody(BaseModel):
    orders: list[MarginOrder] = Field(min_length=1, max_length=20)


@app.post("/margin")
def margin(body: MarginBody, x_sidecar_key: str | None = Header(default=None)):
    """The margin a basket of futures and options needs, hedge benefit included (Fyers span_margin). A calculation only:
    it places no order and ignores open positions. The SDK has no call for it, so it is asked over HTTP."""
    _auth(x_sidecar_key)
    def ask(force: bool) -> dict:
        return requests.post(config.MARGIN_URL, json={"data": [o.model_dump() for o in body.orders]}, timeout=5,
                             headers={"Authorization": f"{config.CLIENT_ID}:{token_manager.access_token(force=force)}"}).json()
    try:
        d = ask(False)
        return ask(True) if d.get("code") == -8 else d  # -8 = token expired (seen on a Saturday, 26 Dec 2026): one new login
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers margin failed: {type(e).__name__}")


class OrderBody(BaseModel):
    symbol: str
    side: str
    type: str
    product: str
    quantity: int
    max_quantity: int
    price: float
    trigger: float | None = None
    tag: str


class CancelBody(BaseModel):
    order_id: str


def _order_call(fn, *args):
    """409 = a clear no, nothing sent. 504 = no clear answer: read the order book, never send again. 502 = not read."""
    try:
        return fn(_client(), *args)
    except orders.Refused as e:
        raise HTTPException(status_code=409, detail=str(e))
    except orders.Unknown as e:
        raise HTTPException(status_code=504, detail=str(e))
    except Exception as e:
        raise HTTPException(status_code=502, detail=f"fyers could not be read: {e}"[:240])


@app.get("/orders")
def get_orders(x_sidecar_key: str | None = Header(default=None)):
    _auth(x_sidecar_key)
    return {"enabled": orders.enabled(), "orders": _order_call(orders.orders)}


@app.get("/positions/net")
def get_net_positions(x_sidecar_key: str | None = Header(default=None)):
    _auth(x_sidecar_key)
    return {"positions": _order_call(orders.net_positions)}


@app.get("/funds")
def get_funds(x_sidecar_key: str | None = Header(default=None)):
    _auth(x_sidecar_key)
    return _order_call(orders.funds)


@app.post("/orders/place")
def place_order(body: OrderBody, x_sidecar_key: str | None = Header(default=None)):
    """Off unless FYERS_ORDERS_ENABLED=true (doc 115): the owner's switch."""
    _auth(x_sidecar_key)
    return _order_call(orders.place, body.model_dump())


@app.post("/orders/cancel")
def cancel_order(body: CancelBody, x_sidecar_key: str | None = Header(default=None)):
    _auth(x_sidecar_key)
    return _order_call(orders.cancel, body.order_id)


@app.get("/health")
def health():
    """Unauthenticated liveness — is the process up (says nothing about the Fyers session)."""
    return {"ok": True, "service": "fyers-sidecar", "port": config.PORT}


@app.post("/session/login")
def session_login(x_sidecar_key: str | None = Header(default=None)):
    """Unattended headless TOTP login — the daily hands-off path (no browser, no human).

    Called by the scheduled `fyers:connect` before market open and by the Feed Status panel. Forces
    a fresh mint via the TOTP flow (send_login_otp -> verify_otp -> verify_pin -> auth_code).
    """
    _auth(x_sidecar_key)
    if not auto_login.can_login():
        raise HTTPException(
            status_code=400,
            detail="TOTP login not configured — need FYERS_PIN + FYERS_TOTP_SECRET and FYERS_FY_ID (or a prior token)",
        )
    try:
        auto_login.login()
    except Exception as e:
        raise HTTPException(status_code=400, detail=f"fyers TOTP login failed: {e}")
    return {"logged_in": True, "via": "totp", **token_manager.status()}


@app.post("/session/activate")
def session_activate(x_sidecar_key: str | None = Header(default=None)):
    """Mint an access token however it can — TOTP login, refresh, or a stored browser auth code.

    Called by the admin Feed Status panel: if TOTP is configured this is fully hands-off; otherwise
    it consumes the authcode.json the callback route wrote after a one-time browser login.
    """
    _auth(x_sidecar_key)
    try:
        token_manager.access_token(force=True)  # TOTP login / refresh / bootstrap as available
    except Exception as e:
        raise HTTPException(status_code=400, detail=str(e))
    return {"activated": True, **token_manager.status()}


if __name__ == "__main__":  # the service entry: host and port from the sidecar's config, never from the unit file
    import uvicorn

    uvicorn.run(app, host=config.HOST, port=config.PORT, ws="none")
