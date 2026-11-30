"""WAIT_PLAN finalists: one trade at a time, both halves, months, without best 3."""
import json
from datetime import datetime
import numpy as np
import wait as W
G = W.G

def run(label, mask, mode, kw, same=True, npg=False):
    busy, net, ks, risks, why = -1, [], [], [], []
    for k, s in enumerate(G.sts):
        if not mask[k] or s.emin <= busy:
            continue
        ent = W.confirm(k, mode, **kw)
        if ent is None or ent[0] <= busy:
            continue
        t = W.trade(k, ent, same, npg)
        if t is None:
            continue
        net.append(t[0]); ks.append(k); risks.append(t[3]); why.append(t[2]); busy = t[1]
    net = np.array(net); ks = np.array(ks); fa = G.fold[ks] == "A"
    eq = np.cumsum(net); dd = float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min())
    mo = {}
    for k, v in zip(ks, net):
        key = datetime.fromtimestamp(G.sts[k].t_entry / 1000, G.trail.IST).strftime("%Y-%m"); mo[key] = round(mo.get(key, 0) + v, 2)
    r = {"label": label, "n": len(net), "win": round(100 * (net > 0).mean(), 1), "pf": round(G.pf(net), 3), "net": round(float(net.sum()), 2),
         "pfA": round(G.pf(net[fa]), 3), "pfB": round(G.pf(net[~fa]), 3), "netA": round(float(net[fa].sum()), 2), "netB": round(float(net[~fa].sum()), 2),
         "dd": round(dd, 2), "wo_best3": round(float(np.sort(net)[:-3].sum()), 2), "full_stops_pct": round(100 * sum(1 for w in why if w == 0) / len(net), 1),
         "avg_loss": round(float(net[net <= 0].mean()), 3), "avg_win": round(float(net[net > 0].mean()), 3),
         "months_pos": f"{sum(1 for v in mo.values() if v > 0)}/{len(mo)}", "months": mo}
    print(f"{label:52} n={r['n']:3} win={r['win']:4} PF={r['pf']:.2f} net={r['net']:+6.2f} A {r['pfA']:.2f} ({r['netA']:+.1f}) B {r['pfB']:.2f} ({r['netB']:+.1f}) "
          f"DD={r['dd']:.2f} woB3={r['wo_best3']:+.2f} stops={r['full_stops_pct']}% avgW/L {r['avg_win']:+.3f}/{r['avg_loss']:+.3f} months+ {r['months_pos']}")
    return r

allm = np.ones(len(G.sts), bool); v3 = G.prior >= 0.75
out = []
for nm, mk in (("v0.2 setups", allm), ("v0.3 setups", v3)):
    print(f"-- {nm}")
    out.append(run(f"{nm}: enter at the break (4R)", mk, "W", {}))
    out.append(run(f"{nm}: at the break + no-progress 30m", mk, "W", {}, npg=True))
    for x in (0.25, 0.5, 0.75, 1.0):
        out.append(run(f"{nm}: wait +{x}R, same target", mk, "P", {"x": x}))
    out.append(run(f"{nm}: wait 5M close beyond, same target", mk, "K", {}))
    out.append(run(f"{nm}: wait 5M close beyond + no-progress 30m", mk, "K", {}, npg=True))
    for n in (10, 15, 20, 30):
        out.append(run(f"{nm}: wait {n} min, same target", mk, "T", {"n": n}))
(W.RESULTS / "wait_final.json").write_text(json.dumps(out, indent=1))
for r in out:
    if r["label"] in ("v0.3 setups: wait +0.75R, same target", "v0.3 setups: enter at the break (4R)", "v0.2 setups: wait +0.75R, same target", "v0.2 setups: enter at the break (4R)"):
        print(r["label"], r["months"])
