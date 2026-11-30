"""Trend Rider tr-0.1 (doc 100 §2 + PREREGISTRATION.md) — setups, the 1M walk, measures, the random control."""
from __future__ import annotations

from dataclasses import dataclass

import numpy as np
from numba import njit

import load

MIN = load.MIN
SEEDS = 200


@dataclass(frozen=True)
class P:
    timing: int = 5  # 5 | 3 (minutes)
    trend: str = "15m"  # 15m | 1h | both
    conf: float = 0.5  # confirmation in R beyond the level (0 = level + 1 tick)
    target: float | None = 4.0  # R from the level; None = no target
    deadline: bool = True
    trend_exit: bool = True

    def label(self) -> str:
        d = P()
        return ",".join(f"{k}={v}" for k, v in self.__dict__.items() if getattr(d, k) != v) or "tr-0.1"


@dataclass
class Setup:
    side: int
    c0: int
    emin: int
    fill: float
    stop: float
    level: float
    r: float
    t: int


@njit(cache=True)
def walk(o, h, l, c, last_tx, txc, txe, emin, n, s, e, stop, tgt, use_tgt, deadline, trend_exit, fee, slip):
    """Returns (net, gross, exit minute, reason 0 stop 1 target 2 trend exit 3 data end)."""
    risk = (e - stop) * s
    sl = stop
    best = e
    dl_done = False
    for mm in range(emin, n):
        first = mm == emin
        if (l[mm] <= sl) if s == 1 else (h[mm] >= sl):
            px = sl if first else (min(sl, o[mm]) if s == 1 else max(sl, o[mm]))
            g = (px - e) * s
            return g - fee * (e + px) - 2 * slip, g, mm, 0
        fav = c[mm] if first else (h[mm] if s == 1 else l[mm])
        if use_tgt and ((fav >= tgt) if s == 1 else (fav <= tgt)):
            g = (tgt - e) * s
            return g - fee * (e + tgt) - 2 * slip, g, mm, 1
        best = max(best, fav) if s == 1 else min(best, fav)
        if deadline and not dl_done and mm - emin + 1 >= 30:
            dl_done = True
            if (best - e) * s < 0.5 * risk:
                nv = e - s * 0.5 * risk
                if ((nv > sl) and (nv < c[mm])) if s == 1 else ((nv < sl) and (nv > c[mm])):
                    sl = nv
        if trend_exit and last_tx[mm] and (txc[mm] - txe[mm]) * s < 0:
            g = (c[mm] - e) * s
            return g - fee * (e + c[mm]) - 2 * slip, g, mm, 2
    g = (c[n - 1] - e) * s
    return g - fee * (e + c[n - 1]) - 2 * slip, g, n - 1, 3


class Market:
    def __init__(self, mk: str, timing: int = 5):
        self.mk, self.timing = mk, timing
        m = self.m = load.minutes(mk)
        c = self.c = load.candles(m, timing)
        self.e20 = load.ema(c.c, 20)
        pc = np.r_[c.c[0], c.c[:-1]]
        self.atr = load.ema(np.maximum(c.h - c.l, np.maximum(abs(c.h - pc), abs(c.l - pc))), 27)
        self.hi = {}
        for key, tf in (("15m", 15), ("1h", 60)):
            k = load.candles(m, tf)
            e20, e50 = load.ema(k.c, 20), load.ema(k.c, 50)
            j = np.searchsorted(k.t + tf * MIN, c.t + timing * MIN, side="right") - 1
            above = e20 > e50
            run = np.zeros(len(k.c), int)
            for x in range(len(k.c)):
                run[x] = (run[x - 1] + 1 if x and above[x] == above[x - 1] else 1)
            last = np.zeros(len(m.t), bool); last[k.m1 - 1] = True
            idx = np.repeat(np.arange(len(k.t)), k.m1 - k.m0)
            self.hi[key] = {"k": k, "e20": e20, "e50": e50, "j": j, "run": run, "last": last,
                            "txc": k.c[idx], "txe": e50[idx]}

    def trend_ok(self, i: int, s: int, which: str) -> bool:
        keys = ("15m", "1h") if which == "both" else (which,)
        for key in keys:
            H = self.hi[key]
            j = H["j"][i]
            if j < 8:
                return False
            k, e20, e50 = H["k"], H["e20"], H["e50"]
            if not ((k.c[j] - e50[j]) * s > 0 and (e20[j] - e50[j]) * s > 0 and (e50[j] - e50[j - 4]) * s > 0 and H["run"][j] >= 8):
                return False
        return True

    def cost(self, price: float) -> float:
        return 2 * self.m.fee_rate * price + 2 * self.m.slip

    def setups(self, p: P, lo: int, hi: int) -> list[Setup]:
        c, m, e20, tick = self.c, self.m, self.e20, self.m.tick
        out = []
        for i in range(1, len(c.t) - 6):
            if not (lo <= c.t[i] < hi):
                continue
            for s in (1, -1):
                if not ((c.c[i - 1] - e20[i - 1]) * s <= 0 and (c.c[i] - e20[i]) * s > 0 and (c.c[i] - c.o[i]) * s > 0):
                    continue
                if not self.trend_ok(i, s, p.trend):
                    continue
                stop = c.l[i] - tick if s == 1 else c.h[i] + tick
                level, trig, red = None, None, -1
                done = None
                for k in range(i + 1, i + 6):
                    if trig is not None and k > red:
                        for mm in range(c.m0[k], c.m1[k]):
                            if (m.h[mm] >= trig) if s == 1 else (m.l[mm] <= trig):
                                fill = max(trig, m.o[mm]) if s == 1 else min(trig, m.o[mm])
                                done = Setup(s, i, mm, float(fill), float(stop), float(level), float((level - stop) * s), int(m.t[mm]))
                                break
                        if done:
                            break
                    if k <= i + 2:
                        if (c.c[k] - e20[k]) * s < 0:
                            break
                        if (c.c[k] - c.o[k]) * s < 0:
                            level = c.h[k] if s == 1 else c.l[k]
                            r = (level - stop) * s
                            if r < 4 * self.cost(level) or r > 2.5 * self.atr[i] or r <= 0:
                                trig = None
                                break
                            trig = level + s * (p.conf * r if p.conf > 0 else tick)
                            red = k
                        if k == i + 2 and level is None:
                            break
                if done:
                    out.append(done)
        out.sort(key=lambda x: x.emin)
        return out

    def trade(self, st: Setup, p: P, side: int | None = None, same_from: Setup | None = None):
        m = self.m
        tx = self.hi["1h" if p.trend == "1h" else "15m"]
        s = st.side if side is None else side
        if same_from is None:
            stop = st.stop
            tgt = st.level + s * p.target * st.r if p.target else 0.0
            te = p.trend_exit
        else:  # random control: same stop and target distance, mirrored around the fill; no trend exit
            dstop = (st.fill - st.stop) * st.side
            dtgt = ((st.level + st.side * p.target * st.r) - st.fill) * st.side if p.target else 0.0
            stop = st.fill - s * dstop
            tgt = st.fill + s * dtgt if p.target else 0.0
            te = False
        return walk(m.o, m.h, m.l, m.c, tx["last"], tx["txc"], tx["txe"], st.emin, len(m.t), s, st.fill, stop, tgt,
                    bool(p.target), p.deadline, te, m.fee_rate, m.slip)


