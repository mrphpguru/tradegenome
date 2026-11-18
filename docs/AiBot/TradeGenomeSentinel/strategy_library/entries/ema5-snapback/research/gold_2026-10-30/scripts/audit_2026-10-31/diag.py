import sys, os, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
ARGS = sys.argv[1:]
from cand import *
days = ["2026-10-27", "2026-10-28", "2026-10-29", "2026-10-30"]
m3 = v.live_m3(days); em = bt.ema(m3)
rows = [json.loads(l) for d in days for l in open(f"D:/laragon/www/tradegenome/storage/bot-sentinel/live/1m/{d}.jsonl")]
m1 = sorted({r["t"]: r for r in rows}.values(), key=lambda r: r["t"])
h = lambda q: (m3[q][0] + bt.IST).strftime("%d %H:%M")
A, B = ARGS[0], ARGS[1]
p = P
def sim(t, entry, short, stop):
    ms = int(t.timestamp()*1000); tgt = entry - 10 if short else entry + 10; mfe = D(0)
    for r in m1:
        if r["t"] < ms: continue
        hi, lo = D(r["h"]), D(r["l"])
        if (hi >= stop) if short else (lo <= stop): return f"LOSS(best {mfe:.1f})"
        if (lo <= tgt) if short else (hi >= tgt): return "WIN"
        mfe = max(mfe, (entry-lo) if short else (hi-entry))
    return "open"
n = len(m3)
for short in (True, False):
    bey = lambda q: v.beyond(m3[q][1], em[q], short)
    for a0 in range(1, n-3):
        if not (A <= h(a0) <= B): continue
        if not (bey(a0) >= p["X"] and bey(a0-1) < p["X"]): continue
        a = a0
        while a < n and bey(a) >= p["X"]: a += 1
        run = a - a0
        k = a
        while k < n and -p["M"] < bey(k) < p["X"]: k += 1
        turns = k - a
        tag = f"{'S' if short else 'L'} run {h(a0)}-{h(a-1)} ({run}) turns {turns}"
        if run < 2: print(tag, "-> run<2"); continue
        if turns > p["T"]: print(tag, f"-> >3 turns"); continue
        if bey(k) >= p["X"]: print(tag, "-> new away close (run resumes)"); continue
        b5 = m3[k][1]; col = "red" if b5.close < b5.open else "green"
        ext = max(em[a0:k]) if short else min(em[a0:k]); move = (ext - em[a0-1]) if short else (em[a0-1] - ext)
        b6 = m3[k+1][1]; ok6 = (b6.close < b5.close) if short else (b6.close > b5.close)
        why = []
        if (col == "green") if short else (col == "red"): why.append(f"C5 {col}")
        if move < p["R"]: why.append(f"EMA rise {move:.2f}")
        if not ok6: why.append(f"C6 {b6.close} not beyond C5 close {b5.close}")
        line = f"{tag} C5 {h(k)} {bey(k):+.2f} {col} rise {move:.2f}"
        if why: print(line, "-> NO:", "; ".join(why)); continue
        e = m3[k+2][1].open
        hi = max(m3[q][1].high for q in range(a0, k+2)) if short else min(m3[q][1].low for q in range(a0, k+2))
        print(line, f"-> TRADE C7 {h(k+2)} @ {e} | fixed10 {sim(m3[k+2][0], e, short, e+10 if short else e-10)} | setup stop {hi} risk {abs(hi-e):.1f}: {sim(m3[k+2][0], e, short, hi+D('0.10') if short else hi-D('0.10'))}")
