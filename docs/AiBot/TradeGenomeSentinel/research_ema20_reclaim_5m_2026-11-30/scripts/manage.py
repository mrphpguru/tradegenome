"""MANAGE_PLAN.md: trade-management rules on crude v0.2 / v0.3 entries, all data to 27 Nov, halves A / B (EXPLORATORY)."""
import csv
import itertools
import json

import numpy as np
from numba import njit

import trail  # noqa: F401  (cache + live recorder)
from engine import Params
from metrics import RESULTS
from trail import END, SEALED_FROM, Trailer

HORIZON = 24 * 60


@njit(cache=True)
def sim2(o, h, l, c, i5, last5, c5c, c5l, c5h, e20, emin, n_end, s, e, risk, tick, fee, slip,
         tgt_r, inv_kind, inv_win, np_min, np_act, be_x, be_y, be_mode, be_t, st_from, part_frac, part_r):
    """Returns (net points per 1 unit, exit minute, reason) — reasons: 0 stop 1 target 2 invalid 3 noprog 4 end."""
    sl = e - s * risk
    tgt = e + s * tgt_r * risk if tgt_r > 0 else np.nan
    ec = i5[emin]
    best = e
    q, booked, fee_px = 1.0, 0.0, e
    armed1 = False  # reached +1R
    be_done = False
    np_done = False
    swing = np.nan
    last = min(n_end, emin + HORIZON)
    for mm in range(emin, last):
        oo, hh, ll, cc = o[mm], h[mm], l[mm], c[mm]
        first = mm == emin
        if (ll <= sl) if s == 1 else (hh >= sl):
            px = sl if first else (min(sl, oo) if s == 1 else max(sl, oo))
            g = booked + q * (px - e) * s
            return g - fee * (fee_px + q * px) - 2 * slip, mm, 0
        favx = (cc if first else hh) if s == 1 else (cc if first else ll)
        if part_frac > 0 and q == 1.0 and ((favx - e) * s >= part_r * risk):
            pp = e + s * part_r * risk
            booked += part_frac * (pp - e) * s
            fee_px += part_frac * pp
            q = 1.0 - part_frac
        if tgt_r > 0 and ((favx >= tgt) if s == 1 else (favx <= tgt)):
            g = booked + q * (tgt - e) * s
            return g - fee * (fee_px + q * tgt) - 2 * slip, mm, 1
        best = max(best, favx) if s == 1 else min(best, favx)
        gain = (best - e) * s / risk
        if gain >= 1.0:
            armed1 = True
        age = mm - emin + 1
        ci = i5[mm]
        # --- decisions at a 5M close
        if last5[mm]:
            k = ci - ec + 1  # candles since entry (the entry candle = 1)
            if inv_kind > 0 and ((inv_win == 0 and not armed1) or (inv_win > 0 and k <= inv_win)):
                lvl = e20[ci] if inv_kind == 1 else e
                if (cc - lvl) * s < 0:
                    g = booked + q * (cc - e) * s
                    return g - fee * (fee_px + q * cc) - 2 * slip, mm, 2
            if be_x > 0 and be_mode == 1 and not be_done and (c5c[ci] - e) * s >= be_x * risk:
                nv = e + s * be_y * risk
                if (nv < cc) if s == 1 else (nv > cc):
                    sl = max(sl, nv) if s == 1 else min(sl, nv)
                be_done = True
            if st_from > 0 and ci - 2 > ec and ci >= 4:
                j = ci - 2
                if s == 1 and c5l[j] < c5l[j - 1] and c5l[j] < c5l[j - 2] and c5l[j] < c5l[j + 1] and c5l[j] < c5l[j + 2]:
                    swing = c5l[j] - tick
                if s == -1 and c5h[j] > c5h[j - 1] and c5h[j] > c5h[j - 2] and c5h[j] > c5h[j + 1] and c5h[j] > c5h[j + 2]:
                    swing = c5h[j] + tick
                if gain >= st_from and not np.isnan(swing) and ((swing < cc) if s == 1 else (swing > cc)):
                    sl = max(sl, swing) if s == 1 else min(sl, swing)
        # --- minute-level decisions
        if be_x > 0 and be_mode != 1 and not be_done and gain >= be_x and (be_mode == 0 or age >= be_t):
            nv = e + s * be_y * risk
            if (nv < cc) if s == 1 else (nv > cc):
                sl = max(sl, nv) if s == 1 else min(sl, nv)
                be_done = True
        if np_min > 0 and not np_done and age >= np_min and gain < 0.5:
            np_done = True
            if np_act == 0:
                g = booked + q * (cc - e) * s
                return g - fee * (fee_px + q * cc) - 2 * slip, mm, 3
            nv = e - s * 0.5 * risk
            if (nv < cc) if s == 1 else (nv > cc):
                sl = max(sl, nv) if s == 1 else min(sl, nv)
    cc = c[last - 1]
    g = booked + q * (cc - e) * s
    return g - fee * (fee_px + q * cc) - 2 * slip, last - 1, 4


