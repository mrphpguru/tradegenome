import sys, os, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
S = "D:/laragon/www/tg-ema5/docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts"
_argv = sys.argv; sys.path.insert(0, S); sys.path.insert(0, "D:/laragon/www/tg-ema5")
sys.argv = ["x", "--version", "0.3"]
import ema5_snapback_02 as v
sys.argv = _argv
from decimal import Decimal as D
bt = v.bt
g = lambda k, d: D(os.environ.get(k, d))
P = dict(X=g("X", "0.5"), M=g("M", "0.5"), C6M=g("C6M", "0.5"), T=int(os.environ.get("T", "3")), R=g("R", "1.5"), N=int(os.environ.get("N", "2")))
def scan(m3, em, p=P, why=False):
    """0.4b: run = >=N consecutive closes >= X beyond the EMA; then up to T hugging candles (|close-EMA| < M, any side);
    C5 = first close >= M back across, coloured with the return; C6 closes >= C6M beyond C5's close; EMA moved >= R; else dead."""
    out = []; n = len(m3)
    for short in (True, False):
        bey = lambda q: v.beyond(m3[q][1], em[q], short)
        for a0 in range(1, n - 3):
            if not (bey(a0) >= p["X"] and bey(a0-1) < p["X"]): continue
            a = a0
            while a < n and bey(a) >= p["X"]: a += 1
            run = a - a0
            k = a
            while k < n and -p["M"] < bey(k) < p["X"]: k += 1
            turns = k - a
            rec = dict(short=short, a0=a0, run=run, turns=turns, c5=k)
            if run < p["N"]: rec["no"] = f"run {run}"
            elif k + 2 >= n: continue
            elif turns > p["T"]: rec["no"] = f"{turns} turns"
            elif bey(k) >= p["X"]: rec["no"] = "run resumes"
            else:
                b5, b6 = m3[k][1], m3[k+1][1]
                ext = max(em[a0:k]) if short else min(em[a0:k]); move = (ext - em[a0-1]) if short else (em[a0-1] - ext)
                c6m = (b5.close - b6.close) if short else (b6.close - b5.close)
                rec.update(move=move, c5m=-bey(k), c6m=c6m)
                if not ((b5.close < b5.open) if short else (b5.close > b5.open)): rec["no"] = "C5 colour"
                elif move < p["R"]: rec["no"] = f"EMA rise {move:.2f}"
                elif c6m < p["C6M"]: rec["no"] = f"C6 only {c6m:.2f} beyond C5 close"
                elif any(m3[q+1][0] - m3[q][0] != bt.STEP for q in range(a0-1, k+2)): rec["no"] = "gap"
                else:
                    hi = max(m3[q][1].high for q in range(a0, k+2)) if short else min(m3[q][1].low for q in range(a0, k+2))
                    rec.update(ext=hi, entry=m3[k+2][1].open, t7=m3[k+2][0], t5=m3[k][0])
            if "no" not in rec or why: out.append(rec)
    return sorted(out, key=lambda s: m3[s["c5"]][0])
