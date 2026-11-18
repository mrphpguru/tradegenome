"""EMA5 snap-back 0.5 trend-filter test (doc 47 §10.17) — gold XAU-USDT, development period only.

Fixed before the run (2026-11-01): trend = the last *closed* 15M or 1H candle before the entry against that timeframe's
EMA(20) of closes; closed below → only sells, closed above → only buys. Higher-timeframe candles are built from the
3M candles (15M = 5, 1H = 20; a bucket missing candles is still used). Compared with no filter, minimum gap 0 and 1,
exits 10 / 10 and setup stop + 1R (ema5_snapback_05_exits). One trade at a time after the filter.

    python -I ema5_snapback_05_trend.py
Writes ../results_0_5/trend.csv.
"""
from __future__ import annotations

import csv
import sys
from bisect import bisect_right
from datetime import timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402
import ema5_snapback_05_exits as xs  # noqa: E402

FRAMES = {"15M": timedelta(minutes=15), "1H": timedelta(hours=1)}
ALPHA20 = D(2) / D(21)


def trend_lookup(m3, step):
    """(bucket end times, close − EMA20 per bucket) for one higher timeframe"""
    sec = int(step.total_seconds())
    buckets = {}
    for t, b in m3:
        k = t - timedelta(seconds=int(t.timestamp()) % sec)
        buckets[k] = b.close  # last 3M close in the bucket = the bucket's close
    ends, diff, e = [], [], None
    for k in sorted(buckets):
        c = buckets[k]
        e = c if e is None else e + ALPHA20 * (c - e)
        ends.append(k + step)
        diff.append(c - e)
    return ends, diff


def allowed(s, look):
    ends, diff = look
    j = bisect_right(ends, s["c7"]) - 1  # last bucket that closed at or before the entry
    if j < 0:
        return False
    return diff[j] < 0 if s["side"] == "short" else diff[j] > 0


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    looks = {f: trend_lookup(m3, st) for f, st in FRAMES.items()}
    _, body, brk, conf = v.PRIMARY
    rows = []
    for gap in (D("0"), D("1")):
        sigs = v.signals(m3, em, gap, body, brk, conf)
        for filt in ("none", *FRAMES):
            fs = sigs if filt == "none" else [s for s in sigs if allowed(s, looks[filt])]
            for exit_ in ("10/10", "setup 1R"):
                if exit_ == "10/10":
                    raw, _, _ = bt.simulate(fs, m1, "E1", (D("10"), D("10")), D("0"))
                    tr = [{"side": t["side"], "entry_time": t["entry_time"], "exit_time": t["exit_time"], "risk": D("10"),
                           "net_pts": t["net_pts"], "r": t["net_pts"] / D("10"), "net_usd": t["net_usd"]} for t in raw]
                else:
                    tr = xs.simulate(fs, m3, em, m1, "setup", "1R")
                row = {"gap": str(gap), "filter": filt, "exit": exit_}
                for side in ("all", "short", "long"):
                    row |= {f"{side}_{k}": x for k, x in xs.stats([t for t in tr if side == "all" or t["side"] == side]).items()}
                rows.append(row)
                print(f"gap {gap} {filt:<4} {exit_:<8} trades {row['all_trades']:>4} win {row['all_win_pct']:>5}% "
                      f"${row['all_net_usd']:>8} PF {row['all_pf']} avgR {row['all_avg_r']:>5} dd ${row['all_max_dd_usd']} | "
                      f"sells {row['short_trades']:>4} {row['short_win_pct']}% ${row['short_net_usd']:>8} | "
                      f"buys {row['long_trades']:>4} {row['long_win_pct']}% ${row['long_net_usd']:>8}", flush=True)
    keys = list(dict.fromkeys(k for r in rows for k in r))
    with open(v.OUT / "trend.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=keys)
        wr.writeheader()
        wr.writerows(rows)
    print("written", v.OUT / "trend.csv")


if __name__ == "__main__":
    main()
