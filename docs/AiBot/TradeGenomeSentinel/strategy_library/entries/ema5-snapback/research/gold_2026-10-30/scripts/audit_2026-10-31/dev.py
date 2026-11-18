import sys, os, pickle
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from cand import *
from datetime import timedelta
from decimal import ROUND_HALF_EVEN
pk = os.path.join(os.path.dirname(os.path.abspath(__file__)), "dev.pkl")
if os.path.exists(pk): m3, m1 = pickle.load(open(pk, "rb"))
else:
    m3, m1 = bt.load(); pickle.dump((m3, m1), open(pk, "wb"))
em = bt.ema(m3)
a = D(2)/D(101); e = None; slow = []
for _, b in m3:
    e = b.close if e is None else e + a*(b.close-e); slow.append(e)
idx = {t: i for i, (t, _) in enumerate(m1)}
def run(sigs, stop_mode, tgt_mode, side="all", trend=False):
    busy = None; tr = []
    for s in sigs:
        if not (bt.DEV_FROM <= s["t7"] < bt.DEV_TO): continue
        sh = s["short"]
        if side == "short" and not sh or side == "long" and sh: continue
        if trend:
            q = s["c5"]
            if sh and not (m3[q][1].close < slow[q] and slow[q] < slow[q-20]): continue
            if not sh and not (m3[q][1].close > slow[q] and slow[q] > slow[q-20]): continue
        if busy and s["t7"] < busy: continue
        i0 = idx.get(s["t7"])
        if i0 is None: continue
        p = s["entry"]
        sl = (p + 10 if sh else p - 10) if stop_mode == "fixed" else (s["ext"] + D("0.10") if sh else s["ext"] - D("0.10"))
        risk = abs(sl - p)
        if risk <= 0: continue
        tp_d = D(10) if tgt_mode == "10" else risk * D(tgt_mode)
        tp = p - tp_d if sh else p + tp_d
        res = None
        for k in range(i0, len(m1)):
            b = m1[k][1]
            if (b.high >= sl) if sh else (b.low <= sl): res, x = "L", sl; break
            if (b.low <= tp) if sh else (b.high >= tp): res, x = "W", tp; break
        if res is None: break
        net = ((p - x) if sh else (x - p)) - (p + x) * bt.FEE
        busy = m1[k][0] + timedelta(minutes=1)
        tr.append((res, net, risk, s))
    n = len(tr); w = sum(1 for t in tr if t[0] == "W")
    tot = sum(t[1] for t in tr); usd = tot * bt.LOTS * bt.UNIT
    days = len({(t[3]["t7"] + bt.IST).date() for t in tr})
    ar = sum(t[2] for t in tr) / n if n else 0
    return n, w, tot, usd, ar
grid = []
for M in (os.environ.get("M","0.75"),):
  for R in ("1.5",):
    P.update(M=D(M), R=D(R))
    sigs = cand(m3, em)
    for side in ("all", "short", "long"):
      for trend in (False, True):
        for stop, tgt in (("fixed", "10"), ("struct", "10"), ("struct", "1"), ("struct", "1.5"), ("struct", "2")):
            n, w, tot, usd, ar = run(sigs, stop, tgt, side, trend)
            if n: print(f"R{R} {side:5s} trend={'Y' if trend else 'n'} stop={stop:6s} tgt={tgt:4s} n={n:4d} win={100*w/n:5.1f}% net_pts={tot:9.2f} usd={usd:9.2f} avg_risk={ar:.2f}")
