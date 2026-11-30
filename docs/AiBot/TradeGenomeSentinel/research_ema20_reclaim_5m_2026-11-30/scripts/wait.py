"""WAIT_PLAN.md: wait-then-enter confirmation entries on crude (all data to 27 Nov, halves A / B, EXPLORATORY)."""
import csv
import json
from datetime import datetime

import numpy as np

import manage as G
from metrics import RESULTS, SEEDS

m, T, cd = G.m, G.T, G.cd
paths = list(csv.DictReader(open(RESULTS / "deep_paths.csv")))
wrong = np.array([r["hit_0.5"] == "False" for r in paths])
TG = 4.0


def confirm(k, mode, x=0.0, n=0):
    """Returns (entry minute, entry price) or None."""
    s = G.sts[k]; sd, e0, S = s.side, s.entry, s.stop
    r0 = (e0 - S) * sd
    ec = T.i5[s.emin]
    stopped = lambda mm: (m.l[mm] <= S) if sd == 1 else (m.h[mm] >= S)
    end = min(s.emin + 240, len(m.t) - 1)
    if mode == "P":
        lvl = e0 + sd * x * r0
        for mm in range(s.emin, end):
            if stopped(mm):
                return None
            fav = (m.c[mm] if mm == s.emin else (m.h[mm] if sd == 1 else m.l[mm]))
            if (fav - lvl) * sd >= 0:
                px = lvl if mm == s.emin else (max(m.o[mm], lvl) if sd == 1 else min(m.o[mm], lvl))
                return mm, px
        return None
    if mode == "K":
        for mm in range(s.emin, end):
            if stopped(mm):
                return None
            if T.last5[mm]:
                if T.i5[mm] - ec >= 6:
                    return None
                if (m.c[mm] - e0) * sd > 0:
                    return mm + 1, m.o[mm + 1]
        return None
    if mode == "T":
        last = s.emin + n - 1
        for mm in range(s.emin, min(last + 1, end)):
            if stopped(mm):
                return None
        if last >= end:
            return None
        return (last + 1, m.o[last + 1]) if (m.c[last] - e0) * sd > 0 else None
    if mode == "RT":
        lvl = e0 + sd * 0.5 * r0
        touched = None
        for mm in range(s.emin, end):
            if stopped(mm):
                return None
            if touched is None:
                fav = (m.c[mm] if mm == s.emin else (m.h[mm] if sd == 1 else m.l[mm]))
                if (fav - lvl) * sd >= 0:
                    touched = mm
                continue
            if mm - touched > 60:
                return None
            if (m.l[mm] <= e0) if sd == 1 else (m.h[mm] >= e0):
                return mm, (min(m.o[mm], e0) if sd == 1 else max(m.o[mm], e0))
        return None
    return s.emin, e0


def trade(k, ent, same_target, noprog, side=None):
    s = G.sts[k]; sd = s.side
    em, e2 = ent
    r2 = (e2 - s.stop) * sd
    if r2 <= 0:
        return None
    tgt = (s.entry + sd * TG * G.risk[k] - e2) * sd / r2 if same_target else TG
    if tgt <= 0.05:
        return None
    side = sd if side is None else side
    net, xm, why = G.sim2(m.o, m.h, m.l, m.c, T.i5, T.last5, cd.c, cd.l, cd.h, G.e20, em, len(m.t), side, e2, r2, m.tick,
                          m.fee_rate, m.slip, float(tgt), 0, 0, 30 if noprog else 0, 1, 0., 0., 0, 0, 0., 0., 2.)
    return net, xm, why, r2


MODES = [("W0 at the break", "W", {}), ("P25 +0.25R", "P", {"x": 0.25}), ("P50 +0.5R", "P", {"x": 0.5}),
         ("P75 +0.75R", "P", {"x": 0.75}), ("K 5M close beyond", "K", {}), ("T10 10 min", "T", {"n": 10}),
         ("T15 15 min", "T", {"n": 15}), ("T30 30 min", "T", {"n": 30}), ("RT break-retest", "RT", {})]

if __name__ == "__main__":
    ents = {lab: [confirm(k, md, **kw) for k in range(len(G.sts))] for lab, md, kw in MODES}
    base_net = np.array([trade(k, (G.sts[k].emin, G.sts[k].entry), False, False)[0] for k in range(len(G.sts))])
    win4 = base_net > 0
    lines = []
    rows = []
    for setname, mask in (("all v0.2 setups", np.ones(len(G.sts), bool)), ("v0.3 setups (prior>=0.75)", G.prior >= 0.75)):
        lines.append(f"\n## {setname} ({int(mask.sum())} setups; wrong-from-start {int((wrong & mask).sum())}, 4R winners at the break {int((win4 & mask).sum())})")
        lines.append("| entry | target | no-progress | entered | wrong avoided | 4R winners missed | win % | PF A | PF B | PF all | net all | R/trade |")
        lines.append("|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|")
        for lab, md, kw in MODES:
            for same in (True, False):
                if md == "W" and not same:
                    continue
                for npg in (False, True):
                    res = {}
                    for k in range(len(G.sts)):
                        if mask[k] and ents[lab][k] is not None:
                            t = trade(k, ents[lab][k], same, npg)
                            if t:
                                res[k] = t
                    ks = np.array(sorted(res)); net = np.array([res[k][0] for k in ks]); rr = np.array([res[k][3] for k in ks])
                    fa = G.fold[ks] == "A"
                    entered_wrong = int(wrong[ks].sum()); missed = int((win4 & mask).sum() - (win4[ks]).sum())
                    r = {"set": setname, "entry": lab, "same_target": same, "noprog": npg, "n": len(ks),
                         "wrong_avoided": int((wrong & mask).sum()) - entered_wrong, "winners_missed": missed,
                         "win": round(100 * float((net > 0).mean()), 1), "pfA": round(G.pf(net[fa]), 3), "pfB": round(G.pf(net[~fa]), 3),
                         "pf": round(G.pf(net), 3), "net": round(float(net.sum()), 2), "r_tr": round(float((net / rr).mean()), 3)}
                    rows.append(r)
                    lines.append(f"| {lab} | {'same price' if same else '4R new risk'} | {'30 min' if npg else '-'} | {r['n']} | {r['wrong_avoided']} | "
                                 f"{r['winners_missed']} | {r['win']} | {r['pfA']} | {r['pfB']} | {r['pf']} | {r['net']:+.2f} | {r['r_tr']:+.3f} |")
    (RESULTS / "wait.md").write_text("\n".join(lines))
    (RESULTS / "wait.json").write_text(json.dumps(rows))
    print("\n".join(lines))
