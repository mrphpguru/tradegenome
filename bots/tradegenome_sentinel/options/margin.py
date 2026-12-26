"""THE margin calculator (SC-1 R19 library first; owner 26 Dec 2026: "automate minimum margin for any strategy", "make
calculator in a way to reuse everywhere"). Give it priced legs (options/position.open_legs), get the money they need:

  · broker    the broker's own calculator, every leg in one basket so a hedge counts (Fyers through sidecar-fyers
              POST /margin). Today's margin only; a calculation, never an order. Off until config says enabled.
  · estimate  our scan of the same legs with config/margin_rules.json's rates. Works for any day, so a backtest can use
              it, and it answers whenever the broker does not.

The answer always says which one it is. Crypto positions: perp_rules.margin_of (value ÷ leverage). Rates, switches and
venues live in config/margin_rules.json; option values come from options/pricing.py, never a second formula.
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.request
from datetime import date
from functools import lru_cache

from bots.tradegenome_sentinel.options import catalog, pricing

_kept: dict[str, tuple[float, dict]] = {}
_down_until = 0.0


@lru_cache(maxsize=1)
def rules() -> dict:
    return json.loads((catalog.CONFIG / "margin_rules.json").read_text(encoding="utf-8"))


def _sign(lg: dict) -> int:
    return 1 if lg["side"] == "buy" else -1


def premium(legs: list[dict]) -> float:
    """What the option legs cost to open: above 0 = paid, below 0 = taken."""
    return sum(_sign(lg) * lg["entry"] * lg["qty"] for lg in legs if lg["kind"] != "FUT")


def _answer(legs: list[dict], kind: str, source: str, total: float, **more) -> dict:
    paid = max(0.0, premium(legs))
    return {"kind": kind, "source": source, "margin_inr": round(total, 2), "premium_inr": round(paid, 2),
            "needed_inr": round(total + paid, 2), **more}


# ---- our estimate ------------------------------------------------------------------------------------------------------

def _moved(legs: list[dict], vol: float) -> list[dict]:
    return [lg if lg["kind"] == "FUT" else {**lg, "iv": max((lg.get("iv") or 0.0) + vol, 0.01)} for lg in legs]


def _value(legs: list[dict], price: float) -> float:
    """The position's profit or loss at `price`, each leg with its own days left."""
    return sum(pricing.position_pnl([lg], price, max(float(lg.get("days") or 0.0), 0.0)) for lg in legs)


def scan_loss(legs: list[dict], spot: float, scan_pct: float) -> float:
    """The worst loss over the scan's price and volatility moves, from today's value."""
    s = rules()["scan"]
    base, rng, worst = _value(legs, spot), spot * scan_pct / 100, 0.0
    for vol in (-s["vol_points"] / 100, s["vol_points"] / 100):
        moved = _moved(legs, vol)
        for step in s["steps"]:
            for way in (-1, 1):
                worst = max(worst, base - _value(moved, spot + way * step * rng))
    x = s["extreme"]
    for way in (-1, 1):
        worst = max(worst, x["cover"] * (base - _value(legs, max(spot + way * x["ranges"] * rng, 0.01))))
    return worst


def estimate(legs: list[dict], spot: float, underlying: str) -> dict | None:
    """Our own margin for the legs at `spot`; None for an underlying with no rate in the library."""
    r = rules()["rates"].get(underlying)
    if not isinstance(r, dict) or not legs or not spot:
        return None
    if all(lg["side"] == "buy" and lg["kind"] != "FUT" for lg in legs):
        return _answer(legs, "estimate", "our estimate", 0.0, span_inr=0.0, exposure_inr=0.0, rates_as_of=rules()["rates"]["as_of"])
    sold = -sum(_sign(lg) * lg["qty"] * pricing.leg_value(lg, spot, max(float(lg.get("days") or 0.0), 0.0))
                for lg in legs if lg["kind"] != "FUT")
    span = max(0.0, scan_loss(legs, spot, r["scan_pct"]) + sold)
    exposure = 0.0
    for lg in legs:
        if lg["kind"] != "FUT" and lg["side"] == "buy":
            continue
        pct = r["exposure_pct"]
        if lg["kind"] != "FUT" and float(lg.get("days") or 0.0) < 1:
            pct += r["expiry_day_pct"]
        exposure += spot * lg["qty"] * pct / 100
    return _answer(legs, "estimate", "our estimate", span + exposure, span_inr=round(span, 2), exposure_inr=round(exposure, 2),
                   rates_as_of=rules()["rates"]["as_of"])


def at_entry(legs: list[dict], underlying: str) -> float | None:
    """The money a tested trade's position needed at its entry, by today's rates (our estimate; a broker has no past).
    legs as options/position.run leaves them: entry, entry_ms, iv, expiry, atm_ref."""
    from bots.tradegenome_sentinel.options import history
    und = catalog.underlying(underlying)
    refs = [float(lg["entry"] if lg["kind"] == "FUT" else lg.get("atm_ref") or 0) for lg in legs or []]
    spot = next((lg["entry"] for lg in legs or [] if lg["kind"] == "FUT"), None) or next((x for x in refs if x), None)
    if und is None or not spot:
        return None
    dated = [{**lg, "strike": lg.get("strike") or 0.0, "iv": lg.get("iv") or 0.0, "days": max(
        history.expiry_ms(date.fromisoformat(lg["expiry"]), und.get("venue", "nse")) - int(lg["entry_ms"]), 0) / 86_400_000} for lg in legs]
    got = estimate(dated, float(spot), underlying)
    return got and got["needed_inr"]


