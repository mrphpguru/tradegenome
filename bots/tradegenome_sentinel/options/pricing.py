"""THE option pricing library (SC-1 R19 library first; config/option_rules.json › fills): Black-76 price, implied
volatility, delta and the other Greeks, the put-call-parity forward, a quote's fair price, test fills and a position's
payoff.

One owner of this maths for every engine (RSI 52/32, the multi-leg builder, replay, paper). Greeks are ESTIMATES from
the stored price (never broker truth): they pick strikes and are shown labelled "estimated"; money always uses real
prices. The builder page's sliders use a JS port (resources/js/option-payoff.js) proved equal by a cross-language test.
"""
from __future__ import annotations

import json
import math
from functools import lru_cache
from pathlib import Path

RULES = Path(__file__).resolve().parents[3] / "config" / "option_rules.json"
_P = json.loads(RULES.read_text(encoding="utf-8"))["pricing"]  # THE settings (rate, volatility bounds), shared with PHP / JS
R = float(_P["rate"])
IV_LOW, IV_HIGH, IV_STEPS = float(_P["iv_low"]), float(_P["iv_high"]), int(_P["iv_steps"])


def _n(x: float) -> float:
    return 0.5 * (1 + math.erf(x / math.sqrt(2)))


def _pdf(x: float) -> float:
    return math.exp(-x * x / 2) / math.sqrt(2 * math.pi)


def b76(f: float, k: float, t: float, v: float, call: bool) -> float:
    if v <= 0 or t <= 0:
        return max(0.0, (f - k) if call else (k - f)) * math.exp(-R * t)
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    d2 = d1 - v * math.sqrt(t)
    df = math.exp(-R * t)
    return df * (f * _n(d1) - k * _n(d2)) if call else df * (k * _n(-d2) - f * _n(-d1))


def implied(f: float, k: float, t: float, px: float, call: bool) -> float | None:
    if px <= 0 or f <= 0 or k <= 0 or t <= 0:
        return None
    lo, hi = IV_LOW, IV_HIGH
    if px <= b76(f, k, t, lo, call) or px >= b76(f, k, t, hi, call):
        return None
    for _ in range(IV_STEPS):
        m = (lo + hi) / 2
        if b76(f, k, t, m, call) < px:
            lo = m
        else:
            hi = m
    return (lo + hi) / 2


def delta(f: float, k: float, t: float, v: float, call: bool) -> float:
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    return math.exp(-R * t) * (_n(d1) if call else _n(d1) - 1)


def greeks(f: float, k: float, t: float, v: float, call: bool) -> dict:
    """Estimated delta, gamma, theta (per calendar day) and vega (per 1 volatility point) of one option, Black-76."""
    if v <= 0 or t <= 0:
        itm = (f > k) if call else (f < k)
        return {"delta": (1.0 if call else -1.0) if itm else 0.0, "gamma": 0.0, "theta": 0.0, "vega": 0.0}
    st = v * math.sqrt(t)
    d1 = (math.log(f / k) + 0.5 * v * v * t) / st
    df = math.exp(-R * t)
    return {"delta": delta(f, k, t, v, call), "gamma": df * _pdf(d1) / (f * st),
            "theta": (-df * f * _pdf(d1) * v / (2 * math.sqrt(t)) + R * b76(f, k, t, v, call)) / 365,
            "vega": df * f * _pdf(d1) * math.sqrt(t) / 100}


def mid(q: dict | None) -> float | None:
    """A quote's fair price: the middle of bid and ask when both exist, else the last price."""
    if not q:
        return None
    b, a = q.get("bid") or 0, q.get("ask") or 0
    if b > 0 and a > 0:
        return (b + a) / 2
    return q.get("ltp") or None


def forward(chain: dict[float, dict], t: float) -> float | None:
    """The forward from put-call parity at the strike where call and put prices are closest. `chain`: strike →
    {"CE": quote, "PE": quote}."""
    best = None
    for k, q in chain.items():
        c, p = mid(q.get("CE")), mid(q.get("PE"))
        if c and p and (best is None or abs(c - p) < best[0]):
            best = (abs(c - p), k, c, p)
    if best is None:
        return None
    _, k, c, p = best
    return k + (c - p) * math.exp(R * t)


