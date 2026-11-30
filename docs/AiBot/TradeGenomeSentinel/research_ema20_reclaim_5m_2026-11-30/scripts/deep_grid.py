"""DEEP_PLAN Part 2: exit x filter grid, scored per entry (overlaps allowed), walk-forward folds A / B."""
import itertools
import json
from datetime import datetime

import numpy as np
from numba import njit

import load
import trail  # noqa: F401
from engine import Params
from metrics import RESULTS
from trail import END, IST, SEALED_FROM, Trailer

HORIZON = 24 * 60


@njit(cache=True)
def sim(o, h, l, c, last5, lo5, hi5, emin, n_end, side, e, risk, tick, fee, slip,
        tgt_r, be_r, trail_kind, trail_from, trail_dist, part_r, tstop):
    """One trade. trail_kind 0 none, 1 under 5M candles, 2 behind best. part_r 0 = no half booking.
    Returns (net points per 1 unit, gross, exit minute index, reason 0 stop 1 target 2 time 3 end)."""
    s = side
    sl = e - s * risk
    tgt = e + s * tgt_r * risk if tgt_r > 0 else np.nan
    pl = e + s * part_r * risk if part_r > 0 else np.nan
    best = e
    q = 1.0  # open size
    booked = 0.0  # gross from the booked half
    fee_px = e  # notional for fees
    last = min(n_end, emin + HORIZON)
    for mm in range(emin, last):
        oo, hh, ll, cc = o[mm], h[mm], l[mm], c[mm]
        first = mm == emin
        if (ll <= sl) if s == 1 else (hh >= sl):
            px = sl if first else (min(sl, oo) if s == 1 else max(sl, oo))
            g = booked + q * (px - e) * s
            return g - fee * (fee_px + q * px) - 2 * slip, g, mm, 0
        favx = (cc if first else hh) if s == 1 else (cc if first else ll)
        if q == 1.0 and part_r > 0 and ((favx >= pl) if s == 1 else (favx <= pl)):
            booked += 0.5 * (pl - e) * s
            fee_px += 0.5 * pl
            q = 0.5
        if tgt_r > 0 and ((favx >= tgt) if s == 1 else (favx <= tgt)):
            g = booked + q * (tgt - e) * s
            return g - fee * (fee_px + q * tgt) - 2 * slip, g, mm, 1
        best = max(best, favx) if s == 1 else min(best, favx)
        gain = (best - e) * s / risk
        new = np.nan
        if be_r > 0 and gain >= be_r:
            new = e
        if trail_kind == 1 and gain >= trail_from and last5[mm]:
            t = lo5[mm] - tick if s == 1 else hi5[mm] + tick
            t = max(t, e) if s == 1 else min(t, e)
            new = t if np.isnan(new) else (max(new, t) if s == 1 else min(new, t))
        if trail_kind == 2 and gain >= trail_from:
            t = best - s * trail_dist * risk
            new = t if np.isnan(new) else (max(new, t) if s == 1 else min(new, t))
        if not np.isnan(new) and ((new < cc) if s == 1 else (new > cc)):
            sl = max(sl, new) if s == 1 else min(sl, new)
        if tstop > 0 and mm - emin + 1 >= tstop:
            g = booked + q * (cc - e) * s
            return g - fee * (fee_px + q * cc) - 2 * slip, g, mm, 2
    cc = c[last - 1]
    g = booked + q * (cc - e) * s
    return g - fee * (fee_px + q * cc) - 2 * slip, g, last - 1, 3


T = Trailer()
M, m = T.M, T.M.m
c5 = M.cd
lo5 = np.zeros(len(m.t)); hi5 = np.zeros(len(m.t))
lo5[c5.m1 - 1] = c5.l; hi5[c5.m1 - 1] = c5.h
sts = [s for s in M.setups(Params(trend="ema50")) if m.dev[0] <= s.t_entry < END]
e20, e50 = M.ema(20), M.ema(50)
fold = np.array(["A" if s.t_entry < SEALED_FROM else "B" for s in sts])
risk = np.array([(s.entry - s.stop) * s.side for s in sts])
cost = np.array([M.cost(s.entry) for s in sts])
atr = np.array([M.atr[s.c0] for s in sts])
prior = np.array([s.side * (c5.c[s.c0] - c5.c[max(s.c0 - 24, 0)]) for s in sts]) / atr
gap = np.array([s.side * (e20[s.c0] - e50[s.c0]) for s in sts]) / atr
hour = np.array([datetime.fromtimestamp(s.t_entry / 1000, IST).hour for s in sts])
sess = np.array([load.session_of(s.t_entry, "crude") for s in sts])

