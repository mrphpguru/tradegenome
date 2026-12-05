"""RSI 52/32 NIFTY backtest at NSE closing prices (PREREGISTRATION.md). Six strike rules, a coin-flip control.

Usage: python3 backtest.py <data dir with bhav.tsv + nifty_m1.tsv> [runs]
Writes results/backtest_<rule>.csv (one row per leg) and results/backtest_summary.json.
"""
from __future__ import annotations

import json
import math
import random
import sys
from bisect import bisect_left
from datetime import date
from pathlib import Path

import pandas as pd

sys.path.insert(0, str(Path(__file__).parent))
from check_signals import hourly, rsi, signals  # noqa: E402

BASE = Path(__file__).resolve().parents[1]
DATA = Path(sys.argv[1]) if len(sys.argv) > 1 else BASE / "data"
RUNS = int(sys.argv[2]) if len(sys.argv) > 2 else 200
LOT, R, STEP, HEDGE_GAP, ROLL_DAY = 65, 0.065, 500, 500, 18
SLIP = {"sold": 2.0, "hedge": 0.5}
DEV_END, CONF_START = date(2024, 12, 31), date(2025, 1, 1)
RULES = ["far200", "near300", "d15", "d20", "d25", "d30"]


def charges_pts(day: date, price: float, sell: bool) -> float:
    """NSE charges for one order of one lot, in NIFTY points."""
    prem = price * LOT
    stt = (0.001 if day >= date(2024, 10, 1) else 0.000625) * prem if sell else 0.0
    txn, sebi = 0.0003503 * prem, 1e-6 * prem
    stamp = 0.0 if sell else 0.00003 * prem
    return (20 + stt + txn + sebi + 0.18 * (20 + txn + sebi) + stamp) / LOT


# ---- Black-76 -------------------------------------------------------------------------------------------------------

def _n(x):
    return 0.5 * (1 + math.erf(x / math.sqrt(2)))


def b76(f, k, t, v, call):
    if v <= 0 or t <= 0:
        return max(0.0, (f - k) if call else (k - f)) * math.exp(-R * t)
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    d2 = d1 - v * math.sqrt(t)
    df = math.exp(-R * t)
    return df * (f * _n(d1) - k * _n(d2)) if call else df * (k * _n(-d2) - f * _n(-d1))


def implied(f, k, t, px, call):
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


def delta(f, k, t, v, call):
    d1 = (math.log(f / k) + 0.5 * v * v * t) / (v * math.sqrt(t))
    return math.exp(-R * t) * (_n(d1) if call else _n(d1) - 1)


# ---- data -----------------------------------------------------------------------------------------------------------

class Chains:
    def __init__(self, path: Path):
        b = pd.read_csv(path, sep="\t", parse_dates=["d", "e"])
        b["d"], b["e"] = b.d.dt.date, b.e.dt.date
        self.days = sorted(b.d.unique())
        self.by = {}
        for (d, e), g in b.groupby(["d", "e"]):
            self.by[(d, e)] = {float(k): (ce, cv, pe, pv) for k, ce, cv, pe, pv in
                               zip(g.k, g.ce_ltp, g.ce_volume, g.pe_ltp, g.pe_volume)}
        self.exp_of_day = {}
        for (d, e) in self.by:
            self.exp_of_day.setdefault(d, []).append(e)
        self._delta = {}

    def monthly(self, d: date, y: int, m: int) -> date | None:
        es = [e for e in self.exp_of_day.get(d, []) if e.year == y and e.month == m]
        return max(es) if es else None

    def price(self, d: date, e: date, k: float, typ: str):
        row = self.by.get((d, e), {}).get(k)
        if row is None:
            return None
        px = row[0] if typ == "CE" else row[2]
        return float(px) if px and px > 0 else None

    def deltas(self, d: date, e: date, typ: str) -> dict[float, float]:
        key = (d, e, typ)
        if key in self._delta:
            return self._delta[key]
        ch = self.by.get((d, e), {})
        t = max((e - d).days, 0.5) / 365
        pairs = [(abs(v[0] - v[2]), k, v[0], v[2]) for k, v in ch.items() if v[0] and v[2] and v[0] > 0 and v[2] > 0]
        out = {}
        if pairs:
            _, k0, c0, p0 = min(pairs)
            f = k0 + (c0 - p0) * math.exp(R * t)
            for k, v in ch.items():
                px, vol = (v[0], v[1]) if typ == "CE" else (v[2], v[3])
                if not px or px <= 0 or not vol:
                    continue
                iv = implied(f, k, t, float(px), typ == "CE")
                if iv:
                    out[k] = abs(delta(f, k, t, iv, typ == "CE"))
        self._delta[key] = out
        return out


