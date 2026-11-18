"""EMA5 snap-back 0.5 · "opposite setup while a trade is open" deep study (REPORT_FLIP_2026-11-01.md §8) — gold,
development period only.

Owner 2026-11-01: "if buy flip clear lose, analyse all the way: buy flip, or not wait, close the trade, save money, or
your idea — think deep with data in all possible ways".

Part A · events (path-free). From the skip baseline (one trade at a time), every taken trade during which a setup on
the other side became ready (the first one). Per event: the open trade's points at that moment, minutes open, what
the open trade did when held, what closing it at the new entry open gives, and what the new trade did on its own.
Grouped by direction and by condition (open points, return candle share, confirm margin, gap candles, minutes open,
session, half of the period). "save" = close-at-event − held (points after fees; > 0: closing was better).

Part B · policies (full simulation, knock-on effects included). The action on an opposite setup is chosen separately
for an open buy and an open sell, from: ignore · exit · exit_if_losing · flip · flip_if_losing (5 × 5 = 25), for
minimum gap 0 / 1 × exits 10/10, 10/7. Each run is also split into the two halves of the development period
(19 Feb – 22 Apr / 22 Apr – 24 Jun) to see whether a gain holds in both. 100 runs on one data set: the best row is
partly luck (selection bias); only a rule that wins in every setting and both halves counts as a lead.

    python -I ema5_snapback_05_conflict.py
    python -I ema5_snapback_05_conflict.py tighten   (Part C only)
Part C · tighten (added after Parts A/B): on an opposite setup the open trade stays, its stop moves to k = 2 / 3 / 5
points beyond the new entry open (only if tighter); for an open buy, an open sell, or both.
Writes ../results_0_5/conflict_events.csv, conflict_policies.csv (conflict_tighten.csv for Part C).
"""
from __future__ import annotations

import csv
import sys
from collections import defaultdict
from decimal import Decimal as D
from itertools import product
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402

ACTIONS = ["ignore", "exit", "exit_if_losing", "flip", "flip_if_losing"]
EXITS = [(D("10"), D("10")), (D("7"), D("10"))]  # (target, stop)
MID = bt.DEV_FROM + (bt.DEV_TO - bt.DEV_FROM) / 2


def levels(side, price, tp, sl):
    short = side == "short"
    return (price - tp, price + sl) if short else (price + tp, price - sl)


def walk(m1, side, entry, tpx, slx, k0, k1=None):
    """first exit over minutes [k0, k1): (k, price, how) or None; both in one minute = the stop"""
    short = side == "short"
    for k in range(k0, len(m1) if k1 is None else k1):
        b = m1[k][1]
        if (b.high >= slx) if short else (b.low <= slx):
            return k, slx, "stop"
        if (b.low <= tpx) if short else (b.high >= tpx):
            return k, tpx, "target"
    return None


def net(side, entry, exit_):
    gross = (entry - exit_) if side == "short" else (exit_ - entry)
    return gross - (entry + exit_) * bt.FEE


def run(sigs, m1, idx, act_buy, act_sell, tp, sl):
    """one position at a time; same-side setups during a trade are skipped; an opposite one gets the action chosen
    for the open side (act_buy when a buy is open, act_sell when a sell is open)"""
    trades, pos = [], None
    for s in sigs:
        if not (bt.DEV_FROM <= s["c7"] < bt.DEV_TO) or (i0 := idx.get(s["c7"])) is None:
            continue
        price = s["c7_open"]
        if pos:
            hit = walk(m1, pos["side"], pos["entry"], pos["tp"], pos["sl"], pos["k"], i0)
            if hit:
                trades.append({**pos, "exit_time": m1[hit[0]][0], "how": hit[2], "net": net(pos["side"], pos["entry"], hit[1])})
                pos = None
            else:
                pos["k"] = i0
        flip_in = False
        if pos:
            if s["side"] == pos["side"]:
                continue
            act = act_buy if pos["side"] == "long" else act_sell
            losing = net(pos["side"], pos["entry"], price) < 0
            if act == "ignore" or (act.endswith("_if_losing") and not losing):
                continue
            if act.startswith("tighten"):  # stop moved to k points beyond the new entry open, if that is tighter
                k = D(act[7:])
                pos["sl"] = min(pos["sl"], price + k) if pos["side"] == "short" else max(pos["sl"], price - k)
                continue
            trades.append({**pos, "exit_time": m1[i0][0], "how": "closed", "net": net(pos["side"], pos["entry"], price)})
            pos, flip_in = None, True
            if act.startswith("exit"):
                continue
        tpx, slx = levels(s["side"], price, tp, sl)
        pos = {"side": s["side"], "entry_time": m1[i0][0], "entry": price, "tp": tpx, "sl": slx, "k": i0, "flip_in": flip_in}
    if pos and (hit := walk(m1, pos["side"], pos["entry"], pos["tp"], pos["sl"], pos["k"])):
        trades.append({**pos, "exit_time": m1[hit[0]][0], "how": hit[2], "net": net(pos["side"], pos["entry"], hit[1])})
    return trades


