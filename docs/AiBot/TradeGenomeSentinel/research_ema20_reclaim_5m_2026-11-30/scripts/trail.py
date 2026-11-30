"""TRAIL_PLAN.md: crude v0.2 entries on all data to 29 Nov, eight exit styles, by period (EXPLORATORY)."""
from __future__ import annotations

import glob
import json
import pickle
from datetime import UTC, datetime
from zoneinfo import ZoneInfo

import numpy as np

import load
import metrics
from engine import Market, Params

IST = ZoneInfo("Asia/Kolkata")
LIVE_DIR = load.LIVE / "storage/bot-sentinel/instruments/cl/live/1m"
END = int(datetime(2026, 11, 30, tzinfo=IST).timestamp() * 1000)  # end of yesterday (IST)
_orig = load.minutes


def minutes_full(market: str) -> load.Minutes:
    """The cache plus the live recorder's settled minutes (live wins an overlap), market hours only, to END."""
    base = _orig(market)
    assert market == "crude"
    pk = load.CACHE / "crude_full_to_20261130.pkl"
    if pk.exists():
        t, o, h, l, c = pickle.loads(pk.read_bytes())
    else:
        rows = {int(t): (o, h, l, c) for t, o, h, l, c in zip(base.t, base.o, base.h, base.l, base.c)}
        for f in sorted(glob.glob(str(LIVE_DIR / "*.jsonl"))):
            for line in open(f):
                r = json.loads(line)
                tt = int(r["t"])
                if tt >= END or load._cme.closed(datetime.fromtimestamp(tt / 1000, UTC)) is not None:
                    continue
                rows[tt] = (float(r["o"]), float(r["h"]), float(r["l"]), float(r["c"]))
        ks = sorted(rows)
        t = np.array(ks, dtype=np.int64)
        o, h, l, c = (np.array([rows[k][i] for k in ks]) for i in range(4))
        pk.write_bytes(pickle.dumps((t, o, h, l, c)))
    return load.Minutes("crude", t, o, h, l, c, base.sha256 + "+live", base.fee_rate, base.slip, base.tick, base.dev)


load.minutes = minutes_full

STYLES = ["T0", "B2", "B", "C5", "C15", "D", "E", "T3"]
SEALED_FROM = int(datetime(2026, 8, 1, tzinfo=IST).timestamp() * 1000)
FORWARD_FROM = int(datetime(2026, 11, 3, 10, 39, tzinfo=UTC).timestamp() * 1000)


