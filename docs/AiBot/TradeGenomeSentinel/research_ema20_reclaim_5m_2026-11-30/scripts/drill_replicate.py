"""DRILL_PLAN §1: v0.3 frozen rule on gold, silver, natgas, btc, eth (development only) vs v0.2. Pre-registered."""
import json
import numpy as np
import metrics
from engine import Market, Params
from simcore import sim


def pf(v):
    g, l = v[v > 0].sum(), -v[v < 0].sum()
    return float(g / l) if l > 0 else 9.99


class Mk:
    def __init__(self, mk):
        self.M = M = Market(mk, 5)
        m, c = M.m, M.cd
        self.m = m
        self.last5 = np.zeros(len(m.t), bool); self.last5[c.m1 - 1] = True
        self.lo5 = np.zeros(len(m.t)); self.hi5 = np.zeros(len(m.t))
        self.lo5[c.m1 - 1] = c.l; self.hi5[c.m1 - 1] = c.h
        self.sts = [s for s in M.setups(Params(trend="ema50")) if m.dev[0] <= s.t_entry < m.dev[1]]
        self.risk = np.array([(s.entry - s.stop) * s.side for s in self.sts])
        atr = np.array([M.atr[s.c0] for s in self.sts])
        self.prior = np.array([s.side * (c.c[s.c0] - c.c[max(s.c0 - 24, 0)]) for s in self.sts]) / atr

    def one(self, k, side, tg, slip=None):
        s, m = self.sts[k], self.m
        return sim(m.o, m.h, m.l, m.c, self.last5, self.lo5, self.hi5, s.emin, len(m.t), side, s.entry, self.risk[k],
                   m.tick, m.fee_rate, m.slip if slip is None else slip, float(tg), 0., 0, 0., 0., 0., 0)

    def run(self, prior_min, tg):
        busy, rows = -1, []
        for k, s in enumerate(self.sts):
            if self.prior[k] < prior_min or s.emin <= busy or self.risk[k] <= 0:
                continue
            net, gross, xm, _ = self.one(k, s.side, tg)
            rows.append((k, net, gross)); busy = xm
        if not rows:
            return {"trades": 0}
        net = np.array([r[1] for r in rows]); g = np.array([r[2] for r in rows])
        opp = np.array([self.one(r[0], -self.sts[r[0]].side, tg)[0] for r in rows])
        rng = np.random.default_rng(20261130)
        pfs = np.array([pf(np.where(rng.random(len(net)) < .5, net, opp)) for _ in range(metrics.SEEDS)])
        eq = np.cumsum(net)
        return {"trades": len(net), "win_pct": round(100 * (net > 0).mean(), 1), "pf": round(pf(net), 3), "pf_gross": round(pf(g), 3),
                "net": round(float(net.sum()), 3), "max_dd": round(float((eq - np.maximum.accumulate(np.r_[0, eq])[1:]).min()), 3),
                "wo_best3": round(float(np.sort(net)[:-3].sum()), 3), "random_p95": round(float(np.percentile(pfs, 95)), 3),
                "random_share_ge": round(float((pfs >= pf(net)).mean()), 3)}


if __name__ == "__main__":
    out = {}
    for mk in ["gold", "silver", "natgas", "btc", "eth"]:
        X = Mk(mk)
        out[mk] = {"v0.2 (2R)": X.run(-99, 2), "v0.3 (prior>=0.75, 4R)": X.run(0.75, 4),
                   "prior>=0.5, 4R": X.run(0.5, 4), "prior>=1.0, 4R": X.run(1.0, 4),
                   "prior>=0.75, 3R": X.run(0.75, 3), "prior>=0.75, 5R": X.run(0.75, 5), "no prior, 4R": X.run(-99, 4),
                   "prior>=0.75, 2R": X.run(0.75, 2)}
        for k, v in out[mk].items():
            print(f"{mk:7} {k:24} n={v['trades']:4} win={v.get('win_pct')} PF={v.get('pf')} gPF={v.get('pf_gross')} net={v.get('net')} "
                  f"dd={v.get('max_dd')} woB3={v.get('wo_best3')} r95={v.get('random_p95')} share={v.get('random_share_ge')}", flush=True)
    a = sum(out[m]["v0.3 (prior>=0.75, 4R)"]["pf"] > out[m]["v0.2 (2R)"]["pf"] for m in out)
    b = sum(out[m]["v0.3 (prior>=0.75, 4R)"]["pf"] >= 1.10 for m in out)
    out["_verdict"] = {"v0.3_better_than_v0.2": f"{a}/5 (need 4)", "v0.3_pf>=1.10": f"{b}/5 (need 3)", "pass": a >= 4 and b >= 3}
    print(out["_verdict"])
    metrics.dump("drill_replicate.json", out)
