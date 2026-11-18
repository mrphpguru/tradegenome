import sys, os, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
S = "D:/laragon/www/tg-ema5/docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts"
sys.path.insert(0, S); sys.path.insert(0, "D:/laragon/www/tg-ema5")
sys.argv = ["x", "--version", "0.3"]
import ema5_snapback_02 as v
from decimal import Decimal as D
bt = v.bt
P = dict(X=D(1), M=D(os.environ.get("M", "0.25")), T=int(os.environ.get("T", "3")), R=D(os.environ.get("R", "1.5")),
         RED=os.environ.get("RED", "1") == "1", CONF=os.environ.get("CONF", "close"), MAXRUN=int(os.environ.get("MAXRUN", "99")))
def cand(m3, em, p=P):
    """candidate 0.4: run of >=2 closes >=X beyond the EMA (no C1/C2 touch); then up to T 'hugging' candles
    (close < X beyond and < M back across); C5 = first close >= M back across, must be red (short) / green (long);
    C6 closes beyond C5's close (CONF=close) or extreme (CONF=low); EMA moved >= R; a failed C6 ends the setup."""
    out = []; n = len(m3)
    for short in (True, False):
        bey = lambda q: v.beyond(m3[q][1], em[q], short)
        last_c5 = -1
        for a0 in range(1, n - 3):
            if not (bey(a0) >= p["X"] and bey(a0-1) < p["X"]): continue  # run starts
            a = a0
            while a < n and bey(a) >= p["X"]: a += 1
            run = a - a0
            if run < 2 or run > p["MAXRUN"]: continue
            k = a
            while k < n and -p["M"] < bey(k) < p["X"]: k += 1
            turns = k - a
            if k + 2 >= n or turns > p["T"] or bey(k) >= p["X"]: continue
            b5 = m3[k][1]
            if p["RED"] and not ((b5.close < b5.open) if short else (b5.close > b5.open)): continue
            ext = max(em[a0:k]) if short else min(em[a0:k])
            move = (ext - em[a0-1]) if short else (em[a0-1] - ext)
            if move < p["R"]: continue
            b6 = m3[k+1][1]
            lvl = (b5.close if p["CONF"] == "close" else b5.low) if short else (b5.close if p["CONF"] == "close" else b5.high)
            if not ((b6.close < lvl) if short else (b6.close > lvl)): continue
            if any(m3[q+1][0] - m3[q][0] != bt.STEP for q in range(a0-1, k+2)): continue
            hi = max(m3[q][1].high for q in range(a0, k+2)) if short else min(m3[q][1].low for q in range(a0, k+2))
            out.append(dict(short=short, c5=k, run=run, turns=turns, move=move, first=k, ext=hi,
                            entry=m3[k+2][1].open, t7=m3[k+2][0], t5=m3[k][0]))
    return sorted(out, key=lambda s: s["t7"])
