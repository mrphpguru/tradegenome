"""NIFTY edge scan (PREREGISTRATION.md): 72 fixed cells, direction and shortlist from discovery only, one read of
confirmation for the shortlist. Input: the NIFTY 1M export (/tmp/smc-cache/nifty_dev.npz, see research_smc_ob_ote)."""
from __future__ import annotations

import json
import math
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

import numpy as np

IST = 19_800_000
DAY = 86_400_000
SPLIT = date(2024, 2, 6)  # confirmation starts (first half of the full days = discovery)
SLIP, FEE = 0.60, 0.00006
OUT = Path(__file__).resolve().parents[1] / "results"


def hm(s: str) -> int:
    h, m = s.split(":")
    return int(h) * 60 + int(m)


class Day:
    def __init__(self, d, mod, o, h, l, c):
        self.d, self.mod, self.o, self.h, self.l, self.c = d, mod, o, h, l, c

    def open_at(self, t):  # open of the first minute at or after t
        i = np.searchsorted(self.mod, hm(t))
        return self.o[i] if i < len(self.mod) else None

    def close_before(self, t):  # close of the last minute before t
        i = np.searchsorted(self.mod, hm(t)) - 1
        return self.c[i] if i >= 0 else None

    @property
    def open(self):
        return self.o[0]

    @property
    def close(self):
        return self.c[-1]


def load_days():
    z = np.load("/tmp/smc-cache/nifty_dev.npz")
    t = z["t"]
    d = (t + IST) // DAY
    mod = ((t + IST) % DAY) // 60_000
    out = []
    for k in np.unique(d):
        s = d == k
        if s.sum() < 300:
            continue
        out.append(Day(date(1970, 1, 1) + timedelta(days=int(k)), mod[s], z["o"][s], z["h"][s], z["l"][s], z["c"][s]))
    return out, str(z["sha"])


def cost(px):
    return (2 * SLIP + 2 * FEE * px) / px


def ret(entry, exit_):
    """Gross long return and the cost share, or None."""
    if entry is None or exit_ is None:
        return None
    return exit_ / entry - 1, cost(entry)


def expiries(days):
    tds = [x.d for x in days]
    tset = set(tds)
    exp = set()
    start, end = tds[0], tds[-1]
    wk = start - timedelta(days=start.weekday())
    while wk <= end:
        target = wk + timedelta(days=3 if wk + timedelta(days=3) < date(2025, 9, 1) else 1)
        dd = target
        while dd >= wk and dd not in tset:
            dd -= timedelta(days=1)
        if dd >= wk and dd in tset:
            exp.add(dd)
        wk += timedelta(days=7)
    return exp


def or_trade(x: Day, mins: int):
    """The first opening-range break (follow), exit at the other side or 15:25. Returns (gross long-equivalent, cost, width)."""
    end = hm("09:15") + mins
    pre = x.mod < end
    if pre.sum() < mins // 2:
        return None
    hi, lo = x.h[pre].max(), x.l[pre].min()
    width = (hi - lo) / x.o[0]
    stop_t = hm("15:25")
    for i in np.flatnonzero((x.mod >= end) & (x.mod < stop_t)):
        up, dn = x.h[i] > hi, x.l[i] < lo
        if up and dn:
            return None
        if up or dn:
            s = 1 if up else -1
            e = max(hi, x.o[i]) if up else min(lo, x.o[i])
            stop = lo if up else hi
            for j in range(i, len(x.mod)):
                if x.mod[j] >= stop_t:
                    return s * (x.c[j - 1] / e - 1), cost(e), width
                if (x.l[j] <= stop) if s == 1 else (x.h[j] >= stop):
                    px = stop if j == i else (min(stop, x.o[j]) if s == 1 else max(stop, x.o[j]))
                    return s * (px / e - 1), cost(e), width
            return s * (x.c[-1] / e - 1), cost(e), width
    return None


