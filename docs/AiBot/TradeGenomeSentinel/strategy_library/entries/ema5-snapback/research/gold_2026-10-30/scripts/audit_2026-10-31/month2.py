import sys, os, io, contextlib
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import cand  # noqa
with contextlib.redirect_stdout(io.StringIO()):
    import dev as d
from collections import defaultdict
P = d.P; P.update(M=d.D("0.5"), R=d.D("1.5"))
sigs = d.cand(d.m3, d.em)
dv = [b for t, b in d.m3 if d.bt.DEV_FROM <= t < d.bt.DEV_TO]
print("dev first close", dv[0].close, "last close", dv[-1].close, "high", max(b.high for b in dv), "low", min(b.low for b in dv))
# reuse run() but capture per-trade: patch by re-implementing month split
for side, stop, tgt in (("short", "struct", "2"), ("short", "struct", "1"), ("short", "fixed", "10"), ("long", "fixed", "10")):
    import types
    res = defaultdict(lambda: [0, 0, d.D(0)])
    busy = None
    # inline copy of run() collecting months
    from datetime import timedelta
    for s in sigs:
        if not (d.bt.DEV_FROM <= s["t7"] < d.bt.DEV_TO): continue
        sh = s["short"]
        if (side == "short") != sh: continue
        if busy and s["t7"] < busy: continue
        i0 = d.idx.get(s["t7"]); p = s["entry"]
        if i0 is None: continue
        sl = (p + 10 if sh else p - 10) if stop == "fixed" else (s["ext"] + d.D("0.10") if sh else s["ext"] - d.D("0.10"))
        risk = abs(sl - p); tpd = d.D(10) if tgt == "10" else risk * d.D(tgt); tp = p - tpd if sh else p + tpd
        r = None
        for k in range(i0, len(d.m1)):
            b = d.m1[k][1]
            if (b.high >= sl) if sh else (b.low <= sl): r, x = 0, sl; break
            if (b.low <= tp) if sh else (b.high >= tp): r, x = 1, tp; break
        if r is None: break
        busy = d.m1[k][0] + timedelta(minutes=1)
        net = ((p - x) if sh else (x - p)) - (p + x) * d.bt.FEE
        m = (s["t7"] + d.bt.IST).strftime("%Y-%m")
        res[m][0] += 1; res[m][1] += r; res[m][2] += net * d.bt.LOTS * d.bt.UNIT
    print(side, stop, tgt, " | ".join(f"{m}: {v[0]} tr {100*v[1]/v[0]:.0f}% ${v[2]:.0f}" for m, v in sorted(res.items())))