def hedge_pick(ch: "Chains", d: date, e: date, k: float, typ: str) -> tuple[float, float] | None:
    """The hedge strike: k, else the nearest strike further out of the money (up to 1,000 points) with a close."""
    for step in range(0, 1001, 50):
        kk = k + step if typ == "CE" else k - step
        p = ch.price(d, e, kk, typ)
        if p is not None:
            return kk, p
    return None


def spot_close(h: pd.DataFrame) -> dict[date, float]:
    return {d: float(c) for d, c in h.close.groupby(h.index.date).last().items()}


# ---- strike rules ---------------------------------------------------------------------------------------------------

def choose(rule: str, ch: Chains, d: date, e: date, typ: str, spot: float) -> float | None:
    rows = ch.by.get((d, e), {})
    cand = []
    for k, (ce, cv, pe, pv) in rows.items():
        if k % STEP:
            continue
        px, vol = (ce, cv) if typ == "CE" else (pe, pv)
        if not px or px <= 0 or not vol:
            continue
        if (typ == "CE" and k <= spot) or (typ == "PE" and k >= spot):
            continue
        cand.append((k, float(px)))
    if not cand:
        return None
    if rule == "far200":
        ok = [k for k, p in cand if p >= 200]
        if not ok:
            return None
        return max(ok) if typ == "CE" else min(ok)
    if rule == "near300":
        return min(cand, key=lambda x: (abs(x[1] - 300), x[0]))[0]
    target = int(rule[1:]) / 100
    ds = ch.deltas(d, e, typ)
    c = [(abs(ds[k] - target), k) for k, _ in cand if k in ds]
    return min(c)[1] if c else None


# ---- the simulation -------------------------------------------------------------------------------------------------

def quarterly_after(ch: Chains, d: date, skip: int = 0) -> date | None:
    y, m, found = d.year, d.month, []
    for _ in range(15):
        m += 1
        if m > 12:
            y, m = y + 1, 1
        if m in (3, 6, 9, 12):
            e = ch.monthly(d, y, m)
            if e:
                found.append(e)
                if len(found) > skip:
                    return found[skip]
    return None


def roll_days(ch: Chains) -> set[date]:
    out, seen = set(), set()
    for d in ch.days:
        if d.day >= ROLL_DAY and (d.year, d.month) not in seen:
            seen.add((d.year, d.month))
            out.add(d)
    return out


def hedge_expiry(ch: Chains, d: date, rolled: bool) -> date | None:
    y, m = d.year, d.month
    if rolled:
        y, m = (y + 1, 1) if m == 12 else (y, m + 1)
    e = ch.monthly(d, y, m)
    if e is None or e <= d:
        y, m = (y + 1, 1) if m == 12 else (y, m + 1)
        e = ch.monthly(d, y, m)
    return e


