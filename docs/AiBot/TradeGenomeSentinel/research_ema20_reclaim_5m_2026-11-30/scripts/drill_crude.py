"""DRILL_PLAN §2 cost stress and §3 'wrong from the start' entries — crude, all data to 27 Nov (EXPLORATORY)."""
from datetime import datetime
import numpy as np
import load, metrics
import trail  # noqa: F401
from engine import Params
from simcore import sim
from trail import END, IST, SEALED_FROM, Trailer

T = Trailer(); M, m, c = T.M, T.M.m, T.M.cd
lo5 = np.zeros(len(m.t)); hi5 = np.zeros(len(m.t)); lo5[c.m1 - 1] = c.l; hi5[c.m1 - 1] = c.h
sts = [s for s in M.setups(Params(trend="ema50")) if m.dev[0] <= s.t_entry < END]
risk = np.array([(s.entry - s.stop) * s.side for s in sts])
atr = np.array([M.atr[s.c0] for s in sts])
prior = np.array([s.side * (c.c[s.c0] - c.c[max(s.c0 - 24, 0)]) for s in sts]) / atr
fold = np.array(["A" if s.t_entry < SEALED_FROM else "B" for s in sts])
pf = lambda v: float(v[v > 0].sum() / -v[v < 0].sum()) if (v < 0).any() else 9.99

def one(k, tg, slip=m.slip, worse=0.0, side=None):
    s = sts[k]; sd = s.side if side is None else side
    e = s.entry + sd * worse
    r = (e - s.stop) * s.side if side is None else risk[k]
    return sim(m.o, m.h, m.l, m.c, T.last5, lo5, hi5, s.emin, len(m.t), sd, e, r, m.tick, m.fee_rate, slip,
               float(tg), 0., 0, 0., 0., 0., 0)

def run(mask, tg, **kw):
    busy, net = -1, []
    for k, s in enumerate(sts):
        if not mask[k] or s.emin <= busy:
            continue
        n_, g, xm, _ = one(k, tg, **kw); net.append(n_); busy = xm
    v = np.array(net); return len(v), round(pf(v), 3), round(float(v.sum()), 2)

print("== §2 cost stress, v0.3 (prior>=0.75, 4R), crude all data")
v3 = prior >= 0.75
for lab, kw in (("as tested (slip 0.01)", {}), ("slip x2 (0.02)", {"slip": 2 * m.slip}), ("slip x3 (0.03)", {"slip": 3 * m.slip}),
                ("entry 1 tick worse", {"worse": m.tick}), ("slip x3 + 1 tick worse", {"slip": 3 * m.slip, "worse": m.tick})):
    print(f"  {lab:24} trades/PF/net = {run(v3, 4, **kw)}   | v0.2 2R: {run(np.ones(len(sts), bool), 2, **kw)}")

