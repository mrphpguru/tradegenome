"""EMA5 snap-back 0.5 "flip" test (doc 47 §10.19) — gold XAU-USDT, development period only.

Owner idea 2026-11-01 (ref.png, 31 Oct 01:24 buy stopped while the 01:51 sell setup was skipped): when a trade is open
and a setup on the other side becomes ready, close the open trade at the new entry candle's open and take the new one.
Fixed before the run; every policy uses the same 0.5 signals (signals(), switch off) and the same exits:

  skip            one trade at a time, a setup during an open trade is skipped (the 0.5 baseline)
  flip            an opposite setup closes the open trade at its entry open and enters; a same-side one is skipped
  flip_if_losing  as flip, only while the open trade is losing at that open (else skipped)
  exit_only       an opposite setup closes the open trade at its entry open; no new trade (added after the first
                  run: flip-closed trades lost more when held, the flipped-in trades lost too)
  flip_sell       only a sell setup flips an open buy; a buy setup never flips a sell (owner 2026-11-01, run second)
  flip_sell_if_losing  as flip_sell, only while the open buy is losing at that open
  renew           any setup during an open trade closes it and enters (same side = a fresh stop / target)
  all             every setup is its own trade, overlapping allowed (reference: no position rule)

Exits stop 10 / target 10 and stop 10 / target 7 (owner 2026-11-01 "ok sl 10 target 7"); minimum gap 0 (primary) and
1 (best of the grid). 1M walk, both levels in one minute = the stop; fee 0.01 % per fill on every close (also a flip
close); entry at the entry candle's open, no slippage; 0.40 lots.

    python -I ema5_snapback_05_flip.py
Writes ../results_0_5/flip.csv and flip.json (the trades of the primary flip run).
"""
from __future__ import annotations

import csv
import json
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402

POLICIES = ["skip", "flip", "flip_if_losing", "exit_only", "flip_sell", "flip_sell_if_losing", "renew", "all"]
EXITS = [(D("10"), D("10")), (D("7"), D("10"))]  # (target, stop)


def run(sigs, m1, idx, policy, tp_pts, sl_pts):
    """trades in entry order; a trade: side, entry/exit time + price, how it closed (target / stop / flip), net pts"""
    trades, opened = [], []

    def close(p, k, price, how):
        short = p["side"] == "short"
        gross = (p["entry"] - price) if short else (price - p["entry"])
        net = gross - (p["entry"] + price) * bt.FEE
        trades.append({**p, "exit_time": m1[k][0], "exit": price, "how": how, "net_pts": net})

    def walk(p, until):
        """advance p over minutes [p.k, until); True when it closed"""
        short = p["side"] == "short"
        for k in range(p["k"], until):
            b = m1[k][1]
            if (b.high >= p["sl"]) if short else (b.low <= p["sl"]):
                close(p, k, p["sl"], "stop")
                return True
            if (b.low <= p["tp"]) if short else (b.high >= p["tp"]):
                close(p, k, p["tp"], "target")
                return True
        p["k"] = until
        return False

    for s in sigs:
        if not (bt.DEV_FROM <= s["c7"] < bt.DEV_TO):
            continue
        i0 = idx.get(s["c7"])
        if i0 is None:
            continue
        opened = [p for p in opened if not walk(p, i0)]
        price, short = s["c7_open"], s["side"] == "short"
        new = {"side": s["side"], "signal_c5": s["c5"], "entry_time": m1[i0][0], "entry": price, "k": i0,
               "tp": price - tp_pts if short else price + tp_pts, "sl": price + sl_pts if short else price - sl_pts,
               "flipped_in": False}
        if opened and policy != "all":
            p = opened[0]
            losing = (price > p["entry"]) if p["side"] == "short" else (price < p["entry"])
            take = (policy == "renew" or (policy in ("flip", "exit_only") and p["side"] != s["side"])
                    or (policy == "flip_if_losing" and p["side"] != s["side"] and losing)
                    or (policy == "flip_sell" and p["side"] == "long" and s["side"] == "short")
                    or (policy == "flip_sell_if_losing" and p["side"] == "long" and s["side"] == "short" and losing))
            if not take:
                continue
            close(p, i0, price, "flip")
            opened, new["flipped_in"] = [], True
            if policy == "exit_only":
                continue
        opened.append(new)
    for p in opened:
        walk(p, len(m1))  # still open at the end of the data: not counted
    trades.sort(key=lambda t: t["entry_time"])
    return trades