def simulate(rule: str, events: list[tuple[date, str]], ch: Chains, spot: dict, rolls: set) -> tuple[list[dict], dict]:
    legs, pos, stats = [], None, {"no_strike": 0, "stale_exit": 0, "rolls": 0}
    last_px: dict = {}
    ev_by_day: dict[date, list[str]] = {}
    for d, s in events:
        ev_by_day.setdefault(d, []).append(s)
    start = events[0][0] if events else None
    trade_no = 0

    def px_or_last(d, leg):
        p = ch.price(d, leg["e"], leg["k"], leg["typ"])
        if p is None:
            stats["stale_exit"] += 1
            return last_px.get((leg["e"], leg["k"], leg["typ"]), 0.0)
        return p

    def close_leg(d, leg, why):
        p = px_or_last(d, leg)
        role = leg["role"]
        sign = 1 if role == "sold" else -1  # sold earns open - close; hedge earns close - open
        gross = sign * (leg["open_px"] - p)
        cost = 2 * SLIP[role] + charges_pts(leg["open_day"], leg["open_px"], role == "sold") + \
            charges_pts(d, p, role != "sold")
        legs.append({**{k: leg[k] for k in ("trade", "side", "role", "typ", "e", "k", "open_day", "open_px")},
                     "close_day": d, "close_px": p, "why": why, "gross": round(gross, 2), "cost": round(cost, 2),
                     "net": round(gross - cost, 2)})

    def open_pos(d, side, rolled, keep_trade=None):
        nonlocal trade_no
        typ = "PE" if side == "PE" else "CE"
        sp = spot.get(d)
        if sp is None:
            return None
        k = e = None
        for skip in (0, 1):
            e = quarterly_after(ch, d, skip)
            k = choose(rule, ch, d, e, typ, sp) if e else None
            if k is not None:
                break
        if k is None:
            stats["no_strike"] += 1
            return None
        he = hedge_expiry(ch, d, rolled)
        hk = k + HEDGE_GAP if typ == "CE" else k - HEDGE_GAP
        got = hedge_pick(ch, d, he, hk, typ) if he else None
        sp_px = ch.price(d, e, k, typ)
        if got is None or sp_px is None:
            stats["no_strike"] += 1
            return None
        hk, hp = got
        if keep_trade is None:
            trade_no += 1
        t = keep_trade or trade_no
        return {"side": side, "rolled_hedge": rolled,
                "legs": [{"trade": t, "side": side, "role": "sold", "typ": typ, "e": e, "k": k, "open_day": d, "open_px": sp_px},
                         {"trade": t, "side": side, "role": "hedge", "typ": typ, "e": he, "k": hk, "open_day": d, "open_px": hp}]}

    for d in ch.days:
        if start is None or d < start:
            continue
        for pos_leg in (pos or {}).get("legs", []):
            p = ch.price(d, pos_leg["e"], pos_leg["k"], pos_leg["typ"])
            if p is not None:
                last_px[(pos_leg["e"], pos_leg["k"], pos_leg["typ"])] = p
        if pos and d in rolls:
            sold, hedge = pos["legs"][0], pos["legs"][-1]
            if sold["e"].year == d.year and sold["e"].month == d.month:
                for lg in pos["legs"]:
                    close_leg(d, lg, "roll")
                new = open_pos(d, pos["side"], True, keep_trade=sold["trade"])
                stats["rolls"] += 1
                pos = new
            elif hedge["role"] == "hedge" and (hedge["e"].year, hedge["e"].month) <= (d.year, d.month):
                close_leg(d, hedge, "hedge_roll")
                he = hedge_expiry(ch, d, True)
                got = hedge_pick(ch, d, he, hedge["k"], hedge["typ"]) if he else None
                if got is not None:
                    pos["legs"][1] = {**hedge, "e": he, "k": got[0], "open_day": d, "open_px": got[1]}
                else:
                    stats["no_hedge"] = stats.get("no_hedge", 0) + 1
                    pos["legs"] = [sold]
                stats["rolls"] += 1
        for s in ev_by_day.get(d, []):
            if pos and pos["side"] == s:
                continue
            if pos:
                for lg in pos["legs"]:
                    close_leg(d, lg, "signal")
                pos = None
            pos = open_pos(d, s, d >= next((r for r in sorted(rolls) if r.year == d.year and r.month == d.month), date.max))
    if pos:
        for lg in pos["legs"]:
            close_leg(ch.days[-1], lg, "open_at_end")
    return legs, stats


