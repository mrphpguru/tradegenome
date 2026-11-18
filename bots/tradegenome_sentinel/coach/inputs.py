"""The coach's facts, shaped from what Sentinel already has (82_DECISION_COACH_C1_PLAN.md §2, §7). Pure: the viewer's
/api/coach reads the sources (bias view, 15M candles, news calendar, journal, CoinDCX portfolio) and passes them in.

  bias(view)                     the trader view's 15M / 1H rows → {"15M": "bull" | "bear" | None, "1H": …}
  atr(bars15)                    ATR(15M) now and its ratio to the median of the last 20 days
  liquidity(levels, price)       untouched key levels above / below price, nearest first
  self_stats(trades, …)          today's trades, R and money, losses in a row, the week's R, the month in % of the account
  positions(portfolio, markets)  every open lot (or position) as coach.size.Position, at its own SL

The day starts 05:30 IST = 00:00 UTC (owner decision 4); the week on Monday, the month on the 1st, both from that hour.
R: the journal's realized R; a trade without one (CoinDCX-synced trades carry no plan) counts its money ÷ today's
risk per trade, so the daily R stop still sees it.
"""
from __future__ import annotations

from datetime import datetime, timedelta, timezone
from decimal import Decimal
from statistics import median

from bots.tradegenome_sentinel.coach.size import Position

UTC = timezone.utc
DIR_VOTE = {"up": "bull", "turning_up": "bull", "down": "bear", "turning_down": "bear"}
ATR_N = 14
MEDIAN_BARS = 20 * 96  # 20 days of 15M candles (CoinDCX trades round the clock)


def bias(view: dict | None) -> dict:
    rows = {r.get("tf"): r for r in (view or {}).get("rows") or [] if r.get("status") == "closed"}
    return {tf: DIR_VOTE.get((rows.get(tf) or {}).get("dir")) for tf in ("15M", "1H")}


def _trs(bars) -> list[Decimal]:
    """True ranges of (open ms, (o, h, l, c)) candles, from the second one."""
    return [max(h - lo, abs(h - bars[i - 1][1][3]), abs(lo - bars[i - 1][1][3]))
            for i, (_, (o, h, lo, c)) in enumerate(bars) if i]


def atr(bars15) -> tuple[Decimal | None, Decimal | None]:
    """(ATR(15M) of the last 14 closed candles — TV.atr's simple mean, ratio to the median ATR of the last 20 days)."""
    tr = _trs(list(bars15))
    if len(tr) < ATR_N:
        return None, None
    roll, s = [], sum(tr[:ATR_N])
    roll.append(s / ATR_N)
    for i in range(ATR_N, len(tr)):
        s += tr[i] - tr[i - ATR_N]
        roll.append(s / ATR_N)
    now = roll[-1]
    base = roll[-MEDIAN_BARS:]
    med = Decimal(str(median(base))) if len(base) >= 96 else None
    return now, (now / med if med else None)


def liquidity(levels: list[dict], price, k: int = 3, name=lambda lv: lv.get("name") or lv.get("kind")) -> dict:
    """{"above": [{price, name}], "below": [...]}, nearest first; `levels`: alerts.engine.key_levels rows."""
    if price is None:
        return {"above": [], "below": []}
    p = Decimal(str(price))
    merged: dict[str, list[str]] = {}  # one row per price: "1D PDH · 4H level"
    for lv in levels:
        ns = merged.setdefault(_plain(lv["price"]), [])
        if name(lv) not in ns:
            ns.append(name(lv))
    rows = [{"price": pr, "name": " · ".join(ns)} for pr, ns in merged.items()]
    up = sorted((r for r in rows if Decimal(r["price"]) > p), key=lambda r: Decimal(r["price"]))
    dn = sorted((r for r in rows if Decimal(r["price"]) < p), key=lambda r: -Decimal(r["price"]))
    return {"above": up[:k], "below": dn[:k]}


