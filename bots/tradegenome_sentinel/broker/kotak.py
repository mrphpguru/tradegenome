"""Kotak Neo as a broker (broker/__init__.py), through the sidecar (sidecar/orders.py): address and key from Laravel's
.env like options/kotak_chain.py. Contracts come from Kotak's own list (instrument_master, refreshed every morning)."""
from __future__ import annotations

import json
import urllib.error
import urllib.request
from datetime import date

from bots.tradegenome_sentinel.broker import Refused, Unknown, rules
from bots.tradegenome_sentinel.options import catalog, kotak_chain
from bots.tradegenome_sentinel.store import db

TIMEOUT_S = 15
TICK_PAISE = 100  # Kotak's list holds the tick in paise (NIFTY option 5.0 = ₹0.05; read on the T40, 27 Dec 2026)


class Kotak:
    name = "kotak"

    def __init__(self, conn=None, http=None) -> None:
        self._conn, self.http = conn, http or self._http

    def _http(self, method: str, path: str, body: dict | None = None) -> tuple[int, dict]:
        env = db._read_env(db.LARAVEL_ENV)
        url, key = env.get("KOTAK_SIDECAR_URL"), env.get("KOTAK_SIDECAR_SECRET")
        if not url or not key:
            raise Refused("the Kotak sidecar's address or key is missing in Laravel's .env")
        req = urllib.request.Request(url.rstrip("/") + path, method=method, headers={"Content-Type": "application/json", "X-Sidecar-Key": key},
                                     data=None if body is None else json.dumps(body).encode())
        try:
            with urllib.request.urlopen(req, timeout=TIMEOUT_S) as r:
                return r.status, json.loads(r.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            try:
                return e.code, json.loads(e.read().decode("utf-8"))
            except ValueError:
                return e.code, {}

    def _read(self, path: str, key: str):
        code, out = self.http("GET", path)
        if code != 200 or key not in out:
            raise RuntimeError(f"Kotak could not be read ({out.get('detail') or code})")
        return out[key]

    def _send(self, path: str, body: dict) -> dict:
        """Only 200 is a yes and only 409 / 401 / 422 a no; everything else leaves the order's fate open."""
        try:
            code, out = self.http("POST", path, body)
        except Refused:
            raise
        except Exception as e:  # noqa: BLE001 - a lost connection after sending says nothing about the order
            raise Unknown(f"no answer from the Kotak sidecar: {type(e).__name__}") from e
        if code == 200 and out.get("order_id"):
            return out
        why = str(out.get("detail") or f"HTTP {code}")[:240]
        raise (Refused if code in (401, 409, 422) else Unknown)(why)

    def place(self, o: dict) -> str:
        return str(self._send("/orders/place", o)["order_id"])

    def cancel(self, order_id: str) -> None:
        self._send("/orders/cancel", {"order_id": str(order_id)})

    def orders(self) -> list[dict]:
        return self._read("/orders", "orders")

    def positions(self) -> dict[str, int]:
        out: dict[str, int] = {}
        for p in self._read("/positions/net", "positions"):
            out[str(p["token"])] = out.get(str(p["token"]), 0) + int(p["net"])
        return out

    def orders_on(self) -> bool:
        return self._read("/orders", "enabled") is True

    def funds(self) -> float:
        return float(self._read("/funds", "available_inr"))

    def quotes(self, contracts: list[dict]) -> dict[str, dict]:
        out: dict[str, dict] = {}
        if not contracts:
            return out
        body = {"instruments": [{"exchange_segment": c["segment"], "instrument_token": c["token"]} for c in contracts], "quote_type": "all"}
        code, got = self.http("POST", "/quotes", body)
        if code != 200:
            raise RuntimeError(f"Kotak prices could not be read ({got.get('detail') or code})")
        for q in got.get("quotes") or []:
            n = kotak_chain.normalise(q)
            out[n["token"]] = {k: n[k] for k in ("bid", "ask", "ltp")}
        return out

    def contract(self, leg: dict, underlying: str, size: str | None = None) -> dict:
        """The leg's own contract in Kotak's list. Anything but exactly one match is refused, never guessed."""
        und = catalog.underlying(underlying) or {}
        v = rules.load()["venues"].get(und.get("venue") or "")
        if v is None:
            raise Refused(f"no order rules for {underlying}")
        name, day = str(size or und["chain"]), date.fromisoformat(leg["expiry"])
        fut = leg["kind"] == "FUT"
        sql = ("SELECT instrument_token, symbol, lot_size, tick_size, expiry_date FROM instrument_master WHERE source='kotak' AND exchange=%s "
               "AND name=%s AND is_active=1 AND ")
        args: tuple = (v["segment"], name)
        if fut:
            sql, args = sql + "instrument_type LIKE 'FUT%%' AND expiry_date >= %s ORDER BY expiry_date LIMIT 1", (*args, day)
        else:
            sql, args = sql + "expiry_date=%s AND strike_price=%s AND option_type=%s LIMIT 2", (*args, day, leg["strike"], leg["kind"])
        if self._conn is None:
            self._conn = db.connect()
        try:
            with self._conn.cursor() as c:
                c.execute(sql, args)
                rows = c.fetchall()
            self._conn.rollback()  # end the read snapshot: the list is refreshed every morning
        except Exception:
            self._conn = None
            raise
        if len(rows) != 1:
            raise Refused(f"{name} {leg['expiry']} {leg.get('strike') or ''} {leg['kind']}: {len(rows)} contracts in Kotak's list")
        tok, sym, lot, tick, exp = rows[0]
        if not lot or not tick:
            raise Refused(f"{sym}: no lot or tick size in Kotak's list")
        return {"token": str(tok), "symbol": str(sym), "segment": v["segment"], "lot": int(lot), "tick": float(tick) / TICK_PAISE, "expiry": str(exp)[:10]}
