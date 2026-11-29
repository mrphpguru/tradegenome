"""Phase 2a: one factor at a time from rule 0.1 (PREREGISTRATION §6), 5M, development only."""
import sys
import metrics
from engine import Market, Params

VARIANTS = [dict()] + [
    dict(rr=1.0), dict(rr=1.5), dict(rr=3.0),
    dict(stop="lowest"), dict(arm="after_c2"), dict(valid_to=4), dict(valid_to=5),
    dict(both_red="c1"), dict(reclaim="open_too"),
    dict(min_risk_x_cost=2.0), dict(min_risk_x_cost=4.0), dict(min_risk_x_cost=8.0),
    dict(trend="h1"), dict(trend="ema50"), dict(sides=(1,)), dict(sides=(-1,)),
]
rows = []
for mk in sys.argv[1:] or ["gold", "silver", "crude", "natgas", "btc", "eth"]:
    M = Market(mk, 5)
    for v in VARIANTS:
        res, _ = metrics.evaluate(M, Params(**v))
        metrics.log_attempt(res, "ofat")
        res.pop("by_month"); rows.append(res)
        print(f"{mk:7} {res['variant'][:28]:28} n={res.get('trades',0):5} win={res.get('win_pct')} PF={res.get('pf')} "
              f"gPF={res.get('pf_gross')} avgR={res.get('avg_r')} r95={res['random'].get('p95_pf')} "
              f"3rds+={res.get('thirds_positive')} woB3={res.get('net_wo_best3',0):.2f} "
              f"fails={[k for k,x in res['verdict']['checks'].items() if not x]}", flush=True)
metrics.dump("ofat_all.json", rows)