@lru_cache(maxsize=1)
def _fills() -> dict:
    return json.loads(RULES.read_text(encoding="utf-8"))["fills"]


def wide(q: dict, underlying: str = "default") -> bool:
    """A quote too wide to be a price (option_rules.json › fills › wide_quote): the first seconds of a market, a far strike
    nobody quotes. With one side only, that side is compared with the last price."""
    w = _fills()["wide_quote"]
    b, a, last = q.get("bid") or 0, q.get("ask") or 0, q.get("ltp") or 0
    lo, hi = (b, a) if b > 0 and a > 0 else sorted((b or a, last)) if (b > 0 or a > 0) and last > 0 else (0, 0)
    return hi - lo > max(w["min_points"].get(underlying, w["min_points"]["default"]), w["pct_of_mid"] / 100 * (lo + hi) / 2)


def test_fill(q: dict | None, sell: bool, underlying: str = "default") -> tuple[float | None, str]:
    """A test / replay fill (option_rules.json › fills): sell at the bid, buy at the ask when the stored quote has them;
    else the last price moved against us by slip_points; no price → (None, 'none'), never a made-up premium. A quote too
    wide to be a price → (None, 'wide'): the caller waits for the next one."""
    if not q:
        return None, "none"
    if wide(q, underlying):
        return None, "wide"
    side = q.get("bid") if sell else q.get("ask")
    if side and side > 0:
        return float(side), "bid" if sell else "ask"
    ltp = q.get("ltp")
    if not ltp:
        return None, "none"
    slips = _fills()["slip_points"]
    slip = (slips.get(underlying) or slips["default"])["sell" if sell else "buy"]
    return (max(0.05, float(ltp) - slip) if sell else float(ltp) + slip), "last+slip"


def leg_value(leg: dict, price: float, days: float, iv_shift_pct: float = 0.0) -> float:
    """One leg's value per unit at underlying `price` with `days` left (0 = at expiry). Options: Black-76 on the leg's
    own volatility (`iv`, moved by iv_shift_pct %); a future is the price itself."""
    if leg["kind"] == "FUT":
        return price
    call = leg["kind"] == "CE"
    if days <= 0:
        return max(0.0, price - leg["strike"]) if call else max(0.0, leg["strike"] - price)
    v = (leg.get("iv") or 0.0) * (1 + iv_shift_pct / 100)
    return b76(price, leg["strike"], days / 365, v, call)


def position_pnl(legs: list[dict], price: float, days: float, iv_shift_pct: float = 0.0) -> float:
    """Profit or loss in money of the whole position at `price`. Each leg: side buy|sell, kind CE|PE|FUT, strike,
    entry (price paid / taken per unit), qty (units = lots × lot size), iv, on."""
    total = 0.0
    for lg in legs:
        if not lg.get("on", True):
            continue
        sign = 1 if lg["side"] == "buy" else -1
        total += sign * lg["qty"] * (leg_value(lg, price, days, iv_shift_pct) - lg["entry"])
    return total


