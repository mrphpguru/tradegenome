"""A broker behind its sidecar (broker/__init__.py). Kotak and Fyers answer in the same words (sidecar/orders.py,
sidecar-fyers/orders.py), so there is one client; what differs is in config/live_orders.json › brokers and in the two
small classes at the end. Contracts come from the broker's own list (instrument_master, refreshed every morning)."""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import date

from bots.tradegenome_sentinel.broker import Refused, Unknown, rules
from bots.tradegenome_sentinel.options import catalog
from bots.tradegenome_sentinel.store import db

TIMEOUT_S = 15


class Sidecar:
    name = label = url_key = secret_key = ""
    url_default: str | None = None

    def __init__(self, conn=None, http=None) -> None:
        self._conn, self.http = conn, http or self._http

    def _http(self, method: str, path: str, body: dict | None = None) -> tuple[int, dict]:
        env = db._read_env(db.LARAVEL_ENV)
        url, key = env.get(self.url_key) or self.url_default, env.get(self.secret_key)
        if not url or not key:
            raise Refused(f"the {self.label} sidecar's address or key is missing in Laravel's .env")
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
            raise RuntimeError(f"{self.label} could not be read ({out.get('detail') or code})")
        return out[key]

    def _send(self, path: str, body: dict) -> dict:
        """Only 200 is a yes and only 409 / 401 / 422 a no; everything else leaves the order's fate open."""
        try:
            code, out = self.http("POST", path, body)
        except Refused:
            raise
        except Exception as e:  # noqa: BLE001 - a lost connection after sending says nothing about the order
            raise Unknown(f"no answer from the {self.label} sidecar: {type(e).__name__}") from e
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

    def funds(self, venue: str = "nse") -> float:
        """The money free for new trades on this exchange."""
        return float(self._read("/funds", "available_inr")[venue])

    def rules(self) -> dict:
        return rules.load()["brokers"][self.name]

    def contract(self, leg: dict, underlying: str, size: str | None = None) -> dict:
        """The leg's own contract in the broker's list. Anything but exactly one match is refused, never guessed."""
        und = catalog.underlying(underlying) or {}
        b, venue = self.rules(), und.get("venue") or ""
        if venue not in b["segments"]:
            raise Refused(f"no {self.label} order rules for {underlying}")
        name, day = str(size or und["chain"]), date.fromisoformat(leg["expiry"])
        fut = leg["kind"] == "FUT"
        sql = ("SELECT instrument_token, symbol, lot_size, tick_size, expiry_date FROM instrument_master WHERE source=%s AND exchange=%s "
               "AND name=%s AND is_active=1 AND ")
        args: tuple = (self.name, b["list_exchange"][venue], name)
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
            raise Refused(f"{name} {leg['expiry']} {leg.get('strike') or ''} {leg['kind']}: {len(rows)} contracts in {self.label}'s list")
        tok, sym, lot, tick, exp = rows[0]
        if not lot or not tick:
            raise Refused(f"{sym}: no lot or tick size in {self.label}'s list")
        return {"token": str(tok), "symbol": str(sym), "segment": b["segments"][venue], "lot": int(lot), "tick": float(tick) / b["tick_per_rupee"],
                "product": b["product"], "counts": b["quantity"][venue], "expiry": str(exp)[:10]}


class Kotak(Sidecar):
    name, label, url_key, secret_key = "kotak", "Kotak", "KOTAK_SIDECAR_URL", "KOTAK_SIDECAR_SECRET"

    def quotes(self, contracts: list[dict]) -> dict[str, dict]:
        from bots.tradegenome_sentinel.options import kotak_chain
        if not contracts:
            return {}
        code, got = self.http("POST", "/quotes", {"instruments": [{"exchange_segment": c["segment"], "instrument_token": c["token"]} for c in contracts], "quote_type": "all"})
        if code != 200:
            raise RuntimeError(f"Kotak prices could not be read ({got.get('detail') or code})")
        rows = [kotak_chain.normalise(q) for q in got.get("quotes") or []]
        return {r["token"]: {k: r[k] for k in ("bid", "ask", "ltp")} for r in rows}


class Fyers(Sidecar):
    name, label, url_key, secret_key, url_default = "fyers", "Fyers", "FYERS_SIDECAR_HOST", "FYERS_SIDECAR_SECRET", "http://127.0.0.1:8766"
    QUOTE_GAP_S, BUSY_WAIT_S, TRIES = 0.5, 1.5, 3  # the plan allows 5 calls a second for the whole account; the price capture uses it too
    sleep = staticmethod(time.sleep)
    _last = 0.0

    def _ask_quotes(self, symbols: str) -> tuple[int, dict]:
        """At most 2 calls a second from here, and a call refused for speed is asked again: it only reads."""
        for left in reversed(range(self.TRIES)):
            self.sleep(max(0.0, self._last + self.QUOTE_GAP_S - time.monotonic()))
            code, got = self.http("GET", "/quotes?" + urllib.parse.urlencode({"symbols": symbols}))
            self._last = time.monotonic()
            busy = code == 429 or got.get("code") == 429 or "limit" in str(got.get("message") or got.get("detail") or "").lower()
            if not busy or not left:
                break
            self.sleep(self.BUSY_WAIT_S)
        return code, got

    def quotes(self, contracts: list[dict]) -> dict[str, dict]:
        if not contracts:
            return {}
        by = {c["symbol"]: c["token"] for c in contracts}
        code, got = self._ask_quotes(",".join(by))
        if code != 200 or got.get("s") != "ok":
            raise RuntimeError(f"Fyers prices could not be read ({got.get('message') or got.get('detail') or code})")
        out = {}
        for r in got.get("d") or []:
            v = r.get("v") or {}
            if r.get("n") in by:
                out[by[r["n"]]] = {"bid": float(v.get("bid") or 0) or None, "ask": float(v.get("ask") or 0) or None, "ltp": float(v.get("lp") or 0) or None}
        return out


def chosen(cfg: dict | None = None) -> Sidecar:
    """The broker of the Auto trade page. Changing it never moves an open trade: each keeps its own."""
    b = (cfg or rules.load())["broker"]
    return named(b.get("use") or b["default"])


def named(name: str) -> Sidecar:
    return {"kotak": Kotak, "fyers": Fyers}[name]()
