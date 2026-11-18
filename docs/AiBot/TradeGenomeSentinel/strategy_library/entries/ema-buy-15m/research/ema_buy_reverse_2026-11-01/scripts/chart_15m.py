"""The mirrored buy on 15M candles with EMA(34) (REPORT §11, the only grid cell positive on gold) on a chart
(owner 2026-11-01: "show 15M EMA34 buy on chart for current month"). Experiment only: writes one self-contained page,
results/chart_15m_ema34_<from>.html; Sentinel untouched.

Exactly the §11 run: gold 1M stored history + live recordings, 15M candles (complete ones only, daily break dropped),
the live engine's scan / open_trade / step_trade with its candle step = 15 min and EMA length 34, rule 0.6 values
mirrored for buys (gap > 1 below the EMA, green return candle ≥ 45 % above, cancel 0.25, confirm 0.35, stop = setup
lowest low − 1, void if not below the entry, target 1R), one trade at a time from 19 Feb, so the trades shown are the
same trades the grid counted.

    python chart_15m.py [YYYY-MM-DD] [EMA] [TF minutes]     (defaults: 2026-10-01, 34, 15)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, minutes_of  # noqa: E402
from tf_compare import candles  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    first = sys.argv[1] if len(sys.argv) > 1 else "2026-10-01"
    length = int(sys.argv[2]) if len(sys.argv) > 2 else 34
    n = int(sys.argv[3]) if len(sys.argv) > 3 else 15
    show_from = int((datetime.fromisoformat(first).replace(tzinfo=UTC) - timedelta(hours=5, minutes=30)).timestamp() * 1000)
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    start = int(START["xau"].timestamp() * 1000)
    ema5.ALPHA, ema5.STEP = D(2) / D(length + 1), n * 60_000
    try:
        cs = candles(gold, n, True)
        em = ema5.ema(cs)
        ready, _, _ = ema5.scan(cs, em, s)
        rows, busy = [], -1
        for r in ready:
            if r["side"] != "long" or r["entry_ms"] < start:
                continue
            skipped = r["entry_ms"] <= busy
            tr = ema5.step_trade(ema5.open_trade(r, s, False), gold)
            if not skipped and tr["status"] in ("win", "loss"):
                busy = tr["exit_ms"]
            if r["entry_ms"] < show_from:
                continue
            rows.append({**{k: tr.get(k) for k in ("entry_ms", "entry", "stop", "target", "status", "exit", "exit_ms", "net_pts", "net_usd")},
                         "skipped": skipped, "gap_ms": r["gap_ms"], "last_gap_ms": r["last_gap_ms"], "gaps": r["gaps"],
                         "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "setup_low": str(r["setup_extreme"]),
                         "share": round(float(r["share"]) * 100), "ret_close": str(r["ret_close"]), "conf_close": str(r["conf_close"])})
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    taken = [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]
    tot = sum((D(x["net_pts"]) for x in taken), D(0))
    ts = sorted(gold)
    summary = {"tf": n, "ema": length, "trades": len(taken), "wins": sum(x["status"] == "win" for x in taken),
               "net_pts": str(round(tot, 2)), "net_usd": str(round(tot * ema5.LOTS, 2)),
               "void": sum(x["status"] == "void" for x in rows), "skipped": sum(x["skipped"] for x in rows),
               "open": sum(not x["skipped"] and x["status"] not in ("win", "loss", "void") for x in rows),
               "from_ms": show_from, "to_ms": ts[-1],
               "history_end_ms": max(t for t in ts if t < int(datetime(2026, 10, 11, tzinfo=UTC).timestamp() * 1000))}
    pad = 40 * n * 60_000
    out_c = [{"time": t // 1000, "open": float(b[0]), "high": float(b[1]), "low": float(b[2]), "close": float(b[3])}
             for t, b in cs if t >= show_from - pad]
    out_e = [{"time": t // 1000, "value": float(round(e, 2))} for (t, _), e in zip(cs, em) if t >= show_from - pad]
    data = {"candles": out_c, "ema": out_e, "trades": rows, "summary": summary}
    html = (HERE / "chart_15m_template.html").read_text(encoding="utf-8").replace("/*DATA*/null", json.dumps(data))
    p = OUT / f"chart_{n}m_ema{length}_{first}.html"
    p.write_text(html, encoding="utf-8")
    print("written", p, json.dumps(summary))
    for x in rows:
        print(f"  {ema5.hm(x['entry_ms'])}  {x['status']:<5} {'(skipped) ' if x['skipped'] else ''}entry {x['entry']} stop {x['stop']} target {x['target']} → {x.get('net_pts')} pts ${x.get('net_usd')}")


if __name__ == "__main__":
    main()