def payoff(legs: list[dict], spot: float, days: float, iv_shift_pct: float = 0.0, width_pct: float = 4.5, n: int = 120) -> dict:
    """The payoff picture: prices, money at expiry and today, breakevens, max profit / loss (None = no limit). The
    prices run ±width_pct around spot and always take in every strike of the legs with a little room past them (owner
    25 Dec 2026, MCX natgas: sold 260 / 380 strikes fell off a 305–334 picture, hiding the cap and the big loss), and the
    breakeven beyond the outer strikes (28 Dec 2026: a sold 240 put for ₹3.50 named only the call side's breakeven), as
    long as it is within half of spot."""
    ks = [float(lg["strike"]) for lg in legs if lg.get("on", True) is not False and lg["kind"] != "FUT" and lg.get("strike")]
    lo, hi = spot * (1 - width_pct / 100), spot * (1 + width_pct / 100)
    if ks:
        lo, hi = min(lo, min(ks) * (1 - width_pct / 200)), max(hi, max(ks) * (1 + width_pct / 200))
        for k, way in ((min(ks), -1), (max(ks), 1)):  # past the outer strike the line at expiry is straight
            v = position_pnl(legs, k, 0)
            slope = position_pnl(legs, k + way, 0) - v
            gap = -v / slope if abs(slope) > 1e-9 else 0.0
            if gap > 0 and abs(k + way * gap - spot) <= spot / 2:
                x = (k + way * gap) * (1 + way * width_pct / 200)
                lo, hi = min(lo, x), max(hi, x)
    xs = [lo + (hi - lo) * i / n for i in range(n + 1)]
    at_exp = [position_pnl(legs, x, 0) for x in xs]
    today = [position_pnl(legs, x, days, iv_shift_pct) for x in xs]
    be = [round(xs[i - 1] + (xs[i] - xs[i - 1]) * (0 - at_exp[i - 1]) / (at_exp[i] - at_exp[i - 1]), 2)
          for i in range(1, len(xs)) if (at_exp[i - 1] < 0) != (at_exp[i] < 0)]
    return {"xs": xs, "at_expiry": at_exp, "today": today, "breakevens": be, **limits(legs, spot)}


def prob_profit(legs: list[dict], spot: float, days: float, iv: float, n: int = 400) -> float | None:
    """The chance the position ends in profit at expiry (owner 21 Dec 2026, Trade numbers): the price at expiry
    lognormal around `spot` with volatility `iv` (the ATM estimate) over `days`; the price range ±6 sigma is cut into n
    cells and a cell counts when the money at expiry at its middle is above 0. An estimate; None without a volatility."""
    if not iv or iv <= 0 or days <= 0 or spot <= 0:
        return None
    sd = iv * math.sqrt(days / 365)
    mu = math.log(spot) - sd * sd / 2
    zs = [-6 + 12 * i / n for i in range(n + 1)]
    p = 0.0
    for a, b in zip(zs, zs[1:]):
        mid_px = math.exp(mu + sd * (a + b) / 2)
        if position_pnl(legs, mid_px, 0) > 0:
            p += _n(b) - _n(a)
    return round(p, 6)


def limits(legs: list[dict], spot: float) -> dict:
    """Max profit / loss at expiry over every price; None where the position has no limit (a slope at the edges)."""
    on = [lg for lg in legs if lg.get("on", True)]
    kinks = sorted({float(lg["strike"]) for lg in on if lg["kind"] != "FUT"} | {0.0})
    vals = [position_pnl(on, k, 0) for k in kinks]
    top = kinks[-1] if kinks else spot
    slope_up = position_pnl(on, top + spot + 1, 0) - position_pnl(on, top + spot, 0)
    mx, mn = max(vals + [position_pnl(on, top + spot, 0)]), min(vals + [position_pnl(on, top + spot, 0)])
    return {"max_profit": None if slope_up > 1e-9 else round(mx, 2),
            "max_loss": None if slope_up < -1e-9 else round(mn, 2)}


def position_greeks(legs: list[dict], spot: float, days: float) -> dict:
    """The whole position's estimated Greeks in money (per 1 point, per day, per volatility point), labelled
    "estimated" wherever shown. A future counts delta 1."""
    out = {"delta": 0.0, "gamma": 0.0, "theta": 0.0, "vega": 0.0}
    for lg in legs:
        if not lg.get("on", True):
            continue
        sign = (1 if lg["side"] == "buy" else -1) * lg["qty"]
        g = ({"delta": 1.0, "gamma": 0.0, "theta": 0.0, "vega": 0.0} if lg["kind"] == "FUT"
             else greeks(spot, lg["strike"], days / 365, lg.get("iv") or 0.0, lg["kind"] == "CE"))
        for k in out:
            out[k] += sign * g[k]
    return out