# ---- the broker's calculator -------------------------------------------------------------------------------------------

def orders(conn, legs: list[dict], und: dict) -> list[dict] | None:
    """The legs as Fyers orders on the MAIN contract, buys first; None when a contract is not in Fyers' own list
    (instrument_master source fyers, refreshed every morning)."""
    v = rules()["venues"][und.get("venue", "nse")]
    main = catalog.per_point(und)
    out = []
    for lg in sorted(legs, key=lambda x: x["side"] != "buy"):
        with conn.cursor() as c:
            if lg["kind"] == "FUT":
                c.execute("SELECT symbol FROM instrument_master WHERE source='fyers' AND exchange=%s AND name=%s AND is_active=1 "
                          "AND instrument_type IN ('FUTIDX','FUTCOM') AND expiry_date >= %s ORDER BY expiry_date LIMIT 1",
                          (v["exchange"], und["chain"], date.fromisoformat(lg["expiry"])))
            else:
                c.execute("SELECT symbol FROM instrument_master WHERE source='fyers' AND exchange=%s AND name=%s AND is_active=1 "
                          "AND expiry_date=%s AND strike_price=%s AND option_type=%s LIMIT 1",
                          (v["exchange"], und["chain"], date.fromisoformat(lg["expiry"]), lg["strike"], lg["kind"]))
            row = c.fetchone()
        if not row:
            return None
        out.append({"symbol": str(row[0]), "qty": lg["lots"] if v["qty"] == "lots" else int(lg["lots"] * main),
                    "side": _sign(lg), "type": 2, "productType": "MARGIN", "limitPrice": 0.0, "stopLoss": 0.0})
    return out


def _post(body: list[dict]) -> dict:
    from bots.tradegenome_sentinel.store import db
    env = db._read_env(db.LARAVEL_ENV)
    url, key = env.get("FYERS_SIDECAR_HOST") or "http://127.0.0.1:8766", env.get("FYERS_SIDECAR_SECRET")
    if not key:
        raise RuntimeError("FYERS_SIDECAR_SECRET missing in Laravel .env")
    req = urllib.request.Request(url.rstrip("/") + "/margin", data=json.dumps({"orders": body}).encode(), method="POST",
                                 headers={"Content-Type": "application/json", "X-Sidecar-Key": key})
    with urllib.request.urlopen(req, timeout=rules()["broker"]["timeout_s"]) as r:
        return json.loads(r.read().decode("utf-8"))


def broker(conn, legs: list[dict], und: dict, size: str | None = None, post=None, now: float | None = None) -> dict | None:
    """The broker's margin for the legs, or None (switched off, no contract, no answer). A smaller contract size is its
    share of the main contract's margin, the same way its prices are (owner 22 Dec 2026)."""
    global _down_until
    b = rules()["broker"]
    now = time.time() if now is None else now
    if not b["enabled"] or conn is None or len(legs) > b["max_legs"]:
        return None
    body = orders(conn, legs, und)
    if not body:
        return None
    key = json.dumps(body)
    hit = _kept.get(key)
    if (hit is None or now - hit[0] > b["keep_s"]) and now >= _down_until:
        try:
            got = (post or _post)(body)
            d = got.get("data") or {}
            if got.get("s") != "ok" or d.get("total") is None:
                raise ValueError(got.get("message") or "no total in the answer")
            hit = (now, {k: float(d.get(k) or 0.0) for k in ("span", "expo", "total", "benefit")})
        except (urllib.error.URLError, OSError, ValueError, TypeError, AttributeError, RuntimeError) as e:
            _down_until = now + b["retry_after_s"]
            print(time.strftime("%H:%M:%S"), f"margin: {b['name']} gave no answer: {type(e).__name__}: {e}"[:300], flush=True)
        else:
            _kept[key] = hit
        for k in [k for k, x in _kept.items() if now - x[0] > b["last_answer_s"]]:
            del _kept[k]
        hit = _kept.get(key)  # no new answer (an expired login): the last one for these legs, with its own date
    if hit is None:
        return None
    share = float(catalog.per_point(und, size)) / float(catalog.per_point(und))
    d = hit[1]
    return _answer(legs, "broker", b["name"], d["total"] * share, span_inr=round(d["span"] * share, 2),
                   exposure_inr=round(d["expo"] * share, 2), hedge_saving_inr=round(d["benefit"] * share, 2), at_ms=int(hit[0] * 1000))


def of(legs: list[dict], spot: float, underlying: str, size: str | None = None, conn=None, post=None) -> dict | None:
    """What a position needs today: the broker's answer, else our estimate. Each leg: side, kind, strike, expiry, lots,
    qty, entry, iv, days. For a past day call estimate(): a broker only knows today."""
    und = catalog.underlying(underlying)
    if und is None:
        return None
    return broker(conn, legs, und, size, post) or estimate(legs, spot, underlying)
