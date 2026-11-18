"""Backtest of FVG after CHoCH by IST session for the strategy page's "When it happens" card: rules A and B, natural gas and crude, each against 20 random-direction runs. Read-only towards the market data, no orders.
Writes the table into strategies/registry.json under each market, which the page reads without a viewer restart. Run again after rebuilding a baseline.
"""
from __future__ import annotations

import gc
import json
import random
import sys
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir())
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(REPO))
import guard  # noqa: E402

from bots.tradegenome_sentinel.alerts import ngfvg  # noqa: E402

REGISTRY = REPO / "bots" / "tradegenome_sentinel" / "strategies" / "registry.json"
SEEDS = 20


def measure(eng, rows, times, sigs, rule, session):
    done = sorted((x for x in eng.book(rows, times, sigs, rule, session) if x["stage"] == "closed"), key=lambda x: x["fill_ms"])
    out = {"trades": len(done), "won": sum(x["r"] > 0 for x in done), "net_r": round(sum(x["r_exact"] for x in done), 1), "usdt": round(sum(x["usdt"] for x in done), 2)}
    if not done:
        return {**out, "win_pct": None, "avg_stop": None, "random_median": None, "random_as_good": None}
    ix = {t: i for i, t in enumerate(times)}
    totals = []
    for seed in range(SEEDS):
        rng = random.Random(5000 + seed)
        total, free = 0.0, -1
        for x in done:
            i = ix[x["fill_ms"]]
            if i < free:
                continue
            res = eng.run(rows, rng.choice([-1, 1]), i, x["entry"], x["ticks"])
            if res:
                total += res["r"]
                free = res["x"] + 1
        totals.append(total)
    real = sum(x["r_exact"] for x in done)
    return {**out, "win_pct": round(100 * out["won"] / len(done), 1), "avg_stop": round(sum(x["ticks"] for x in done) / len(done), 1), "random_median": round(sorted(totals)[SEEDS // 2], 1), "random_as_good": sum(t >= real for t in totals)}


def main():
    guard.start()
    tables = {}
    for key, eng in ngfvg.MARKETS.items():
        minutes = eng.history_minutes()
        rows, marks, b3, b15 = eng.structure(minutes)
        sigs, times = eng.signals(rows, marks, b3, b15, 0)
        tables[key] = {"data_to": datetime.fromtimestamp(times[-1] / 1000, UTC).date().isoformat(), "signals": len(sigs), "qty": eng.qty,
                       "rows": [{"session": s, "A": measure(eng, rows, times, sigs, "A", s), "B": measure(eng, rows, times, sigs, "B", s)} for s in ngfvg.SESSIONS]}
        for x in tables[key]["rows"]:
            print(key, x["session"], "A", x["A"], "B", x["B"]["trades"], x["B"]["net_r"], flush=True)
        del minutes, rows, marks, b3, b15, sigs, times
        gc.collect()
    d = json.loads(REGISTRY.read_text(encoding="utf-8"))
    st = next(x for x in d["strategies"] if x["id"] == "ng-fvg-choch")
    for key, table in tables.items():
        st["markets"][key]["sessions"] = table
    REGISTRY.write_text(json.dumps(d, ensure_ascii=False, indent=1) + chr(10), encoding="utf-8", newline=chr(10))
    print("peak MB", round(guard.peak_mb()))


if __name__ == "__main__":
    main()
