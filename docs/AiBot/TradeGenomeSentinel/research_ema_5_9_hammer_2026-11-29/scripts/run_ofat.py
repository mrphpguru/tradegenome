"""Phase 2a: one factor at a time from rule 0.1 (development only; PREREGISTRATION.md §7)."""
import sys
import metrics
from engine import Market, Params

VARIANTS = [dict()] + [
    dict(window=3), dict(window=5), dict(window=10),
    dict(wick=1.5), dict(wick=3.0),
    dict(rr=1.0), dict(rr=1.5), dict(rr=3.0), dict(rr=None),
    dict(exit_ema="slow"), dict(exit_ema="fast"),
    dict(stop="extreme"), dict(stop="ema9"),
    dict(exit_ema="none", stop="extreme"),
    dict(touch="wick"), dict(entry="break"),
    dict(trend="h1"), dict(trend="ema50"),
    dict(vol=(0.0, 1.0)), dict(vol=(1.0, 2.0)), dict(vol=(2.0, 99.0)),
    dict(min_risk_x_cost=2.0), dict(min_risk_x_cost=4.0), dict(min_risk_x_cost=8.0),
    dict(sides=(1,)), dict(sides=(-1,)), dict(tie="ema"), dict(max_hold=5),
]
rows = []
for mk in sys.argv[1:] or ["gold", "silver", "crude", "natgas", "btc", "eth"]:
    for tf in (1, 3, 5):
        M = Market(mk, tf)
        for v in VARIANTS:
            res, _ = metrics.evaluate(M, Params(tf=tf, **v))
            metrics.log_attempt(res, "ofat")
            res.pop("by_month"); rows.append(res)
            print(f"{mk:7}{tf}M {res['variant'][:40]:40} n={res.get('trades',0):5} win={res.get('win_pct')} PF={res.get('pf')} "
                  f"gPF={res.get('pf_gross')} avgR={res.get('avg_r')} r95={res['random'].get('p95_pf')} "
                  f"3rds+={res.get('thirds_positive')} {'PASS' if res['verdict']['pass'] else ''}", flush=True)
metrics.dump("ofat_" + "_".join(sys.argv[1:] or ["all"]) + ".json", rows)
