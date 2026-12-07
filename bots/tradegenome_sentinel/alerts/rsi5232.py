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
The trade's story (doc 102 Story view, doc 104 §3, owner 6 Dec 2026 "a story any layman understands"): `story()` tells one
position — backtest (research CSV legs, NSE closing prices) or paper (the loop's own record) — in plain words, day by
day, from the same numbers.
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
        b = {"open_ms": o_ms, "close_ms": end, "last_ms": ts[-1], "complete": bool(opens) and ts[-1] == end - 60_000,
             "close": float(minutes[ts[-1]][-1])}
        if len(minutes[ts[0]]) >= 4:  # (open, high, low, close) minutes: the candle's own range too (the Story view)
            b.update(open=float(minutes[ts[0]][0]), high=max(float(minutes[t][1]) for t in ts), low=min(float(minutes[t][2]) for t in ts))
        out.append(b)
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
    """NSE charges for one order of one lot, in NIFTY points — today's rates from the one owner
    (options/charges.py ← config/option_charges.json; owner's Kotak screen 6 Dec 2026), applied to every trade. `day`
    is kept for callers; historical rates are not modelled ("what it costs to trade it now")."""
    from bots.tradegenome_sentinel.options import charges
    return charges.order_pts(price, lot, sell)


# a backtest at NSE closing prices assumes this slippage a side (doc 104 §4) — not a charge; paper fills cross the spread
BACKTEST_SLIP = {"sold": 2.0, "hedge": 0.5}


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


# the versions on paper side by side (doc 104 §7): state key in the alert store, card tag, version 0.2's sit-out rule
VERSIONS = ({"version": "0.1", "state": "rsi5232", "tag": None, "skip_short_days": None},
            {"version": "0.2", "state": "rsi5232_v02", "tag": "v0.2", "skip_short_days": 5})


def card_head(label: str, side: str, ms: int, tag: str | None = None) -> str:
    return f"{'🔴' if side == 'CE' else '🟢'} {label} · {NAME}{' ' + tag if tag else ''} · SELL {side} · from {day_hm(ms)}"


def sit_out_text(label: str, sig: dict, gap: int, tag: str | None = None) -> str:
    return (f"{label}: {NAME}{' ' + tag if tag else ''} · signal SELL {sig['side']} sat out (paper)\n"
            f"RSI {sig['rsi']} at the {hm(sig['ms'])} candle close, only {gap} day{'s' if gap != 1 else ''} after the previous signal "
            f"(version 0.2 sits out a signal that comes ≤ 5 days after the one before)\nNext: flat until the next signal")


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


# ---- the trade's story (doc 102 Story view; doc 104 §3; mockups/104_rsi5232_trade_story_mockup.html) -----------------
#
# One position in plain words: the signal candle, the opening, every day held (NIFTY's close, how far it is from the
# sold strike, both options' prices, the money so far), each roll, the exit signal and the result. Shape = the Story
# view's (89_TRADE_STORY.md §4, doc 102 §3) plus the options parts the panel shows when present: bet, result, legs,
# words, charts. Facts only: every number comes from the legs, the NSE closing prices and the hourly candles passed in.

STORY_PHASES = ("setup", "entered", "ended")
# Key days (owner 6 Dec 2026: "long trades: the important days, but sometimes day by day, hour by hour"). Version keydays-0.1:
# the signal, the opening, every roll, the exit and the close always; a held day when NIFTY moved or opened ≥ BIG_MOVE_PCT
# from the day before, the closest close to the sold strike, and the best and worst days for the money (before charges).
KEY_DAYS_VERSION, BIG_MOVE_PCT = "keydays-0.1", 1.5
WHY_ROLL = {"hedge_roll": "hedge", "roll": "sold"}


def day_close_ms(d: date) -> int:
    """15:30 IST of d: the NSE close a backtest fill uses."""
    return int((datetime(d.year, d.month, d.day, 15, 30, tzinfo=UTC) - IST).timestamp() * 1000)


def backtest_legs(rows: list[dict]) -> list[dict]:
    """One trade's rows of the research backtest CSV (results/backtest_d30.csv) as legs in the paper record's shape,
    filled at the NSE close of their days. Gross points and prices = the CSV; costs = today's charges (options/charges.py)
    + BACKTEST_SLIP, so the backtest costs what trading it now would."""
    out = []
    for r in rows:
        out.append({"role": r["role"], "typ": r["typ"], "expiry": r["e"], "strike": float(r["k"]),
                    "open_ms": day_close_ms(date.fromisoformat(r["open_day"])), "open_px": float(r["open_px"]), "open_how": "close",
                    "close_ms": day_close_ms(date.fromisoformat(r["close_day"])), "close_px": float(r["close_px"]),
                    "close_how": "close", "why": r["why"], "gross_pts": float(r["gross"])})
        lg = out[-1]
        cost = (2 * BACKTEST_SLIP[lg["role"]] + charges_pts(date.fromisoformat(r["open_day"]), lg["open_px"], lg["role"] == "sold")
                + charges_pts(date.fromisoformat(r["close_day"]), lg["close_px"], lg["role"] != "sold"))
        lg["cost_pts"], lg["net_pts"] = round(cost, 2), round(lg["gross_pts"] - cost, 2)
    return sorted(out, key=lambda x: (x["open_ms"], x["role"] != "sold"))


def leg_key(lg: dict) -> str:
    return f"{lg['expiry']}|{float(lg['strike']):.0f}|{lg['typ']}"


def _g(v: float) -> str:
    """Indian digit grouping: 1,23,456."""
    s = f"{abs(int(round(v))):d}"
    if len(s) > 3:
        head, tail = s[:-3], s[-3:]
        parts = []
        while len(head) > 2:
            parts.insert(0, head[-2:])
            head = head[:-2]
        s = ",".join([head, *parts, tail]) if head else ",".join([*parts, tail])
    return s


def inr(v: float | None, sign: bool = True) -> str:
    if v is None:
        return "—"
    r = round(v)
    return ("−" if r < 0 else "+" if sign and r > 0 else "") + "₹" + _g(r)


def pts(v: float | None, sign: bool = True) -> str:
    if v is None:
        return "—"
    return ("−" if v < 0 else "+" if sign and v > 0 else "") + f"{abs(v):,.2f}"


def _n_pts(v: float) -> str:
    n = round(abs(v))
    return f"{n:,} point{'' if n == 1 else 's'}"


def _p2(v: float) -> str:
    return f"{v:,.2f}"


def _when(ms: int) -> str:
    t = datetime.fromtimestamp(ms / 1000, UTC) + IST
    return t.strftime("%a %d %b") + " · " + t.strftime("%I:%M %p").lstrip("0")


def _opt(lg: dict, long: bool = False) -> str:
    e = date.fromisoformat(lg["expiry"])
    kind = "put" if lg["typ"] == "PE" else "call"
    return f"{lg['strike']:,.0f} {e.strftime('%B')} {kind}" if long else f"{lg['strike']:,.0f} {kind} · {e.day} {e.strftime('%b')}"


def _gross(lg: dict, price: float) -> float:
    return (lg["open_px"] - price) if lg["role"] == "sold" else (price - lg["open_px"])


def position_now(position: dict) -> dict:
    """The position at its latest real prices (the Strategies page's "Position now"; the story's box shows any replay
    time): each option's newest price point (a fill, an NSE close, a capture, a live quote — never filled in), its P&L in
    points before charges, and the total in points and rupees."""
    lot, rows, tot, costs = position["lot"], [], 0.0, 0.0
    for lg in position["legs"]:
        last = lg["prices"][-1]
        closed = lg["close_ms"] is not None
        sold = lg["role"] == "sold"
        pnl = (lg["open_px"] - last[1]) if sold else (last[1] - lg["open_px"])
        at = last[3] if len(last) > 3 else last[0]
        # owner 7 Dec 2026 ("how 0 on trade, not possible"): one owner of the position's numbers — the charges to open it
        # and to close it at this price (the owner's Kotak rates), so the footer, the card and the story agree to the rupee
        cost = charges_pts(ist_date(lg.get("open_ms") or at), lg["open_px"], sold) + charges_pts(ist_date(at), last[1], not sold)
        tot += pnl
        costs += cost
        rows.append({"name": lg["name"], "role": lg["role"], "tag": lg["tag"], "open_px": lg["open_px"], "price": last[1],
                     "src": last[2], "at_ms": at, "closed": closed, "pnl_pts": round(pnl, 2), "cost_pts": round(cost, 2)})
    return {"legs": rows, "pnl_pts": round(tot, 2), "pnl_inr": round(tot * lot, 2), "costs_pts": round(costs, 2),
            "net_pts": round(tot - costs, 2), "net_inr": round((tot - costs) * lot, 2),
            "at_ms": max((r["at_ms"] for r in rows), default=None), "before_charges": True}


def _what_next(ext: dict | None, sig_all: list[dict], put: bool, nxt: dict | None, skip_days: int | None, bt: bool) -> dict | None:
    """The rule's move at the exit signal: the next trade it opens there, or (version 0.2) sitting out a quick flip."""
    new = "call" if put else "put"
    gap = None
    if ext is not None:
        before = [x for x in sig_all if x["ms"] < ext["ms"]]
        gap = (ist_date(ext["ms"]) - ist_date(before[-1]["ms"])).days if before else None
    link = {"story": nxt["story"], "date": nxt.get("date")} if nxt and nxt.get("story") else None
    if skip_days and gap is not None and gap <= skip_days:
        later = f" The next trade opens on {nxt['when']}." if nxt and nxt.get("when") else ""
        return {"text": (f"Version 0.2 sits this signal out: the signal before it was only {gap} day{'s' if gap != 1 else ''} earlier "
                         f"(≤ {skip_days}), a quick flip. We stay flat until the next signal.{later}"),
                "facts": [["Days since the last signal", str(gap)], ["Rule", f"sit out ≤ {skip_days} days"]], "link": link}
    if nxt and nxt.get("legs") and nxt.get("same"):
        sold = next((lg for lg in nxt["legs"] if lg["role"] == "sold"), None)
        hedge = next((lg for lg in nxt["legs"] if lg["role"] != "sold"), None)
        if sold:
            text = (f"At this same signal the rule opens the next trade (no. {nxt['n']}): it sells the {_opt(sold, True)} for "
                    f"₹{_p2(sold['open_px'])}" + (f" and buys the insurance {_opt(hedge, True)} for ₹{_p2(hedge['open_px'])}" if hedge else "")
                    + (" — in the backtest at that day's NSE close." if bt else "."))
            facts = [["Sell", f"{_opt(sold, True)} · ₹{_p2(sold['open_px'])}"]] + ([["Insurance", f"{_opt(hedge, True)} · ₹{_p2(hedge['open_px'])}"]] if hedge else [])
            return {"text": text, "facts": facts, "link": link}
    if nxt and nxt.get("when"):
        return {"text": f"The next trade opens on {nxt['when']}.", "facts": [], "link": link}
    if ext is not None:
        return {"text": f"The rule opens the next position at this signal: it sells a {new} (strike by the same delta rule) and buys its insurance. Its own story starts at this candle.",
                "facts": [], "link": None}
    return None


def story(trade: dict, bars: list[dict], daily: dict[str, dict[str, float]],
          intraday: dict[str, list[tuple[int, float, str]]] | None = None,
          live: dict[str, tuple[int, float, str]] | None = None, nxt: dict | None = None, skip_days: int | None = None) -> dict:
    """The Story view of one RSI 52/32 position.
    trade: {source 'backtest' | 'paper', n (backtest trade number) | None, side 'PE' | 'CE', legs (paper shape, rolls
    included, oldest first), joined}. bars: NIFTY hourly candles (open / high / low / close), from well before the
    entry (the RSI needs ~100 candles) to the end. daily: {'YYYY-MM-DD': {leg_key: NSE closing price}}.
    intraday: {leg_key: [(ms, price, source)]} — the live captures where they exist (hour by hour); never filled in.
    live: {leg_key: (ms, price, source)} — a quote taken now for each OPEN option (a paper position's price now).
    nxt: the next trade of the same record {n, story, legs (its opening legs)} or None; skip_days: version 0.2's quick-flip
    limit (doc 104 §7). Owner 6 Dec 2026: "the story ends at the exit signal; the new entry we have to plan" — the exit
    signal and the closing of both options are ONE step on the signal candle, then "What next" on the same candle."""
    legs, side, bt = trade["legs"], trade["side"], trade["source"] == "backtest"
    put = side == "PE"
    word = "put" if put else "call"
    lot = LOT
    t0 = min(lg["open_ms"] for lg in legs)
    done = all(lg.get("close_ms") and lg.get("net_pts") is not None for lg in legs)
    at_end = any(lg.get("why") == "open_at_end" for lg in legs)
    t1 = max((lg.get("close_ms") or 0) for lg in legs) if done else None
    mark = (lambda ms: ms - 60_000) if bt else (lambda ms: ms)  # a 15:30 close fill sits on the day's last 1H candle
    rs = rsi([b["close"] for b in bars])
    for b, r in zip(bars, rs):
        b["rsi"] = r
    sig_all = signals(bars)
    sig = next((x for x in reversed(sig_all) if x["side"] == side and x["ms"] <= t0), None)
    ext = None
    if sig is not None and done and not at_end:
        ext = next((x for x in sig_all if x["ms"] > sig["ms"] and x["side"] != side and x["ms"] <= t1), None)
    bar_at = {b["close_ms"]: b for b in bars}
    days: dict[date, list[dict]] = {}
    for b in bars:
        days.setdefault(ist_date(b["open_ms"]), []).append(b)
    dlist = sorted(days)

    def nclose(d):
        return days[d][-1]["close"] if d in days else None

    def prev_close(d):
        before = [x for x in dlist if x < d]
        return nclose(before[-1]) if before else None

    sold0 = next(lg for lg in legs if lg["role"] == "sold")
    hedge0 = next((lg for lg in legs if lg["role"] != "sold" and lg["open_ms"] == sold0["open_ms"]), None)

    def dist(spot, k):  # how far NIFTY is on the safe side of the sold strike (negative: past it)
        return spot - k if put else k - spot

    def dist_text(spot, k):
        v = dist(spot, k)
        where = ("above" if v >= 0 else "below") if put else ("below" if v >= 0 else "above")
        return f"{_n_pts(v)} {where} our {k:,.0f}"

    def active(d):
        return [lg for lg in legs if ist_date(lg["open_ms"]) <= d and (not lg.get("close_ms") or ist_date(lg["close_ms"]) > d)]

    def money(d, sold_only=False):
        """Points per lot if everything were closed at d's NSE close, before charges; None when a price is missing."""
        tot = 0.0
        for lg in legs:
            if sold_only and lg["role"] != "sold":
                continue
            if ist_date(lg["open_ms"]) > d:
                continue
            if lg.get("close_ms") and ist_date(lg["close_ms"]) <= d:
                tot += _gross(lg, lg["close_px"])
                continue
            p = (daily.get(d.isoformat()) or {}).get(leg_key(lg))
            if p is None and bt and ist_date(lg["open_ms"]) == d:
                p = lg["open_px"]
            if p is None:
                return None
            tot += _gross(lg, p)
        return tot

    steps: list[dict] = []

    def step(name, phase, at, price, text, facts, ring=False, pos=None, when_ms=None, meta=None):
        steps.append({"n": len(steps) + 1, "step": name, "phase": phase, "at": at, "ms": at, "tf": "1H", "price": price, "when": _when(when_ms or (at + 60_000 if bt else at)),
                      "pos": pos or ("above" if put else "below"), "ring": ring, "text": text, "now": text, "facts": facts,
                      "key": meta is None or bool(meta.get("roll")), "why": [], "_m": meta})

    open_d = ist_date(t0)
    # ① the signal
    if sig is not None:
        sb = bar_at.get(sig["ms"])
        lvl = "above 52" if put else "below 32"
        reads = (f"The rule reads this as NIFTY being strong, so it sells a {word}: we bet NIFTY stays above "
                 f"{sold0['strike']:,.0f} until {date.fromisoformat(sold0['expiry']):%d %b}.") if put else (
                 f"The rule reads this as NIFTY being weak, so it sells a {word}: we bet NIFTY stays below "
                 f"{sold0['strike']:,.0f} until {date.fromisoformat(sold0['expiry']):%d %b}.")
        if trade.get("joined"):
            text = (f"Paper started on the side the strength meter (RSI) already held: its last signal closed at "
                    f"{sig['rsi']:.1f}, {lvl}. " + reads)
        else:
            text = f"NIFTY's strength meter (RSI, 14 hourly closes) closed at {sig['rsi']:.1f}, {lvl}. " + reads
        step("Signal", "setup", sb["open_ms"] if sb else sig["ms"] - HOUR_MS, sig["price"], text,
             [["NIFTY", _p2(sig["price"])], ["RSI", f"{sig['rsi']:.2f} {'>' if put else '<'} {UPPER if put else LOWER:.0f}"]],
             when_ms=sig["ms"])
    # ② the opening
    spot0 = nclose(open_d) if bt else (trade.get("spot") or nclose(open_d))
    how = ("at NSE's 3:30 PM closing prices (the backtest's way; the paper record uses live bid / ask)" if bt
           else "at live Kotak prices (sell at the bid, buy at the ask)")
    text = f"Opened {how}. We SOLD a {_opt(sold0, True)} for ₹{_p2(sold0['open_px'])} (money we collect)"
    text += (f" and BOUGHT a cheaper {_opt(hedge0, True)} for ₹{_p2(hedge0['open_px'])} (insurance)." if hedge0 else "; no insurance price.")
    f = [["NIFTY", _p2(spot0)] if spot0 else ["NIFTY", "—"]]
    if spot0:
        f.append([f"From our {sold0['strike']:,.0f}", dist_text(spot0, sold0["strike"]).split(" our")[0]])
    f += [["Sold " + word, _p2(sold0["open_px"])]] + ([["Insurance", _p2(hedge0["open_px"])]] if hedge0 else [])
    step("Opened", "entered", mark(sold0["open_ms"]), spot0, text, f, ring=True)
    # ③ every day held
    last_d = ist_date(t1) if t1 else (dlist[-1] if dlist else open_d)
    exit_d = ist_date(ext["ms"]) if ext else None
    for d in [x for x in dlist if open_d < x <= last_d and x != exit_d and not (done and x == last_d)]:
        c, pc = nclose(d), prev_close(d)
        parts = []
        if pc is not None:
            o = days[d][0].get("open")
            gap = (o - pc) if o is not None else None
            if gap is not None and abs(gap) >= 0.5:
                parts.append(f"NIFTY opened {_n_pts(gap)} {'higher' if gap > 0 else 'lower'} than the day before")
            parts.append(f"closed {'up' if c >= pc else 'down'} {abs(c - pc):,.0f} at {_p2(c)}")
        text = (" and ".join(parts) if parts else f"NIFTY closed at {_p2(c)}") + f": {dist_text(c, next((lg['strike'] for lg in active(d) if lg['role'] == 'sold'), sold0['strike']))}."
        text = text[0].upper() + text[1:]
        f = [["NIFTY", _p2(c)]]
        for lg in sorted(active(d), key=lambda x: x["role"] != "sold"):
            p = (daily.get(d.isoformat()) or {}).get(leg_key(lg))
            nm = "Sold " + word if lg["role"] == "sold" else "Insurance"
            f.append([nm, "no NSE price" if p is None else f"{_p2(p)} ({pts(_gross(lg, p))})"])
        rolled = [lg for lg in legs if lg.get("close_ms") and ist_date(lg["close_ms"]) == d and lg.get("why") in WHY_ROLL]
        ring = bool(rolled)
        for lg in rolled:
            new = next((x for x in legs if x["role"] == lg["role"] and ist_date(x["open_ms"]) == d and x is not lg), None)
            if lg["why"] == "hedge_roll":
                text += (f" It is the roll day (first trading day on or after the 18th), so the insurance rolled: we sold the "
                         f"{date.fromisoformat(lg['expiry']):%B} one at ₹{_p2(lg['close_px'])}")
                text += f" and bought the {_opt(new, True)} at ₹{_p2(new['open_px'])}." if new else "."
            elif lg["role"] == "sold":
                text += (f" The sold {word} reached its expiry month, so it rolled: we bought it back at ₹{_p2(lg['close_px'])}")
                text += f" and sold a {_opt(new, True)} at ₹{_p2(new['open_px'])} (strike chosen again by the rule)." if new else "."
            else:
                text += f" The insurance was chosen again beside the new sold {word}: we sold the old one at ₹{_p2(lg['close_px'])}"
                text += f" and bought the {_opt(new, True)} at ₹{_p2(new['open_px'])}." if new else "."
        mny = money(d)
        f.append(["Money now", "—" if mny is None else inr(mny * lot), 0 if mny is None else (1 if mny > 0 else -1 if mny < 0 else 0)])
        gap_v = (days[d][0].get("open") - pc) if (pc is not None and days[d][0].get("open") is not None) else None
        step("Rolled" if ring else "Held", "entered", mark(day_close_ms(d)), c, text, f, ring=ring,
             meta={"roll": ring, "close": c, "chg_pct": None if pc is None else (c - pc) / pc * 100, "chg": None if pc is None else c - pc,
                   "gap_pct": None if gap_v is None else gap_v / pc * 100, "gap": gap_v,
                   "dist": dist(c, next((lg["strike"] for lg in active(d) if lg["role"] == "sold"), sold0["strike"])),
                   "k": next((lg["strike"] for lg in active(d) if lg["role"] == "sold"), sold0["strike"]),
                   "money": None if mny is None else mny * lot})
    # ④ the exit signal
    if ext is not None:
        eb = bar_at.get(ext["ms"])
        d = exit_d
        pc = prev_close(d)
        o = days[d][0].get("open") if d in days else None
        lead = f"NIFTY opened {_n_pts(o - pc)} {'higher' if o > pc else 'lower'} than the day before. " if (o is not None and pc is not None and abs(o - pc) >= 0.5) else ""
        k = next((lg["strike"] for lg in legs if lg["role"] == "sold" and lg.get("why") != "roll"), sold0["strike"])
        text = (lead + f"Exit signal: the strength meter closed at {ext['rsi']:.1f}, {'below 32' if put else 'above 52'}. "
                f"The rule closes both options and switches side (sells a {'call' if put else 'put'}). "
                f"NIFTY was at {_p2(ext['price'])}: {dist_text(ext['price'], k)}.")
        exit_step = (eb["open_ms"] if eb else ext["ms"] - HOUR_MS, text,
                     [["NIFTY", _p2(ext["price"])], ["RSI", f"{ext['rsi']:.2f} {'<' if put else '>'} {LOWER if put else UPPER:.0f}"]])
    else:
        exit_step = None
    # ⑤ closed (or still open)
    net = round(sum(lg["net_pts"] for lg in legs), 2) if done else None
    sold_net = round(sum(lg["net_pts"] for lg in legs if lg["role"] == "sold"), 2) if done else None
    hedge_net = round(sum(lg["net_pts"] for lg in legs if lg["role"] != "sold"), 2) if done else None
    if done:
        fin = [lg for lg in legs if ist_date(lg["close_ms"]) == last_d and lg.get("why") not in WHY_ROLL]
        bits = []
        for lg in sorted(fin, key=lambda x: x["role"] != "sold"):
            bits.append((f"bought back the sold {word} at ₹{_p2(lg['close_px'])} ({pts(lg['gross_pts'])})" if lg["role"] == "sold"
                         else f"sold the insurance at ₹{_p2(lg['close_px'])} ({pts(lg['gross_pts'])})"))
        c = nclose(last_d)
        if at_end:
            text = (f"The backtest data ends on {last_d:%d %b %Y} with the position still open: valued at that day's closing "
                    f"prices — we {' and '.join(bits)}.")
        elif exit_step is not None and bt:
            text = (f"Both options are closed on this signal. Backtest prices: NSE's 3:30 PM close that day — we only have "
                    f"closing prices for these options before June 2026; on paper and live they close at the signal with live "
                    f"bid/ask. We {' and '.join(bits)}.")
        elif exit_step is not None:
            fill = max(lg["close_ms"] for lg in fin) if fin else t1
            text = f"Both options closed at live prices at {hm(fill)} IST, on this signal. We {' and '.join(bits)}."
        else:
            text = f"Closed {'at NSE' + chr(39) + 's 3:30 PM closing prices' if bt else 'at live prices'}. We {' and '.join(bits)}."
        text += (f" Result {pts(net)} pts × {lot} = {inr(net * lot)} after charges"
                 + (f"; without the insurance {inr(sold_net * lot)}." if hedge0 else "."))
        closes = [[("Sold " + word) if lg["role"] == "sold" else "Insurance", f"{_p2(lg['close_px'])} ({pts(lg['gross_pts'])})"]
                  for lg in sorted(fin, key=lambda x: x["role"] != "sold")] + [["Result", inr(net * lot), 1 if net > 0 else -1 if net < 0 else 0]]
        if exit_step is not None and not at_end:  # ④ exit signal → both options closed: one step on the signal candle
            step("Exit signal · closed", "ended", exit_step[0], ext["price"], exit_step[1] + " " + text, exit_step[2] + closes,
                 ring=True, pos="below" if put else "above", when_ms=ext["ms"])
        else:
            step("Still open · data ends" if at_end else "Closed", "ended", mark(t1), c, text, [["NIFTY", _p2(c) if c else "—"]] + closes, ring=True)
        # ⑤ what next (no mark on the chart: the same candle) — the rule's next move at this signal
        if not at_end:
            what = _what_next(ext, sig_all, put, nxt, skip_days, bt)
            if what:
                step("What next", "ended", steps[-1]["at"], None, what["text"], what["facts"], when_ms=ext["ms"] if ext else t1)
                if what.get("link"):
                    steps[-1]["link"] = what["link"]
    elif exit_step is not None:  # the exit signal seen, the closing not recorded yet
        step("Exit signal", "ended", exit_step[0], ext["price"], exit_step[1], exit_step[2], ring=True, pos="below" if put else "above", when_ms=ext["ms"])
    # key days (KEY_DAYS_VERSION): why each held day is worth reading, and what the quiet days between them did
    held_steps = [x for x in steps if x["_m"] is not None]
    for x in held_steps:
        m_ = x["_m"]
        if m_["chg_pct"] is not None and abs(m_["chg_pct"]) >= BIG_MOVE_PCT:
            x["why"].append(f"Big move: NIFTY {'rose' if m_['chg'] > 0 else 'fell'} {_n_pts(m_['chg'])} ({abs(m_['chg_pct']):.1f}%) in a day.")
        if m_["gap_pct"] is not None and abs(m_["gap_pct"]) >= BIG_MOVE_PCT:
            x["why"].append(f"Big gap: NIFTY opened {_n_pts(m_['gap'])} ({abs(m_['gap_pct']):.1f}%) {'above' if m_['gap'] > 0 else 'below'} the day before's close.")
    if held_steps:
        near = min(held_steps, key=lambda x: x["_m"]["dist"])
        near["why"].append(f"The closest NIFTY came to our {near['_m']['k']:,.0f} at a day's close: {dist_text(near['_m']['close'], near['_m']['k'])}.")
        with_m = [x for x in held_steps if x["_m"]["money"] is not None]
        if with_m:
            best, worst = max(with_m, key=lambda x: x["_m"]["money"]), min(with_m, key=lambda x: x["_m"]["money"])
            if best["_m"]["money"] > 0:
                best["why"].append(f"The best day for the money while held: {inr(best['_m']['money'])} if closed that evening (before charges).")
            if worst["_m"]["money"] < 0:
                worst["why"].append(f"The worst day for the money while held: {inr(worst['_m']['money'])} if closed that evening (before charges).")
    for x in held_steps:
        if x["why"]:
            x["key"] = True
        if x["_m"]["roll"]:
            x["why"].insert(0, "Roll day: the rule changes an option.")
    quiet: list[dict] = []
    for x in steps:
        if not x["key"]:
            quiet.append(x)
            continue
        if quiet:
            cl = [q["_m"]["close"] for q in quiet]
            mo = [q["_m"]["money"] for q in quiet if q["_m"]["money"] is not None]
            if len(quiet) == 1:
                x["quiet"] = (f"1 quiet day before this: NIFTY closed at {_p2(cl[0])}" + (f"; money {inr(mo[0])} (before charges)." if mo else "."))
            else:
                x["quiet"] = (f"{len(quiet)} quiet days before this: NIFTY closed between {_p2(min(cl))} and {_p2(max(cl))}"
                              + (f"; money between {inr(min(mo))} and {inr(max(mo))} (before charges)." if mo else "."))
            quiet = []
    for x in steps:
        del x["_m"]
    # the chart: each option's strike from its opening candle to its closing candle (doc 102: no endless lines)
    lines = []
    for lg in legs:
        e = date.fromisoformat(lg["expiry"])
        sold = lg["role"] == "sold"
        lines.append({"kind": "level", "points": [[mark(lg["open_ms"]), lg["strike"]], [mark(lg["close_ms"]) if lg.get("close_ms") else None, lg["strike"]]],
                      "label": f"{'Sold' if sold else 'Insurance'} {lg['strike']:,.0f} · {e.day} {e:%b}", "dash": not sold,
                      "color": "hold" if sold else "accent",
                      "tip": (f"The sold {word}: we lose when NIFTY goes {'below' if put else 'above'} {lg['strike']:,.0f}" if sold
                              else f"The insurance {word} ({e:%d %b}): it gains when NIFTY {'falls' if put else 'rises'}")})
    candles = []
    for x, kind, lab in ((sig, "signal", "RSI {r:.1f} {op} {lvl}"), (ext, "exit", "RSI {r:.1f} {op} {lvl}")):
        if x is None or x["ms"] not in bar_at:
            continue
        b = bar_at[x["ms"]]
        up = x["side"] == "PE"
        candles.append({"kind": "confirm" if kind == "exit" else "signal", "ms": b["open_ms"], "tf_ms": HOUR_MS,
                        "high": b.get("high", b["close"]), "low": b.get("low", b["close"]),
                        "label": lab.format(r=x["rsi"], op=">" if up else "<", lvl=52 if up else 32),
                        "tip": f"{'Signal' if kind == 'signal' else 'Exit signal'}: RSI(14) closed at {x['rsi']:.2f} at {hm(x['ms'])} IST"})
    # the panel's options parts
    bet = [{"tag": "SOLD", "tone": "sell", "text": (f"{_opt(sold0, True)} for ₹{_p2(sold0['open_px'])} → we collect "
            f"{inr(sold0['open_px'] * lot, False)} now. We keep it while NIFTY stays {'above' if put else 'below'} "
            f"{sold0['strike']:,.0f}; we lose when NIFTY {'falls well below' if put else 'rises well above'} it.")}]
    if hedge0:
        bet.append({"tag": "BOUGHT", "tone": "buy", "text": (f"{_opt(hedge0, True)} for ₹{_p2(hedge0['open_px'])} (cost "
                    f"{inr(hedge0['open_px'] * lot, False)}) — the insurance. It gains when NIFTY {'falls' if put else 'rises'}, "
                    f"so a big move against us hurts less.")})
    result = []
    if done:
        result.append({"label": "This trade, after charges" + (" (still open)" if at_end else ""), "value": inr(net * lot),
                       "sub": f"{pts(net)} pts × {lot}", "tone": 1 if net > 0 else -1})
        if hedge0:
            result.append({"label": "Without insurance", "value": inr(sold_net * lot), "sub": f"{pts(sold_net)} pts × {lot}",
                           "tone": 1 if sold_net > 0 else -1})
            result.append({"label": "The insurance saved" if hedge_net >= 0 else "The insurance cost", "value": inr(hedge_net * lot),
                           "sub": f"{pts(hedge_net)} pts × {lot}", "tone": 1 if hedge_net > 0 else -1})
    rows = []
    for lg in legs:
        rows.append({"tag": "SOLD" if lg["role"] == "sold" else "BOUGHT", "tone": "sell" if lg["role"] == "sold" else "buy",
                     "name": _opt(lg), "open": f"{ist_date(lg['open_ms']):%d %b} {_p2(lg['open_px'])}",
                     "close": f"{ist_date(lg['close_ms']):%d %b} {_p2(lg['close_px'])}" if lg.get("close_px") is not None else "open",
                     "pts": pts(lg.get("gross_pts")), "cost": "—" if lg.get("cost_pts") is None else f"{lg['cost_pts']:.2f}",
                     "inr": "—" if lg.get("net_pts") is None else ("−" if lg["net_pts"] < 0 else "+") + "₹" + f"{abs(lg['net_pts'] * lot):,.2f}",
                     "tone_v": 0 if lg.get("net_pts") is None else (1 if lg["net_pts"] > 0 else -1)})
    gross = round(sum(lg.get("gross_pts") or 0 for lg in legs), 2) if done else None
    cost = round(sum(lg.get("cost_pts") or 0 for lg in legs), 2) if done else None
    leg_table = {"title": "Each option" + (" · same as the backtest file" if bt else ""), "rows": rows,
                 "total": None if not done else {"pts": pts(gross), "cost": f"{cost:.2f}", "inr": ("−" if net < 0 else "+") + "₹" + f"{abs(net * lot):,.2f}",
                                                 "net": f"{pts(net)} pts", "tone_v": 1 if net > 0 else -1},
                 "note": ("Charges = NSE fees + ₹20 brokerage an order, plus 2 points slippage a side on the sold option and 0.5 on the "
                          "insurance (doc 104 §4)." if bt else "Charges = NSE fees + ₹20 brokerage an order (live bid / ask fills).")}
    # money by day (before charges; the last point after charges) and the RSI line over the trade
    held = [d for d in dlist if open_d <= d <= last_d]
    m_this, m_bare = [], []
    for d in held:
        last = done and d == last_d
        v = net if last else money(d)
        w = sold_net if last else money(d, sold_only=True)
        lab = d.strftime("%a %d %b") + (" · opened" if d == open_d else " · closed" if last else "")
        m_this.append([mark(day_close_ms(d)), lab, None if v is None else round(v * lot)])
        m_bare.append([mark(day_close_ms(d)), lab, None if w is None else round(w * lot)])
    fr0 = (sig and bar_at.get(sig["ms"]) or {"open_ms": t0})["open_ms"] - 2 * 86_400_000
    fr1 = (t1 or (bars[-1]["close_ms"] if bars else t0)) + 86_400_000
    rsi_pts = [[b["open_ms"], round(b["rsi"], 2)] for b in bars if fr0 <= b["open_ms"] <= fr1 and b.get("rsi") is not None]
    dots = [{"ms": bar_at[x["ms"]]["open_ms"], "v": x["rsi"], "tone": "go" if x["side"] == "PE" else "stop", "label": f"{x['rsi']:.1f}"}
            for x in (sig, ext) if x is not None and x["ms"] in bar_at]
    charts = [{"kind": "money", "title": f"Money on this trade, day by day · 1 lot ({lot})",
               "note": "At each day's 3:30 PM close, before charges; the last point after charges." if done else "At each day's 3:30 PM close, before charges.",
               "series": [{"name": "This trade", "tone": "ink", "points": m_this}]
               + ([{"name": "Without insurance", "tone": "stop", "dash": True, "points": m_bare}] if hedge0 else [])},
              {"kind": "rsi", "title": "Strength meter · RSI (14 hours)", "points": rsi_pts,
               "guides": [{"v": UPPER, "tone": "go", "label": "52"}, {"v": LOWER, "tone": "stop", "label": "32"}], "dots": dots}]
    words = [["Put" if put else "Call", (f"an option that gains when NIFTY {'falls' if put else 'rises'}. Selling one = we are paid now "
              f"and lose if NIFTY goes {'below' if put else 'above'} its number (the strike).")],
             ["Insurance", f"a cheaper {word} further away that we buy (the hedge). It limits the loss of the sold {word}."],
             ["Roll", "on the 18th the insurance moves to the next month, so it never runs out before the sold option."],
             ["RSI", "NIFTY's strength meter, 0–100, from the last 14 hourly closes. Above 52 = strong, below 32 = weak."]]
    checks = []
    if sig is not None:
        checks.append({"ok": True, "text": f"RSI {sig['rsi']:.2f} {'above 52' if put else 'below 32'} at the {hm(sig['ms'])} candle close ({ist_date(sig['ms']):%d %b})"})
    if spot0:
        otm = sold0["strike"] < spot0 if put else sold0["strike"] > spot0
        checks.append({"ok": sold0["strike"] % STRIKE_STEP == 0 and otm,
                       "text": f"Sold strike {sold0['strike']:,.0f}: a multiple of 500, {'out of' if otm else 'NOT out of'} the money (NIFTY {_p2(spot0)})"})
    e0 = date.fromisoformat(sold0["expiry"])
    checks.append({"ok": e0.month in (3, 6, 9, 12) and (e0.year, e0.month) > (open_d.year, open_d.month),
                   "text": f"Sold expiry {e0:%d %b %Y}: a quarterly after {open_d:%B}"})
    if hedge0:
        gap = abs(hedge0["strike"] - sold0["strike"])
        checks.append({"ok": gap == HEDGE_GAP, "text": f"Insurance {hedge0['strike']:,.0f}: {gap:,.0f} points further out"
                       + ("" if gap == HEDGE_GAP else " (the nearest priced strike)")})
    for lg in legs:
        if lg.get("why") == "hedge_roll":
            checks.append({"ok": True, "text": f"Insurance rolled on {ist_date(lg['close_ms']):%d %b} (first trading day on or after the 18th)"})
    if ext is not None:
        checks.append({"ok": True, "text": f"Exit: RSI {ext['rsi']:.2f} {'below 32' if put else 'above 52'} at the {hm(ext['ms'])} candle close ({ist_date(ext['ms']):%d %b})"})
    held_days = len(held) - 1 if held else 0
    vals = [x[2] for x in m_this[:-1] if x[2] is not None] if done else [x[2] for x in m_this if x[2] is not None]
    facts = [{"name": "Days held", "value": f"{held_days} trading day{'s' if held_days != 1 else ''}"},
             {"name": "NIFTY", "value": f"{_p2(spot0)} → {_p2(nclose(last_d))}" if spot0 and nclose(last_d) else "—"},
             {"name": "Charges (all orders)", "value": "—" if cost is None else f"{cost:.2f} pts · {inr(cost * lot, False)}"},
             {"name": "Best day (before charges)", "value": inr(max(vals)) if vals else "—"},
             {"name": "Worst day (before charges)", "value": inr(min(vals)) if vals else "—"},
             {"name": "Prices", "value": "NSE closing prices (bhavcopy)" if bt else "live Kotak bid / ask"}]
    d0, d1 = open_d, last_d
    span = f"{d0:%a %d %b} → {d1:%a %d %b %Y}" if done else f"from {d0:%a %d %b %Y} · open"
    res_txt = inr(net * lot) if done else "open"
    if done and not at_end:
        now_line = (f"Ended {_when(t1)}. " + (f"NIFTY's strength meter turned {'below 32' if put else 'above 52'}, so the rule closed both options. " if ext else "")
                    + f"Result {inr(net * lot)} for 1 lot" + (f". Without the insurance it would have been {inr(sold_net * lot)}." if hedge0 else "."))
    elif at_end:
        now_line = f"Still open when the backtest data ends ({d1:%d %b %Y}): {inr(net * lot)} at that day's closing prices."
    else:
        now_line = steps[-1]["text"] if steps else "Open."
    if steps:
        steps[-1] = {**steps[-1], "now": now_line}
    # hour by hour (owner 6 Dec: "sometimes day by day, hours by hours"): NIFTY's 1H candles over the trade with the RSI,
    # the distance to the sold strike and each option's price where one exists — a live capture inside that hour, the
    # NSE close on the day's last candle, else none (the page says so; nothing is filled in)
    caps = intraday or {}
    hours = []
    prev_c = None
    # each option's own price points over the trade (owner 6 Dec: "as the trade progresses I must see the options and the
    # P&L"): its fills, every NSE close, and a live capture per hour where one exists — never a filled-in price
    # each point: [chart time (the candle it sits on), price, source, real time (shown on the page)]
    leg_px: list[list[list]] = [[[mark(lg["open_ms"]), lg["open_px"], "fill", lg["open_ms"]]] for lg in legs]
    for b in bars:
        d = ist_date(b["open_ms"])
        if not (open_d <= d <= last_d):
            prev_c = b["close"]
            continue
        k = next((lg["strike"] for lg in active(d) if lg["role"] == "sold"), sold0["strike"])
        opts = []
        legs_on = [lg for lg in legs if lg["open_ms"] - 60_000 <= b["close_ms"] and (not lg.get("close_ms") or lg["close_ms"] > b["open_ms"])]
        for lg in sorted(legs_on, key=lambda x: x["role"] != "sold"):
            nm = ("Sold " + word) if lg["role"] == "sold" else "Insurance"
            got = [c for c in caps.get(leg_key(lg), []) if b["open_ms"] <= c[0] < b["close_ms"]]
            li = legs.index(lg)
            if b["close_ms"] >= day_close_ms(d) and (daily.get(d.isoformat()) or {}).get(leg_key(lg)) is not None:
                opts.append([nm, daily[d.isoformat()][leg_key(lg)], "NSE close"])  # the day's last hour: the price the backtest uses
                if mark(day_close_ms(d)) > leg_px[li][-1][0] and (not lg.get("close_ms") or day_close_ms(d) < lg["close_ms"]):
                    leg_px[li].append([mark(day_close_ms(d)), daily[d.isoformat()][leg_key(lg)], "NSE close", day_close_ms(d)])
            elif got:
                opts.append([nm, got[-1][1], got[-1][2]])
                if got[-1][0] > leg_px[li][-1][0]:
                    leg_px[li].append([got[-1][0], got[-1][1], got[-1][2], got[-1][0]])
            else:
                opts.append([nm, None, None])
        hours.append({"ms": b["open_ms"], "close_ms": b["close_ms"], "day": f"{d:%a %d %b}", "when": _when(b["close_ms"]).split(" · ")[1],
                      "open": b.get("open"), "high": b.get("high"), "low": b.get("low"), "close": b["close"],
                      "chg": None if prev_c is None else round(b["close"] - prev_c, 2),
                      "rsi": None if b.get("rsi") is None else round(b["rsi"], 2), "dist": round(dist(b["close"], k), 2), "k": k, "opts": opts})
        prev_c = b["close"]
    for lg, px in zip(legs, leg_px):
        if lg.get("close_ms") and lg.get("close_px") is not None:
            px.append([mark(lg["close_ms"]), lg["close_px"], "fill", lg["close_ms"]])
        elif live and leg_key(lg) in live and live[leg_key(lg)][0] > px[-1][0]:  # an open option: its quote now
            q = live[leg_key(lg)]
            px.append([q[0], q[1], q[2], q[0]])
    position = {"lot": lot, "side": side, "start_ms": mark(t0), "end_ms": mark(t1) if t1 else None, "net": net,
                "legs": [{"name": _opt(lg), "role": lg["role"], "tag": "SOLD" if lg["role"] == "sold" else "BOUGHT",
                          "open_ms": mark(lg["open_ms"]), "open_px": lg["open_px"],
                          "close_ms": mark(lg["close_ms"]) if lg.get("close_ms") else None, "close_px": lg.get("close_px"),
                          "gross": lg.get("gross_pts"), "prices": px} for lg, px in zip(legs, leg_px)],
                "nifty": [[h["close_ms"], h["close"]] for h in hours]}
    position["now"] = position_now(position)
    charts.insert(1, {"kind": "prices", "title": "Option prices day by day",
                      "note": "Each option's price from its opening to its closing: NSE closing prices, plus the hours we captured live.",
                      "series": [{"name": ("Sold " if lg["role"] == "sold" else "Insurance ") + _opt(lg), "tone": "hold" if lg["role"] == "sold" else "accent",
                                  "dash": lg["role"] != "sold", "points": [[p_[0], p_[1]] for p_ in px]} for lg, px in zip(legs, leg_px)]})
    tf = "1H" if (d1 - d0).days <= 6 else "4H"
    vtag = f" v{trade['version']}" if trade.get("version") and trade["version"] != "0.1" else ""
    return {"strategy": KIND, "name": f"{NAME}{vtag} · " + (f"backtest trade {trade['n']}" if bt else "paper"),
            "head": f"SELL {side} · {span} · {res_txt} (1 lot)", "side": "long" if put else "short",
            "tf": tf, "tf_ms": HOUR_MS if tf == "1H" else 4 * HOUR_MS, "frame": {"from_ms": fr0, "to_ms": fr1},
            "focus_ms": (bar_at[sig["ms"]]["open_ms"] if sig and sig["ms"] in bar_at else t0), "numbered": True,
            "phases": list(STORY_PHASES), "layers": ["setup", "steps"], "steps": steps, "lines": lines, "candles": candles, "touches": [], "boxes": [],
            "series": [], "levels": [], "path": [], "now": None, "checks": checks, "facts": facts,
            "bet": bet, "result": result, "legs": leg_table, "charts": charts, "words": words,
            "net_pts": net, "net_inr": None if net is None else round(net * lot, 2), "source": trade["source"], "n": trade.get("n"),
            "no_bells": bt, "key_days": KEY_DAYS_VERSION, "hours": hours, "position": position,
            "hours_note": ("Option prices each hour only where we captured them live (Kotak / SmartAPI, nearest expiries, from Jun 2026); "
                           "the day's last hour shows NSE's closing price; '—' = no price for that hour.")}  # a backtest trade rang no phone: the panel leaves out doc 102's ring / silent tags