def stats(tr):
    if not tr:
        return {"trades": 0}
    w = [t for t in tr if t["net_pts"] > 0]
    net = sum((t["net_pts"] for t in tr), D(0))
    gw = sum((t["net_pts"] for t in w), D(0))
    gl = -sum((t["net_pts"] for t in tr if t["net_pts"] <= 0), D(0))
    eq = peak = dd = D(0)
    for t in sorted(tr, key=lambda t: t["exit_time"]):
        eq += t["net_pts"]
        peak, dd = max(peak, eq), max(dd, peak - eq)
    r2 = lambda x: float(round(x, 2))
    return {"trades": len(tr), "win_pct": r2(D(100) * len(w) / len(tr)), "net_pts": r2(net), "net_usd": r2(net * bt.LOTS),
            "pf": r2(gw / gl) if gl else None, "avg_pts": r2(net / len(tr)), "max_dd_usd": r2(dd * bt.LOTS)}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    rows, keep = [], None
    for gap in (D("0"), D("1")):
        sigs = v.signals(m3, em, gap, body, brk, conf)
        for tp, sl in EXITS:
            for pol in POLICIES:
                tr = run(sigs, m1, idx, pol, tp, sl)
                flips = [t for t in tr if t["how"] == "flip"]
                fin = [t for t in tr if t["flipped_in"]]
                row = {"gap": str(gap), "exit": f"{sl}/{tp}", "policy": pol, **stats(tr),
                       "sells": stats([t for t in tr if t["side"] == "short"]).get("net_usd"),
                       "buys": stats([t for t in tr if t["side"] == "long"]).get("net_usd"),
                       "flip_closes": len(flips), "flip_close_usd": stats(flips).get("net_usd"),
                       "flipped_in": len(fin), "flipped_in_usd": stats(fin).get("net_usd"),
                       "flipped_in_win_pct": stats(fin).get("win_pct")}
                rows.append(row)
                if gap == 0 and (tp, sl) == EXITS[0] and pol == "flip":
                    keep = tr
                print(f"gap {gap} {sl}/{tp} {pol:<15} trades {row['trades']:>5} win {row['win_pct']:>5}% "
                      f"${row['net_usd']:>8} PF {row['pf']} avg {row['avg_pts']:>5} dd ${row['max_dd_usd']:>7} | "
                      f"sells ${row['sells']} buys ${row['buys']} | flips {row['flip_closes']} closed ${row['flip_close_usd']} "
                      f"→ new {row['flipped_in']} ${row['flipped_in_usd']} ({row['flipped_in_win_pct']}%)", flush=True)
    with open(v.OUT / "flip.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=list(dict.fromkeys(k for r in rows for k in r)))
        wr.writeheader()
        wr.writerows(rows)
    out = [{"side": t["side"], "entry_time": t["entry_time"].isoformat(), "entry": str(t["entry"]),
            "exit_time": t["exit_time"].isoformat(), "exit": str(t["exit"]), "how": t["how"],
            "flipped_in": t["flipped_in"], "net_pts": str(round(t["net_pts"], 2))} for t in keep]
    (v.OUT / "flip.json").write_text(json.dumps({"run": "gap 0, 10/10, flip", "trades": out}, indent=1), encoding="utf-8")
    print("written", v.OUT / "flip.csv")


if __name__ == "__main__":
    main()
