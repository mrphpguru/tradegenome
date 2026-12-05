"""Rule 0.1 on development data: 6 variants x markets, random control for the primary, 10M / 30M robustness.
Writes results/v01.json and prints the table. PREREGISTRATION.md §3-5."""
from __future__ import annotations

import json
import sys
import time
from dataclasses import asdict
from datetime import datetime, timezone
from pathlib import Path

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parent))
import engine as E  # noqa: E402

OUT = Path(__file__).resolve().parents[1] / "results"


def measures(mk, R) -> dict:
    tr = R.trades
    if not tr:
        return {"trades": 0, "skipped": R.skipped}
    r = np.array([x.r for x in tr])
    g = np.array([x.gross / x.o.risk for x in tr])
    t = np.array([mk.t[x.o.fill_min] for x in tr])
    eq = np.cumsum(r)
    dd = float((np.maximum.accumulate(np.r_[0, eq])[1:] - eq).max())
    streak = cur = 0
    for v in r:
        cur = cur + 1 if v <= 0 else 0
        streak = max(streak, cur)
    lo, hi = mk.t[0], mk.t[-1] + 1
    edges = [lo + (hi - lo) * k / 3 for k in range(4)]
    thirds = [round(float(r[(t >= edges[k]) & (t < edges[k + 1])].sum()), 2) for k in range(3)]
    mid = lo + (hi - lo) / 2
    halves = [E.pf(r[t < mid]), E.pf(r[t >= mid])]
    years = {}
    for v, ms in zip(r, t):
        y = datetime.fromtimestamp(ms / 1000, timezone.utc).year
        years[y] = round(years.get(y, 0) + float(v), 2)
    hold = np.array([(x.exit_min - x.o.fill_min) for x in tr])
    side = {k: {"n": int((np.array([x.o.side for x in tr]) == s).sum()), "net_r": round(float(r[np.array([x.o.side for x in tr]) == s].sum()), 2)}
            for k, s in (("buy", 1), ("sell", -1))}
    cost = float((g - r).sum())
    return {"trades": len(tr), "skipped": R.skipped, "win_pct": round(100 * float((r > 0).mean()), 1), "pf": round(E.pf(r), 3),
            "gross_pf": round(E.pf(g), 3), "avg_r": round(float(r.mean()), 4), "net_r": round(float(r.sum()), 2),
            "max_dd_r": round(dd, 2), "worst_streak": streak, "cost_pct_of_gross_win": round(100 * cost / max(float(g[g > 0].sum()), 1e-9), 1),
            "hold_min_median": int(np.median(hold)), "thirds": thirds, "halves_pf": [round(x, 3) for x in halves],
            "net_r_without_best3": round(float(np.sort(r)[:-3].sum()), 2) if len(r) > 3 else None, "by_side": side, "by_year": years}


def main(markets):
    res = {"rule": "0.1", "written": datetime.now(timezone.utc).isoformat(timespec="seconds"), "markets": {}}
    for name in markets:
        t0 = time.time()
        mk = E.market(name)
        C = E.candles(mk, 15)
        M = {"minutes": len(mk.t), "sha": mk.sha[:16], "from": int(mk.t[0]), "to": int(mk.t[-1]), "variants": {}}
        for entry in ("OB", "FIB"):
            F = E.Funnel()
            orders = E.detect(mk, C, 1, entry, F) + E.detect(mk, C, -1, entry, F)
            for ex in ("HALF", "T1", "T2"):
                R = E.run(mk, 15, entry, ex, orders=list(orders), F=F)
                M["variants"][f"{entry}+{ex}"] = {**measures(mk, R), "funnel": asdict(F)}
                if entry == "OB" and ex == "HALF":
                    rc = E.random_control(mk, R, ex)
                    M["random_pf_p95"] = round(float(np.percentile(rc, 95)), 3)
                    M["random_pf_median"] = round(float(np.median(rc)), 3)
        for tf in (10, 30):  # robustness: the primary on neighbour structure timeframes
            R = E.run(mk, tf, "OB", "HALF")
            m = measures(mk, R)
            M[f"tf{tf}"] = {k: m.get(k) for k in ("trades", "pf", "gross_pf", "net_r")}
        M["secs"] = round(time.time() - t0, 1)
        res["markets"][name] = M
        p = M["variants"]["OB+HALF"]
        print(f"{name}: {p.get('trades')} trades PF {p.get('pf')} avgR {p.get('avg_r')} netR {p.get('net_r')} | rand p95 {M['random_pf_p95']} | "
              f"10M {M['tf10']['gross_pf']} 30M {M['tf30']['gross_pf']} | {M['secs']}s", flush=True)
    OUT.mkdir(exist_ok=True)
    (OUT / "v01.json").write_text(json.dumps(res, indent=1, default=float))


if __name__ == "__main__":
    main(sys.argv[1:] or ["nifty", "crude", "gold", "silver", "natgas"])
