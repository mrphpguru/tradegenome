"""EMA buy on reverse 0.1 · chart of the current month (owner 2026-11-01: "show me on chart on current months so that
i can visualize it"). Experiment only: writes one self-contained page, results/chart_<from>.html; Sentinel untouched.

Candles: gold 1M from the stored history (storage/bot-backtest/xau_usdt_1m.json, to 10 Oct) and the live recorder
(storage/bot-sentinel/live/1m, from 13 Oct), built into 3M candles by the live engine (alerts/ema5.py m3_candles);
sell setups by the live engine's scan with rule 0.6 (sells only). The buy rule (REPORT.md §5) on top:
  sell enters at its entry candle's open p; sell stop S = setup high + 1; risk = S − p
  price reaches S before p − risk  → buy trigger at S (the minute's open if above)
  filter: the last closed 1H candle closed above its 1H EMA(20)
  buy stop p, target buy + (buy − p); the fill minute's low at the stop = the stop; one buy at a time.

    python chart_month.py [YYYY-MM-DD]     (default: the 1st of the current month)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
MAIN = Path(r"D:\laragon\www\tradegenome")
sys.path.insert(0, str(MAIN))

from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
FEE, LOTS = ema5.FEE, ema5.LOTS
A20 = D(2) / D(21)
MIN = 60_000


def load_minutes(since_ms: int) -> dict[int, tuple]:
    rows = json.loads((MAIN / "storage/bot-backtest/xau_usdt_1m.json").read_text())["rows"]
    out = {int(r["time"]): tuple(D(str(r[k])) for k in ("open", "high", "low", "close")) for r in rows if int(r["time"]) >= since_ms}
    now = datetime.now(UTC)
    days = (now - datetime.fromtimestamp(since_ms / 1000, UTC)).days + 2
    live = ema5.recent_minutes(now, days=days, root=MAIN / "storage/bot-sentinel/live/1m")
    out.update({t: v for t, v in live.items() if t >= since_ms and t not in out})
    return out


def hour_filter(minutes: dict) -> dict[int, bool]:
    """hour open ms → the closed 1H candle before it closed above its EMA(20)"""
    closes = {}
    for t in sorted(minutes):
        closes[t - t % 3_600_000] = minutes[t][3]
    ok, e, prev = {}, None, None
    for h in sorted(closes):
        if prev is not None:
            ok[h] = prev[0] > prev[1]
        e = closes[h] if e is None else e + A20 * (closes[h] - e)
        prev = (closes[h], e)
    return ok


def net(entry, exit_):
    return exit_ - entry - (entry + exit_) * FEE


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    now = datetime.now(UTC)
    first = sys.argv[1] if len(sys.argv) > 1 else now.strftime("%Y-%m-01")
    show_from = int((datetime.fromisoformat(first).replace(tzinfo=UTC) - timedelta(hours=5, minutes=30)).timestamp() * 1000)
    warm = show_from - 10 * 86_400_000
    minutes = load_minutes(warm)
    ts = sorted(minutes)
    m3 = ema5.m3_candles(minutes)
    em = ema5.ema(m3)
    hf = hour_filter(minutes)
    s = ema5.settings_of(ema5.RULE_06)
    ready, _, _ = ema5.scan(m3, em, s)
    sells, buys, free = [], [], -1
    for r in ready:
        if r["side"] != "short" or r["entry_ms"] < show_from or r["entry_ms"] not in minutes:
            continue
        p = minutes[r["entry_ms"]][0]
        sx = r["setup_extreme"] + 1
        risk = sx - p
        sell = {"gap_ms": r["gap_ms"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "entry_ms": r["entry_ms"], "entry": str(p),
                "stop": str(sx), "target": str(p - risk), "result": "void" if risk <= 0 else "open"}
        sells.append(sell)
        if risk <= 0:
            continue
        trig = None
        for t in (x for x in ts if x >= r["entry_ms"]):
            o, h, lo, c = minutes[t]
            if h >= sx:
                trig = (t, max(sx, o))
                sell |= {"result": "stopped", "end_ms": t}
                break
            if lo <= p - risk:
                sell |= {"result": "target", "end_ms": t}
                break
        if not trig:
            continue
        t0, bp = trig
        hour = t0 - t0 % 3_600_000
        passes = hf.get(hour, False)
        b = {"sell_entry_ms": r["entry_ms"], "gap_ms": r["gap_ms"], "trigger_ms": t0, "entry": str(bp), "stop": str(p),
             "target": str(bp + (bp - p)), "risk": str(round(bp - p, 2)), "filter": passes, "skipped": False, "status": "open"}
        if not passes:
            b["status"] = "filtered"
        elif t0 <= free:
            b["skipped"], b["status"] = True, "skipped"
        if b["status"] == "open" or b["status"] == "skipped":
            stop, tgt = p, bp + (bp - p)
            if minutes[t0][2] <= stop:
                b |= {"status": "loss", "exit": str(stop), "exit_ms": t0}
            else:
                for t in (x for x in ts if x > t0):
                    o, h, lo, c = minutes[t]
                    if lo <= stop:
                        b |= {"status": "loss", "exit": str(stop), "exit_ms": t}
                        break
                    if h >= tgt:
                        b |= {"status": "win", "exit": str(tgt), "exit_ms": t}
                        break
            if b.get("exit") is not None:
                n = net(bp, D(b["exit"]))
                b |= {"net_pts": str(round(n, 2)), "net_usd": str(round(n * LOTS, 2))}
            if b["skipped"]:
                b["status"] = "skipped"
            elif b["status"] in ("win", "loss", "open"):
                free = b.get("exit_ms", 10**15)
        buys.append(b)
    taken = [b for b in buys if b["status"] in ("win", "loss")]
    tot = sum((D(b["net_pts"]) for b in taken), D(0))
    summary = {"buys": len(taken), "wins": sum(b["status"] == "win" for b in taken), "net_pts": str(round(tot, 2)),
               "net_usd": str(round(tot * LOTS, 2)), "filtered": sum(b["status"] == "filtered" for b in buys),
               "skipped": sum(b["status"] == "skipped" for b in buys), "open": sum(b["status"] == "open" for b in buys),
               "sells": len(sells), "sells_stopped": sum(x["result"] == "stopped" for x in sells),
               "from_ms": show_from, "to_ms": ts[-1], "history_end_ms": max(t for t in ts if t < int(datetime(2026, 10, 11, tzinfo=UTC).timestamp() * 1000))}
    candles = [{"time": t // 1000, "open": float(b[0]), "high": float(b[1]), "low": float(b[2]), "close": float(b[3])}
               for t, b in m3 if t >= show_from - 3 * 3_600_000]
    emas = [{"time": t // 1000, "value": float(round(e, 2))} for (t, _), e in zip(m3, em) if t >= show_from - 3 * 3_600_000]
    data = {"candles": candles, "ema": emas, "sells": sells, "buys": buys, "summary": summary}
    html = (HERE / "chart_template.html").read_text(encoding="utf-8").replace("/*DATA*/null", json.dumps(data))
    p = OUT / f"chart_{first}.html"
    p.write_text(html, encoding="utf-8")
    print("written", p, json.dumps(summary))


if __name__ == "__main__":
    main()