FILTERS = {
    "none": np.ones(len(sts), bool),
    "prior_run>=1ATR": prior >= 1.0,
    "prior_run>=0.5ATR": prior >= 0.5,
    "ema_gap>=0.5ATR": gap >= 0.5,
    "prior>=0.5 & gap>=0.5": (prior >= 0.5) & (gap >= 0.5),
    "risk>=4xcost": risk >= 4 * cost,
    "IST 05-15h": (hour >= 5) & (hour < 15),
}
EXITS = []
for tg, be, tr, pt, ts in itertools.product(
        (1, 1.5, 2, 2.5, 3, 4, 5, 0), (0, 1, 1.5, 2),
        ((0, 0, 0), (1, 1, 0), (1, 1.5, 0), (1, 2, 0), (2, 1.5, 1), (2, 2, 1), (2, 2, 1.5), (2, 3, 1.5)),
        (0, 1, 1.5), (0, 60, 120, 240)):
    if (be and tg and be >= tg) or (pt and tg and pt >= tg) or (tr[0] and tg and tr[1] >= tg):
        continue
    EXITS.append((tg, be, tr, pt, ts))


def name(x):
    tg, be, tr, pt, ts = x
    t = {0: "-", 1: f"5Mtrail@{tr[1]}", 2: f"best-{tr[2]}R@{tr[1]}"}[tr[0]]
    return f"tgt={tg or 'none'} be={be or '-'} trail={t} half={pt or '-'} tstop={ts or '-'}"


# simulate every exit once per entry (filters only select rows)
net = np.zeros((len(EXITS), len(sts)))
for xi, (tg, be, tr, pt, ts) in enumerate(EXITS):
    for k, s in enumerate(sts):
        net[xi, k] = sim(m.o, m.h, m.l, m.c, T.last5, lo5, hi5, s.emin, len(m.t), s.side, s.entry, risk[k], m.tick,
                         m.fee_rate, m.slip, float(tg), float(be), tr[0], float(tr[1]), float(tr[2]), float(pt), ts)[0]


def pf(v):
    g, lo = v[v > 0].sum(), -v[v < 0].sum()
    return g / lo if lo > 0 else 9.99


rows = []
for fn, mask in FILTERS.items():
    for xi, x in enumerate(EXITS):
        r = {"filter": fn, "exit": name(x), "xi": xi}
        for f in ("A", "B"):
            v = net[xi, mask & (fold == f)]
            r[f"n_{f}"] = int(len(v)); r[f"pf_{f}"] = round(float(pf(v)), 3); r[f"net_{f}"] = round(float(v.sum()), 3)
            r[f"r_{f}"] = round(float((v / risk[mask & (fold == f)]).mean()), 4) if len(v) else 0
        v = net[xi, mask]
        r["pf_all"] = round(float(pf(v)), 3); r["net_all"] = round(float(v.sum()), 3)
        r["wo_best3"] = round(float(np.sort(v)[:-3].sum()), 3)
        rows.append(r)


def spearman(a, b):
    ra, rb = np.argsort(np.argsort(a)), np.argsort(np.argsort(b))
    return float(np.corrcoef(ra, rb)[0, 1])


out = {"entries": len(sts), "fold_sizes": {"A": int((fold == "A").sum()), "B": int((fold == "B").sum())},
       "exits": len(EXITS), "filters": list(FILTERS), "combos": len(rows)}
lines = [f"# Deep grid — {len(sts)} entries (A {out['fold_sizes']['A']}, B {out['fold_sizes']['B']}), "
         f"{len(EXITS)} exits × {len(FILTERS)} filters = {len(rows)} combinations (each entry scored on its own)"]
# 1. rank stability between folds
lines.append("\n## Do results on A predict B? (rank correlation over all combinations, by net R per trade)")
for fn in FILTERS:
    sub = [r for r in rows if r["filter"] == fn]
    lines.append(f"- {fn}: exits ranked on A vs B, Spearman = {spearman([r['r_A'] for r in sub], [r['r_B'] for r in sub]):+.2f}")
