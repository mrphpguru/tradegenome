"""Stages 1–2 (doc 100 §6): tr-0.1 and its 9 variants on all six markets, development only."""
import csv
import json
import rider
from metrics_io import RESULTS

VARIANTS = [rider.P(), rider.P(trend="1h"), rider.P(trend="both"), rider.P(conf=0.0), rider.P(conf=0.75),
            rider.P(target=3.0), rider.P(target=None), rider.P(deadline=False), rider.P(trend_exit=False), rider.P(timing=3)]
MARKETS = ["gold", "silver", "crude", "natgas", "btc", "eth"]
CME = ["gold", "silver", "crude", "natgas"]
out = {}
cache = {}
for p in VARIANTS:
    lab = p.label(); out[lab] = {}
    for mk in MARKETS:
        key = (mk, p.timing)
        if key not in cache:
            cache[key] = rider.Market(mk, p.timing)
        M = cache[key]
        lo, hi = M.m.dev
        r = rider.evaluate(M, p, lo, hi)
        out[lab][mk] = r
        print(f"{lab:16} {mk:6} n={r['trades']:4} win={r.get('win_pct')} PF={r.get('pf')} gPF={r.get('pf_gross')} net={r.get('net')} "
              f"h1/h2={r.get('net_half1')}/{r.get('net_half2')} woB3={r.get('wo_best3')} r95={r.get('rand_p95')} dd={r.get('max_dd')} "
              f"fee%={r.get('fees_pct_gross')} hold={r.get('median_hold_min')} exits={r.get('exits')} {'PASS' if r['pass'] else ''}", flush=True)
    passed = [mk for mk in CME if out[lab][mk]["pass"]]
    floor = all(out[lab][mk].get("pf", 0) >= 0.9 for mk in CME)
    out[lab]["_verdict"] = {"cme_passed": passed, "no_cme_below_0.9": floor, "pass": len(passed) >= 3 and floor}
    print(f"  => {lab}: CME passed {passed}, none below 0.9: {floor} -> {'PASS' if out[lab]['_verdict']['pass'] else 'fail'}\n", flush=True)
(RESULTS / "stage12.json").write_text(json.dumps(out, indent=1))
with (RESULTS / "attempts.csv").open("w", newline="") as fh:
    w = csv.writer(fh); w.writerow(["variant", "market", "trades", "win_pct", "pf", "pf_gross", "net", "half1", "half2", "wo_best3", "rand_p95", "max_dd", "pass"])
    for lab, d in out.items():
        for mk in MARKETS:
            r = d[mk]; w.writerow([lab, mk, r["trades"], r.get("win_pct"), r.get("pf"), r.get("pf_gross"), r.get("net"), r.get("net_half1"),
                                   r.get("net_half2"), r.get("wo_best3"), r.get("rand_p95"), r.get("max_dd"), r["pass"]])