class Trailer:
    def __init__(self):
        self.M = Market("crude", 5)
        m = self.M.m
        self.c5 = self.M.cd
        self.c15 = load.candles(m, 15)
        self.last5 = np.zeros(len(m.t), bool)
        self.last5[self.c5.m1 - 1] = True
        self.i5 = np.repeat(np.arange(len(self.c5.t)), self.c5.m1 - self.c5.m0)
        self.last15 = np.zeros(len(m.t), bool)
        self.last15[self.c15.m1 - 1] = True
        self.i15 = np.repeat(np.arange(len(self.c15.t)), self.c15.m1 - self.c15.m0)
        self.e20 = self.M.ema(20)

    def walk(self, st, style: str, side: int | None = None, risk: float | None = None):
        m, M = self.M.m, self.M
        s = st.side if side is None else side
        e = st.entry
        risk = (e - st.stop) * st.side if risk is None else risk
        if risk <= 0:
            return None
        sl = e - s * risk
        k_tgt = {"T0": 2, "B2": 2, "T3": 3}.get(style)
        tgt = e + s * k_tgt * risk if k_tgt else None
        best = e
        armed = False  # reached +1R
        for mm in range(st.emin, len(m.t)):
            o, h, l, c = m.o[mm], m.h[mm], m.l[mm], m.c[mm]
            if (l <= sl) if s == 1 else (h >= sl):
                px = sl if mm == st.emin else (min(sl, o) if s == 1 else max(sl, o))
                return self._t(st, s, e, px, mm, "stop", risk)
            if tgt is not None:
                hit = ((c >= tgt) if s == 1 else (c <= tgt)) if mm == st.emin else ((h >= tgt) if s == 1 else (l <= tgt))
                if hit:
                    return self._t(st, s, e, tgt, mm, "target", risk)
            best = max(best, h) if s == 1 else min(best, l)
            gain = (best - e) * s
            armed = armed or gain >= risk
            new = None
            if style in ("B", "B2") and gain >= risk:
                new = e + s * (int(gain // risk) - 1) * risk
            elif style == "D":
                new = best - s * risk
            elif style == "C5" and armed and self.last5[mm]:
                ci = self.i5[mm]
                new = self.c5.l[ci] - m.tick if s == 1 else self.c5.h[ci] + m.tick
                new = max(new, e) if s == 1 else min(new, e)
            elif style == "C15" and armed and self.last15[mm]:
                ci = self.i15[mm]
                new = self.c15.l[ci] - 0.05 if s == 1 else self.c15.h[ci] + 0.05
                new = max(new, e) if s == 1 else min(new, e)
            elif style == "E" and armed:
                new = e
                if self.last5[mm] and (c - self.e20[self.i5[mm]]) * s < 0:
                    return self._t(st, s, e, c, mm, "ema", risk)
            if new is not None and ((new < c) if s == 1 else (new > c)):
                sl = max(sl, new) if s == 1 else min(sl, new)
        return self._t(st, s, e, m.c[-1], len(m.t) - 1, "end", risk)

    def _t(self, st, s, e, x, mm, reason, risk):
        gross = (x - e) * s
        net = gross - (self.M.m.fee_rate * (e + x) + 2 * self.M.m.slip)
        return {"st": st, "side": s, "exit": float(x), "xmin": int(mm), "reason": reason, "risk": float(risk),
                "gross": float(gross), "net": float(net), "mins": int(mm - st.emin + 1)}

    def run(self, style: str, lo: int, hi: int):
        busy, out = -1, []
        for st in self.setups:
            if not (lo <= st.t_entry < hi) or st.emin <= busy:
                continue
            tr = self.walk(st, style)
            if tr:
                out.append(tr)
                busy = tr["xmin"]
        return out


def summary(trs):
    if not trs:
        return {"trades": 0}
    net = np.array([t["net"] for t in trs]); g = np.array([t["gross"] for t in trs])
    eq = np.cumsum(net)
    dd = float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min())
    w = net > 0
    return {"trades": len(trs), "win_pct": round(100 * w.mean(), 1), "pf": round(metrics.pf(net), 3),
            "pf_gross": round(metrics.pf(g), 3), "net_pts": round(float(net.sum()), 3), "max_dd": round(dd, 3),
            "avg_win": round(float(net[w].mean()), 3) if w.any() else 0, "avg_loss": round(float(net[~w].mean()), 3) if (~w).any() else 0,
            "median_min": float(np.median([t["mins"] for t in trs])),
            "best_win": round(float(net.max()), 3),
            "net_wo_best3": round(float(np.sort(net)[:-3].sum()), 3) if len(net) > 3 else 0.0}


def random_pf(T: Trailer, trs, style):
    same = np.array([t["net"] for t in trs])
    opp = np.array([(lambda x: np.nan if x is None else x["net"])(T.walk(t["st"], style, side=-t["side"], risk=t["risk"]))
                    for t in trs])
    rng = np.random.default_rng(20261130)
    pfs = []
    for _ in range(metrics.SEEDS):
        v = np.where(rng.random(len(trs)) < 0.5, same, opp)
        pfs.append(metrics.pf(v[~np.isnan(v)]))
    pfs = np.array(pfs)
    return {"p95_pf": round(float(np.percentile(pfs, 95)), 3), "median_pf": round(float(np.median(pfs)), 3),
            "share_ge_real": round(float((pfs >= metrics.pf(same)).mean()), 3)}


if __name__ == "__main__":
    T = Trailer()
    T.setups = T.M.setups(Params(trend="ema50"))
    m = T.M.m
    periods = {"development": (m.dev[0], SEALED_FROM), "sealed": (SEALED_FROM, FORWARD_FROM),
               "forward 3-29 Nov": (FORWARD_FROM, END), "all": (m.dev[0], END)}
    out = {"data": {"first": str(datetime.fromtimestamp(m.t[0] / 1000, UTC)), "last": str(datetime.fromtimestamp(m.t[-1] / 1000, UTC)),
                    "minutes": len(m.t)}, "styles": {}}
    keep = {}
    for sty in STYLES:
        out["styles"][sty] = {}
        for pn, (lo, hi) in periods.items():
            trs = T.run(sty, lo, hi)
            out["styles"][sty][pn] = summary(trs)
            if pn == "all":
                keep[sty] = trs
                months = {}
                for t in trs:
                    k = datetime.fromtimestamp(t["st"].t_entry / 1000, IST).strftime("%Y-%m")
                    months[k] = round(months.get(k, 0) + t["net"], 3)
                out["styles"][sty]["months"] = months
                out["styles"][sty]["exits"] = {r: sum(1 for t in trs if t["reason"] == r) for r in {t["reason"] for t in trs}}
    for sty in STYLES:
        out["styles"][sty]["random_all"] = random_pf(T, keep[sty], sty)
    metrics.dump("trail_all_to_20261129.json", out)
    print(out["data"])
    for pn in periods:
        print(f"\n== {pn}")
        for sty in STYLES:
            r = out["styles"][sty][pn]
            print(f"  {sty:4} n={r['trades']:4} win={r.get('win_pct')} PF={r.get('pf')} gPF={r.get('pf_gross')} net={r.get('net_pts')} "
                  f"dd={r.get('max_dd')} avgW={r.get('avg_win')} avgL={r.get('avg_loss')} hold={r.get('median_min')}m woB3={r.get('net_wo_best3')}")
    print("\n== random control on all data (same entries, coin-flip side, same risk)")
    for sty in STYLES:
        print(" ", sty, out["styles"][sty]["random_all"], "| exits", out["styles"][sty]["exits"])
    print("\n== months (all data, net pts)")
    for sty in STYLES:
        print(" ", sty, out["styles"][sty]["months"])
