"""EMA5 snap-back 0.5 · option B month by month over all gold data (REPORT_FLIP_2026-11-01.md §12).
Owner 2026-11-01: "run option B for all data and give report comparative month wise". Development, validation and
holdout are all used (§9, §11), so this is a description of the whole period, not a test.

Rules compared (one trade at a time, entries from the development start 19 Feb to the data end):
  live now      both sides · gap 0 · fixed stop 10 / target 10 (the Sentinel settings today)
  B · 10        sells only · gap 1 · stop = setup high + 1 / target 10
  B · 1R        sells only · gap 1 · stop = setup high + 1 / target 1 x risk
  sells 10/10   sells only · gap 1 · fixed stop 10 / target 10 (the validation rule, §9)

    python -I ema5_snapback_05_monthly.py
Writes ../results_0_5/monthly.csv.
"""
from __future__ import annotations

import csv
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402
from ema5_snapback_05_stops import one_at_a_time, outcome  # noqa: E402

RULES = {"live now": (D("0"), "both", "fixed10", "10"), "B · 10": (D("1"), "sells", "setup+1", "10"),
         "B · 1R": (D("1"), "sells", "setup+1", "1R"), "sells 10/10": (D("1"), "sells", "fixed10", "10")}
START = bt.GOLD.periods["development"][0]
PERIOD = [("dev", bt.GOLD.periods["validation"][0]), ("val", bt.GOLD.periods["holdout"][0]), ("hold", None)]


def period_of(t):
    return next(p for p, end in PERIOD if end is None or t < end)


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    cache, rows = {}, []
    for name, (gap, sides, stop, tgt) in RULES.items():
        if gap not in cache:
            cache[gap] = [s for s in v.signals(m3, em, gap, body, brk, conf) if s["c7"] >= START and s["c7"] in idx]
        sigs = [s for s in cache[gap] if sides == "both" or s["side"] == "short"]
        for t in one_at_a_time([outcome(s, m3, m1, idx, stop, tgt) for s in sigs]):
            at = m1[t["entry_k"]][0]
            rows.append({"rule": name, "month": at.strftime("%Y-%m"), "period": period_of(at), "side": t["side"],
                         "won": t["win"], "net": t["net"], "risk": t["risk"]})
    out = []
    per_month = {}
    for r in rows:
        per_month.setdefault(r["month"], set()).add(r["period"])
    order = [p for p, _ in PERIOD]
    keys = [(m, "/".join(sorted(ps, key=order.index))) for m, ps in sorted(per_month.items())]
    keys += [("dev", "dev"), ("val", "val"), ("hold", "hold"), ("ALL", "ALL")]
    for month, per in keys:
        for name in RULES:
            sel = [r for r in rows if r["rule"] == name and (month == "ALL" or (r["month"] == month if month not in ("dev", "val", "hold") else r["period"] == month))]
            n = len(sel)
            w = sum(r["won"] for r in sel)
            net = sum((r["net"] for r in sel), D(0))
            gw = sum((r["net"] for r in sel if r["net"] > 0), D(0))
            gl = -sum((r["net"] for r in sel if r["net"] <= 0), D(0))
            out.append({"month": month, "period": per, "rule": name, "trades": n, "win_pct": round(100 * w / n, 1) if n else None,
                        "net_usd": float(round(net * bt.LOTS, 2)), "pf": float(round(gw / gl, 2)) if gl else None})
    with open(v.OUT / "monthly.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=list(out[0]))
        wr.writeheader()
        wr.writerows(out)
    for month in dict.fromkeys(o["month"] for o in out):
        cells = [o for o in out if o["month"] == month]
        print(f"{month:<8} {cells[0]['period']:<5} " + " | ".join(f"{o['rule']}: {o['trades']:>4} {o['win_pct']}% ${o['net_usd']:>8} PF {o['pf']}" for o in cells))
    eq = {}
    for name in RULES:
        e = peak = dd = D(0)
        for r in (r for r in rows if r["rule"] == name):
            e += r["net"]
            peak, dd = max(peak, e), max(dd, peak - e)
        eq[name] = float(round(dd * bt.LOTS, 2))
    print("max drawdown $:", eq)


if __name__ == "__main__":
    main()
