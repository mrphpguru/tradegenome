"""RSI 52/32 NIFTY options (104_RSI_5232_NIFTY.md) — paper, read-only, no orders.

The rule (version 0.1, owner 5–6 Dec 2026; research `exp/nifty-rsi-5232`, research_nifty_rsi_5232_2026-12-06):
  1. NIFTY 1-hour candles anchored at 09:15 IST (the NSE calendar's buckets; the last one 15:15–15:30), RSI(14)
     Wilder on the closes. A candle closing with RSI > 52 → hold a short PE; < 32 → hold a short CE. Stop-and-reverse:
     the opposite signal closes both legs and opens the other side at that candle's close.
  2. Sold leg: NIFTY option, strike a multiple of 500, out of the money, expiry = the first quarterly (Mar / Jun / Sep /
     Dec monthly) whose month is after the current month; the strike whose |delta| is nearest 0.30 (Black-76 on the
     strike's own implied volatility, forward from put-call parity at the strike nearest the money, r 6.5 %).
  3. Hedge: buy the monthly option 500 points further out of the money, same lots (this month's monthly before the
     roll moment, else next month's).
  4. Roll moment: the 15:15 candle close of the first trading day on or after the 18th. The hedge rolls to next
     month's monthly (same strike); if the sold leg expires this month it rolls to the next quarterly (fresh strike by
     rule 2) and the hedge is chosen again 500 beyond it.
  5. Paper fills: sell at the bid, buy at the ask (the last price when there is no bid / ask; the record says so).
     1 lot (65). Points per lot after NSE charges.
Hourly candles take the close of the last minute present (the 15:15–15:19 auction minutes are often missing from the
store since 3 Aug 2026); the research backtest built them the same way.

Pure functions; the alert loop (alerts/__main__.py pass_rsi5232) owns state, prices (options/kotak_chain.py) and cards.
"""
from __future__ import annotations

import math
from datetime import UTC, date, datetime, timedelta

NAME = "RSI 52/32 NIFTY options"
KIND = "rsi5232"
VERSION = "0.1"
DEFAULTS = {"on": True}
RSI_LEN, UPPER, LOWER = 14, 52.0, 32.0
TARGET_DELTA, STRIKE_STEP, HEDGE_GAP = 0.30, 500, 500
ROLL_DAY, ROLL_HM = 18, (15, 15)
LOT, R = 65, 0.065
WARM_DAYS = 400  # calendar days of minutes read: every signal after the first ~3 weeks is the true cross (parity 172/173 vs research)
SEARCH = 0.20  # strikes looked at: within ±20 % of the price
HOUR_MS = 3_600_000
IST = timedelta(hours=5, minutes=30)


def settings_of(saved: dict | None) -> dict:
    return {**DEFAULTS, **{k: v for k, v in (saved or {}).items() if k in DEFAULTS}}


def clean(patch: dict, current: dict) -> dict:
    out = dict(current)
    if "on" in patch:
        out["on"] = bool(patch["on"])
    return out


# ---- candles and the signal ----------------------------------------------------------------------------------------

def hourly(minutes: dict[int, tuple], cal) -> list[dict]:
    """1-hour candles in time order from minutes (open ms → a tuple whose LAST item is the close), bucketed by the NSE calendar:
    {open_ms, close_ms (bucket end), last_ms (newest minute in it), complete (its last session minute is present),
    close}. Minutes outside a session are ignored."""
    from bots.tradegenome_sentinel.data.bars import Timeframe
    buckets: dict[int, list] = {}
    for t in sorted(minutes):
        dt = datetime.fromtimestamp(t / 1000, UTC)
        if cal.closed(dt):
            continue
        o = cal.bucket_open(dt, Timeframe.H1)
        buckets.setdefault(int(o.timestamp() * 1000), []).append(t)
    out = []
    for o_ms, ts in sorted(buckets.items()):
        opens = cal.session_minutes(datetime.fromtimestamp(o_ms / 1000, UTC), Timeframe.H1)
        end = int(opens[-1].timestamp() * 1000) + 60_000 if opens else o_ms + HOUR_MS
        out.append({"open_ms": o_ms, "close_ms": end, "last_ms": ts[-1], "complete": bool(opens) and ts[-1] == end - 60_000,
                    "close": float(minutes[ts[-1]][-1])})
    return out


