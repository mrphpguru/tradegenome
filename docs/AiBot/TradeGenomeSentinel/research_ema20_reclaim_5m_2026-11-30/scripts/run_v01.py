"""Rule 0.1 exactly as pre-registered: every market at 5M (development), with the 4M / 6M timeframe check."""
import metrics
from engine import Market, Params

out = []
for mk in ["gold", "silver", "crude", "natgas", "btc", "eth"]:
    tfg = {}
    for tf in (4, 6):
        r, _ = metrics.evaluate(Market(mk, tf), Params(tf=tf), control=False)
        tfg[f"{tf}M"] = r.get("pf_gross", 0)
    res, _ = metrics.evaluate(Market(mk, 5), Params(), tf_gross=tfg)
    metrics.log_attempt(res, "v0.1")
    out.append(res)
    print(f"{mk:7} n={res.get('trades',0):4} skip={res['skipped']:3} win={res.get('win_pct')}% PF={res.get('pf')} gPF={res.get('pf_gross')} "
          f"avgR={res.get('avg_r')} net={res.get('total_net_pts',0):.2f} woBest3={res.get('net_wo_best3',0):.2f} "
          f"rand95={res['random'].get('p95_pf')} 3rds+={res.get('thirds_positive')} tf={tfg} fee%={res.get('fees_pct_of_gross_abs')} "
          f"hold={res.get('median_hold_min')}m PASS={res['verdict']['pass']}", flush=True)
    print("        fails:", [k for k, v in res["verdict"]["checks"].items() if not v], "| sides:", res["by_side"])
metrics.dump("v01_all.json", out)
