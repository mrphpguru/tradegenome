"""The mirrored EMA5 buy (REPORT §9) on 3M, 4M, 5M and 15M candles (owner 2026-11-01: "check buy only on 4 min,
5 min, 15 min charts and compare with 3 min").

Same rule and the same point values on every timeframe (gap > 1, body ≥ 45 %, cancel 0.25, confirm 0.35, stop the
setup's lowest low − 1, target 1R, one trade at a time), through the live engine's code (alerts/ema5.py scan /
open_trade / step_trade) with its candle step set to the timeframe. A candle counts only when all its minutes were
recorded; gold drops the daily-break candles as the live engine does. Gold: stored history 19 Feb – 10 Oct + live
recordings to today; silver and natural gas: their history, point values scaled by price (as §7). Fees 0.01 % per
fill; gold $ at 0.40 lots. A description of all the data, not a pre-registered test.

    python tf_compare.py      (writes ../results/tf_compare.json)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, minutes_of, settings_for  # noqa: E402
from mirror import month, summ, trades  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402
from bots.tradegenome_sentinel.data.sessions import closed  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402

TFS = {"3M": 3, "4M": 4, "5M": 5, "15M": 15}


def candles(minutes, n, gold):
    step = n * 60_000
    b = {}
    for t in sorted(minutes):
        o, h, lo, c = minutes[t]
        k = t - t % step
        if k in b:
            x = b[k]
            x[1], x[2], x[3], x[4] = max(x[1], h), min(x[2], lo), c, x[4] + 1
        else:
            b[k] = [o, h, lo, c, 1]
    return [(k, tuple(v[:4])) for k, v in sorted(b.items())
            if v[4] == n and not (gold and closed(datetime.fromtimestamp(k / 1000, UTC)))]


def run(minutes, n, s, start, gold):
    ema5.STEP = n * 60_000  # scan's candle step (contiguity and the entry candle)
    try:
        return trades(minutes, candles(minutes, n, gold), s, "long", start)
    finally:
        ema5.STEP = 180_000


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    P = ip.get("xau").periods
    bounds = [("dev", P["development"][0], P["development"][1]), ("val", P["validation"][0], P["validation"][1]),
              ("hold", P["holdout"][0], datetime(2026, 10, 11, tzinfo=UTC)), ("fwd", datetime(2026, 10, 11, tzinfo=UTC), None)]
    res = {"xau": {}}
    start = int(START["xau"].timestamp() * 1000)
    months_all = {}
    for name, n in TFS.items():
        tr = run(gold, n, s, start, True)
        per = {}
        for pn, a, b in bounds:
            lo, hi = int(a.timestamp() * 1000), int(b.timestamp() * 1000) if b else 10**15
            per[pn] = summ([t for t in tr if lo <= t["entry_ms"] < hi], usd=True)
        months = {}
        for t in tr:
            months.setdefault(month(t["entry_ms"]), []).append(t)
        months_all[name] = {k: summ(v, usd=True) for k, v in sorted(months.items())}
        med = sorted(t["risk_pct"] for t in tr)[len(tr) // 2] if tr else None
        res["xau"][name] = {"all": summ(tr, usd=True), "periods": per, "months": months_all[name], "median_risk_pct": round(med, 3) if med else None}
        a = res["xau"][name]["all"]
        print(f"GOLD {name:<4} {a['trades']:>4} trades · {a['won_pct']}% · {a['avg_r']:+}R · ${a['net_usd']} · PF {a['pf']} · stop~{res['xau'][name]['median_risk_pct']}% | "
              + " | ".join(f"{pn} {v.get('trades')}·{v.get('won_pct')}%·${v.get('net_usd')}" for pn, v in per.items()))
    print("\nGOLD month by month (net $, trades):")
    for m in sorted({k for v in months_all.values() for k in v}):
        print(f"   {m}  " + "  ".join(f"{name} {months_all[name].get(m, {}).get('net_usd', 0):>8} ({months_all[name].get(m, {}).get('trades', 0):>3})" for name in TFS))
    for mk in ("xag", "natgas"):
        minutes = minutes_of(mk)
        sx, _ = settings_for(minutes)
        sx = sx | {"sells": False, "buys": True}
        res[mk] = {}
        for name, n in TFS.items():
            tr = run(minutes, n, sx, int(START[mk].timestamp() * 1000), False)
            res[mk][name] = summ(tr)
            a = res[mk][name]
            print(f"{mk.upper():<6} {name:<4} {a.get('trades'):>4} trades · {a.get('won_pct')}% · {a.get('avg_r')}R · PF {a.get('pf')}")
    (HERE.parent / "results" / "tf_compare.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main()
