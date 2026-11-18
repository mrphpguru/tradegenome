"""EMA5 0.6 mirrored for buys (owner 2026-11-01: "forget everything, come to basics: what works in the sell, just
reverse it for the buy; give a report, we will refine from there").

The sell rule 0.6 (47 §10.19), mirrored: a candle whose HIGH is more than 1 point BELOW the EMA(5) arms a buy (any
number of gap candles); the return candle is the first GREEN candle with ≥ 45 % of its body ABOVE the EMA; cancel
while waiting: a close ≥ 0.25 BELOW the last gap candle's LOW; confirm: the next candle closes ≥ 0.35 ABOVE the
return candle's close; entry at the next candle's open; stop = the LOWEST low from the first gap candle to the
confirm candle − 1 (void if not below the entry); target 1 × risk; one trade at a time. The live engine's own code
(alerts/ema5.py scan + open_trade + step_trade) runs both sides, so the buy is the exact mirror of the sell.

Gold: stored history 19 Feb – 10 Oct (development / validation / holdout) + the live recordings 13 Oct – now
(forward), 3M candles as the live engine builds them. Silver and natural gas: their stored 1M history, point values
scaled by median price / 4200 (as REPORT §7). Fees 0.01 % per fill; gold $ at 0.40 lots.

    python mirror.py      (writes ../results/mirror.json)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, m3_of, minutes_of, settings_for  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402

IST_MS = 19_800_000


def trades(minutes, m3, s, side, start_ms):
    """one side, one trade at a time, as ema5.past: closed trades with R"""
    em = ema5.ema(m3)
    ready, _, _ = ema5.scan(m3, em, s)
    out, busy = [], -1
    for r in ready:
        if r["side"] != side or r["entry_ms"] < start_ms or r["entry_ms"] <= busy:
            continue
        tr = ema5.step_trade(ema5.open_trade(r, s, False), minutes)
        if tr["status"] == "void":
            continue
        if tr["status"] not in ("win", "loss"):  # never resolved before the data ends (or a data hole): not counted, not blocking
            print(f"   unresolved {side} trade at {datetime.fromtimestamp(r['entry_ms'] / 1000, UTC)} entry {tr.get('entry')} stop {tr.get('stop')} target {tr.get('target')}")
            continue
        busy = tr["exit_ms"]
        p, x = D(tr["entry"]), D(tr["exit"])
        risk = abs(D(tr["stop"]) - p)
        # exact, not tr["net_pts"]: that is rounded to 0.01, which distorts natural gas (risk ~0.03)
        n = (x - p if side == "long" else p - x) - (p + x) * ema5.FEE
        out.append({"entry_ms": tr["entry_ms"], "won": tr["status"] == "win", "net_pts": n,
                    "r": float(n / risk), "risk_pct": float(risk / p * 100)})
    return out


def summ(tr, usd=False):
    n = len(tr)
    if not n:
        return {"trades": 0}
    r = [t["r"] for t in tr]
    gw, gl = sum(x for x in r if x > 0), -sum(x for x in r if x <= 0)
    out = {"trades": n, "won_pct": round(100 * sum(t["won"] for t in tr) / n, 1), "avg_r": round(sum(r) / n, 3),
           "total_r": round(sum(r), 1), "pf": round(gw / gl, 2) if gl else None}
    if usd:
        out["net_usd"] = float(round(sum((t["net_pts"] for t in tr), D(0)) * ema5.LOTS, 2))
    return out


def month(ms):
    return datetime.fromtimestamp((ms + IST_MS) / 1000, UTC).strftime("%Y-%m")


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    res = {}
    # gold: stored history + live recordings, the live engine's candles and settings
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    m3 = ema5.m3_candles(gold)
    base = ema5.settings_of(ema5.RULE_06)
    sides = {"BUY (mirror)": ("long", base | {"sells": False, "buys": True}), "SELL (0.6)": ("short", base)}
    P = ip.get("xau").periods
    bounds = [("development", P["development"][0], P["development"][1]), ("validation", P["validation"][0], P["validation"][1]),
              ("holdout", P["holdout"][0], datetime(2026, 10, 11, tzinfo=UTC)), ("forward (live recordings)", datetime(2026, 10, 11, tzinfo=UTC), None)]
    start = int(START["xau"].timestamp() * 1000)
    g = {}
    for name, (side, s) in sides.items():
        tr = trades(gold, m3, s, side, start)
        per = {}
        for pn, a, b in bounds:
            lo, hi = int(a.timestamp() * 1000), int(b.timestamp() * 1000) if b else 10**15
            per[pn] = summ([t for t in tr if lo <= t["entry_ms"] < hi], usd=True)
        months = {}
        for t in tr:
            months.setdefault(month(t["entry_ms"]), []).append(t)
        g[name] = {"all": summ(tr, usd=True), "periods": per, "months": {k: summ(v, usd=True) for k, v in sorted(months.items())},
                   "median_risk_pct": round(sorted(t["risk_pct"] for t in tr)[len(tr) // 2], 3) if tr else None}
        print(f"\nGOLD {name}: {g[name]['all']} · median stop {g[name]['median_risk_pct']} %")
        for pn, v in per.items():
            print(f"   {pn:<26} {v}")
    print("\nGOLD month by month (IST): BUY mirror | SELL 0.6")
    for mth in sorted(set(g["BUY (mirror)"]["months"]) | set(g["SELL (0.6)"]["months"])):
        b, s_ = g["BUY (mirror)"]["months"].get(mth, {}), g["SELL (0.6)"]["months"].get(mth, {})
        print(f"   {mth}  BUY {b.get('trades', 0):>3} · {b.get('won_pct')}% · ${b.get('net_usd')}   |   SELL {s_.get('trades', 0):>3} · {s_.get('won_pct')}% · ${s_.get('net_usd')}")
    res["xau"] = g
    for mk in ("xag", "natgas"):
        minutes = minutes_of(mk)
        s, k = settings_for(minutes)
        m3x = m3_of(minutes)
        x = {}
        for name, side in (("BUY (mirror)", "long"), ("SELL (0.6)", "short")):
            tr = trades(minutes, m3x, s | ({"sells": False, "buys": True} if side == "long" else {}), side, int(START[mk].timestamp() * 1000))
            months = {}
            for t in tr:
                months.setdefault(month(t["entry_ms"]), []).append(t["r"])
            x[name] = {"all": summ(tr), "months_r": {k2: round(sum(v), 1) for k2, v in sorted(months.items())}}
            print(f"\n{mk.upper()} {name}: {x[name]['all']} | months R {x[name]['months_r']}")
        res[mk] = x
    (HERE.parent / "results" / "mirror.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main()
