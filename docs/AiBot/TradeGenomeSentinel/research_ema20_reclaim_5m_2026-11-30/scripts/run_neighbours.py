"""Phase 2c: timeframes 3/4/6/10/15M and EMA 18/21/25 at 5M for rule 0.1; the crude + EMA50 cell's own neighbourhood."""
import metrics
from engine import Market, Params

rows = []
def go(mk, P, tag):
    res, _ = metrics.evaluate(Market(mk, P.tf), P)
    metrics.log_attempt(res, tag)
    res.pop("by_month"); rows.append(res)
    print(f"{tag:10} {mk:7} {P.tf:2}M ema{P.ema} {res['variant'][:14]:14} n={res.get('trades',0):5} win={res.get('win_pct')} "
          f"PF={res.get('pf')} gPF={res.get('pf_gross')} r95={res['random'].get('p95_pf')} 3rds+={res.get('thirds_positive')} "
          f"woB3={res.get('net_wo_best3',0):.2f}", flush=True)

for mk in ["gold", "silver", "crude", "natgas", "btc", "eth"]:
    for tf in (3, 4, 6, 10, 15):
        go(mk, Params(tf=tf), "tf")
    for n in (18, 21, 25):
        go(mk, Params(ema=n), "ema")
for tf in (3, 4, 6, 10):
    go("crude", Params(tf=tf, trend="ema50"), "crude50")
for n in (18, 21, 25):
    go("crude", Params(ema=n, trend="ema50"), "crude50")
metrics.dump("neighbours.json", rows)
