"""DEEP_PLAN finalists, one trade at a time, with the same-risk random control, months and neighbours."""
import json
from datetime import datetime
import numpy as np
import deep_grid as G
from metrics import RESULTS, SEEDS

def run(mask, tg, be=0, tr=(0, 0, 0), pt=0, ts=0, side_flip=False):
    busy, out = -1, []
    for k, s in enumerate(G.sts):
        if not mask[k] or s.emin <= busy:
            continue
        sd = -s.side if side_flip else s.side
        net, gross, xm, why = G.sim(G.m.o, G.m.h, G.m.l, G.m.c, G.T.last5, G.lo5, G.hi5, s.emin, len(G.m.t), sd, s.entry,
                                    G.risk[k], G.m.tick, G.m.fee_rate, G.m.slip, float(tg), float(be), tr[0], float(tr[1]),
                                    float(tr[2]), float(pt), ts)
        out.append((k, net, gross, xm, why)); busy = xm
    return out

def report(label, mask, tg, **kw):
    tr = run(mask, tg, **kw)
    ks = [t[0] for t in tr]; net = np.array([t[1] for t in tr]); g = np.array([t[2] for t in tr]); r = net / G.risk[ks]
    opp = []
    for k in ks:
        s = G.sts[k]
        opp.append(G.sim(G.m.o, G.m.h, G.m.l, G.m.c, G.T.last5, G.lo5, G.hi5, s.emin, len(G.m.t), -s.side, s.entry, G.risk[k],
                         G.m.tick, G.m.fee_rate, G.m.slip, float(tg), 0., 0, 0., 0., 0., 0)[0])
    opp = np.array(opp); rng = np.random.default_rng(20261130)
    pfs = np.array([G.pf(np.where(rng.random(len(net)) < .5, net, opp)) for _ in range(SEEDS)])
    eq = np.cumsum(net); dd = float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min())
    fa = np.array([G.fold[k] == "A" for k in ks])
    months = {}
    for k, v in zip(ks, net):
        mo = datetime.fromtimestamp(G.sts[k].t_entry / 1000, G.IST).strftime("%Y-%m"); months[mo] = round(months.get(mo, 0) + v, 2)
    res = {"label": label, "trades": len(net), "win_pct": round(100 * (net > 0).mean(), 1), "pf": round(G.pf(net), 3),
           "pf_gross": round(G.pf(g), 3), "net_pts": round(float(net.sum()), 2), "r_per_trade": round(float(r.mean()), 3),
           "max_dd": round(dd, 2), "wo_best3": round(float(np.sort(net)[:-3].sum()), 2),
           "A": {"n": int(fa.sum()), "pf": round(G.pf(net[fa]), 3), "net": round(float(net[fa].sum()), 2)},
           "B": {"n": int((~fa).sum()), "pf": round(G.pf(net[~fa]), 3), "net": round(float(net[~fa].sum()), 2)},
           "random_p95": round(float(np.percentile(pfs, 95)), 3), "random_share_ge": round(float((pfs >= G.pf(net)).mean()), 3),
           "months": months}
    print(f"{label:46} n={res['trades']:3} win={res['win_pct']:4} PF={res['pf']:.2f} (g {res['pf_gross']:.2f}) net={res['net_pts']:+6.2f} "
          f"R/tr={res['r_per_trade']:+.3f} DD={res['max_dd']:.2f} woB3={res['wo_best3']:+.2f} A {res['A']} B {res['B']} "
          f"rand95={res['random_p95']} share={res['random_share_ge']}")
    return res

F = G.FILTERS
out = []
out.append(report("v0.2 as is (2R)", F["none"], 2))
out.append(report("v0.2 + 3R", F["none"], 3))
out.append(report("v0.2 + 4R", F["none"], 4))
for th in (0.25, 0.5, 0.75, 1.0, 1.5):
    msk = G.prior >= th
    for tg in (3, 4, 5):
        out.append(report(f"prior_run>={th} ATR, {tg}R", msk, tg))
out.append(report("prior_run>=0.5, 4R, be@2", G.prior >= 0.5, 4, be=2))
for k, v in out[-1]["months"].items(): pass
print("\nmonths prior>=0.5 4R:", next(o for o in out if o["label"] == "prior_run>=0.5 ATR, 4R")["months"])
print("months v0.2:", out[0]["months"])
(RESULTS / "deep_final.json").write_text(json.dumps(out, indent=1))
