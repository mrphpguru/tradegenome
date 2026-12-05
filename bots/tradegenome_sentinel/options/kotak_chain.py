"""NIFTY option prices for a strategy, read-only (104_RSI_5232_NIFTY.md).

  · identity: Laravel's `instrument_master` (source kotak, nse_fo; Kotak's scrip master, refreshed every morning) gives
    every listed NIFTY expiry and each contract's Kotak token. Sentinel only reads it.
  · prices: the Kotak sidecar's POST /quotes (live price, open interest, 5-level depth); its address and key come from
    Laravel's .env (KOTAK_SIDECAR_URL / KOTAK_SIDECAR_SECRET), never from source.
A quote here is {"token", "symbol", "ltp", "bid", "ask", "bid_qty", "ask_qty", "oi"}; bid / ask are None when the
book side is empty.
"""
from __future__ import annotations

import json
import urllib.error
import urllib.request
from datetime import date

from bots.tradegenome_sentinel.store import db

UNDERLYING = "NIFTY"
BATCH = 50


def _env() -> dict:
    return db._read_env(db.LARAVEL_ENV)


def expiries(conn, today: date) -> list[date]:
    """Every NIFTY option expiry Kotak lists, from today on."""
    with conn.cursor() as c:
        c.execute("SELECT DISTINCT expiry_date FROM instrument_master WHERE source='kotak' AND exchange='nse_fo' "
                  "AND instrument_type='OPTIDX' AND symbol LIKE %s AND expiry_date >= %s ORDER BY expiry_date",
                  (UNDERLYING + "%", today))
        return [r[0] if isinstance(r[0], date) else date.fromisoformat(str(r[0])[:10]) for r in c.fetchall()]


def tokens(conn, expiry: date, strikes: list[float], typs: tuple[str, ...] = ("CE", "PE")) -> dict[tuple[float, str], dict]:
    """(strike, type) → {"token", "symbol"} for one expiry."""
    if not strikes:
        return {}
    marks = ",".join(["%s"] * len(strikes))
    with conn.cursor() as c:
        c.execute(f"SELECT strike_price, option_type, instrument_token, symbol FROM instrument_master WHERE source='kotak' "
                  f"AND exchange='nse_fo' AND instrument_type='OPTIDX' AND symbol LIKE %s AND expiry_date = %s "
                  f"AND strike_price IN ({marks})", (UNDERLYING + "%", expiry, *strikes))
        rows = c.fetchall()
    return {(float(k), str(t).upper()): {"token": str(tok), "symbol": sym} for k, t, tok, sym in rows
            if str(t).upper() in typs and str(sym).upper().startswith(UNDERLYING) and not str(sym).upper().startswith("NIFTYNXT")}


def _side(depth: dict | None, key: str) -> tuple[float | None, int | None]:
    for lvl in (depth or {}).get(key) or []:
        p = float(lvl.get("price") or 0)
        if p > 0:
            return p, int(lvl.get("quantity") or 0)
    return None, None


def normalise(q: dict) -> dict:
    bid, bq = _side(q.get("depth"), "buy")
    ask, aq = _side(q.get("depth"), "sell")
    ltp = float(q.get("ltp") or 0) or None
    return {"token": str(q.get("token")), "symbol": q.get("symbol"), "ltp": ltp, "bid": bid, "ask": ask,
            "bid_qty": bq, "ask_qty": aq, "oi": q.get("oi")}


def quotes(tokens_: list[str], timeout: float = 20) -> dict[str, dict]:
    """token → quote, through the Kotak sidecar. Raises RuntimeError when the sidecar cannot answer."""
    env = _env()
    url, key = env.get("KOTAK_SIDECAR_URL"), env.get("KOTAK_SIDECAR_SECRET")
    if not url or not key:
        raise RuntimeError("KOTAK_SIDECAR_URL / KOTAK_SIDECAR_SECRET missing in Laravel .env")
    out: dict[str, dict] = {}
    for i in range(0, len(tokens_), BATCH):
        body = json.dumps({"instruments": [{"exchange_segment": "nse_fo", "instrument_token": t} for t in tokens_[i:i + BATCH]],
                           "quote_type": "all"}).encode()
        req = urllib.request.Request(url.rstrip("/") + "/quotes", data=body, method="POST",
                                     headers={"Content-Type": "application/json", "X-Sidecar-Key": key})
        try:
            with urllib.request.urlopen(req, timeout=timeout) as r:
                data = json.loads(r.read().decode("utf-8"))
        except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
            raise RuntimeError(f"Kotak quotes failed: {type(e).__name__}: {e}"[:300]) from e
        for q in data.get("quotes") or []:
            n = normalise(q)
            out[n["token"]] = n
    return out


def chain(conn, expiry: date, strikes: list[float], typs: tuple[str, ...] = ("CE", "PE"), get=quotes) -> dict[float, dict]:
    """strike → {"CE": quote, "PE": quote} (with "token" / "symbol") for one expiry."""
    ids = tokens(conn, expiry, strikes, typs)
    qs = get([v["token"] for v in ids.values()]) if ids else {}
    out: dict[float, dict] = {}
    for (k, t), v in ids.items():
        q = qs.get(v["token"])
        if q:
            out.setdefault(k, {})[t] = {**q, "symbol": v["symbol"]}
    return out


def one(conn, expiry: date, strike: float, typ: str, get=quotes) -> dict | None:
    return (chain(conn, expiry, [strike], (typ,), get).get(strike) or {}).get(typ)