def pf(v):
    g, l = v[v > 0].sum(), -v[v < 0].sum()
    return float(g / l) if l > 0 else (9.99 if g > 0 else 0.0)


def evaluate(M: Market, p: P, lo: int, hi: int) -> dict:
    sts = M.setups(p, lo, hi)
    busy, rows = -1, []
    for st in sts:
        if st.emin <= busy:
            continue
        net, gross, xm, why = M.trade(st, p)
        rows.append((st, net, gross, why, xm))
        busy = xm
    if not rows:
        return {"trades": 0, "setups": len(sts), "pass": False}
    net = np.array([r[1] for r in rows]); g = np.array([r[2] for r in rows])
    t = np.array([r[0].t for r in rows])
    mid = lo + (hi - lo) // 2
    opp = np.array([M.trade(r[0], p, side=-r[0].side, same_from=r[0])[0] for r in rows])
    same_ctrl = np.array([M.trade(r[0], p, side=r[0].side, same_from=r[0])[0] for r in rows])
    rng = np.random.default_rng(20261130)
    pfs = np.array([pf(np.where(rng.random(len(net)) < .5, same_ctrl, opp)) for _ in range(SEEDS)])
    eq = np.cumsum(net)
    res = {
        "setups": len(sts), "trades": len(rows), "win_pct": round(100 * float((net > 0).mean()), 1),
        "pf": round(pf(net), 3), "pf_gross": round(pf(g), 3), "net": round(float(net.sum()), 4),
        "net_half1": round(float(net[t < mid].sum()), 4), "net_half2": round(float(net[t >= mid].sum()), 4),
        "max_dd": round(float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min()), 4),
        "wo_best3": round(float(np.sort(net)[:-3].sum()), 4) if len(net) > 3 else 0.0,
        "fees_pct_gross": round(100 * float((g - net).sum() / max(abs(g).sum(), 1e-12)), 1),
        "exits": {nm: int(sum(1 for r in rows if r[3] == i)) for i, nm in enumerate(["stop", "target", "trend_exit", "end"])},
        "rand_p95": round(float(np.percentile(pfs, 95)), 3), "rand_median": round(float(np.median(pfs)), 3),
        "ctrl_same_side_pf": round(pf(same_ctrl), 3),
        "median_hold_min": float(np.median([r[4] - r[0].emin + 1 for r in rows])),
        "buys": int(sum(1 for r in rows if r[0].side == 1)),
    }
    checks = {"trades>=60": res["trades"] >= 60, "pf>=1.20": res["pf"] >= 1.20, "beats_random_p95": res["pf"] > res["rand_p95"],
              "wo_best3>0": res["wo_best3"] > 0, "both_halves>0": res["net_half1"] > 0 and res["net_half2"] > 0}
    res["checks"] = checks
    res["pass"] = all(checks.values())
    return res
