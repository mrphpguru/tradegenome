import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from cand import *
days = ["2026-10-28", "2026-10-29", "2026-10-30"]
m3 = v.live_m3(days); em = bt.ema(m3)
rows = [json.loads(l) for d in days for l in open(f"D:/laragon/www/tradegenome/storage/bot-sentinel/live/1m/{d}.jsonl")]
m1 = sorted({r["t"]: r for r in rows}.values(), key=lambda r: r["t"])
h = lambda q: (m3[q][0] + bt.IST).strftime("%d %H:%M")
def sim(t, entry, short, stop):
    ms = int(t.timestamp()*1000); tgt = entry - 10 if short else entry + 10; mfe = D(0)
    for r in m1:
        if r["t"] < ms: continue
        hi, lo = D(r["h"]), D(r["l"])
        if (hi >= stop) if short else (lo <= stop): return f"LOSS {(r['t']-ms)//60000}m (best {mfe:.1f})"
        if (lo <= tgt) if short else (hi >= tgt): return f"WIN {(r['t']-ms)//60000}m"
        mfe = max(mfe, (entry-lo) if short else (hi-entry))
    return "open"
for s in cand(m3, em):
    if not ("29 05" <= h(s["c5"]) <= "29 18"): continue
    sh = s["short"]; e = s["entry"]
    fixed = sim(s["t7"], e, sh, e + 10 if sh else e - 10)
    struct = sim(s["t7"], e, sh, s["ext"] + D("0.01") if sh else s["ext"] - D("0.01"))
    print(f"{'S' if sh else 'L'} C5 {h(s['c5'])} (first back {h(s['first'])}) run {s['run']} turns {s['turns']} ema {s['move']:.2f} "
          f"entry {e} | fixed10: {fixed} | stop beyond setup {s['ext']} (risk {abs(s['ext']-e):.2f}): {struct}")
