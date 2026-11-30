"""MANAGE_PLAN: combine the rules that beat the baseline in both halves; one trade at a time; neighbours; random control."""
import json
from datetime import datetime
import numpy as np
import manage as G
from metrics import RESULTS, SEEDS

def one(k, p, side=None):
    s = G.sts[k]
    return G.sim2(G.m.o, G.m.h, G.m.l, G.m.c, G.T.i5, G.T.last5, G.cd.c, G.cd.l, G.cd.h, G.e20, s.emin, len(G.m.t),
                  s.side if side is None else side, s.entry, G.risk[k], G.m.tick, G.m.fee_rate, G.m.slip, p["tgt_r"],
                  p["inv_kind"], p["inv_win"], p["np_min"], p["np_act"], p["be_x"], p["be_y"], p["be_mode"], p["be_t"],
                  p["st_from"], p["part_frac"], p["part_r"])

def run(label, mask, **kw):
    p = {**G.BASE, **kw}
    busy, ks, net, why = -1, [], [], []
    for k, s in enumerate(G.sts):
        if not mask[k] or s.emin <= busy:
            continue
        n_, xm, r = one(k, p); ks.append(k); net.append(n_); why.append(r); busy = xm
    net = np.array(net); ks = np.array(ks)
    opp = np.array([one(k, p, side=-G.sts[k].side)[0] for k in ks])
    rng = np.random.default_rng(20261130)
    pfs = np.array([G.pf(np.where(rng.random(len(net)) < .5, net, opp)) for _ in range(SEEDS)])
    fa = G.fold[ks] == "A"
    eq = np.cumsum(net); dd = float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min())
    stops = sum(1 for w in why if w == 0)
    mo = {}
    for k, v in zip(ks, net):
        key = datetime.fromtimestamp(G.sts[k].t_entry / 1000, G.trail.IST).strftime("%Y-%m"); mo[key] = round(mo.get(key, 0) + v, 2)
    res = {"label": label, "trades": len(net), "win": round(100 * (net > 0).mean(), 1), "pf": round(G.pf(net), 3), "net": round(float(net.sum()), 2),
           "dd": round(dd, 2), "full_stops": stops, "stop_share": round(100 * stops / len(net), 1),
           "avg_loss": round(float(net[net <= 0].mean()), 3), "avg_win": round(float(net[net > 0].mean()), 3),
           "pfA": round(G.pf(net[fa]), 3), "pfB": round(G.pf(net[~fa]), 3), "netA": round(float(net[fa].sum()), 2), "netB": round(float(net[~fa].sum()), 2),
           "wo_best3": round(float(np.sort(net)[:-3].sum()), 2), "rand_share": round(float((pfs >= G.pf(net)).mean()), 3),
           "exits": {n: int(sum(1 for w in why if w == i)) for i, n in enumerate(["stop", "target", "ema20_exit", "no_progress", "end"])}, "months": mo}
    print(f"{label:62} n={res['trades']:3} win={res['win']:4} PF={res['pf']:.2f} net={res['net']:+6.2f} DD={res['dd']:6.2f} "
          f"full stops {res['stop_share']:4}% avgL={res['avg_loss']:+.3f} avgW={res['avg_win']:+.3f} PF A/B {res['pfA']}/{res['pfB']} "
          f"woB3={res['wo_best3']:+.2f} rand={res['rand_share']}")
    return res

allm = np.ones(len(G.sts), bool); v3 = G.prior >= 0.75
out = []
for nm, mk in (("v0.2 entries", allm), ("v0.3 entries", v3)):
    out.append(run(f"{nm} · 4R, no management", mk, tgt_r=4.0))
    out.append(run(f"{nm} · 4R + EMA20 exit first 2", mk, tgt_r=4.0, inv_kind=1, inv_win=2))
    out.append(run(f"{nm} · 4R + no-progress 30m stop -0.5R", mk, tgt_r=4.0, np_min=30, np_act=1))
    out.append(run(f"{nm} · 4R + no-progress 60m exit", mk, tgt_r=4.0, np_min=60, np_act=0))
    out.append(run(f"{nm} · 4R + EMA20 first 2 + no-progress 30m -0.5R", mk, tgt_r=4.0, inv_kind=1, inv_win=2, np_min=30, np_act=1))
    out.append(run(f"{nm} · 4R + EMA20 first 2 + no-progress 60m exit", mk, tgt_r=4.0, inv_kind=1, inv_win=2, np_min=60, np_act=0))
print("\n-- neighbours of 'v0.3 · 4R + EMA20 first w + no-progress N min stop -0.5R'")
for w in (1, 2, 3):
    for n in (20, 30, 45, 60):
        out.append(run(f"  v0.3 · 4R + EMA20 first {w} + np {n}m -0.5R", v3, tgt_r=4.0, inv_kind=1, inv_win=w, np_min=n, np_act=1))
for t in (3.0, 5.0):
    out.append(run(f"  v0.3 · {t:g}R + EMA20 first 2 + np 30m -0.5R", v3, tgt_r=t, inv_kind=1, inv_win=2, np_min=30, np_act=1))
(RESULTS / "manage_final.json").write_text(json.dumps(out, indent=1))
