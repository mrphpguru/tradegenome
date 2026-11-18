"""EMA buy on reverse · exploration on gold DEVELOPMENT data only (19 Feb – 24 Jun 2026 IST).

Owner 2026-11-01: "now we have to work on a buy strategy, totally separate from the previous one; name it EMA buy on
reverse; set some rules on your best thoughts based on data". The EMA5 research showed that buying the snap-back up to
the EMA loses everywhere (REPORT_FLIP §7–8, 0.5 dev tests): after a run below the EMA, a return up to it usually
fails. So the buy candidates below look for proof that the down-pressure failed, not for a return to the EMA.
Fixed before the run (3M candles, EMA(5), one buy at a time, 0.40 lots, 0.01 % fee per fill, 1M walk, stop and
target in one minute = the stop):

  A · failed sell      a rule-0.6 sell setup (gap 1, body 45 %, cancel 0.25, confirm 0.35) enters, and price reaches
                       its setup stop (setup high + 1) before the sell's 1R target → buy at that level (the minute's
                       open if it opened above). Stop: the sell's entry price (where the sellers failed). If the fill
                       minute's low reaches that stop it counts as the stop.
  D · broken pullback  a sell is armed (a candle fully above the EMA, low > EMA + 1) and while it waits a candle closes
                       ≥ 0.25 above the last gap candle's high (the rule's cancel: buyers broke the high) → buy at the
                       next candle's open. Stop: the lowest low from the last gap candle to the break candle − 1.
  B · reclaim          after K ≥ 3 / 5 candles fully below the EMA (high < EMA), the first green candle closing above
                       the EMA with ≥ 50 % of its body above it, and the next candle closing ≥ 0.35 higher → buy at the
                       next open. Stop: the lowest low from the run's first candle to the confirm candle − 1.

Exits for every family: target 1 × risk, and fixed stop 10 / target 10. Reported: trades, win %, net $, PF, the two
halves of development (stability), month by month. Validation, holdout and the recordings after 10 Oct are not read.

    python -I explore.py      (writes ../results/explore.csv)
"""
from __future__ import annotations

import csv
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
EMA5 = HERE.parents[3] / "ema5-snapback" / "research" / "gold_2026-10-30" / "scripts"
sys.path.insert(0, str(EMA5))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402
from ema5_snapback_05_conflict import net, walk  # noqa: E402

OUT = HERE.parent / "results"
OUT.mkdir(exist_ok=True)
STEP = bt.STEP
ONE, TEN, BRK, CONF = D("1"), D("10"), D("0.25"), D("0.35")


def fill_and_walk(m1, k, price, slx, tpx):
    """a buy filled in minute k: conservative on the fill minute (its low at the stop = the stop), then the 1M walk"""
    if m1[k][1].low <= slx:
        return k, slx, "stop"
    return walk(m1, "long", price, tpx, slx, k + 1)


def trade(m1, k, price, slx, mode):
    risk = price - slx
    if risk <= 0:
        return None
    if mode == "10/10":
        slx, risk = price - TEN, TEN
    hit = fill_and_walk(m1, k, price, slx, price + risk)
    if hit is None:
        return None
    return {"entry_k": k, "exit_k": hit[0], "risk": risk, "win": hit[2] == "target", "net": net("long", price, hit[1]),
            "t": m1[k][0]}


def fam_a(m3, em, m1, idx):
    _, body, brk, conf = v.PRIMARY
    out = []
    for s in v.signals(m3, em, ONE, body, brk, conf):
        if s["side"] != "short" or s["c7"] not in idx:
            continue
        i = s["i"]
        sx = max(m3[k][1].high for k in range(i["gaps"][0], i["conf"] + 1)) + ONE
        p = s["c7_open"]
        if sx <= p:
            continue
        hit = walk(m1, "short", p, p - (sx - p), sx, idx[s["c7"]])
        if hit and hit[2] == "stop":
            k = hit[0]
            out.append((k, max(sx, m1[k][1].open), p))
    return out