def _plain(v) -> str:
    s = f"{Decimal(str(v)):f}"
    return s.rstrip("0").rstrip(".") if "." in s else s


def day_start(now_ms: int) -> int:
    t = datetime.fromtimestamp(now_ms / 1000, UTC)
    return int(datetime(t.year, t.month, t.day, tzinfo=UTC).timestamp() * 1000)


def _money(t: dict, rate) -> Decimal | None:
    if t.get("realized_pnl") is None:
        return None
    v = Decimal(str(t["realized_pnl"]))
    if (t.get("currency") or "INR") == "USDT":
        return v * Decimal(str(rate)) if rate is not None else None
    return v


def self_stats(trades: list[dict], now_ms: int, rate, risk_money, account_inr) -> dict:
    """trades: viewer/journal.py rows of every market since the month start (the week's start when earlier), each with
    its "market_key". risk_money: today's risk per trade in INR, one number or {market key: …} (a trade without R
    counts its money ÷ its own market's risk per trade). Money in INR (USDT at CoinDCX's rate)."""
    d0 = day_start(now_ms)
    t = datetime.fromtimestamp(d0 / 1000, UTC)
    w0 = d0 - t.weekday() * 86_400_000
    m0 = int(datetime(t.year, t.month, 1, tzinfo=UTC).timestamp() * 1000)
    def rm_of(x: dict) -> Decimal | None:
        v = risk_money.get(x.get("market_key")) if isinstance(risk_money, dict) else risk_money
        return Decimal(str(v)) if v else None

    def r_of(x: dict, money: Decimal | None) -> Decimal | None:
        if x.get("realized_r") is not None:
            return Decimal(str(x["realized_r"]))
        rm = rm_of(x)
        return money / rm if money is not None and rm else None

    closed = sorted((x for x in trades if x.get("status") == "closed" and x.get("closed_ms")), key=lambda x: x["closed_ms"])
    today = [x for x in closed if x["closed_ms"] >= d0]
    opened_today = [x for x in trades if (x.get("opened_ms") or 0) >= d0]
    day_r, day_money, r_known = Decimal(0), Decimal(0), True
    for x in today:
        m = _money(x, rate)
        r = r_of(x, m)
        day_money += m or 0
        if r is None:
            r_known = False
        else:
            day_r += r
    run, last_loss = 0, None
    for x in reversed(today):
        m = _money(x, rate)
        if m is None or m >= 0:
            break
        run += 1
        last_loss = last_loss or x["closed_ms"]
    week = [r_of(x, _money(x, rate)) for x in closed if x["closed_ms"] >= w0]
    month = [_money(x, rate) for x in closed if x["closed_ms"] >= m0]
    acc = Decimal(str(account_inr)) if account_inr else None
    return {"day": {"trades": len(opened_today), "r": day_r if r_known else None, "money": day_money,
                    "losses_in_row": run, "last_loss_ms": last_loss},
            "week_r": None if any(r is None for r in week) else sum(week, Decimal(0)),
            "month_pct": (sum((m or 0 for m in month), Decimal(0)) / acc * 100) if acc else None}


def positions(portfolio: dict, market_of_pair: dict[str, str]) -> list[Position]:
    """Every open trade as coach.size.Position: each lot at its own SL (order, typed, else the position's), else the
    whole position at its SL. A pair without a Sentinel market keeps CoinDCX's market name."""
    out = []
    for p in (portfolio or {}).get("positions") or []:
        mk = market_of_pair.get(p.get("pair")) or (p.get("market") or "").lower()
        w = p.get("margin") or "INR"
        lots = p.get("lots") or []
        for x in lots or [p]:
            q, e = x.get("qty"), x.get("entry")
            if not q or e is None:
                continue
            sl = x.get("stop_loss")
            out.append(Position(mk, w, x.get("side") or p.get("side"), Decimal(str(q)), Decimal(str(e)),
                                Decimal(str(sl)) if sl else None))
    return out