def final(bars: list[dict], now_ms: int, wait_ms: int = 10 * 60_000) -> list[dict]:
    """The candles whose close is known: complete, or a later candle exists, or `wait_ms` after the bucket ended (the
    store writes minutes 1.5–2.5 min late; auction minutes may never come)."""
    return [b for i, b in enumerate(bars) if b["complete"] or i + 1 < len(bars) or now_ms >= b["close_ms"] + wait_ms]


def rsi(closes: list[float], n: int = RSI_LEN) -> list[float | None]:
    """Wilder RSI (alpha 1/n, seeded by the first change), as pandas ewm(adjust=False) in the research."""
    out: list[float | None] = [None]
    up = dn = None
    for i in range(1, len(closes)):
        d = closes[i] - closes[i - 1]
        u, w = max(d, 0.0), max(-d, 0.0)
        up = u if up is None else up + (u - up) / n
        dn = w if dn is None else dn + (w - dn) / n
        out.append(100.0 if dn == 0 else 100 - 100 / (1 + up / dn))
    return out


def signals(bars: list[dict], warm: int = 100) -> list[dict]:
    """Stop-and-reverse sides: {ms (candle close), side 'PE' | 'CE' (the side to SELL), rsi, price}. The first `warm`
    candles only settle the RSI."""
    r = rsi([b["close"] for b in bars])
    pos, out = None, []
    for i, b in enumerate(bars):
        if i < warm or r[i] is None:
            continue
        new = "CE" if r[i] < LOWER else "PE" if r[i] > UPPER else None
        if new and new != pos:
            out.append({"ms": b["close_ms"], "side": new, "rsi": round(r[i], 2), "price": b["close"]})
            pos = new
    return out


def side_now(bars: list[dict]) -> tuple[str | None, float | None]:
    sig = signals(bars)
    r = rsi([b["close"] for b in bars])
    return (sig[-1]["side"] if sig else None), (round(r[-1], 2) if r and r[-1] is not None else None)


# ---- expiries and the roll -----------------------------------------------------------------------------------------

def monthly(expiries: list[date], y: int, m: int) -> date | None:
    es = [e for e in expiries if e.year == y and e.month == m]
    return max(es) if es else None


def quarterly_after(expiries: list[date], d: date, skip: int = 0) -> date | None:
    y, m, found = d.year, d.month, []
    for _ in range(15):
        y, m = (y + 1, 1) if m == 12 else (y, m + 1)
        if m in (3, 6, 9, 12):
            e = monthly(expiries, y, m)
            if e:
                found.append(e)
                if len(found) > skip:
                    return found[skip]
    return None


def hedge_expiry(expiries: list[date], d: date, after_roll: bool) -> date | None:
    y, m = d.year, d.month
    if after_roll:
        y, m = (y + 1, 1) if m == 12 else (y, m + 1)
    e = monthly(expiries, y, m)
    if e is None or e <= d:
        y, m = (y + 1, 1) if m == 12 else (y, m + 1)
        e = monthly(expiries, y, m)
    return e


def roll_day(d: date, cal) -> date:
    """The first trading day on or after the ROLL_DAY of d's month."""
    x = date(d.year, d.month, ROLL_DAY)
    for _ in range(15):
        if cal.day(x).trading:
            return x
        x += timedelta(days=1)
    return x


def roll_ms(d: date, cal) -> int:
    """The roll moment of d's month: ROLL_HM IST on its roll day, in UTC ms."""
    r = roll_day(d, cal)
    return int((datetime(r.year, r.month, r.day, *ROLL_HM, tzinfo=UTC) - IST).timestamp() * 1000)


def after_roll(ms: int, cal) -> bool:
    d = ist_date(ms)
    return ms >= roll_ms(d, cal)


def ist_date(ms: int) -> date:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).date()


# ---- Black-76 and the strike ----------------------------------------------------------------------------------------

def _n(x: float) -> float:
    return 0.5 * (1 + math.erf(x / math.sqrt(2)))


def b76(f: float, k: float, t: float, v: float, call: bool) -> float:
    if v <= 0 or t <= 0:
        return max(0.0, (f - k) if call else (k - f)) * math.exp(-R * t)
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    d2 = d1 - v * math.sqrt(t)
    df = math.exp(-R * t)
    return df * (f * _n(d1) - k * _n(d2)) if call else df * (k * _n(-d2) - f * _n(-d1))


def implied(f: float, k: float, t: float, px: float, call: bool) -> float | None:
    lo, hi = 1e-4, 3.0
    if px <= b76(f, k, t, lo, call) or px >= b76(f, k, t, hi, call):
        return None
    for _ in range(60):
        mid = (lo + hi) / 2
        if b76(f, k, t, mid, call) < px:
            lo = mid
        else:
            hi = mid
    return (lo + hi) / 2


