"""EMA buy on reverse · round 3: one uptrend filter, gold DEVELOPMENT data only.

Rounds 1–2: every buy shape loses on development (19 Feb – 24 Jun), and every one made money in February only — gold
rose in February and fell ~24 % from March to June. So round 3 tests one filter, fixed before the run, on all four
shapes (A failed sell, D broken pullback, B2 reclaim K ≥ 3 closes, E higher low): buy only when the last closed 1H
candle closed above its 1H EMA(20) (1H candles built from the 1M minutes, hours in UTC). Same costs and exits.

    python -I explore3.py      (writes ../results/explore3.csv)
"""
from __future__ import annotations

import csv
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from explore import OUT, bt, fam_a, fam_d, one_at_a_time, summ, trade  # noqa: E402
from explore2 import fam_b2, fam_e  # noqa: E402

ALPHA = D(2) / D(21)


def uptrend_by_minute(m1):
    """minute index → True when the last closed 1H candle closed above its EMA(20)"""
    hours, closes = [], []
    for k, (t, b) in enumerate(m1):
        h = t.replace(minute=0, second=0, microsecond=0)
        if hours and hours[-1] == h:
            closes[-1] = b.close
        else:
            hours.append(h)
            closes.append(b.close)
    above, e = {}, None
    for h, c in zip(hours, closes):
        e = c if e is None else e + ALPHA * (c - e)
        above[h] = c > e
    out = []
    for t, _ in m1:
        prev = t.replace(minute=0, second=0, microsecond=0) - (t - t)  # this hour
        out.append(None)
    hs = sorted(above)
    pos = {h: i for i, h in enumerate(hs)}
    for k, (t, _) in enumerate(m1):
        h = t.replace(minute=0, second=0, microsecond=0)
        i = pos.get(h)
        out[k] = above[hs[i - 1]] if i else False  # the hour before the current one is the last closed
    return out


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    up = uptrend_by_minute(m1)
    mid = bt.DEV_FROM + (bt.DEV_TO - bt.DEV_FROM) / 2
    fams = {"A · failed sell": fam_a(m3, em, m1, idx), "D · broken pullback": fam_d(m3, em, m1, idx),
            "B2 · reclaim K≥3 closes": fam_b2(m3, em, idx, 3), "E · higher low": fam_e(m3, em, idx)}
    rows = []
    for name, cands in fams.items():
        cands = [c for c in cands if bt.DEV_FROM <= m1[c[0]][0] < bt.DEV_TO]
        for filt in ("no filter", "1H uptrend"):
            cs = cands if filt == "no filter" else [c for c in cands if up[c[0]]]
            for mode in ("1R", "10/10"):
                tr = one_at_a_time([trade(m1, k, p, sl, mode) for k, p, sl in cs])
                a, b = [t for t in tr if t["t"] < mid], [t for t in tr if t["t"] >= mid]
                months = {}
                for t in tr:
                    months.setdefault(t["t"].strftime("%m"), []).append(t["net"])
                mon = " ".join(f"{k}:{float(sum(x, D(0)) * bt.LOTS):+.0f}" for k, x in sorted(months.items()))
                s, sa, sb = summ(tr), summ(a), summ(b)
                rows.append({"family": name, "filter": filt, "exit": mode, **s, "half1_usd": sa.get("net_usd"),
                             "half2_usd": sb.get("net_usd"), "months": mon})
                print(f"{name:<24} {filt:<10} {mode:<6} trades {s['trades']:>4} won {s.get('win_pct')}% net ${s.get('net_usd')} "
                      f"avg {s.get('avg_pts')} PF {s.get('pf')} | halves ${sa.get('net_usd')} / ${sb.get('net_usd')} | {mon}")
    with open(OUT / "explore3.csv", "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows(rows)


if __name__ == "__main__":
    main()
