"""Diagnosis part 2 (PREREGISTRATION_part2.md): entry-time chop filters on RSI 52/32 0.1, real Kotak charges.
Reuses research_rsi5232_sl_2026-12-06/scripts/sl.py (the 0.1 backtest + charges + an entry hook).
Usage: python3 chop.py <data dir> [runs]
"""
from __future__ import annotations

import json
import random
import sys
from datetime import date
from pathlib import Path

import pandas as pd

HERE = Path(__file__).resolve().parent
SL = HERE.parents[1] / "research_rsi5232_sl_2026-12-06/scripts"
sys.path.insert(0, str(SL))
DATA, RUNS = sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 100
import sl  # noqa: E402  (sets the 0.1 modules up with the data dir and the Kotak charges)

B, CS = sl.B, sl.CS


def daily_ohlc():
    m = pd.read_csv(Path(DATA) / "nifty_m1.tsv", sep="\t", parse_dates=["ts_utc"])
    m["ts"] = m.ts_utc + pd.Timedelta(hours=5, minutes=30)
    t = m.ts.dt.time
    m = m[(t >= pd.Timestamp("09:15").time()) & (t < pd.Timestamp("15:30").time())]
    g = m.groupby(m.ts.dt.date).agg(o=("open", "first"), h=("high", "max"), l=("low", "min"), c=("close", "last"))
    return g


def adx(g, n=14):
    up, dn = g.h.diff(), -g.l.diff()
    pdm = up.where((up > dn) & (up > 0), 0.0)
    ndm = dn.where((dn > up) & (dn > 0), 0.0)
    tr = pd.concat([g.h - g.l, (g.h - g.c.shift()).abs(), (g.l - g.c.shift()).abs()], axis=1).max(axis=1)
    atr = tr.ewm(alpha=1 / n, adjust=False).mean()
    pdi = 100 * pdm.ewm(alpha=1 / n, adjust=False).mean() / atr
    ndi = 100 * ndm.ewm(alpha=1 / n, adjust=False).mean() / atr
    dx = 100 * (pdi - ndi).abs() / (pdi + ndi)
    return dx.ewm(alpha=1 / n, adjust=False).mean()


