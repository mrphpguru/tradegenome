"""The mirrored EMA buy (REPORT §9) on 3M / 4M / 5M / 15M × EMA 3 / 5 / 8 / 13 / 21 / 34 (Fibonacci), month by month
(owner 2026-11-01: "do test month wise on diff time frame and diff EMA like Fibonacci series, see if any diff").

Everything else as §9–10: the setup stop (lowest low gap → confirm − 1, void if not below the entry), target 1R, one
trade at a time, same point values, the live engine's code with its candle step and EMA length set per run. Gold:
history 19 Feb – 10 Oct + live recordings to today ($ at 0.40 lots); silver / natural gas: history, values scaled by
price, as a cross-check. 24 combinations: by luck alone, the best of 24 looks better than it is, so what counts is a
combination that holds across months AND on the other two markets.

    python fib_grid.py      (writes ../results/fib_grid.json)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, minutes_of, settings_for  # noqa: E402
from mirror import month, summ  # noqa: E402
from tf_compare import TFS, run  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

EMAS = [3, 5, 8, 13, 21, 34]


def go(minutes, n, length, s, start, gold):
    ema5.ALPHA = D(2) / D(length + 1)
    try:
        return run(minutes, n, s, start, gold)
    finally:
        ema5.ALPHA = D(2) / D(6)


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    start = int(START["xau"].timestamp() * 1000)
    res = {"xau": {}, "xag": {}, "natgas": {}}
    months = sorted({month(t) for t in gold if t >= start})
    print("GOLD · TF × EMA: trades · won · avg R · net $ · PF · months positive")
    for tf, n in TFS.items():
        for L in EMAS:
            tr = go(gold, n, L, s, start, True)
            by = {}
            for t in tr:
                by.setdefault(month(t["entry_ms"]), []).append(t)
            bym = {m: summ(v, usd=True) for m, v in sorted(by.items())}
            pos = sum(1 for v in bym.values() if v.get("net_usd", 0) > 0)
            a = summ(tr, usd=True)
            res["xau"][f"{tf} EMA{L}"] = {**a, "months": bym, "months_positive": pos, "months_total": len(bym)}
            print(f"  {tf:<4} EMA{L:<3} {a.get('trades', 0):>4} · {a.get('won_pct')}% · {a.get('avg_r', 0):+.3f}R · ${a.get('net_usd', 0):>8} · PF {a.get('pf')} · {pos}/{len(bym)}")
    for mk in ("xag", "natgas"):
        minutes = minutes_of(mk)
        sx, _ = settings_for(minutes)
        sx = sx | {"sells": False, "buys": True}
        st = int(START[mk].timestamp() * 1000)
        for tf, n in TFS.items():
            for L in EMAS:
                res[mk][f"{tf} EMA{L}"] = summ(go(minutes, n, L, sx, st, False))
    print("\nAVG R per trade · gold | silver | natural gas")
    for tf in TFS:
        for L in EMAS:
            k = f"{tf} EMA{L}"
            g, x, ng = res["xau"][k], res["xag"][k], res["natgas"][k]
            print(f"  {k:<11} {g.get('avg_r', 0):+.3f} ({g.get('trades', 0):>3}) | {x.get('avg_r', 0):+.3f} ({x.get('trades', 0):>3}) | {ng.get('avg_r', 0):+.3f} ({ng.get('trades', 0):>3})")
    print("\nGOLD net $ by month (IST)")
    print("  " + " " * 11 + "".join(f"{m[5:]:>7}" for m in months))
    for k, v in res["xau"].items():
        print(f"  {k:<11}" + "".join(f"{v['months'].get(m, {}).get('net_usd', 0):>7.0f}" for m in months))
    (HERE.parent / "results" / "fib_grid.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main()
