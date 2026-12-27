"""NIFTY option prices for a strategy, read-only (104_RSI_5232_NIFTY.md).

  · identity: Laravel's `instrument_master` (source kotak, nse_fo; Kotak's scrip master, refreshed every morning) gives
    every listed NIFTY expiry and each contract's Kotak token. Sentinel only reads it.
  · prices: the Kotak sidecar's POST /quotes (live price, open interest, 5-level depth); its address and key come from
    Laravel's .env (KOTAK_SIDECAR_URL / KOTAK_SIDECAR_SECRET), never from source.
  · daily closes: NSE bhavcopy (Laravel's `option_chain_captures` source=bhavcopy ⨝ `option_chain_strikes`, written by
    `market:backfill-bhavcopy`) — the day-by-day prices of a trade's story (`closes`); intraday captures (source kotak /
    smartapi, the nearest expiries from Jun 2026) — its hour-by-hour prices where they exist (`captured`).
A quote here is {"token", "symbol", "ltp", "bid", "ask", "bid_qty", "ask_qty", "oi"}; bid / ask are None when the
book side is empty.
"""
from __future__ import annotations

import json
import urllib.error
import urllib.request
from datetime import date, timedelta

from bots.tradegenome_sentinel.store import db

UNDERLYING = "NIFTY"
BATCH = 40  # Kotak refuses a call of exactly 50 symbols ("max value to 50"), seen 21 Nov and 27 Dec 2026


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


def closes(conn, contracts: list[tuple[str, float, str]], d0: date, d1: date) -> dict[str, dict[str, float]]:
    """NSE closing prices (bhavcopy) of the given contracts (expiry 'YYYY-MM-DD', strike, 'CE' | 'PE') on each trading
    day d0..d1: {'YYYY-MM-DD': {'<expiry>|<strike>|<typ>': price}}. A day without a price for a contract leaves it out."""
    out: dict[str, dict[str, float]] = {}
    if not contracts:
        return out
    with conn.cursor() as c:
        for e, k, typ in sorted(set(contracts)):
            col = "pe_ltp" if typ == "PE" else "ce_ltp"
            c.execute(f"SELECT DATE(cc.captured_at), s.{col} FROM option_chain_captures cc JOIN option_chain_strikes s "
                      "ON s.capture_id = cc.id WHERE cc.source='bhavcopy' AND cc.underlying=%s AND cc.expiry_date=%s "
                      "AND s.strike=%s AND cc.captured_at >= %s AND cc.captured_at < %s ORDER BY cc.captured_at",
                      (UNDERLYING, e, k, d0.isoformat(), (d1 + timedelta(days=1)).isoformat()))
            for d, px in c.fetchall():
                if px is not None:
                    out.setdefault(str(d)[:10], {})[f"{e}|{float(k):.0f}|{typ}"] = float(px)
    return out


INTRADAY_SOURCES = ("kotak", "smartapi")  # Kotak first (primary), SmartAPI where Kotak has no capture that minute


def captured(conn, contracts: list[tuple[str, float, str, int, int]]) -> dict[str, list[tuple[int, float, str]]]:
    """Intraday last prices of the given contracts (expiry, strike, typ, since_ms, until_ms: the time each was held) as
    captured live (option_chain_captures, sources INTRADAY_SOURCES): {'<expiry>|<strike>|<typ>': [(ms, price, source)]}
    oldest first, one per minute (Kotak's when both have it). Most far (quarterly) contracts have none: only the nearest
    expiries are captured."""
    from datetime import UTC, datetime  # noqa: PLC0415
    out: dict[str, list[tuple[int, float, str]]] = {}
    with conn.cursor() as c:
        for e, k, typ, since_ms, until_ms in sorted(set(contracts)):
            lo = datetime.fromtimestamp(since_ms / 1000, UTC).strftime("%Y-%m-%d %H:%M:%S")
            hi = datetime.fromtimestamp(until_ms / 1000, UTC).strftime("%Y-%m-%d %H:%M:%S")
            col = "pe_ltp" if typ == "PE" else "ce_ltp"
            c.execute(f"SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', cc.captured_at) * 1000, s.{col}, cc.source "
                      "FROM option_chain_captures cc JOIN option_chain_strikes s ON s.capture_id = cc.id "
                      "WHERE cc.underlying=%s AND cc.expiry_date=%s AND cc.source IN %s AND cc.captured_at >= %s "
                      "AND cc.captured_at < %s AND s.strike=%s ORDER BY cc.captured_at",
                      (UNDERLYING, e, INTRADAY_SOURCES, lo, hi, k))
            by_min: dict[int, tuple[int, float, str]] = {}
            for ms, px, src in c.fetchall():
                if px is None or float(px) <= 0:
                    continue
                m = int(ms) // 60_000 * 60_000
                if m not in by_min or (src == "kotak" and by_min[m][2] != "kotak"):
                    by_min[m] = (int(ms), float(px), str(src))
            if by_min:
                key = f"{e}|{float(k):.0f}|{typ}"
                out[key] = sorted({**{x[0]: x for x in out.get(key, [])}, **{x[0]: x for x in by_min.values()}}.values())
    return out