def build(days):
    """cells: name -> {family, conditional, baseline, rows: [(day, gross_long, cost)]}."""
    cells = {}

    def add(name, fam, d, r, base=None):
        c = cells.setdefault(name, {"family": fam, "baseline": base, "rows": []})
        if r is not None:
            c["rows"].append((d, r[0], r[1]))

    exp = expiries(days)
    closes = np.array([x.close for x in days])
    gap_bins = [(-9, -0.01, "gap≤−1%"), (-0.01, -0.005, "gap −1…−0.5%"), (-0.005, -0.002, "gap −0.5…−0.2%"),
                (0.002, 0.005, "gap +0.2…+0.5%"), (0.005, 0.01, "gap +0.5…+1%"), (0.01, 9, "gap≥+1%")]
    big_bins = [(-9, -0.015, "prev ≤−1.5%"), (-0.015, -0.008, "prev −1.5…−0.8%"), (0.008, 0.015, "prev +0.8…+1.5%"), (0.015, 9, "prev ≥+1.5%")]
    slots = [("09:15", "09:45")] + [(f"{h:02d}:{m:02d}", f"{(h + (m + 30) // 60):02d}:{(m + 30) % 60:02d}") for h, m in
                                    [(9, 45), (10, 15), (10, 45), (11, 15), (11, 45), (12, 15), (12, 45), (13, 15), (13, 45), (14, 15), (14, 45)]] + [("15:15", "15:30")]
    wd = ["Mon", "Tue", "Wed", "Thu", "Fri"]
    widths = {15: [], 30: []}
    for k, x in enumerate(days):
        d = x.d
        pc = days[k - 1].close if k > 0 else None
        win = {"09:20→11:00": ret(x.open_at("09:20"), x.close_before("11:00")), "09:20→15:25": ret(x.open_at("09:20"), x.close_before("15:25")),
               "11:00→15:25": ret(x.open_at("11:00"), x.close_before("15:25"))}
        for w, r in win.items():
            add(f"ALL {w}", "base", d, r)
        oc = ret(x.open, x.close)
        on = ret(pc, x.open) if pc else None
        add("ALL open→close", "F6", d, oc)
        add("ALL prev close→open", "F6", d, on)
        if pc:
            g = x.open / pc - 1
            for lo, hi, nm in gap_bins:
                if lo < g <= hi if hi < 0 else lo <= g < hi:
                    for w, r in win.items():
                        add(f"F1 {nm} {w}", "F1", d, r, f"ALL {w}")
        for a, b in slots:
            add(f"F2 {a}→{b}", "F2", d, ret(x.open_at(a), x.close_before(b)))
        f30 = ret(x.open, x.close_before("09:45"))
        last = ret(x.open_at("15:00"), x.close_before("15:30"))
        add("ALL 15:00→15:30", "base", d, last)
        if f30:
            add(f"F2b first30 {'up' if f30[0] > 0 else 'down'} → 15:00→15:30", "F2b", d, last, "ALL 15:00→15:30")
        m14 = ret(x.open, x.close_before("14:00"))
        late = ret(x.open_at("14:00"), x.close_before("15:25"))
        add("ALL 14:00→15:25", "base", d, late)
        if m14:
            add(f"F2b to14:00 {'up' if m14[0] > 0 else 'down'} → 14:00→15:25", "F2b", d, late, "ALL 14:00→15:25")
        if d.weekday() < 5:  # Mon-Fri cells only (special Saturday sessions have none)
            add(f"F3 {wd[d.weekday()]} open→close", "F3", d, oc, "ALL open→close")
        if on and d.weekday() < 5:
            add(f"F3 {wd[d.weekday()]} prev close→open", "F3", d, on, "ALL prev close→open")
        if d in exp:
            add("F3b expiry open→close", "F3b", d, oc, "ALL open→close")
            add("F3b expiry 14:00→15:25", "F3b", d, late, "ALL 14:00→15:25")
        if k > 0 and days[k - 1].d in exp:
            add("F3b day after expiry open→close", "F3b", d, oc, "ALL open→close")
        cc = ret(pc, x.close) if pc else None
        add("ALL prev close→close", "base", d, cc)
        if k > 1:
            pr = days[k - 1].close / days[k - 2].close - 1
            for lo, hi, nm in big_bins:
                if lo < pr <= hi if hi < 0 else lo <= pr < hi:
                    add(f"F4 {nm} → open→close", "F4", d, oc, "ALL open→close")
                    add(f"F4 {nm} → prev close→close", "F4", d, cc, "ALL prev close→close")
        for mins in (15, 30):
            t = or_trade(x, mins)
            hist = widths[mins]
            if t:
                add(f"F5 OR{mins} all", "F5", d, t[:2])
                if len(hist) >= 60:
                    med = float(np.median(hist[-60:]))
                    add(f"F5 OR{mins} {'narrow' if t[2] < med else 'wide'}", "F5", d, t[:2])
            pre = x.mod < hm("09:15") + mins
            if pre.any():
                hist.append((x.h[pre].max() - x.l[pre].min()) / x.o[0])
        if k >= 1:
            for n in (50, 200):
                if k >= n:
                    sma = closes[k - n:k].mean()
                    st = "above" if closes[k - 1] > sma else "below"
                    add(f"F7 SMA{n} {st} → open→close", "F7", d, oc, "ALL open→close")
                    add(f"F7 SMA{n} {st} → prev close→open", "F7", d, on, "ALL prev close→open")
    return cells


