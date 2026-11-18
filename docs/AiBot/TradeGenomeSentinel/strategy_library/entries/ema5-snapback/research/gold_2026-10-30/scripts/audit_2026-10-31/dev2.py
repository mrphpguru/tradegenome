import sys, os, pickle
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from cand2 import *
from datetime import timedelta
from collections import defaultdict
pk = os.path.join(os.path.dirname(os.path.abspath(__file__)), "dev.pkl")
m3, m1 = pickle.load(open(pk, "rb"))
em = bt.ema(m3)
idx = {t: i for i, (t, _) in enumerate(m1)}
sigs = [s for s in scan(m3, em) if bt.DEV_FROM <= s["t7"] < bt.DEV_TO]
def run(side, stop, tgt, months=False):
    busy = None; tr = []
    for s in sigs:
        sh = s["short"]
        if side == "short" and not sh or side == "long" and sh: continue
        if busy and s["t7"] < busy: continue
        i0 = idx.get(s["t7"]); p = s["entry"]
        if i0 is None: continue
        sl = (p + 10 if sh else p - 10) if stop == "fixed" else (s["ext"] + D("0.10") if sh else s["ext"] - D("0.10"))
        risk = abs(sl - p); tpd = D(10) if tgt == "10" else risk * D(tgt); tp = p - tpd if sh else p + tpd
        r = None
        for k in range(i0, len(m1)):
            b = m1[k][1]
            if (b.high >= sl) if sh else (b.low <= sl): r, x = 0, sl; break
            if (b.low <= tp) if sh else (b.high >= tp): r, x = 1, tp; break
        if r is None: break
        busy = m1[k][0] + timedelta(minutes=1)
        net = ((p - x) if sh else (x - p)) - (p + x) * bt.FEE
        tr.append((r, net, risk, s))
    n = len(tr); w = sum(t[0] for t in tr); usd = sum(t[1] for t in tr) * bt.LOTS * bt.UNIT
    line = f"{side:5s} stop={stop:6s} tgt={tgt:4s} n={n:4d} win={100*w/n:5.1f}% pts={sum(t[1] for t in tr):8.1f} usd={usd:8.2f} risk={sum(t[2] for t in tr)/n:.1f}"
    if months:
        mm = defaultdict(lambda: [0, 0, D(0)])
        for r, net, _, s in tr:
            m = (s["t7"] + bt.IST).strftime("%b"); mm[m][0] += 1; mm[m][1] += r; mm[m][2] += net * bt.LOTS * bt.UNIT
        line += "\n      " + " · ".join(f"{m} {v[0]} {100*v[1]/v[0]:.0f}% ${v[2]:.0f}" for m, v in mm.items())
    print(line)
print("signals", len(sigs), "per trading day", round(len(sigs)/89, 1))
for side in ("all", "short", "long"):
    for stop, tgt in (("fixed", "10"), ("struct", "10"), ("struct", "1"), ("struct", "1.5"), ("struct", "2")):
        run(side, stop, tgt, months=(side == "short" and tgt in ("2", "10")))
