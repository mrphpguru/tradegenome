"""SEALED_TEST_v0.2.md: crude, rule v0.2, entries 1 Aug 2026 00:00 IST -> end of cache. One run."""
from datetime import datetime
from zoneinfo import ZoneInfo
import numpy as np
import load, metrics
from engine import Market, Params

P = Params(trend="ema50")
M = Market("crude", 5)
lo = int(datetime(2026, 8, 1, tzinfo=ZoneInfo("Asia/Kolkata")).timestamp() * 1000)
hi = int(M.m.t[-1]) + 1
trades, info = M.run(P, window=(lo, hi))
S = metrics.measures(trades, (lo, hi), M)
RC = metrics.random_control(M, trades, P)
net = np.array([t.net for t in trades])
passes = {"trades>=60": S["trades"] >= 60, "net>0": S["total_net_pts"] > 0, "pf>=1.10": S["pf"] >= 1.10}
res = {"rule": "v0.2 = 0.1 + trend=ema50", "window": [lo, hi], "data_sha256": M.m.sha256, **info, **S, "random": RC,
       "pass": all(passes.values()), "checks": passes,
       "by_side": metrics.split(trades, lambda t: "buy" if t.setup.side == 1 else "sell"),
       "by_session": metrics.split(trades, lambda t: load.session_of(t.setup.t_entry, "crude")),
       "by_month": metrics.split(trades, metrics.month_ist)}
metrics.dump("sealed_v02.json", res)
print({k: res[k] for k in ("setups", "skipped", "trades", "win_pct", "pf", "pf_gross", "total_net_pts", "total_gross_pts",
                           "max_dd_pts", "worst_streak", "net_wo_best3", "avg_risk_pts", "thirds_net_pts", "exits")})
print("random", RC); print("checks", passes, "PASS" if res["pass"] else "FAIL")
print("months", {k: (v["n"], v["net_pts"], v["pf"]) for k, v in res["by_month"].items()})
print("sides", res["by_side"]); print("sessions", res["by_session"])
w = net > 0; print("avg win", net[w].mean().round(4), "avg loss", net[~w].mean().round(4))
