"""EMA buy on reverse 0.1 · the pre-registered one-time test on validation + holdout (REPORT.md §6).

Rule (§5): an EMA5 0.6 sell setup enters and price reaches its setup stop (setup high + 1) before the sell's 1R target
→ buy at that level (the minute's open if above); only when the last closed 1H candle closed above its 1H EMA(20);
stop = the sell's entry price; target 1 × risk; one buy at a time. Pass: net > $0 with >= 30 trades over 24 Jun – end
of data. Development is run in the same pass as the check (must equal §4: 63 trades, −$6.44).

    python -I test_val_hold.py      (writes ../results/test_val_hold.json)
"""
from __future__ import annotations

import json
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from explore import OUT, bt, fam_a, one_at_a_time, trade  # noqa: E402
from explore3 import uptrend_by_minute  # noqa: E402

P = bt.GOLD.periods


def stats(tr):
    n = len(tr)
    if not n:
        return {"trades": 0}
    tot = sum((t["net"] for t in tr), D(0))
    gw = sum((t["net"] for t in tr if t["net"] > 0), D(0))
    gl = -sum((t["net"] for t in tr if t["net"] <= 0), D(0))
    eq = peak = dd = D(0)
    streak = worst = 0
    months = {}
    for t in tr:
        eq += t["net"]
        peak, dd = max(peak, eq), max(dd, peak - eq)
        streak = streak + 1 if t["net"] <= 0 else 0
        worst = max(worst, streak)
        months.setdefault(t["t"].strftime("%Y-%m"), []).append(t["net"])
    f = lambda x: float(round(x, 2))
    w = sum(t["win"] for t in tr)
    return {"trades": n, "wins": w, "win_pct": f(D(100) * w / n), "net_usd": f(tot * bt.LOTS), "avg_pts": f(tot / n),
            "pf": f(gw / gl) if gl else None, "max_dd_usd": f(dd * bt.LOTS), "worst_streak": worst,
            "median_risk": f(sorted(t["risk"] for t in tr)[n // 2]),
            "by_month_usd": {k: f(sum(x, D(0)) * bt.LOTS) for k, x in sorted(months.items())}}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    up = uptrend_by_minute(m1)
    cands = fam_a(m3, em, m1, idx)
    end = m1[-1][0]
    periods = {"development": P["development"], "validation": P["validation"], "holdout": (P["holdout"][0], None),
               "TEST validation + holdout": (P["validation"][0], None)}
    out = {"rule": "EMA buy on reverse 0.1 (REPORT §5)", "pass_line": "1H filter · 1R over validation + holdout: net > $0 with >= 30 trades",
           "data_end": end.isoformat(), "runs": {}}
    for pname, (a, b) in periods.items():
        inside = [c for c in cands if m1[c[0]][0] >= a and (b is None or m1[c[0]][0] < b)]
        for filt in ("1H uptrend", "no filter"):
            cs = inside if filt == "no filter" else [c for c in inside if up[c[0]]]
            for mode in ("1R", "10/10"):
                tr = one_at_a_time([trade(m1, k, p, sl, mode) for k, p, sl in cs])
                st = stats(tr)
                key = f"{pname} · {filt} · {mode}"
                out["runs"][key] = {**st, "trades_list": [{"entry": t["t"].isoformat(), "risk": str(t["risk"]), "won": t["win"],
                                                           "net_pts": str(round(t["net"], 2))} for t in tr]}
                print(f"{key:<44} trades {st['trades']:>4} won {st.get('win_pct')}% net ${st.get('net_usd')} avg {st.get('avg_pts')} "
                      f"PF {st.get('pf')} dd ${st.get('max_dd_usd')} streak {st.get('worst_streak')} {st.get('by_month_usd')}")
    d = out["runs"]["development · 1H uptrend · 1R"]
    assert d["trades"] == 63 and d["net_usd"] == -6.44, "development check does not match REPORT §4"
    p = out["runs"]["TEST validation + holdout · 1H uptrend · 1R"]
    out["verdict"] = "PASS" if p["trades"] >= 30 and p["net_usd"] > 0 else "FAIL"
    print("VERDICT (pre-registered):", out["verdict"])
    (OUT / "test_val_hold.json").write_text(json.dumps(out, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
