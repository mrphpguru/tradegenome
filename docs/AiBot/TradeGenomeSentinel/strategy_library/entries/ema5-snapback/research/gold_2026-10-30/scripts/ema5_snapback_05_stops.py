"""EMA5 snap-back 0.5 · candle stop (1 point beyond the candle) vs fixed stop 10 — gold, development period only
(REPORT_FLIP_2026-11-01.md §10). Validation was used once (§9) and is not read; the holdout stays sealed.

Owner 2026-11-01: "check or confirm: candle 1 point up / down, or fixed SL 10 — which saves money when wrong".
Stops (sell; buy mirrored):
  fixed10       entry + 10
  return+1      the return candle's high + 1
  setup+1       the highest high from the first gap candle to the confirm candle + 1
  return+1 ≤10  return+1, but never farther than 10 from the entry (a wider candle stop is cut to 10)
Targets: fixed 10 points · 1 × risk · 2 × risk. Entry at the open after the confirm candle; 1M walk, both levels in
one minute = the stop; fee 0.01 % per fill; 0.40 lots.

Part 1 · matched (every setup on its own, no one-at-a-time): the same setups under each stop, so "when wrong" is the
same trades. For the setups that lose with fixed 10: what the candle stop lost instead. For the setups that win with
fixed 10: how many the tighter candle stop knocked out first.
Part 2 · the rule as traded (one trade at a time): net result per stop × target.

    python -I ema5_snapback_05_stops.py
Writes ../results_0_5/stops.csv.
"""
from __future__ import annotations

import csv
import statistics as stt
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402
from ema5_snapback_05_conflict import net, walk  # noqa: E402

STOPS = ["fixed10", "return+1", "setup+1", "return+1 ≤10"]
TARGETS = ["10", "1R", "2R"]
ONE, TEN = D("1"), D("10")


def stop_of(s, m3, kind):
    short, price, i = s["side"] == "short", s["c7_open"], s["i"]
    if kind == "fixed10":
        return price + TEN if short else price - TEN
    span = range(i["gaps"][0], i["conf"] + 1) if kind == "setup+1" else [i["ret"]]
    x = max(m3[k][1].high for k in span) + ONE if short else min(m3[k][1].low for k in span) - ONE
    if kind == "return+1 ≤10":
        x = min(x, price + TEN) if short else max(x, price - TEN)
    return x


def outcome(s, m3, m1, idx, stop_kind, target):
    short, price = s["side"] == "short", s["c7_open"]
    slx = stop_of(s, m3, stop_kind)
    risk = (slx - price) if short else (price - slx)
    if risk <= 0:
        return None
    reward = TEN if target == "10" else risk * (2 if target == "2R" else 1)
    tpx = price - reward if short else price + reward
    hit = walk(m1, s["side"], price, tpx, slx, idx[s["c7"]])
    if hit is None:
        return None
    return {"risk": risk, "win": hit[2] == "target", "net": net(s["side"], price, hit[1]), "exit_k": hit[0],
            "entry_k": idx[s["c7"]], "side": s["side"]}


def one_at_a_time(rows):
    out, free = [], -1
    for r in rows:
        if r and r["entry_k"] > free:
            out.append(r)
            free = r["exit_k"]
    return out


def summ(tr):
    if not tr:
        return {}
    w = [t for t in tr if t["win"]]
    L = [t for t in tr if not t["win"]]
    tot = sum((t["net"] for t in tr), D(0))
    gw, gl = sum((t["net"] for t in tr if t["net"] > 0), D(0)), -sum((t["net"] for t in tr if t["net"] <= 0), D(0))
    f = lambda x: float(round(x, 2))
    return {"trades": len(tr), "win_pct": f(D(100) * len(w) / len(tr)), "median_risk": f(stt.median([t["risk"] for t in tr])),
            "avg_loss_pts": f(sum((t["net"] for t in L), D(0)) / len(L)) if L else None,
            "avg_win_pts": f(sum((t["net"] for t in w), D(0)) / len(w)) if w else None,
            "net_usd": f(tot * bt.LOTS), "pf": f(gw / gl) if gl else None}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    rows = []
    for gap in (D("0"), D("1")):
        allsig = [s for s in v.signals(m3, em, gap, body, brk, conf) if bt.DEV_FROM <= s["c7"] < bt.DEV_TO and s["c7"] in idx]
        for sides in ("both", "sells only"):
            sigs = [s for s in allsig if sides == "both" or s["side"] == "short"]
            tag = f"gap {gap} · {sides}"
            # Part 1 · matched, target 10
            res = {k: [outcome(s, m3, m1, idx, k, "10") for s in sigs] for k in STOPS}
            ok = [j for j in range(len(sigs)) if all(res[k][j] for k in STOPS)]
            base = res["fixed10"]
            lost = [j for j in ok if not base[j]["win"]]
            won = [j for j in ok if base[j]["win"]]
            print(f"\n=== {tag}: {len(ok)} setups (matched, target 10) · fixed 10 loses {len(lost)}, wins {len(won)} ===")
            for k in STOPS[1:]:
                save = sum((res[k][j]["net"] - base[j]["net"] for j in lost), D(0))
                cost = sum((res[k][j]["net"] - base[j]["net"] for j in won), D(0))
                knocked = sum(not res[k][j]["win"] for j in won)
                rescued = sum(res[k][j]["win"] for j in lost)
                medr = stt.median([res[k][j]["risk"] for j in ok])
                print(f"  {k:<13} median risk {float(medr):>5.2f} pts | on fixed-10 losers: lost {float(sum((res[k][j]['net'] for j in lost), D(0)) / len(lost)):+.2f} "
                      f"pts each instead of {float(sum((base[j]['net'] for j in lost), D(0)) / len(lost)):+.2f} → saves ${float(save * bt.LOTS):.2f}"
                      f" ({rescued} even won) | on fixed-10 winners: knocked out {knocked}/{len(won)} → costs ${float(cost * bt.LOTS):.2f}"
                      f" | net ${float((save + cost) * bt.LOTS):+.2f}")
                rows.append({"setting": tag, "part": "matched t10", "stop": k, "setups": len(ok), "fixed10_losers": len(lost),
                             "save_on_losers_usd": float(round(save * bt.LOTS, 2)), "winners_knocked_out": knocked,
                             "fixed10_winners": len(won), "cost_on_winners_usd": float(round(cost * bt.LOTS, 2)),
                             "net_vs_fixed10_usd": float(round((save + cost) * bt.LOTS, 2)), "median_risk": float(medr)})
            # Part 2 · as traded
            print(f"  --- as traded, one trade at a time ({tag})")
            for k in STOPS:
                for tgt in TARGETS:
                    if k == "fixed10" and tgt != "10":
                        continue
                    tr = one_at_a_time([outcome(s, m3, m1, idx, k, tgt) for s in sigs])
                    st = summ(tr)
                    rows.append({"setting": tag, "part": "traded", "stop": k, "target": tgt, **st})
                    print(f"  stop {k:<13} target {tgt:<3} trades {st['trades']:>4} won {st['win_pct']:>5}% median risk {st['median_risk']:>5} "
                          f"avg loss {st['avg_loss_pts']:>6} avg win {st['avg_win_pts']:>6} net ${st['net_usd']:>8} PF {st['pf']}")
    with open(v.OUT / "stops.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=list(dict.fromkeys(k for r in rows for k in r)))
        wr.writeheader()
        wr.writerows(rows)
    print("written", v.OUT / "stops.csv")


if __name__ == "__main__":
    main()
