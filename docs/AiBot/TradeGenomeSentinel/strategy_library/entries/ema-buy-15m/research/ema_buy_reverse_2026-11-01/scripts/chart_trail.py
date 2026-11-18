"""15M EMA34 buy · the 1R exit vs the trail exit on a chart (owner 2026-11-01: "show trail exit on chart for current
month with clear profit diff analysis if exit early if continue"). Experiment only: results/chart_trail_<from>.html.

Same trades as chart_15m.py / REPORT §11 (the entries chosen one at a time under the 1R exit, held fixed so each
trade compares like for like). Two exits per trade:
  1R     stop = setup low − 1, target 1 × risk (the tested rule)
  trail  same stop; when price reaches 1R the stop moves to the entry, then at every 15M close it moves up to the
         lowest low of the last three closed 15M candles (never down); exit when a minute's low reaches it
         (REPORT §13.2, "all: at 1R stop → entry, trail under the last 3 candles' low")
A trade that never reaches 1R is the same under both. Also reported: the trail run with its own one-at-a-time
entries (a longer trade can block later setups).

    python chart_trail.py [YYYY-MM-DD | all] [default month YYYY-MM | all]      (default 2026-10-01)
    python chart_trail.py all 2026-09     (every month from 19 Feb, opens on September)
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
N, LENGTH = 15, 34
SPAN = N * 60_000
FEE, LOTS = ema5.FEE, ema5.LOTS


def net(p, x):
    return x - p - (p + x) * FEE


def trail(minutes, ts, pos, entry_ms, p, stop, target, lows):
    """→ dict(exit, exit_ms, arm_ms, steps=[(ms, level)]) or status open"""
    cur, arm, steps = stop, None, [(entry_ms, stop)]
    for k in range(pos[entry_ms], len(ts)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        if lo <= cur:
            return {"exit": cur, "exit_ms": t, "arm_ms": arm, "steps": steps}
        if arm is None and h >= target:
            arm = t
            cur = max(cur, p)
            steps.append((t + 60_000, cur))
        if arm is not None and (t + 60_000) % SPAN == 0:
            ck = t + 60_000 - SPAN
            if ck in lows and lows[ck] > cur:
                cur = lows[ck]
                steps.append((t + 60_000, cur))
    return {"exit": None, "exit_ms": None, "arm_ms": arm, "steps": steps, "last": minutes[ts[-1]][3]}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    first = sys.argv[1] if len(sys.argv) > 1 else "2026-10-01"
    default_month = sys.argv[2] if len(sys.argv) > 2 else first[:7]
    if first == "all":
        show_from = int(START["xau"].timestamp() * 1000)
    else:
        show_from = int((datetime.fromisoformat(first).replace(tzinfo=UTC) - timedelta(hours=5, minutes=30)).timestamp() * 1000)
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    ts = sorted(gold)
    pos = {t: i for i, t in enumerate(ts)}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    start = int(START["xau"].timestamp() * 1000)
    ema5.ALPHA, ema5.STEP = D(2) / D(LENGTH + 1), SPAN
    try:
        cs = candles(gold, N, True)
        em = ema5.ema(cs)
        ready, _, _ = ema5.scan(cs, em, s)
        lows = {cs[i][0]: min(cs[j][1][2] for j in range(i - 2, i + 1)) for i in range(2, len(cs))}
        rows, busy, busy_t, own, months = [], -1, -1, [], {}
        for r in ready:
            if r["side"] != "long" or r["entry_ms"] < start:
                continue
            tr = ema5.step_trade(ema5.open_trade(r, s, False), gold)
            if tr["status"] not in ("win", "loss"):
                continue
            p, stop, tgt = D(tr["entry"]), D(tr["stop"]), D(tr["target"])
            tl = trail(gold, ts, pos, tr["entry_ms"], p, stop, tgt, lows)
            # the trail with its own one-at-a-time entries (from the show month on)
            if r["entry_ms"] > busy_t and tl["exit"] is not None and r["entry_ms"] >= show_from:
                own.append(net(p, tl["exit"]))
                busy_t = tl["exit_ms"]
            elif r["entry_ms"] > busy_t and tl["exit"] is None and r["entry_ms"] >= show_from:
                own.append(net(p, tl["last"]))
                busy_t = 10**15
            if r["entry_ms"] <= busy:
                continue
            busy = tr["exit_ms"]
            n1 = net(p, D(tr["exit"]))
            x2 = tl["exit"] if tl["exit"] is not None else tl["last"]
            n2 = net(p, x2)
            mth = datetime.fromtimestamp((r["entry_ms"] + 19_800_000) / 1000, UTC).strftime("%Y-%m")
            m = months.setdefault(mth, {"trades": 0, "usd1": D(0), "usd2": D(0)})
            m["trades"] += 1
            m["usd1"] += n1 * LOTS
            m["usd2"] += n2 * LOTS
            if r["entry_ms"] < show_from:
                continue
            rows.append({"entry_ms": tr["entry_ms"], "entry": str(p), "stop": str(stop), "target": str(tgt), "risk": str(p - stop),
                         "status": tr["status"], "exit": tr["exit"], "exit_ms": tr["exit_ms"],
                         "net1": str(round(n1, 2)), "r1": round(float(n1 / (p - stop)), 2),
                         "t_exit": str(x2), "t_exit_ms": tl["exit_ms"], "t_open": tl["exit"] is None, "arm_ms": tl["arm_ms"],
                         "net2": str(round(n2, 2)), "r2": round(float(n2 / (p - stop)), 2),
                         "steps": [(ms, str(v)) for ms, v in tl["steps"]],
                         "gap_ms": r["gap_ms"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "gaps": r["gaps"],
                         "share": round(float(r["share"]) * 100)})
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    t1 = sum((D(x["net1"]) for x in rows), D(0))
    t2 = sum((D(x["net2"]) for x in rows), D(0))
    reached = [x for x in rows if x["arm_ms"]]
    summary = {"trades": len(rows), "wins1": sum(x["status"] == "win" for x in rows),
               "net1": str(round(t1, 2)), "usd1": str(round(t1 * LOTS, 2)), "net2": str(round(t2, 2)), "usd2": str(round(t2 * LOTS, 2)),
               "reached": len(reached), "better": sum(D(x["net2"]) > D(x["net1"]) for x in reached),
               "worse": sum(D(x["net2"]) < D(x["net1"]) for x in reached),
               "own_trades": len(own), "own_net": str(round(sum(own, D(0)), 2)), "own_usd": str(round(sum(own, D(0)) * LOTS, 2)),
               "from_ms": show_from, "to_ms": ts[-1],
               "months": {k: {"trades": v["trades"], "usd1": round(float(v["usd1"]), 2), "usd2": round(float(v["usd2"]), 2)} for k, v in sorted(months.items())}}
    pad = 40 * SPAN
    data = {"candles": [{"time": t // 1000, "open": float(b[0]), "high": float(b[1]), "low": float(b[2]), "close": float(b[3])} for t, b in cs if t >= show_from - pad],
            "ema": [{"time": t // 1000, "value": float(round(e, 2))} for (t, _), e in zip(cs, em) if t >= show_from - pad],
            "trades": rows, "summary": summary, "default_month": default_month}
    html = (HERE / "chart_trail_template.html").read_text(encoding="utf-8").replace("/*DATA*/null", json.dumps(data))
    p = OUT / f"chart_trail_{first}.html"
    p.write_text(html, encoding="utf-8")
    print("written", p)
    for k, v in summary["months"].items():
        print(f"  {k}  {v['trades']:>3} trades  1R ${v['usd1']:>8}  trail ${v['usd2']:>8}  diff ${v['usd2'] - v['usd1']:+.2f}")
    for x in rows:
        print(f"  {ema5.hm(x['entry_ms'])} {datetime.fromtimestamp((x['entry_ms'] + 19_800_000) / 1000, UTC):%m-%d}  {x['status']:<4} 1R {x['net1']:>7} ({x['r1']:+.2f}R)  trail {x['net2']:>7} ({x['r2']:+.2f}R){' open' if x['t_open'] else ''}  diff {D(x['net2']) - D(x['net1']):+.2f}")


if __name__ == "__main__":
    main()
