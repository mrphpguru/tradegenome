"""Step 1: gold grid + controls + pass bar (PREREGISTRATION.md §3–5). Writes results/gold_grid.json and prints a table.
Step 2 (`run.py replicate`): finalist on silver development, MCX gold; `run.py replicate --unseal`: + silver sealed."""
from __future__ import annotations

import json
import statistics as st
import sys
from dataclasses import asdict
from itertools import product
from pathlib import Path

import engine as E
import load as L

OUT = Path(__file__).resolve().parent.parent / "results"
JULY = 1782844200000  # 1 Jul 2026 00:00 IST
DAY = 86_400_000

GRID = (
    [("A", (x, s, h)) for x, s, h in product((0.25, 0.5, 1.0), (1.5, 3.0), (15, 30, 60))]
    + [("B", (n, sm, h)) for n, sm, h in product((5, 15), ("range", "atr"), (60, 240))]
    + [("C", (k, t, m)) for k, t, m in product((3, 6), ((6, 30), (12, 30)), ("fade", "with"))]
)
AXES = {"A": ((0.25, 0.5, 1.0), (1.5, 3.0), (15, 30, 60)), "B": ((5, 15), ("range", "atr"), (60, 240)),
        "C": ((3, 6), ((6, 30), (12, 30)), ("fade", "with"))}


def name(fam, p):
    if fam == "A":
        return f"A bracket ±{p[0]}A stop {p[1]}A out {p[2]}m"
    if fam == "B":
        return f"B first-{p[0]}m break stop {p[1]} out {p[2]}m"
    return f"C next {p[1][0]:02d}:{p[1][1]:02d} {p[2]} if move≥{p[0]}A"


def one(b, t0, typ, fam, p, cost, conservative=True):
    A = E.atr15(b, t0)
    if not A:
        return None
    f = {"A": E.fam_a, "B": E.fam_b, "C": E.fam_c}[fam]
    return f(b, t0, typ, A, *p, cost, conservative)


def run_set(b, evs, fam, p, slip_of, conservative=True):
    out = []
    for t0, typ in evs:
        pref = E.last_close(b, t0 - E.MIN)
        if pref is None:
            continue
        tr = one(b, t0, typ, fam, p, E.Cost(slip_of(t0, pref)), conservative)
        if tr:
            out.append(tr)
    return out


def control_events(b, evs):
    every = L.all_event_ms()
    out = []
    for t0, typ in evs:
        for d in (-3, -2, -1, 1, 2, 3):
            t = t0 + d * DAY
            if t in b and all(abs(t - e) > 6 * 3_600_000 for e in every):
                out.append((t, typ))
    return out


def stats(trs):
    r = [t.r for t in trs]
    if not r:
        return {"n": 0}
    return {"n": len(r), "won": sum(1 for x in r if x > 0), "total_r": round(sum(r), 2), "mean_r": round(st.mean(r), 3),
            "total_usd": round(sum(t.pnl for t in trs), 1),
            "h1": round(sum(t.r for t in trs if t.event_ms < JULY), 2),
            "h2": round(sum(t.r for t in trs if t.event_ms >= JULY), 2),
            "wo_best3": round(sum(sorted(r)[:-3]), 2)}


def gold_slip(base):
    return lambda t0, p: base


def scaled_slip(base, ref=3800.0):
    return lambda t0, p: base * p / ref


