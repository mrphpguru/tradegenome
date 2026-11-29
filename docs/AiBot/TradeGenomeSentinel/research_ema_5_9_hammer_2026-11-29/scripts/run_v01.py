"""Rule 0.1 exactly as pre-registered, every market x 1M / 3M / 5M, development only."""
import metrics
from engine import Market, Params

out = []
for mk in ["gold", "silver", "crude", "natgas", "btc", "eth"]:
    for tf in (1, 3, 5):
        M = Market(mk, tf)
        res, _ = metrics.evaluate(M, Params(tf=tf))
        res_tie, _ = metrics.evaluate(M, Params(tf=tf, tie="ema"), control=False)
        res["conservative_tie_pf"] = res_tie.get("pf")
        metrics.log_attempt(res, "v0.1")
        out.append(res)
        print(f"{mk:7}{tf}M n={res.get('trades',0):5} win={res.get('win_pct')}% PF={res.get('pf')} gross={res.get('pf_gross')} "
              f"avgR={res.get('avg_r')} rand95={res['random'].get('p95_pf')} thirds+={res.get('thirds_positive')} "
              f"exits={res.get('exits')} hold={res.get('median_hold_min')}m fee%={res.get('fees_pct_of_gross_abs')} PASS={res['verdict']['pass']}",
              flush=True)
metrics.dump("v01_all.json", out)
