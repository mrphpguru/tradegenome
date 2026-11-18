"""EMA5 snap-back 0.5 · sells only, gap 1 — the pre-registered validation run (REPORT_FLIP_2026-11-01.md §9).

Owner go 2026-11-01: "yes test sells only gap 1 on validation". Fixed before the run (§9.1): rule 0.5 with minimum
gap 1, body 45 %, cancel 0.25, confirm 0.35; the watch on both sides as in the rule, only sell setups traded, one
trade at a time; primary exit stop 10 / target 10 (pass = net > $0 with ≥ 30 trades), secondary 10 / 7. The same
rule on the development period as the reference. The holdout stays sealed: no entry at or after its start is read.

    python -I ema5_snapback_05_validation.py
Writes ../results_0_5/validation_sells_gap1.json (summary + every trade).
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
import ema5_snapback_05_conflict as cf  # noqa: E402

GAP = D("1")
EXITS = {"primary 10/10": (D("10"), D("10")), "secondary 10/7": (D("7"), D("10"))}  # (target, stop)
PERIODS = {"development": bt.GOLD.periods["development"], "validation": bt.GOLD.periods["validation"]}
HOLDOUT_FROM = bt.GOLD.periods["holdout"][0]


def stats(tr):
    n = len(tr)
    if not n:
        return {"trades": 0}
    w = [t for t in tr if t["how"] == "target"]
    net = sum((t["net"] for t in tr), D(0))
    gw = sum((t["net"] for t in tr if t["net"] > 0), D(0))
    gl = -sum((t["net"] for t in tr if t["net"] <= 0), D(0))
    eq = peak = dd = D(0)
    streak = worst = 0
    for t in tr:
        eq += t["net"]
        peak, dd = max(peak, eq), max(dd, peak - eq)
        streak = streak + 1 if t["net"] <= 0 else 0
        worst = max(worst, streak)
    r2 = lambda x: float(round(x, 2))
    months = {}
    for t in tr:
        months.setdefault(t["entry_time"].strftime("%Y-%m"), []).append(t["net"])
    return {"trades": n, "wins": len(w), "win_pct": r2(D(100) * len(w) / n), "net_pts": r2(net), "net_usd": r2(net * bt.LOTS),
            "avg_pts": r2(net / n), "pf": r2(gw / gl) if gl else None, "max_dd_usd": r2(dd * bt.LOTS), "worst_losing_streak": worst,
            "by_month_usd": {k: r2(sum(x, D(0)) * bt.LOTS) for k, x in sorted(months.items())}}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not v.checks():
        raise SystemExit("0.5 checks failed; nothing run")
    m3, m1 = bt.load()
    m3 = [x for x in m3 if x[0] < HOLDOUT_FROM]  # the holdout is never read, not even for an exit
    m1 = [x for x in m1 if x[0] < HOLDOUT_FROM]
    em = bt.ema(m3)
    idx = {t: i for i, (t, _) in enumerate(m1)}
    _, body, brk, conf = v.PRIMARY
    sells = [s for s in v.signals(m3, em, GAP, body, brk, conf) if s["side"] == "short"]
    out = {"rule": "0.5 · gap 1 · body 45 % · cancel 0.25 · confirm 0.35 · sells only · one trade at a time",
           "pass_line": "primary 10/10: net > $0 with >= 30 trades", "runs": {}}
    for pname, (a, b) in PERIODS.items():
        assert b <= HOLDOUT_FROM
        bt.DEV_FROM, bt.DEV_TO = a, b  # cf.run reads the period bounds from bt at call time
        for ename, (tp, sl) in EXITS.items():
            tr = cf.run(sells, m1, idx, "ignore", "ignore", tp, sl)
            assert all(a <= t["entry_time"] < b for t in tr)
            st = stats(tr)
            out["runs"][f"{pname} · {ename}"] = {**st, "trades_list": [
                {"entry_time": t["entry_time"].isoformat(), "entry": str(t["entry"]), "exit_time": t["exit_time"].isoformat(),
                 "how": t["how"], "net_pts": str(round(t["net"], 2))} for t in tr]}
            print(f"{pname:<11} {ename:<15} trades {st['trades']:>4} won {st.get('win_pct')}% net ${st.get('net_usd')} "
                  f"avg {st.get('avg_pts')} pts PF {st.get('pf')} dd ${st.get('max_dd_usd')} streak {st.get('worst_losing_streak')} "
                  f"months {st.get('by_month_usd')}")
    p = out["runs"]["validation · primary 10/10"]
    out["verdict"] = "PASS" if p["trades"] >= 30 and p["net_usd"] > 0 else "FAIL"
    print("VERDICT (pre-registered primary):", out["verdict"])
    (v.OUT / "validation_sells_gap1.json").write_text(json.dumps(out, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
