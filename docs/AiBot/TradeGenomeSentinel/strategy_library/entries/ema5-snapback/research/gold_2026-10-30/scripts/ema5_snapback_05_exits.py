"""EMA5 snap-back 0.5 exit test (doc 47 §10.16) — gold XAU-USDT, development period only.

Signals are 0.5's own (ema5_snapback_05.signals, body 45 %, cancel 0.25, confirm 0.35), minimum gap 0 / 0.25 / 0.5 / 1.
Owner 2026-11-01: initial stop 1 point beyond the last high (short; low for a long), target trailing, to be tested.
"Last high" is read two ways (the stop anchor):
  setup   the highest high from the first gap candle to the confirm candle
  return  the return candle's high
Exits (risk R = entry to the initial stop):
  1R / 2R      fixed target at 1 or 2 × R, no trailing
  candle       after each closed 3M candle, the stop moves to 1 point beyond that candle's high (only ever tighter)
  ema          exit at the close of the first 3M candle that closes back beyond the EMA(5) (initial stop stays)
  distance     the stop follows the best price at a distance of R (checked on 1M, moved after each minute)
Walked on 1M; a stop and a target in the same minute = the stop. Fee 0.01 % per fill, 0.40 lots, one trade at a time.

    python -I ema5_snapback_05_exits.py
Writes ../results_0_5/exits.csv and exits.json.
"""
from __future__ import annotations

import csv
import json
import sys
from datetime import timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402

GAPS = v.GAPS
ANCHORS = ("setup", "return")
EXITS = ("1R", "2R", "candle", "ema", "distance")
ONE = D("1")
MIN = timedelta(minutes=1)


def simulate(sigs, m3, em, m1, anchor, exit_):
    idx1 = {t: i for i, (t, _) in enumerate(m1)}
    end3 = {t + bt.STEP: j for j, (t, _) in enumerate(m3)}
    trades, busy = [], None
    for s in sigs:
        if not (bt.DEV_FROM <= s["c7"] < bt.DEV_TO) or (busy and s["c7"] < busy):
            continue
        k0 = idx1.get(s["c7"])
        if k0 is None:
            continue
        short = s["side"] == "short"
        i = s["i"]
        span = range(i["gaps"][0], i["conf"] + 1) if anchor == "setup" else [i["ret"]]
        lvl = max(m3[q][1].high for q in span) if short else min(m3[q][1].low for q in span)
        p = s["c7_open"]
        stop = lvl + ONE if short else lvl - ONE
        risk = (stop - p) if short else (p - stop)
        if risk <= 0:
            continue  # price already beyond the stop at the entry open
        tgt = None
        if exit_ in ("1R", "2R"):
            m = D(exit_[0])
            tgt = p - m * risk if short else p + m * risk
        best, x, kx = p, None, None
        for k in range(k0, len(m1)):
            b = m1[k][1]
            if (b.high >= stop) if short else (b.low <= stop):
                x, kx = stop, k
                break
            if tgt is not None and ((b.low <= tgt) if short else (b.high >= tgt)):
                x, kx = tgt, k
                break
            if exit_ == "distance":
                best = min(best, b.low) if short else max(best, b.high)
                stop = min(stop, best + risk) if short else max(stop, best - risk)
            j = end3.get(m1[k][0] + MIN)
            if j is not None and m3[j][0] >= s["c7"]:
                c3 = m3[j][1]
                if exit_ == "candle":
                    stop = min(stop, c3.high + ONE) if short else max(stop, c3.low - ONE)
                elif exit_ == "ema" and ((c3.close > em[j]) if short else (c3.close < em[j])):
                    x, kx = c3.close, k
                    break
        if x is None:
            break  # still open at the end of the data
        gross = (p - x) if short else (x - p)
        net = gross - (p + x) * bt.FEE
        busy = m1[kx][0] + MIN
        trades.append({"side": s["side"], "entry_time": m1[k0][0], "exit_time": busy, "entry": p, "exit": x,
                       "risk": risk, "net_pts": net, "r": net / risk, "net_usd": net * bt.LOTS * bt.UNIT})
    return trades


def stats(tr):
    f2 = lambda x: float(round(x, 2))
    if not tr:
        return {"trades": 0}
    net = sum((t["net_usd"] for t in tr), D(0))
    gw = sum((t["net_usd"] for t in tr if t["net_usd"] > 0), D(0))
    gl = -sum((t["net_usd"] for t in tr if t["net_usd"] < 0), D(0))
    peak = dd = run = D(0)
    for t in tr:
        run += t["net_usd"]
        peak, dd = max(peak, run), max(dd, max(peak, run) - run)
    return {"trades": len(tr), "win_pct": f2(D(100) * sum(t["net_usd"] > 0 for t in tr) / len(tr)), "net_usd": f2(net),
            "pf": f2(gw / gl) if gl else None, "avg_r": f2(sum((t["r"] for t in tr), D(0)) / len(tr)),
            "avg_risk_pts": f2(sum((t["risk"] for t in tr), D(0)) / len(tr)), "max_dd_usd": f2(dd),
            "median_minutes": sorted((t["exit_time"] - t["entry_time"]).total_seconds() / 60 for t in tr)[len(tr) // 2]}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    _, body, brk, conf = v.PRIMARY
    rows = []
    for gap in GAPS:
        sigs = v.signals(m3, em, gap, body, brk, conf)
        for anchor in ANCHORS:
            for exit_ in EXITS:
                tr = simulate(sigs, m3, em, m1, anchor, exit_)
                row = {"gap": str(gap), "anchor": anchor, "exit": exit_}
                for side in ("all", "short", "long"):
                    row |= {f"{side}_{k}": x for k, x in stats([t for t in tr if side == "all" or t["side"] == side]).items()}
                rows.append(row)
                print(f"gap {gap:<4} {anchor:<6} {exit_:<8} trades {row['all_trades']:>4} win {row['all_win_pct']:>5}% "
                      f"${row['all_net_usd']:>8} avgR {row['all_avg_r']:>5} risk {row['all_avg_risk_pts']:>5} | "
                      f"sells {row['short_trades']:>4} ${row['short_net_usd']:>8} avgR {row['short_avg_r']:>5} | "
                      f"buys {row['long_trades']:>4} ${row['long_net_usd']:>8} avgR {row['long_avg_r']:>5}", flush=True)
    keys = list(dict.fromkeys(k for r in rows for k in r))
    with open(v.OUT / "exits.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=keys)
        wr.writeheader()
        wr.writerows(rows)
    (v.OUT / "exits.json").write_text(json.dumps({"spec": "docs/AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md §10.16",
                                                  "signals": {"body": str(body), "break": str(brk), "confirm": str(conf)},
                                                  "period": [str(bt.DEV_FROM), str(bt.DEV_TO)], "rows": rows}, indent=1), encoding="utf-8")
    print("written", v.OUT / "exits.csv")


if __name__ == "__main__":
    main()