def summarise(legs: list[dict], lo: date | None = None, hi: date | None = None) -> dict:
    df = pd.DataFrame(legs)
    if df.empty:
        return {"trades": 0, "net": 0.0}
    first = df.groupby("trade").open_day.min()
    keep = first[(first >= (lo or date.min)) & (first <= (hi or date.max))].index
    df = df[df.trade.isin(keep)]
    tr = df.groupby("trade").agg(net=("net", "sum"), gross=("gross", "sum"), cost=("cost", "sum"), side=("side", "first"),
                                 day=("open_day", "min"))
    if tr.empty:
        return {"trades": 0, "net": 0.0}
    eq = tr.sort_values("day").net.cumsum()
    yrs = tr.groupby(tr.day.map(lambda x: x.year)).net.sum().round(1)
    return {"trades": int(len(tr)), "net": round(float(tr.net.sum()), 1), "gross": round(float(tr.gross.sum()), 1),
            "cost": round(float(tr.cost.sum()), 1), "win_pct": round(float((tr.net > 0).mean() * 100), 1),
            "avg_win": round(float(tr.net[tr.net > 0].mean()), 1) if (tr.net > 0).any() else None,
            "avg_loss": round(float(tr.net[tr.net <= 0].mean()), 1) if (tr.net <= 0).any() else None,
            "worst": round(float(tr.net.min()), 1), "best": round(float(tr.net.max()), 1),
            "deepest_fall": round(float((eq - eq.cummax()).min()), 1),
            "net_without_best3": round(float(tr.net.sum() - tr.net.nlargest(3).sum()), 1),
            "by_side": {k: round(float(v), 1) for k, v in tr.groupby("side").net.sum().items()},
            "by_year": {int(k): float(v) for k, v in yrs.items()}}


def main():
    ch = Chains(DATA / "bhav.tsv")
    h = hourly()
    h["rsi"] = rsi(h.close)
    sig = signals(h)
    spot = spot_close(h)
    days = set(ch.days)
    events = []
    for ts, s in zip(sig.ts, sig.sell):
        d = ts.date()
        while d not in days and d <= ch.days[-1]:
            d = date.fromordinal(d.toordinal() + 1)
        if d in days:
            events.append((d, s))
    rolls = roll_days(ch)
    out = {"signals": len(events), "first": str(events[0][0]), "last": str(events[-1][0]), "rules": {}}
    for rule in RULES:
        legs, stats = simulate(rule, events, ch, spot, rolls)
        pd.DataFrame(legs).to_csv(BASE / f"results/backtest_{rule}.csv", index=False)
        out["rules"][rule] = {"stats": stats, "all": summarise(legs),
                              "dev": summarise(legs, hi=DEV_END), "conf": summarise(legs, lo=CONF_START)}
        print(rule, stats, "dev", out["rules"][rule]["dev"]["net"], out["rules"][rule]["dev"]["trades"], flush=True)
    rng = random.Random(20261206)
    for rule in RULES:
        devs, confs = [], []
        for _ in range(RUNS):
            ev = [(d, rng.choice(["PE", "CE"])) for d, _ in events]
            legs, _ = simulate(rule, ev, ch, spot, rolls)
            devs.append(summarise(legs, hi=DEV_END)["net"])
            confs.append(summarise(legs, lo=CONF_START)["net"])
        q = lambda xs, p: round(sorted(xs)[int(p * (len(xs) - 1))], 1)  # noqa: E731
        out["rules"][rule]["random"] = {"runs": RUNS, "dev_median": q(devs, .5), "dev_p90": q(devs, .9),
                                        "conf_median": q(confs, .5), "conf_p90": q(confs, .9)}
        print(rule, "random", out["rules"][rule]["random"], flush=True)
    (BASE / "results/backtest_summary.json").write_text(json.dumps(out, indent=1, default=str))


if __name__ == "__main__":
    main()