def main():
    ch = B.Chains(Path(DATA) / "bhav.tsv")
    h = CS.hourly()
    h["rsi"] = CS.rsi(h.close)
    spot, rolls, days = B.spot_close(h), B.roll_days(ch), ch.days
    ev = sl.to_days(sl.sig_levels(h), days)
    sig_days = [d for d, _ in ev]
    g = daily_ohlc()
    gd = list(g.index)
    prev = {gd[i]: gd[i - 1] for i in range(1, len(gd))}
    ema = {n: g.c.ewm(span=n, adjust=False).mean() for n in (20, 50, 100)}
    ax = adx(g)
    tdi = {d: i for i, d in enumerate(days)}

    def last_gap(d):  # calendar days since the previous signal
        i = sig_days.index(d) if d in sig_days else None
        return None if not i else (d - sig_days[i - 1]).days

    def flips(d, window):  # signals in the `window` trading days before d
        i = tdi.get(d)
        if i is None:
            return 0
        lo = days[max(0, i - window)]
        return sum(1 for x in sig_days if lo <= x < d)

    def trend(n):
        def f(d, s):
            p = prev.get(d)
            if p is None:
                return True
            up = g.c[p] > ema[n][p]
            return up if s == "PE" else not up
        return f

    def adx_min(v):
        return lambda d, s: (prev.get(d) is None) or (ax[prev[d]] >= v)

    F = {
        "a1 prev trade ≤5d": lambda d, s: not ((last_gap(d) or 99) <= 5),
        "a1 ≤3d": lambda d, s: not ((last_gap(d) or 99) <= 3),
        "a1 ≤8d": lambda d, s: not ((last_gap(d) or 99) <= 8),
        "a2 ≥2 flips/10d": lambda d, s: flips(d, 10) < 2,
        "a2 ≥3 flips/10d": lambda d, s: flips(d, 10) < 3,
        "a2 ≥2 flips/5d": lambda d, s: flips(d, 5) < 2,
        "b trend EMA50": trend(50),
        "b trend EMA20": trend(20),
        "b trend EMA100": trend(100),
        "c ADX ≥20": adx_min(20),
        "c ADX ≥15": adx_min(15),
        "c ADX ≥25": adx_min(25),
    }
    base = sl.simulate(ev, ch, spot, rolls)
    bdf = pd.DataFrame(base)
    bt = bdf.groupby("trade").agg(o=("open_day", "min"), c=("close_day", "max"), side=("side", "first"), net=("net", "sum"))
    bt["kind"] = ["short loser" if (r.c - r.o).days <= 5 and r.net < 0 else "long winner" if (r.c - r.o).days > 5 and r.net > 0 else "other" for r in bt.itertuples()]
    by_open = {(r.o, r.side): r for r in bt.itertuples()}
    out = {"0.1": {"all": B.summarise(base), "dev": B.summarise(base, hi=sl.DEV_END), "conf": B.summarise(base, lo=sl.CONF_START), "y2026": B.summarise(base, lo=date(2026, 1, 1))}}
    assert abs(out["0.1"]["all"]["net"] - 685.2) < 0.3, out["0.1"]["all"]
    print(f"{'0.1':22s} all {out['0.1']['all']['net']:8.1f} dev {out['0.1']['dev']['net']:7.1f} conf {out['0.1']['conf']['net']:7.1f} 2026 {out['0.1']['y2026']['net']:7.1f}", flush=True)
    rng = random.Random(20261206)
    for name, f in F.items():
        legs = sl.simulate(ev, ch, spot, rolls, allow=f)
        skipped = [(d, s) for d, s in ev if not f(d, s)]
        kinds = {"short loser": 0, "long winner": 0, "other": 0, "no 0.1 trade": 0}
        saved = 0.0
        for d, s in skipped:
            r = by_open.get((d, s))
            if r is None:
                kinds["no 0.1 trade"] += 1
            else:
                kinds[r.kind] += 1
                saved -= r.net
        res = {"skipped": len(skipped), "kinds": kinds, "0.1_net_of_skipped": round(-saved, 1),
               "all": B.summarise(legs), "dev": B.summarise(legs, hi=sl.DEV_END), "conf": B.summarise(legs, lo=sl.CONF_START), "y2026": B.summarise(legs, lo=date(2026, 1, 1))}
        k = len(skipped)
        devs = []
        for _ in range(RUNS):
            drop = set(rng.sample(range(len(ev)), k))
            al = {ev[i] for i in drop}
            lr = sl.simulate(ev, ch, spot, rolls, allow=lambda d, s, al=al: (d, s) not in al)
            devs.append(B.summarise(lr, hi=sl.DEV_END)["net"])
        devs.sort()
        res["random_skip_dev_p90"] = round(devs[int(0.9 * (len(devs) - 1))], 1)
        res["random_skip_dev_median"] = round(devs[len(devs) // 2], 1)
        out[name] = res
        print(f"{name:22s} skip {k:3d} (short losers {kinds['short loser']:2d}, long winners {kinds['long winner']:2d}, 0.1 net of skipped {res['0.1_net_of_skipped']:7.1f}) "
              f"all {res['all']['net']:8.1f} dev {res['dev']['net']:7.1f} (rand p90 {res['random_skip_dev_p90']:7.1f}) conf {res['conf']['net']:7.1f} "
              f"2026 {res['y2026']['net']:7.1f} fall {res['all']['deepest_fall']:8.1f} devNoBest3 {res['dev']['net_without_best3']:7.1f}", flush=True)
    (HERE.parent / "results/chop_summary.json").write_text(json.dumps(out, indent=1, default=str))


if __name__ == "__main__":
    main()