# §3 features known at entry
e20 = M.ema(20); e50_15 = load.ema(load.candles(m, 15).c, 50)
c15 = load.candles(m, 15)
rows = []
for k, s in enumerate(sts):
    i, sd, e = s.c0, s.side, s.entry
    ci = int(np.searchsorted(c.m0, s.emin, side="right") - 1)  # candle of entry (not closed at entry)
    pc = ci - 1  # last closed candle at entry
    def room(n):
        a = max(pc - n + 1, 0)
        ext = c.h[a:pc + 1].max() if sd == 1 else c.l[a:pc + 1].min()
        return (ext - e) * sd / risk[k]
    day0 = datetime.fromtimestamp(s.t_entry / 1000, IST).replace(hour=0, minute=0)
    d0 = int(np.searchsorted(m.t, int(day0.timestamp() * 1000)))
    dh, dl = m.h[d0:s.emin].max() if s.emin > d0 else e, m.l[d0:s.emin].min() if s.emin > d0 else e
    place = ((e - dl) / (dh - dl) if dh > dl else 0.5) if sd == 1 else ((dh - e) / (dh - dl) if dh > dl else 0.5)
    j15 = int(np.searchsorted(c15.t + 15 * load.MIN, c.t[pc] + 5 * load.MIN, side="right") - 1)
    pull = min(c.l[i + 1:i + 3]) if sd == 1 else max(c.h[i + 1:i + 3])
    n4, g4, _, _ = one(k, 4)
    # path class at 4R exit: did it reach +0.5R before the stop?
    best, hit05 = 0.0, False
    for mm in range(s.emin, min(s.emin + 1440, len(m.t))):
        if (m.l[mm] <= s.stop) if sd == 1 else (m.h[mm] >= s.stop):
            break
        fav = ((m.c[mm] if mm == s.emin else m.h[mm]) - e) if sd == 1 else (e - (m.c[mm] if mm == s.emin else m.l[mm]))
        if fav >= 0.5 * risk[k]:
            hit05 = True; break
    rows.append({"k": k, "fold": fold[k], "wrong": int(not hit05), "net4": n4, "r4": n4 / risk[k],
                 "room_1h": room(12), "room_4h": room(48), "room_24h": room(288), "place_in_day": place,
                 "last_bar_close_loc": ((c.c[pc] - c.l[pc]) / (c.h[pc] - c.l[pc]) if c.h[pc] > c.l[pc] else .5) if sd == 1 else
                                       ((c.h[pc] - c.c[pc]) / (c.h[pc] - c.l[pc]) if c.h[pc] > c.l[pc] else .5),
                 "last_bar_range_atr": (c.h[pc] - c.l[pc]) / atr[k],
                 "entry_beyond_c0_close_atr": sd * (e - c.c[i]) / atr[k],
                 "pullback_vs_e20_atr": sd * (pull - e20[i + 2]) / atr[k],
                 "min_c0_to_entry": (s.emin - c.m1[i]) , "risk_atr": risk[k] / atr[k], "prior_atr": prior[k],
                 "with_15m_e50": int(sd * (c15.c[j15] - e50_15[j15]) > 0), "with_1h": int(M.h1_up[i] if sd == 1 else M.h1_dn[i])})

print(f"\n== §3 'wrong from the start' (never +0.5R): {sum(r['wrong'] for r in rows)} of {len(rows)} entries")
print("   per feature: quintile → share wrong (A | B) and R/trade at 4R (A | B); 'consistent' = same direction in both halves")
lines = []
for f in ["room_1h", "room_4h", "room_24h", "place_in_day", "last_bar_close_loc", "last_bar_range_atr", "entry_beyond_c0_close_atr",
          "pullback_vs_e20_atr", "min_c0_to_entry", "risk_atr", "prior_atr", "with_15m_e50", "with_1h"]:
    vals = np.array([r[f] for r in rows])
    if len(set(vals)) <= 2:
        bins = [(v, v) for v in sorted(set(vals))]
        lab = [f"={v:g}" for v, _ in bins]; idx = [np.array([r[f] == v for r in rows]) for v, _ in bins]
    else:
        q = np.quantile(vals, [0, .2, .4, .6, .8, 1])
        idx = [(vals >= q[j]) & ((vals < q[j + 1]) if j < 4 else (vals <= q[j + 1])) for j in range(5)]
        lab = [f"{q[j]:.2f}…{q[j+1]:.2f}" for j in range(5)]
    cells, wA, wB = [], [], []
    for L, ix in zip(lab, idx):
        A = [r for r, x in zip(rows, ix) if x and r["fold"] == "A"]; B = [r for r, x in zip(rows, ix) if x and r["fold"] == "B"]
        sa = np.mean([r["wrong"] for r in A]) if A else np.nan; sb = np.mean([r["wrong"] for r in B]) if B else np.nan
        ra = np.mean([r["r4"] for r in A]) if A else np.nan; rb = np.mean([r["r4"] for r in B]) if B else np.nan
        wA.append(ra); wB.append(rb)
        cells.append(f"{L}: wrong {100*sa:.0f}|{100*sb:.0f}% R {ra:+.2f}|{rb:+.2f}")
    sp = np.corrcoef(np.argsort(np.argsort(wA)), np.argsort(np.argsort(wB)))[0, 1] if len(wA) > 2 else (1.0 if (wA[1]-wA[0])*(wB[1]-wB[0]) > 0 else -1.0)
    line = f"{f:26} [A/B agree {sp:+.2f}]  " + " · ".join(cells)
    lines.append(line); print(line)
import csv
with (metrics.RESULTS / "drill_entry_features.csv").open("w", newline="") as fh:
    w = csv.DictWriter(fh, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)
(metrics.RESULTS / "drill_entry_features.md").write_text("\n".join(lines))
