"""EMA5 snap-back 0.5 · sells only, gap 1, stop = setup high + 1 — the pre-registered holdout run
(REPORT_FLIP_2026-11-01.md §11). Owner go 2026-11-01: "first go with A".

Fixed before the run (§11.1): rule 0.5 with minimum gap 1, body 45 %, cancel 0.25, confirm 0.35; the watch on both
sides as in the rule, only sell setups traded, one trade at a time. Primary exit: stop = highest high from the first
gap candle to the confirm candle + 1, target 10 (pass = net > $0 with >= 30 trades). Secondary: same stop, target
1 x risk. Reference: fixed 10/10. The same rule on the development period as the check (must equal §10.2).

    python -I ema5_snapback_05_holdout.py
Writes ../results_0_5/holdout_sells_gap1_setupstop.json (summary + every trade).
"""
from __future__ import annotations

import json
import sys
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import ema5_snapback_05 as v  # noqa: E402
from ema5_snapback_05_stops import one_at_a_time, outcome  # noqa: E402

GAP = D("1")
EXITS = {"primary · setup+1 / target 10": ("setup+1", "10"), "secondary · setup+1 / 1R": ("setup+1", "1R"),
         "reference · fixed 10/10": ("fixed10", "10")}
DEV = bt.GOLD.periods["development"]
HOLDOUT_FROM = bt.GOLD.periods["holdout"][0]


def stats(tr, m1):
    n = len(tr)
    if not n:
        return {"trades": 0}
    r2 = lambda x: float(round(x, 2))
    net = sum((t["net"] for t in tr), D(0))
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
        months.setdefault(m1[t["entry_k"]][0].strftime("%Y-%m"), []).append(t["net"])
    wins = sum(t["win"] for t in tr)
    return {"trades": n, "wins": wins, "win_pct": r2(D(100) * wins / n), "net_pts": r2(net), "net_usd": r2(net * bt.LOTS),
            "avg_pts": r2(net / n), "pf": r2(gw / gl) if gl else None, "max_dd_usd": r2(dd * bt.LOTS),
            "worst_losing_streak": worst, "by_month_usd": {k: r2(sum(x, D(0)) * bt.LOTS) for k, x in sorted(months.items())}}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    sells = [s for s in v.signals(m3, em, GAP, body, brk, conf) if s["side"] == "short" and s["c7"] in idx]
    periods = {"development": lambda t: DEV[0] <= t < DEV[1], "holdout": lambda t: t >= HOLDOUT_FROM}
    out = {"rule": "0.5 · gap 1 · body 45 % · cancel 0.25 · confirm 0.35 · sells only · one trade at a time",
           "pass_line": "primary (setup+1 / target 10) on holdout: net > $0 with >= 30 trades",
           "holdout_data_end": m1[-1][0].isoformat(), "runs": {}}
    for pname, inside in periods.items():
        sigs = [s for s in sells if inside(s["c7"])]
        for ename, (stop, tgt) in EXITS.items():
            res = [outcome(s, m3, m1, idx, stop, tgt) for s in sigs]
            tr = one_at_a_time(res)
            st = stats(tr, m1)
            st["unresolved_at_data_end"] = sum(1 for r in res if r is None)
            out["runs"][f"{pname} · {ename}"] = {**st, "trades_list": [
                {"entry_time": m1[t["entry_k"]][0].isoformat(), "exit_time": m1[t["exit_k"]][0].isoformat(),
                 "risk_pts": str(t["risk"]), "won": t["win"], "net_pts": str(round(t["net"], 2))} for t in tr]}
            print(f"{pname:<11} {ename:<32} trades {st['trades']:>4} won {st.get('win_pct')}% net ${st.get('net_usd')} "
                  f"avg {st.get('avg_pts')} pts PF {st.get('pf')} dd ${st.get('max_dd_usd')} streak {st.get('worst_losing_streak')} "
                  f"months {st.get('by_month_usd')}")
    d = out["runs"]["development · primary · setup+1 / target 10"]
    assert d["trades"] == 299 and d["net_usd"] == 66.32, "development reference does not match §10.2"
    p = out["runs"]["holdout · primary · setup+1 / target 10"]
    out["verdict"] = "PASS" if p["trades"] >= 30 and p["net_usd"] > 0 else "FAIL"
    print("VERDICT (pre-registered primary):", out["verdict"])
    (v.OUT / "holdout_sells_gap1_setupstop.json").write_text(json.dumps(out, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