def main():
    b = L.bars("xau")
    evs = [e for e in L.events("xau") if e[1] in L.TRADE_SET]
    other = [e for e in L.events("xau") if e[1] not in L.TRADE_SET]
    ctrl = control_events(b, evs)
    rows = {}
    for fam, p in GRID:
        main_ = run_set(b, evs, fam, p, gold_slip(3.0))
        s = stats(main_)
        s["name"] = name(fam, p)
        s["fam"], s["p"] = fam, list(p) if fam != "C" else [p[0], list(p[1]), p[2]]
        s["control_mean_r"] = stats(run_set(b, ctrl, fam, p, gold_slip(3.0))).get("mean_r")
        s["control_n"] = stats(run_set(b, ctrl, fam, p, gold_slip(3.0))).get("n")
        s["slip1_mean_r"] = stats(run_set(b, evs, fam, p, gold_slip(1.0))).get("mean_r")
        s["slip6_mean_r"] = stats(run_set(b, evs, fam, p, gold_slip(6.0))).get("mean_r")
        s["neutral_mean_r"] = stats(run_set(b, evs, fam, p, gold_slip(3.0), conservative=False)).get("mean_r")
        s["report_only"] = stats(run_set(b, other, fam, p, gold_slip(3.0)))
        by = {}
        for t in main_:
            typ = dict(evs)[t.event_ms]
            by.setdefault(typ, []).append(t.r)
        s["by_type"] = {k: [len(v), round(sum(v), 2)] for k, v in by.items()}
        rows[(fam, p)] = s
    for (fam, p), s in rows.items():
        nb = []
        for i, axis in enumerate(AXES[fam]):
            j = axis.index(p[i])
            for jj in (j - 1, j + 1):
                if 0 <= jj < len(axis):
                    q = list(p)
                    q[i] = axis[jj]
                    nb.append(rows[(fam, tuple(q))].get("mean_r") or 0)
        s["neighbour_pos"] = sum(1 for x in nb if x > 0)
        c = s.get("control_mean_r") or 0
        s["checks"] = {
            "n>=20": s["n"] >= 20,
            "mean>=0.20R": (s.get("mean_r") or -9) >= 0.20,
            "beats control by 0.20R": (s.get("mean_r") or -9) - c >= 0.20,
            "both halves >0": s.get("h1", -1) > 0 and s.get("h2", -1) > 0,
            "without best 3 >0": s.get("wo_best3", -1) > 0,
            "a neighbour >0": s["neighbour_pos"] >= 1,
            "$6 slippage >0": (s.get("slip6_mean_r") or -9) > 0,
        }
        s["pass"] = all(s["checks"].values())
    order = {"A": 0, "B": 1, "C": 2}
    passers = sorted((s for s in rows.values() if s["pass"]), key=lambda s: (-s["total_r"], order[s["fam"]]))
    OUT.mkdir(exist_ok=True)
    (OUT / "gold_grid.json").write_text(json.dumps({"events": len(evs), "control_events": len(ctrl),
                                                    "rows": list(rows.values()),
                                                    "finalist": passers[0]["name"] if passers else None},
                                                   indent=1, default=str))
    print(f"gold events {len(evs)}, control events {len(ctrl)}")
    print(f"{'variant':44}{'n':>4}{'won':>4}{'totR':>7}{'meanR':>7}{'ctrl':>7}{'H1':>7}{'H2':>7}{'-b3':>7}{'s1':>7}{'s6':>7}{'neut':>7} nb pass")
    for s in rows.values():
        if not s["n"]:
            print(f"{s['name']:44}   0")
            continue
        print(f"{s['name']:44}{s['n']:>4}{s['won']:>4}{s['total_r']:>7.1f}{s['mean_r']:>7.2f}{(s['control_mean_r'] or 0):>7.2f}"
              f"{s['h1']:>7.1f}{s['h2']:>7.1f}{s['wo_best3']:>7.1f}{(s['slip1_mean_r'] or 0):>7.2f}{(s['slip6_mean_r'] or 0):>7.2f}"
              f"{(s['neutral_mean_r'] or 0):>7.2f} {s['neighbour_pos']:>2} {'PASS' if s['pass'] else ''}")
    print("finalist:", passers[0]["name"] if passers else None)
    if passers:
        fam, p = passers[0]["fam"], passers[0]["p"]
        p = tuple(p) if fam != "C" else (p[0], tuple(p[1]), p[2])
        runs = L.bias_runs("xau")
        trs = run_set(b, evs, fam, p, gold_slip(3.0))
        for t in trs:
            t.bias = E.bias_at(runs, t.entry_ms)
        (OUT / "gold_finalist_trades.json").write_text(json.dumps([asdict(t) | {"type": dict(evs)[t.event_ms]} for t in trs],
                                                                  indent=1))


def replicate():
    g = json.loads((OUT / "gold_grid.json").read_text())
    fin = next(s for s in g["rows"] if s["name"] == g["finalist"])
    fam, p = fin["fam"], fin["p"]
    p = tuple(p) if fam != "C" else (p[0], tuple(p[1]), p[2])
    res = {"finalist": fin["name"]}
    xs = L.bars("xag")
    sev = [e for e in L.events("xag") if e[1] in L.TRADE_SET]
    dev = [e for e in sev if e[0] < L.SILVER_SEALED_MS]
    res["silver_dev"] = stats(run_set(xs, dev, fam, p, scaled_slip(3.0)))
    res["silver_dev_control"] = stats(run_set(xs, control_events(xs, dev), fam, p, scaled_slip(3.0)))
    if "--unseal" in sys.argv:
        sealed = [e for e in sev if e[0] >= L.SILVER_SEALED_MS]
        res["silver_sealed"] = stats(run_set(xs, sealed, fam, p, scaled_slip(3.0)))
        res["silver_sealed_trades"] = [asdict(t) for t in run_set(xs, sealed, fam, p, scaled_slip(3.0))]
    mb = L.mcx_gold()
    xb = L.bars("xau")
    mev = [e for e in L.events("xau") if e[1] in ("us_cpi", "us_jobs") and e[0] - E.MIN in mb]
    ratio = lambda t0, p_: 3.0 * p_ / (E.last_close(xb, t0 - E.MIN) or 3800)  # noqa: E731  $3 in MCX rupees
    res["mcx_gold"] = stats(run_set(mb, mev, fam, p, ratio))
    res["mcx_gold_trades"] = [asdict(t) for t in run_set(mb, mev, fam, p, ratio)]
    tag = "replication_sealed" if "--unseal" in sys.argv else "replication_dev"
    (OUT / f"{tag}.json").write_text(json.dumps(res, indent=1, default=str))
    print(json.dumps({k: v for k, v in res.items() if not k.endswith("trades")}, indent=1))


if __name__ == "__main__":
    replicate() if "replicate" in sys.argv else main()