allr = spearman([r["r_A"] for r in rows], [r["r_B"] for r in rows])
lines.append(f"- everything together: Spearman = {allr:+.2f}")
out["spearman_all"] = allr
# 2. pick on one fold, test on the other
lines.append("\n## Pick the best on one half, test it on the other (min 40 trades in each half)")
ok = [r for r in rows if r["n_A"] >= 40 and r["n_B"] >= 40]
for pick, test in (("A", "B"), ("B", "A")):
    top = sorted(ok, key=lambda r: -r[f"r_{pick}"])[:10]
    lines.append(f"\n**Top 10 by net R/trade on {pick} → their result on {test}**\n")
    lines.append(f"| filter | exit | n {pick} | R/tr {pick} | PF {pick} | n {test} | R/tr {test} | PF {test} | net {test} |")
    lines.append("|---|---|---:|---:|---:|---:|---:|---:|---:|")
    for r in top:
        lines.append(f"| {r['filter']} | {r['exit']} | {r['n_'+pick]} | {r['r_'+pick]:+.3f} | {r['pf_'+pick]} | {r['n_'+test]} | "
                     f"{r['r_'+test]:+.3f} | {r['pf_'+test]} | {r['net_'+test]:+.2f} |")
    out[f"top_on_{pick}_test_{test}_mean_r"] = round(float(np.mean([r[f'r_{test}'] for r in top])), 4)
# 3. robust region: positive on both halves
both = [r for r in ok if r["r_A"] > 0 and r["r_B"] > 0 and r["wo_best3"] > 0]
lines.append(f"\n## Positive on both halves and without the best 3: {len(both)} of {len(ok)} combinations")
for fn in FILTERS:
    sub = [r for r in ok if r["filter"] == fn]
    good = [r for r in sub if r["r_A"] > 0 and r["r_B"] > 0]
    lines.append(f"- {fn}: {len(good)} of {len(sub)} exits positive on both halves; median R/trade A {np.median([r['r_A'] for r in sub]):+.3f}, "
                 f"B {np.median([r['r_B'] for r in sub]):+.3f}")
lines.append("\n**Best 15 by the weaker half (min of R/trade on A and B)**\n")
lines.append("| filter | exit | n A | R/tr A | PF A | n B | R/tr B | PF B | net all | without best 3 |")
lines.append("|---|---|---:|---:|---:|---:|---:|---:|---:|---:|")
for r in sorted(both, key=lambda r: -min(r["r_A"], r["r_B"]))[:15]:
    lines.append(f"| {r['filter']} | {r['exit']} | {r['n_A']} | {r['r_A']:+.3f} | {r['pf_A']} | {r['n_B']} | {r['r_B']:+.3f} | "
                 f"{r['pf_B']} | {r['net_all']:+.2f} | {r['wo_best3']:+.2f} |")
# 4. one factor at a time around v0.2 (filter none): what each exit factor does, by half
lines.append("\n## Each exit factor on its own (filter none; average over all other settings), R per trade A / B")
for fi, label in ((0, "target"), (1, "break-even"), (2, "trail"), (3, "half booking"), (4, "time stop")):
    groups = {}
    for xi, x in enumerate(EXITS):
        key = x[fi] if fi != 2 else {0: "-", 1: f"5M@{x[2][1]}", 2: f"best-{x[2][2]}@{x[2][1]}"}[x[2][0]]
        groups.setdefault(key, []).append(xi)
    sub = {r["xi"]: r for r in rows if r["filter"] == "none"}
    parts = [f"{k}: {np.mean([sub[i]['r_A'] for i in v]):+.3f} / {np.mean([sub[i]['r_B'] for i in v]):+.3f}" for k, v in groups.items()]
    lines.append(f"- **{label}** — " + " · ".join(parts))
# 5. filters on their own at v0.2's exit
v02 = next(i for i, x in enumerate(EXITS) if x == (2, 0, (0, 0, 0), 0, 0))
t3 = next(i for i, x in enumerate(EXITS) if x == (3, 0, (0, 0, 0), 0, 0))
t4 = next(i for i, x in enumerate(EXITS) if x == (4, 0, (0, 0, 0), 0, 0))
lines.append("\n## Filters at fixed exits (R per trade, n) A / B")
lines.append("| filter | 2R: A | 2R: B | 3R: A | 3R: B | 4R: A | 4R: B |\n|---|---|---|---|---|---|---|")
for fn in FILTERS:
    rr = {r["xi"]: r for r in rows if r["filter"] == fn}
    cell = lambda i, f: f"{rr[i]['r_'+f]:+.3f} ({rr[i]['n_'+f]})"
    lines.append(f"| {fn} | {cell(v02,'A')} | {cell(v02,'B')} | {cell(t3,'A')} | {cell(t3,'B')} | {cell(t4,'A')} | {cell(t4,'B')} |")
(RESULTS / "deep_grid.md").write_text("\n".join(lines))
(RESULTS / "deep_grid.json").write_text(json.dumps({"summary": out, "rows": rows}, separators=(",", ":")))
print("\n".join(lines))
