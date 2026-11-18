import sys, os, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
ARGS = sys.argv[1:]
from cand2 import *
days = ["2026-10-27", "2026-10-28", "2026-10-29", "2026-10-30"]
m3 = v.live_m3(days); em = bt.ema(m3)
rows = [json.loads(l) for d in days for l in open(f"D:/laragon/www/tradegenome/storage/bot-sentinel/live/1m/{d}.jsonl")]
m1 = sorted({r["t"]: r for r in rows}.values(), key=lambda r: r["t"])
h = lambda q: (m3[q][0] + bt.IST).strftime("%d %H:%M")
def sim(t, entry, short, stop):
    ms = int(t.timestamp()*1000); tgt = entry - 10 if short else entry + 10; mfe = D(0)
    for r in m1:
        if r["t"] < ms: continue
        hi, lo = D(r["h"]), D(r["l"])
        if (hi >= stop) if short else (lo <= stop): return f"LOSS(best {mfe:.1f})"
        if (lo <= tgt) if short else (hi >= tgt): return "WIN"
        mfe = max(mfe, (entry-lo) if short else (hi-entry))
    return "open"
A, B = ARGS[0], ARGS[1]; show_no = len(ARGS) > 2
for s in scan(m3, em, why=True):
    if not (A <= h(s["c5"]) <= B): continue
    sh = s["short"]; tag = f"{'S' if sh else 'L'} run {h(s['a0'])} ({s['run']}) turns {s['turns']} C5 {h(s['c5'])}"
    if "no" in s:
        if show_no and s["run"] >= 2: print("   ", tag, "-> no:", s["no"], f"(C5 {s.get('c5m',0):.2f} C6 {s.get('c6m',0):.2f})" if "c6m" in s else "")
        continue
    e = s["entry"]
    print("TRADE", tag, f"C5 {s['c5m']:.2f} C6 {s['c6m']:.2f} rise {s['move']:.1f} @ {e} | fixed10 {sim(s['t7'], e, sh, e+10 if sh else e-10)} | setup stop risk {abs(s['ext']-e):.1f}: {sim(s['t7'], e, sh, s['ext']+D('0.10') if sh else s['ext']-D('0.10'))}")
