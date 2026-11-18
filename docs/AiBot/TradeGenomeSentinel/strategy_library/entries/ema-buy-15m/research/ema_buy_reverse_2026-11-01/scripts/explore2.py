"""EMA buy on reverse · exploration round 2, gold DEVELOPMENT data only (19 Feb – 24 Jun 2026 IST).

Round 1 (explore.py): A failed sell ≈ break-even (1R −$14), D broken pullback loses (−$225), B reclaim after ≥ 3
candles fully below the EMA looks right but fires 13 times in 4 months. Round 2, fixed before the run, the last
round on development (two standard reversal shapes, same costs and exits as round 1):

  B2 · reclaim     after K ≥ 3 / 5 consecutive closes below the EMA, the first green candle closing above the EMA
                   with ≥ 50 % of its body above it, and the next candle closing ≥ 0.35 higher → buy at the next
                   open. Stop: the lowest low from the run's first candle to the confirm candle − 1.
  E · higher low   after ≥ 3 consecutive closes below the EMA (the run's lowest low = L1), a candle closes above the
                   EMA (reclaim); its high and any higher highs straight after it make H; the first lower high starts
                   the pullback, whose lowest low is L2. A close above H while L2 stays above L1 → buy at the next
                   open. Stop: L2 − 1. A low at or below L1, or 20 candles after the reclaim, ends the watch.

    python -I explore2.py      (writes ../results/explore2.csv)
"""
from __future__ import annotations

import csv
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from explore import CONF, ONE, OUT, STEP, bt, one_at_a_time, summ, trade  # noqa: E402

LIMIT = 20


def fam_b2(m3, em, idx, kmin):
    out, run0, n = [], None, 0
    for i in range(len(m3) - 2):
        t, b = m3[i]
        e = em[i]
        if i and t - m3[i - 1][0] != STEP:
            run0, n = None, 0
        if b.close < e:
            run0 = i if n == 0 else run0
            n += 1
            continue
        if n >= kmin and b.close > b.open:
            share = (b.close - max(b.open, e)) / (b.close - b.open)
            nt, nb = m3[i + 1]
            if (share >= D("0.5") and nt - t == STEP and nb.close >= b.close + CONF
                    and m3[i + 2][0] - nt == STEP and m3[i + 2][0] in idx):
                low = min(m3[k][1].low for k in range(run0, i + 2)) - ONE
                out.append((idx[m3[i + 2][0]], m3[i + 2][1].open, low))
        run0, n = None, 0
    return out


def fam_e(m3, em, idx):
    out, n, l1, st = [], 0, None, None
    for i in range(len(m3) - 1):
        t, b = m3[i]
        e = em[i]
        if i and t - m3[i - 1][0] != STEP:
            n, l1, st = 0, None, None
        if st:
            if b.low <= st["l1"] or i - st["at"] > LIMIT:
                st = None
            elif not st["pulled"]:
                if b.high > st["h"]:
                    st["h"] = b.high
                    continue
                st["pulled"], st["l2"] = True, b.low
                continue
            else:
                st["l2"] = min(st["l2"], b.low)
                if b.close > st["h"]:
                    nt = m3[i + 1][0]
                    if nt - t == STEP and nt in idx:
                        out.append((idx[nt], m3[i + 1][1].open, st["l2"] - ONE))
                    st = None
                continue
        if b.close < e:
            l1 = b.low if n == 0 else min(l1, b.low)
            n += 1
            continue
        if n >= 3:
            st = {"l1": l1, "h": b.high, "at": i, "pulled": False, "l2": None}
        n, l1 = 0, None
    return out


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    mid = bt.DEV_FROM + (bt.DEV_TO - bt.DEV_FROM) / 2
    fams = {"B2 · reclaim K≥3 closes": fam_b2(m3, em, idx, 3), "B2 · reclaim K≥5 closes": fam_b2(m3, em, idx, 5),
            "E · higher low": fam_e(m3, em, idx)}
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
            print(f"{name:<24} {mode:<6} signals {len(cands):>4} trades {s['trades']:>4} won {s.get('win_pct')}% net ${s.get('net_usd')} "
                  f"avg {s.get('avg_pts')} PF {s.get('pf')} risk~{s.get('median_risk')} | halves ${sa.get('net_usd')} / ${sb.get('net_usd')} | {mon}")
    with open(OUT / "explore2.csv", "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)


if __name__ == "__main__":
    main()