def delta(f: float, k: float, t: float, v: float, call: bool) -> float:
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    return math.exp(-R * t) * (_n(d1) if call else _n(d1) - 1)


def years(now_ms: int, expiry: date) -> float:
    """Time to expiry in years, to 15:30 IST on the expiry day (at least half a day)."""
    end = datetime(expiry.year, expiry.month, expiry.day, 15, 30, tzinfo=UTC) - IST
    return max((end.timestamp() * 1000 - now_ms) / 86_400_000, 0.5) / 365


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


def choose(chain: dict[float, dict], spot: float, typ: str, t: float) -> dict | None:
    """The sold strike by rule 2: {strike, delta, iv, forward} or None. Out of the money vs `spot`, multiples of
    STRIKE_STEP, priced (mid) and with a solvable implied volatility."""
    f = forward(chain, t)
    if f is None:
        return None
    best = None
    for k, q in chain.items():
        if k % STRIKE_STEP or (typ == "CE" and k <= spot) or (typ == "PE" and k >= spot):
            continue
        px = mid(q.get(typ))
        if not px:
            continue
        iv = implied(f, k, t, px, typ == "CE")
        if not iv:
            continue
        d = abs(delta(f, k, t, iv, typ == "CE"))
        if best is None or abs(d - TARGET_DELTA) < abs(best["delta"] - TARGET_DELTA):
            best = {"strike": k, "delta": round(d, 3), "iv": round(iv, 4), "forward": round(f, 2)}
    return best


def hedge_strike(k: float, typ: str) -> float:
    return k + HEDGE_GAP if typ == "CE" else k - HEDGE_GAP


def candidates(spot: float, step: int = STRIKE_STEP) -> list[float]:
    """The strikes to price: multiples of `step` within ±SEARCH of the price."""
    lo, hi = math.ceil(spot * (1 - SEARCH) / step) * step, math.floor(spot * (1 + SEARCH) / step) * step
    return [float(k) for k in range(lo, hi + 1, step)]


# ---- paper fills and costs -----------------------------------------------------------------------------------------

def fill(q: dict | None, sell: bool) -> tuple[float | None, str]:
    """Paper fill: sell at the bid, buy at the ask; the last price when that side is empty."""
    if not q:
        return None, "none"
    side = q.get("bid") if sell else q.get("ask")
    if side and side > 0:
        return float(side), "bid" if sell else "ask"
    return (float(q["ltp"]), "ltp") if q.get("ltp") else (None, "none")


def charges_pts(day: date, price: float, sell: bool, lot: int = LOT) -> float:
    """NSE charges for one order of one lot, in NIFTY points (brokerage Rs 20, STT on the sell premium, exchange,
    SEBI, GST, stamp)."""
    prem = price * lot
    stt = (0.001 if day >= date(2024, 10, 1) else 0.000625) * prem if sell else 0.0
    txn, sebi = 0.0003503 * prem, 1e-6 * prem
    stamp = 0.0 if sell else 0.00003 * prem
    return (20 + stt + txn + sebi + 0.18 * (20 + txn + sebi) + stamp) / lot


def leg(role: str, typ: str, expiry: date, strike: float, token: str | None, ms: int, q: dict | None) -> dict:
    px, how = fill(q, role == "sold")
    return {"role": role, "typ": typ, "expiry": expiry.isoformat(), "strike": strike, "token": token, "open_ms": ms,
            "open_px": px, "open_how": how, "open_bid": (q or {}).get("bid"), "open_ask": (q or {}).get("ask")}


def close_leg(lg: dict, ms: int, q: dict | None, why: str) -> dict:
    """The leg's result in points per lot: sold earns open − close, the hedge close − open; NSE charges both orders."""
    px, how = fill(q, lg["role"] != "sold")
    if px is None:
        return {**lg, "close_ms": ms, "close_px": None, "close_how": how, "why": why, "net_pts": None}
    gross = (lg["open_px"] - px) if lg["role"] == "sold" else (px - lg["open_px"])
    cost = charges_pts(ist_date(lg["open_ms"]), lg["open_px"], lg["role"] == "sold") + \
        charges_pts(ist_date(ms), px, lg["role"] != "sold")
    return {**lg, "close_ms": ms, "close_px": px, "close_how": how, "close_bid": (q or {}).get("bid"),
            "close_ask": (q or {}).get("ask"), "why": why, "gross_pts": round(gross, 2), "cost_pts": round(cost, 2),
            "net_pts": round(gross - cost, 2)}