def fam_d(m3, em, m1, idx):
    out, st = [], None
    for i, (t, b) in enumerate(m3):
        e = em[i]
        if i and t - m3[i - 1][0] != STEP:
            st = None
        if st:
            if b.low > e + ONE:
                st = {"ext": b.high, "last": i}
                continue
            if b.close >= st["ext"] + BRK:
                if i + 1 < len(m3) and m3[i + 1][0] - t == STEP and m3[i + 1][0] in idx:
                    low = min(m3[k][1].low for k in range(st["last"], i + 1)) - ONE
                    out.append((idx[m3[i + 1][0]], m3[i + 1][1].open, low))
                st = None
                continue
            if b.close < b.open and min(b.open, b.close) < e:  # a red candle reaching below the EMA ends the watch
                st = None
            continue
        if b.low > e + ONE:
            st = {"ext": b.high, "last": i}
    return out


def fam_b(m3, em, m1, idx, kmin):
    out, run0, n = [], None, 0
    i = 0
    while i < len(m3) - 2:
        t, b = m3[i]
        e = em[i]
        if i and t - m3[i - 1][0] != STEP:
            run0, n = None, 0
        if b.high < e:
            run0 = i if n == 0 else run0
            n += 1
            i += 1
            continue
        if n >= kmin and b.close > b.open and b.close > e:
            share = (b.close - max(b.open, e)) / (b.close - b.open)
            nt, nb = m3[i + 1]
            if (share >= D("0.5") and nt - t == STEP and nb.close >= b.close + CONF
                    and m3[i + 2][0] - nt == STEP and m3[i + 2][0] in idx):
                low = min(m3[k][1].low for k in range(run0, i + 2)) - ONE
                out.append((idx[m3[i + 2][0]], m3[i + 2][1].open, low))
        run0, n = None, 0
        i += 1
    return out


def one_at_a_time(rows):
    out, free = [], -1
    for r in sorted((r for r in rows if r), key=lambda r: r["entry_k"]):
        if r["entry_k"] > free:
            out.append(r)
            free = r["exit_k"]
    return out


def summ(tr):
    n = len(tr)
    if not n:
        return {"trades": 0}
    tot = sum((t["net"] for t in tr), D(0))
    gw = sum((t["net"] for t in tr if t["net"] > 0), D(0))
    gl = -sum((t["net"] for t in tr if t["net"] <= 0), D(0))
    f = lambda x: float(round(x, 2))
    return {"trades": n, "win_pct": f(D(100) * sum(t["win"] for t in tr) / n), "net_usd": f(tot * bt.LOTS),
            "avg_pts": f(tot / n), "pf": f(gw / gl) if gl else None, "median_risk": f(sorted(t["risk"] for t in tr)[n // 2])}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    mid = bt.DEV_FROM + (bt.DEV_TO - bt.DEV_FROM) / 2
    fams = {"A · failed sell": fam_a(m3, em, m1, idx), "D · broken pullback": fam_d(m3, em, m1, idx),
            "B · reclaim K≥3": fam_b(m3, em, m1, idx, 3), "B · reclaim K≥5": fam_b(m3, em, m1, idx, 5)}
    rows = []
    for name, cands in fams.items():
        cands = [c for c in cands if bt.DEV_FROM <= m1[c[0]][0] < bt.DEV_TO]
        for mode in ("1R", "10/10"):
            tr = one_at_a_time([trade(m1, k, p, sl, mode) for k, p, sl in cands])
            a, b = [t for t in tr if t["t"] < mid], [t for t in tr if t["t"] >= mid]
            months = {}
            for t in tr:
                months.setdefault(t["t"].strftime("%m"), []).append(t["net"])
            mon = " ".join(f"{k}:{float(sum(x, D(0)) * bt.LOTS):+.0f}" for k, x in sorted(months.items()))
            s, sa, sb = summ(tr), summ(a), summ(b)
            rows.append({"family": name, "exit": mode, **s, "half1_usd": sa.get("net_usd"), "half2_usd": sb.get("net_usd"), "months": mon})
            print(f"{name:<20} {mode:<6} signals {len(cands):>4} trades {s['trades']:>4} won {s.get('win_pct')}% net ${s.get('net_usd')} "
                  f"avg {s.get('avg_pts')} PF {s.get('pf')} risk~{s.get('median_risk')} | halves ${sa.get('net_usd')} / ${sb.get('net_usd')} | {mon}")
    with open(OUT / "explore.csv", "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)


if __name__ == "__main__":
    main()