def usd(xs):
    return float(round(sum(xs, D(0)) * bt.LOTS, 2))


def events(sigs, m1, idx, tp, sl):
    """Part A: the first opposite setup during each trade of the skip baseline"""
    out, base = [], run(sigs, m1, idx, "ignore", "ignore", tp, sl)
    dev = [s for s in sigs if bt.DEV_FROM <= s["c7"] < bt.DEV_TO and s["c7"] in idx]
    j = 0
    for t in base:
        while j < len(dev) and dev[j]["c7"] <= t["entry_time"]:
            j += 1
        s = next((x for x in dev[j:] if x["c7"] <= t["exit_time"] and x["side"] != t["side"]), None)
        if s is None:
            continue
        i0, price = idx[s["c7"]], s["c7_open"]
        tpx, slx = levels(s["side"], price, tp, sl)
        new = walk(m1, s["side"], price, tpx, slx, i0)
        if new is None:
            continue
        open_pts = (t["entry"] - price) if t["side"] == "short" else (price - t["entry"])
        out.append({"dir": "buy open · sell setup" if t["side"] == "long" else "sell open · buy setup",
                    "event_time": s["c7"], "open_pts": open_pts, "minutes_open": (s["c7"] - t["entry_time"]).total_seconds() / 60,
                    "held": t["net"], "held_win": t["how"] == "target", "closed": net(t["side"], t["entry"], price),
                    "new": net(s["side"], price, new[1]), "new_win": new[2] == "target",
                    "share": s["share"], "margin": s["margin"], "gaps": s["run"], "waits": len(s["i"]["waits"]),
                    "session": bt.session(s["c7"]), "half": "1st" if s["c7"] < MID else "2nd"})
    return out


BUCKETS = {
    "open_pts": [("≤ −5", lambda x: x <= -5), ("−5 … −2", lambda x: -5 < x <= -2), ("−2 … 0", lambda x: -2 < x <= 0),
                 ("0 … +2", lambda x: 0 < x <= 2), ("+2 … +5", lambda x: 2 < x <= 5), ("> +5", lambda x: x > 5)],
    "share": [("45–60 %", lambda x: x < D("0.6")), ("60–80 %", lambda x: D("0.6") <= x < D("0.8")), ("≥ 80 %", lambda x: x >= D("0.8"))],
    "margin": [("< 0.5", lambda x: x < D("0.5")), ("0.5–1", lambda x: D("0.5") <= x < 1), ("1–2", lambda x: 1 <= x < 2), ("≥ 2", lambda x: x >= 2)],
    "gaps": [("1", lambda x: x == 1), ("2–3", lambda x: 2 <= x <= 3), ("≥ 4", lambda x: x >= 4)],
    "minutes_open": [("< 10", lambda x: x < 10), ("10–30", lambda x: 10 <= x < 30), ("30–60", lambda x: 30 <= x < 60), ("≥ 60", lambda x: x >= 60)],
    "session": [(n, (lambda n: lambda x: x == n)(n)) for n in ("Asia", "London", "New York", "other")],
    "half": [("1st", lambda x: x == "1st"), ("2nd", lambda x: x == "2nd")],
}