def key(side: str, ms: int) -> str:
    return f"{side}|{ms}"


def score(trades: list[dict]) -> dict:
    done = [t for t in trades if t.get("net_pts") is not None]
    pts = sum(t["net_pts"] for t in done)
    wins = sum(t["net_pts"] > 0 for t in done)
    return {"trades": len(done), "wins": wins, "net_pts": round(pts, 2), "net_inr": round(pts * LOT, 0)}


# ---- messages (facts, never instructions) ---------------------------------------------------------------------------

def hm(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M")


def day_hm(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%d %b %H:%M")


def contract(lg: dict) -> str:
    e = date.fromisoformat(lg["expiry"])
    return f"{int(lg['strike'])} {lg['typ']} {e.strftime('%d %b %y')}"


def _px(lg: dict, at: str) -> str:
    p, how = lg.get(f"{at}_px"), lg.get(f"{at}_how")
    if p is None:
        return "no price"
    ba = ""
    if lg.get(f"{at}_bid") or lg.get(f"{at}_ask"):
        ba = f" (bid {lg.get(f'{at}_bid') or '–'} / ask {lg.get(f'{at}_ask') or '–'})"
    return f"{p:.2f}{' last price' if how == 'ltp' else ''}{ba}"


def card_head(label: str, side: str, ms: int) -> str:
    return f"{'🔴' if side == 'CE' else '🟢'} {label} · {NAME} · SELL {side} · from {day_hm(ms)}"


def open_text(label: str, pos: dict, sig: dict, joined: bool = False) -> str:
    s, h = pos["legs"][0], pos["legs"][1] if len(pos["legs"]) > 1 else None
    why = (f"RSI {sig['rsi']} {'above 52' if sig['side'] == 'PE' else 'below 32'} at the {hm(sig['ms'])} candle close"
           if not joined else f"paper starts on the running side (last RSI signal {day_hm(sig['ms'])}, RSI {sig['rsi']})")
    spot = pos.get("spot") or sig["price"]
    credit = s["open_px"] - h["open_px"] if h and s["open_px"] is not None and h["open_px"] is not None else None
    return (f"{label}: {NAME} · SELL {pos['side']} (paper, 1 lot {LOT})\n{why}; NIFTY {spot:.2f}\n"
            f"Sell {contract(s)} @ {_px(s, 'open')}, delta {pos.get('delta')}\n"
            + (f"Buy {contract(h)} @ {_px(h, 'open')} (hedge)\n" if h else "No hedge price: hedge missing\n")
            + (f"Net credit {credit:.2f} pts (₹{credit * LOT:,.0f})\n" if credit is not None else "")
            + "Next: hold until RSI crosses the other side; hedge rolls on the 18th at 15:15")


def roll_text(label: str, pos: dict, closed: list[dict], what: str) -> str:
    lines = [f"{label}: {NAME} · {what}"]
    for c in closed:
        lines.append(f"Closed {contract(c)} @ {_px(c, 'close')} → {c['net_pts']} pts")
    for lg in pos["legs"]:
        if lg["open_ms"] == pos.get("rolled_ms"):
            lines.append(f"{'Sell' if lg['role'] == 'sold' else 'Buy'} {contract(lg)} @ {_px(lg, 'open')}")
    lines.append("Next: hold until RSI crosses the other side")
    return "\n".join(lines)


def result_text(label: str, trade: dict, sc: dict, why: str) -> str:
    lines = [f"{label}: {NAME} · SELL {trade['side']} closed ({why})"]
    for c in trade["legs"]:
        lines.append(f"{'Sold' if c['role'] == 'sold' else 'Hedge'} {contract(c)}: {_px(c, 'open')} → {_px(c, 'close')} = "
                     f"{c['net_pts']} pts")
    lines.append(f"Trade {trade['net_pts']} pts after charges (₹{trade['net_pts'] * LOT:,.0f} a lot)")
    lines.append(f"Paper score {sc['wins']}/{sc['trades']} wins, {sc['net_pts']} pts (₹{sc['net_inr']:,.0f})")
    return "\n".join(lines)


def no_price_text(label: str, side: str, what: str) -> str:
    return f"{label}: {NAME} · SELL {side} · {what}\nNo option prices from Kotak yet; trying again every minute"