T = Trailer()
M, m, cd = T.M, T.M.m, T.M.cd
e20 = M.ema(20)
sts = [s for s in M.setups(Params(trend="ema50")) if m.dev[0] <= s.t_entry < END]
risk = np.array([(s.entry - s.stop) * s.side for s in sts])
atr = np.array([M.atr[s.c0] for s in sts])
prior = np.array([s.side * (cd.c[s.c0] - cd.c[max(s.c0 - 24, 0)]) for s in sts]) / atr
fold = np.array(["A" if s.t_entry < SEALED_FROM else "B" for s in sts])
mfe = np.array([float(r["mfe_r"]) for r in csv.DictReader(open(RESULTS / "deep_paths.csv"))])
assert len(mfe) == len(sts)

BASE = dict(tgt_r=2.0, inv_kind=0, inv_win=0, np_min=0, np_act=0, be_x=0.0, be_y=0.0, be_mode=0, be_t=0, st_from=0.0,
            part_frac=0.0, part_r=2.0)


def score(p):
    out = np.zeros(len(sts))
    for k, s in enumerate(sts):
        out[k] = sim2(m.o, m.h, m.l, m.c, T.i5, T.last5, cd.c, cd.l, cd.h, e20, s.emin, len(m.t), s.side, s.entry,
                      risk[k], m.tick, m.fee_rate, m.slip, p["tgt_r"], p["inv_kind"], p["inv_win"], p["np_min"], p["np_act"],
                      p["be_x"], p["be_y"], p["be_mode"], p["be_t"], p["st_from"], p["part_frac"], p["part_r"])[0]
    return out


def pf(v):
    g, lo = v[v > 0].sum(), -v[v < 0].sum()
    return float(g / lo) if lo > 0 else 9.99


RULES = [("none", {})]
for kind, nm in ((1, "EMA20"), (2, "entry")):
    for w in (1, 2, 3, 6, 0):
        RULES.append((f"exit on 5M close back beyond {nm}, {'before +1R' if w == 0 else f'first {w} candles'}",
                      {"inv_kind": kind, "inv_win": w}))
for n in (15, 30, 60, 120):
    RULES.append((f"no progress (<+0.5R) after {n} min: exit", {"np_min": n, "np_act": 0}))
    RULES.append((f"no progress (<+0.5R) after {n} min: stop to -0.5R", {"np_min": n, "np_act": 1}))
for x, y in itertools.product((1.0, 1.5, 2.0), (-0.5, -0.25, 0.0, 0.25)):
    RULES.append((f"BE touch +{x}R -> stop {y:+}R", {"be_x": x, "be_y": y, "be_mode": 0}))
    RULES.append((f"BE 5M close +{x}R -> stop {y:+}R", {"be_x": x, "be_y": y, "be_mode": 1}))
