"""Kotak Neo broker sidecar (FastAPI).

Internal service. Every endpoint requires the shared secret in the
`X-Sidecar-Key` header — only Laravel knows it. Run with:

    uvicorn main:app --host 127.0.0.1 --port 8765
"""
from __future__ import annotations

import logging

import urllib3.util.connection
from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel

import neo_client
import orders
import ws_discovery
from config import config

logging.basicConfig(level=logging.INFO)
logger = logging.getLogger("kotak-sidecar")

# Orders are taken only from the registered address, the T40's IPv4: never leave over its changing IPv6 (doc 115 §7;
# CoinDCX refused exactly that on 22 Dec 2026).
urllib3.util.connection.HAS_IPV6 = False

app = FastAPI(title="TradeGenome Kotak Neo sidecar", version="KN-1")


def require_secret(x_sidecar_key: str | None = Header(default=None)) -> None:
    if not config.SHARED_SECRET or x_sidecar_key != config.SHARED_SECRET:
        raise HTTPException(status_code=401, detail="bad or missing X-Sidecar-Key")


class LoginBody(BaseModel):
    totp: str | None = None


class QuotesBody(BaseModel):
    instruments: list[dict]
    quote_type: str | None = None
    raw: bool = False


@app.get("/health")
def health() -> dict:
    # Unauthenticated liveness probe (no secrets revealed).
    return {"ok": True, "service": "kotak-sidecar", "phase": "KN-1"}


@app.post("/session/login", dependencies=[Depends(require_secret)])
def session_login(body: LoginBody) -> dict:
    try:
        return neo_client.login(totp_override=body.totp)
    except Exception as exc:
        logger.exception("login failed")
        raise HTTPException(status_code=400, detail=f"login failed: {exc}")


@app.get("/session/status", dependencies=[Depends(require_secret)])
def session_status() -> dict:
    return neo_client.status()


@app.post("/session/logout", dependencies=[Depends(require_secret)])
def session_logout() -> dict:
    neo_client.logout()
    return {"connected": False}


@app.get("/positions", dependencies=[Depends(require_secret)])
def get_positions(raw: bool = False) -> dict:
    try:
        return {"positions": neo_client.positions(raw=raw)}
    except Exception as exc:
        logger.exception("positions failed")
        raise HTTPException(status_code=502, detail=f"positions failed: {exc}")


@app.get("/tradebook", dependencies=[Depends(require_secret)])
def get_tradebook(raw: bool = False) -> dict:
    try:
        return {"trades": neo_client.tradebook(raw=raw)}
    except Exception as exc:
        logger.exception("tradebook failed")
        raise HTTPException(status_code=502, detail=f"tradebook failed: {exc}")


@app.get("/orderbook", dependencies=[Depends(require_secret)])
def get_orderbook() -> dict:
    try:
        return {"orders": neo_client.orderbook()}
    except Exception as exc:
        logger.exception("orderbook failed")
        raise HTTPException(status_code=502, detail=f"orderbook failed: {exc}")


class OrderBody(BaseModel):
    segment: str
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


def _order_call(fn, *args) -> dict:
    """409 = a clear no, nothing sent. 504 = no clear answer: read the order book, never send again."""
    try:
        return fn(*args)
    except orders.Refused as exc:
        raise HTTPException(status_code=409, detail=str(exc))
    except orders.Unknown as exc:
        raise HTTPException(status_code=504, detail=str(exc))


@app.get("/orders", dependencies=[Depends(require_secret)])
def get_orders() -> dict:
    try:
        return {"enabled": config.ORDERS_ENABLED, "orders": orders.orders()}
    except Exception as exc:
        logger.exception("orders failed")
        raise HTTPException(status_code=502, detail=f"orders failed: {exc}")


@app.post("/orders/place", dependencies=[Depends(require_secret)])
def place_order(body: OrderBody) -> dict:
    return _order_call(orders.place, body.model_dump())


@app.post("/orders/cancel", dependencies=[Depends(require_secret)])
def cancel_order(body: CancelBody) -> dict:
    return _order_call(orders.cancel, body.order_id)


@app.get("/positions/net", dependencies=[Depends(require_secret)])
def get_net_positions() -> dict:
    try:
        return {"positions": orders.net_positions()}
    except Exception as exc:
        logger.exception("net positions failed")
        raise HTTPException(status_code=502, detail=f"net positions failed: {exc}")


@app.get("/funds", dependencies=[Depends(require_secret)])
def get_funds() -> dict:
    try:
        return orders.funds()
    except Exception as exc:
        logger.exception("funds failed")
        raise HTTPException(status_code=502, detail=f"funds failed: {exc}")


class MarginBody(BaseModel):
    segment: str
    token: str
    price: float
    quantity: int
    side: str = "buy"


@app.post("/margin", dependencies=[Depends(require_secret)])
def get_margin(body: MarginBody) -> dict:
    """Read only: what an order would need. No order is sent."""
    try:
        return orders.margin(**body.model_dump())
    except orders.Refused as exc:
        raise HTTPException(status_code=409, detail=str(exc))
    except Exception as exc:
        logger.exception("margin failed")
        raise HTTPException(status_code=502, detail=f"margin failed: {exc}")


@app.get("/holdings", dependencies=[Depends(require_secret)])
def get_holdings() -> dict:
    try:
        return {"holdings": neo_client.holdings()}
    except Exception as exc:
        logger.exception("holdings failed")
        raise HTTPException(status_code=502, detail=f"holdings failed: {exc}")


@app.get("/scripmaster", dependencies=[Depends(require_secret)])
def get_scripmaster() -> dict:
    try:
        return neo_client.scrip_master_paths()
    except Exception as exc:
        logger.exception("scripmaster failed")
        raise HTTPException(status_code=502, detail=f"scripmaster failed: {exc}")


@app.post("/quotes", dependencies=[Depends(require_secret)])
def get_quotes(body: QuotesBody) -> dict:
    try:
        return {"quotes": neo_client.quotes(body.instruments, body.quote_type, raw=body.raw)}
    except Exception as exc:
        logger.exception("quotes failed")
        raise HTTPException(status_code=502, detail=f"quotes failed: {exc}")


# --------------------------------------------------------------------------- #
# Streaming (Step 4) — runtime-enabled, no restart. Reuses the EXISTING session #
# (no re-login), runs the WS in a background thread alongside REST capture.      #
# --------------------------------------------------------------------------- #
_stream: ws_discovery.Discovery | None = None


@app.post("/stream/subscribe", dependencies=[Depends(require_secret)])
def stream_subscribe() -> dict:
    """Start passive WS discovery on the live session. Idempotent — a second call is a no-op."""
    global _stream
    try:
        client = neo_client._client()   # raises if the session isn't established yet
    except Exception as exc:
        raise HTTPException(status_code=400, detail=f"not connected: {exc}")
    if _stream is None:
        _stream = ws_discovery.Discovery(client)
        _stream.start()
        logger.info("WS streaming started (discovery)")
    return {"streaming": True, **_stream.status()}


@app.get("/stream/status", dependencies=[Depends(require_secret)])
def stream_status() -> dict:
    if _stream is None:
        return {"streaming": False}
    return {"streaming": True, **_stream.status()}


@app.post("/stream/stop", dependencies=[Depends(require_secret)])
def stream_stop() -> dict:
    global _stream
    if _stream is not None:
        _stream.stop()
    return {"streaming": False}


if __name__ == "__main__":  # the service entry: host and port from the sidecar's config, never from the unit file
    import uvicorn

    uvicorn.run(app, host=config.HOST, port=config.PORT, ws="none")