def stats(g, c, s):
    """g gross long returns, c cost shares, s direction. Net in the cell's direction."""
    net = s * g - c
    n = len(net)
    if n < 2:
        return {"n": n}
    sd = net.std(ddof=1)
    w, lo = net[net > 0].sum(), -net[net < 0].sum()
    return {"n": n, "gross_bps": round(1e4 * float((s * g).mean()), 2), "net_bps": round(1e4 * float(net.mean()), 2),
            "t": round(float(net.mean() / (sd / math.sqrt(n))) if sd > 0 else 0.0, 2), "hit": round(100 * float((net > 0).mean()), 1),
            "pf": round(float(w / lo), 3) if lo > 0 else None}


def welch(a, b):
    va, vb = a.var(ddof=1) / len(a), b.var(ddof=1) / len(b)
    return float((a.mean() - b.mean()) / math.sqrt(va + vb)) if va + vb > 0 else 0.0


def main():
    days, sha = load_days()
    cells = build(days)
    disc = lambda rows: [r for r in rows if r[0] < SPLIT]  # noqa: E731
    conf = lambda rows: [r for r in rows if r[0] >= SPLIT]  # noqa: E731
    table, short = [], []
    for name, c in cells.items():
        if c["family"] == "base":
            continue
        rows = disc(c["rows"])
        if len(rows) < 2:
            continue
        g = np.array([r[1] for r in rows])
        co = np.array([r[2] for r in rows])
        s = 1 if g.mean() >= 0 else -1
        st = stats(g, co, s)
        st.update(name=name, family=c["family"], side="long" if s == 1 else "short")
        ok = st["n"] >= 60 and st["net_bps"] > 0 and st["t"] >= 3.0
        if c["baseline"]:
            b = np.array([r[1] for r in disc(cells[c["baseline"]]["rows"])])
            st["vs_all_t"] = round(welch(s * g, s * b), 2)
            ok = ok and st["vs_all_t"] >= 2.0
        st["shortlisted"] = ok
        table.append(st)
        if ok:
            short.append((name, s))
    table.sort(key=lambda x: -x.get("t", 0))
    confirmed = []
    for name, s in short:  # the one read of confirmation
        rows = conf(cells[name]["rows"])
        g = np.array([r[1] for r in rows])
        co = np.array([r[2] for r in rows])
        st = stats(g, co, s)
        net = s * g - co
        st["net_wo_best3_bps_total"] = round(1e4 * float(np.sort(net)[:-3].sum()), 1) if len(net) > 3 else None
        parts = np.array_split(net, 3)
        st["thirds_bps_total"] = [round(1e4 * float(p.sum()), 1) for p in parts]
        st["net_bps_2x_cost"] = round(1e4 * float((s * g - 2 * co).mean()), 2)
        st["confirmed"] = bool(st["n"] >= 40 and st["net_bps"] > 0 and st["t"] >= 2.0 and (st["net_wo_best3_bps_total"] or 0) > 0
                               and sum(1 for p in st["thirds_bps_total"] if p > 0) >= 2 and st["net_bps_2x_cost"] > 0)
        confirmed.append({"name": name, "side": "long" if s == 1 else "short", **st})
    OUT.mkdir(exist_ok=True)
    res = {"data_sha": sha, "days": len(days), "discovery_days": sum(1 for x in days if x.d < SPLIT),
           "confirmation_days": sum(1 for x in days if x.d >= SPLIT), "cells": len(table), "discovery": table, "confirmation": confirmed,
           "written": datetime.now(timezone.utc).isoformat(timespec="seconds")}
    (OUT / "scan.json").write_text(json.dumps(res, indent=1, ensure_ascii=False))
    print(f"days {res['days']} (discovery {res['discovery_days']}, confirmation {res['confirmation_days']}), cells {len(table)}")
    print("\nTop 20 cells in discovery by t (net, cell's own direction):")
    for x in table[:20]:
        print(f"  {'★' if x['shortlisted'] else ' '} {x['name']:42} {x['side']:5} n {x['n']:4} net {x.get('net_bps'):7} bps t {x.get('t'):5} hit {x.get('hit')} vsAll {x.get('vs_all_t', '-')}")
    print(f"\nShortlisted: {len(short)}")
    for x in confirmed:
        print(f"  {'✔' if x['confirmed'] else '✘'} {x['name']} {x['side']}: n {x['n']} net {x.get('net_bps')} bps t {x.get('t')} hit {x.get('hit')} thirds {x['thirds_bps_total']} wo-best3 {x['net_wo_best3_bps_total']} 2x {x['net_bps_2x_cost']}")


if __name__ == "__main__":
    main()