for x, t in itertools.product((1.0, 1.5), (30, 60, 120)):
    RULES.append((f"BE +{x}R after {t} min -> stop 0R", {"be_x": x, "be_y": 0.0, "be_mode": 2, "be_t": t}))
for x in (1.0, 1.5, 2.0, 3.0):
    RULES.append((f"structure trail (5M swing) from +{x}R", {"st_from": x}))
for fr in (1 / 3, 0.5):
    RULES.append((f"book {fr:.0%} at +2R", {"part_frac": fr, "part_r": 2.0}))
    RULES.append((f"book {fr:.0%} at +2R + structure trail from +2R", {"part_frac": fr, "part_r": 2.0, "st_from": 2.0}))


def evaluate(entry_mask, tgt):
    base = score({**BASE, "tgt_r": tgt})
    rows = []
    for name, extra in RULES:
        p = {**BASE, "tgt_r": tgt, **extra}
        if extra.get("part_frac") and tgt <= 2:
            p["tgt_r"] = 4.0  # partial at 2R needs a farther target
        v = score(p) if extra else base
        r = {"rule": name}
        for f in ("A", "B", "all"):
            mk = entry_mask & ((fold == f) if f != "all" else True)
            vv, bb, rr = v[mk], base[mk], risk[mk]
            d = (vv - bb) / rr
            r[f] = {"n": int(mk.sum()), "win": round(100 * float((vv > 0).mean()), 1), "pf": round(pf(vv), 3),
                    "net": round(float(vv.sum()), 2), "r_tr": round(float((vv / rr).mean()), 3),
                    "saved_R": round(float(d[bb <= 0].sum()), 1), "given_R": round(float(d[bb > 0].sum()), 1),
                    "rescued": int(((bb <= 0) & (mfe[mk] >= 1) & (vv > 0)).sum())}
        r["beats_base_both"] = r["A"]["r_tr"] > rows[0]["A"]["r_tr"] and r["B"]["r_tr"] > rows[0]["B"]["r_tr"] if rows else None
        rows.append(r)
    return rows


if __name__ == "__main__":
    res = {}
    lines = []
    for label, mask in (("all v0.2 entries", np.ones(len(sts), bool)), ("v0.3 entries (prior>=0.75)", prior >= 0.75)):
        for tgt in (2.0, 4.0):
            key = f"{label} · target {tgt:g}R"
            rows = evaluate(mask, tgt)
            res[key] = rows
            b = rows[0]
            lines.append(f"\n## {key} — baseline: A R/tr {b['A']['r_tr']:+.3f} PF {b['A']['pf']} | B R/tr {b['B']['r_tr']:+.3f} PF {b['B']['pf']} "
                         f"| all PF {b['all']['pf']} net {b['all']['net']:+.2f} (n {b['all']['n']})")
            lines.append("| rule | A: R/tr | B: R/tr | all: PF | all: net | win % | R saved on losers | R given up on winners | converted rescued | both halves better |")
            lines.append("|---|---:|---:|---:|---:|---:|---:|---:|---:|---|")
            for r in sorted(rows[1:], key=lambda r: -min(r["A"]["r_tr"] - b["A"]["r_tr"], r["B"]["r_tr"] - b["B"]["r_tr"])):
                lines.append(f"| {r['rule']} | {r['A']['r_tr']:+.3f} | {r['B']['r_tr']:+.3f} | {r['all']['pf']} | {r['all']['net']:+.2f} | "
                             f"{r['all']['win']} | {r['all']['saved_R']:+.1f} | {r['all']['given_R']:+.1f} | {r['all']['rescued']} | "
                             f"{'✓' if r['beats_base_both'] else ''} |")
    (RESULTS / "manage.md").write_text("\n".join(lines))
    (RESULTS / "manage.json").write_text(json.dumps(res))
    print("\n".join(lines))
