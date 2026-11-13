"""The standard measures of a run (doc 48 §4), computed from its trades only, so every run is measured the same way.

Money and points are Decimal from the trades file's strings; percentages are rounded half-even to 2 dp like the
research scripts. Descriptive only: no measure says whether a strategy is good.
"""
from __future__ import annotations

import math
import statistics as stx
from collections import defaultdict
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D

IST = timedelta(hours=5, minutes=30)


def f2(x):
    return None if x is None else float(round(x, 2))


def parse_time(s):
    return datetime.strptime(s, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)


def session(t):
    """The world session from the one session catalog (config/sessions.json, doc 75), daylight saving followed."""
    from bots.tradegenome_sentinel import session_catalog
    return session_catalog.label(session_catalog.session_of(t if isinstance(t, int) else int(t.timestamp() * 1000)))



def _group(trades):
    w = sum(t["result"] == "win" for t in trades)
    usd = sum((D(t["net_usd"]) for t in trades), D(0))
    return {"trades": len(trades), "wins": w, "win_pct": f2(D(100) * w / len(trades)), "net_usd": f2(usd)}


def measures(trades):
    n = len(trades)
    if n == 0:
        return {"trades": 0}
    net = [D(t["net_pts"]) for t in trades]
    usd = [D(t["net_usd"]) for t in trades]
    wins = [t for t in trades if t["result"] == "win"]
    losses = [t for t in trades if t["result"] == "loss"]
    p = len(wins) / n
    avg_win = sum((D(t["net_pts"]) for t in wins), D(0)) / len(wins) if wins else None
    avg_loss = -sum((D(t["net_pts"]) for t in losses), D(0)) / len(losses) if losses else None
    breakeven, note = None, None
    if avg_win is not None and avg_win <= 0:
        note = "a win still loses money after fees"
    elif avg_win is not None and avg_loss is not None and avg_loss > 0:
        breakeven = D(100) * avg_loss / (avg_win + avg_loss)
    gains = sum((x for x in net if x > 0), D(0))
    pains = -sum((x for x in net if x < 0), D(0))
    peak = cum = worst_dd = D(0)
    for x in usd:
        cum += x
        peak = max(peak, cum)
        worst_dd = max(worst_dd, peak - cum)
    streak = worst = 0
    for t in trades:
        streak = streak + 1 if t["result"] == "loss" else 0
        worst = max(worst, streak)
    r = [D(t["net_pts"]) / D(t["risk_pts"]) for t in trades if t.get("risk_pts") and D(t["risk_pts"]) > 0]
    by_s, by_side, by_m = defaultdict(list), defaultdict(list), defaultdict(list)
    for t in trades:
        et = parse_time(t["entry_time"])
        by_s[session(et)].append(t)
        by_side[t["side"]].append(t)
        by_m[(et + IST).strftime("%Y-%m")].append(t)
    total = sum(net, D(0))
    return {
        "trades": n, "wins": len(wins), "losses": len(losses), "other": n - len(wins) - len(losses),
        "win_pct": f2(D(100) * len(wins) / n),
        "win_pct_noise": round(196 * math.sqrt(p * (1 - p) / n), 1),
        "breakeven_win_pct": f2(breakeven), "breakeven_note": note,
        "avg_net_pts": f2(total / n), "total_net_pts": f2(total), "total_net_usd": f2(sum(usd, D(0))),
        "avg_net_r": f2(sum(r, D(0)) / len(r)) if len(r) == n else None,
        "avg_fees_pts": f2(sum((D(t["fees_pts"]) for t in trades), D(0)) / n) if all("fees_pts" in t for t in trades) else None,
        "profit_factor": f2(gains / pains) if pains > 0 else None,
        "max_drawdown_usd": f2(worst_dd), "worst_losing_streak": worst,
        "median_minutes": stx.median(t["minutes"] for t in trades) if all("minutes" in t for t in trades) else None,
        "by_session": {k: _group(v) for k, v in sorted(by_s.items())},
        "by_side": {k: _group(v) for k, v in sorted(by_side.items())},
        "by_month": {k: _group(v) for k, v in sorted(by_m.items())},
    }