def group(ev):
    n = len(ev)
    if not n:
        return None
    f = lambda x: float(round(x, 2))
    return {"n": n, "held_win_pct": f(D(100) * sum(e["held_win"] for e in ev) / n),
            "avg_save_pts": f(sum((e["closed"] - e["held"] for e in ev), D(0)) / n),
            "exit_better_pct": f(D(100) * sum(e["closed"] > e["held"] for e in ev) / n),
            "save_usd": usd([e["closed"] - e["held"] for e in ev]),
            "new_win_pct": f(D(100) * sum(e["new_win"] for e in ev) / n), "new_avg_pts": f(sum((e["new"] for e in ev), D(0)) / n),
            "flip_vs_hold_usd": usd([e["closed"] + e["new"] - e["held"] for e in ev])}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    if sys.argv[1:] == ["tighten"]:
        return tighten(m3, em, m1, idx)
    erows, prows = [], []
    for gap in (D("0"), D("1")):
        sigs = v.signals(m3, em, gap, body, brk, conf)
        for tp, sl in EXITS:
            tag = f"gap {gap} · {sl}/{tp}"
            ev = events(sigs, m1, idx, tp, sl)
            print(f"\n=== {tag}: {len(ev)} events ===")
            for d in ("buy open · sell setup", "sell open · buy setup"):
                dv = [e for e in ev if e["dir"] == d]
                for feat, bks in [("all", [("all", None)]), *BUCKETS.items()]:
                    for name, test in bks:
                        g = group(dv if test is None else [e for e in dv if test(e[feat])])
                        if not g:
                            continue
                        erows.append({"setting": tag, "dir": d, "by": feat, "bucket": name, **g})
                        if feat in ("all", "open_pts", "share", "half"):
                            print(f"{d:<22} {feat:<9} {name:<9} n {g['n']:>4} | held wins {g['held_win_pct']:>5}% | close now: "
                                  f"{g['avg_save_pts']:>+6} pts/event, better {g['exit_better_pct']:>5}%, ${g['save_usd']:>8} | "
                                  f"new trade {g['new_win_pct']:>5}% {g['new_avg_pts']:>+6} pts | flip vs hold ${g['flip_vs_hold_usd']:>8}")
            for ab, as_ in product(ACTIONS, ACTIONS):
                tr = run(sigs, m1, idx, ab, as_, tp, sl)
                h1 = [t["net"] for t in tr if t["entry_time"] < MID]
                h2 = [t["net"] for t in tr if t["entry_time"] >= MID]
                prows.append({"setting": tag, "when_buy_open": ab, "when_sell_open": as_, "trades": len(tr),
                              "win_pct": float(round(D(100) * sum(t["net"] > 0 for t in tr) / len(tr), 2)),
                              "net_usd": usd([t["net"] for t in tr]), "half1_usd": usd(h1), "half2_usd": usd(h2),
                              "sells_usd": usd([t["net"] for t in tr if t["side"] == "short"]),
                              "buys_usd": usd([t["net"] for t in tr if t["side"] == "long"])})
            base = next(r for r in prows if r["setting"] == tag and r["when_buy_open"] == "ignore" and r["when_sell_open"] == "ignore")
            print(f"--- policies ({tag}); skip = ${base['net_usd']} (halves ${base['half1_usd']} / ${base['half2_usd']})")
            for r in sorted([r for r in prows if r["setting"] == tag], key=lambda r: -r["net_usd"])[:8]:
                both = r["half1_usd"] > base["half1_usd"] and r["half2_usd"] > base["half2_usd"]
                print(f"  buy open → {r['when_buy_open']:<15} sell open → {r['when_sell_open']:<15} ${r['net_usd']:>8} "
                      f"({r['net_usd'] - base['net_usd']:+.2f}) halves ${r['half1_usd']} / ${r['half2_usd']}{'  both halves better' if both else ''}")
    for name, rows in (("conflict_events.csv", erows), ("conflict_policies.csv", prows)):
        with open(v.OUT / name, "w", newline="", encoding="utf-8") as fh:
            wr = csv.DictWriter(fh, fieldnames=list(rows[0]))
            wr.writeheader()
            wr.writerows(rows)
    print("written", v.OUT / "conflict_events.csv", v.OUT / "conflict_policies.csv")


def tighten(m3, em, m1, idx):
    _, body, brk, conf = v.PRIMARY
    rows = []
    for gap in (D("0"), D("1")):
        sigs = v.signals(m3, em, gap, body, brk, conf)
        for tp, sl in EXITS:
            tag = f"gap {gap} · {sl}/{tp}"
            res = {}
            for ab, as_ in [("ignore", "ignore")] + [(x, y) for k in ("2", "3", "5") for x, y in
                                                      ((f"tighten{k}", "ignore"), ("ignore", f"tighten{k}"), (f"tighten{k}", f"tighten{k}"))]:
                tr = run(sigs, m1, idx, ab, as_, tp, sl)
                res[(ab, as_)] = r = {"setting": tag, "when_buy_open": ab, "when_sell_open": as_, "trades": len(tr),
                                      "net_usd": usd([t["net"] for t in tr]),
                                      "half1_usd": usd([t["net"] for t in tr if t["entry_time"] < MID]),
                                      "half2_usd": usd([t["net"] for t in tr if t["entry_time"] >= MID])}
                b = res[("ignore", "ignore")]
                rows.append(r)
                print(f"{tag} buy open → {ab:<9} sell open → {as_:<9} ${r['net_usd']:>8} ({r['net_usd'] - b['net_usd']:+.2f}) "
                      f"halves {r['half1_usd'] - b['half1_usd']:+.2f} / {r['half2_usd'] - b['half2_usd']:+.2f}", flush=True)
    with open(v.OUT / "conflict_tighten.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=list(rows[0]))
        wr.writeheader()
        wr.writerows(rows)


if __name__ == "__main__":
    main()
