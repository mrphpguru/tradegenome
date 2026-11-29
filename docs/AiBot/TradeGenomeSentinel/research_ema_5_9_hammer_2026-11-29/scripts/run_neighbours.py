"""Phase 2c: is gold 3M's gross edge real? Neighbouring timeframes and EMA pairs (development only)."""
import metrics
from engine import Market, Params

rows = []
for mk in ("gold", "silver"):
    for tf in (2, 3, 4, 6):
        M = Market(mk, tf)
        for fast, slow in ((5, 9), (4, 8), (6, 10), (5, 10), (4, 9), (8, 13), (3, 7)):
            res, tr = metrics.evaluate(M, Params(tf=tf, fast=fast, slow=slow))
            metrics.log_attempt(res, "neighbours")
            res.pop("by_month"); rows.append(res)
            rc = res["random"]
            print(f"{mk:6} {tf}M ema{fast}/{slow:<3} n={res.get('trades',0):4} win={res.get('win_pct')} PF={res.get('pf')} "
                  f"gPF={res.get('pf_gross')} symR95={rc.get('sym_p95_pf')} symMed={rc.get('sym_median_pf')} "
                  f"3rds+={res.get('thirds_positive')}", flush=True)
metrics.dump("neighbours.json", rows)
