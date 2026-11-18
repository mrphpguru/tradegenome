"""Multi-timeframe trend buy (5M · 15M · 1H) — the pre-registered one-time test (REPORT.md §8.1).

  1H   last closed 1H candle closed above its EMA(20), and that EMA(20) is above its value 3 closed 1H candles ago
  15M  a 15M candle closes with low ≤ its EMA(20) and close > its EMA(50) → armed for the next six 5M candles;
       pullback low = lowest low since that 15M candle opened
  5M   while armed: a 5M close above the highest high of the previous three 5M candles, above the 15M EMA(20), with
       the 1H condition still true → buy at the next 5M open; a 5M close below the 15M EMA(50) ends the watch
  stop pullback low − 0.025 % of price (no trade if risk < 0.10 % of price); target 1.5R (1R, 2R reported);
  one trade at a time; both levels in one minute = the stop; the entry minute counts in full; 0.01 % per fill.

    python mtf_buy.py      (gold, silver, natural gas; writes ../results/mtf_buy.json)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import FEE, START, minutes_of  # noqa: E402

MIN = 60_000
TF = {"5m": 5 * MIN, "15m": 15 * MIN, "1h": 60 * MIN}
BUF, MIN_RISK = D("0.00025"), D("0.0010")
TARGETS = {"1R": D(1), "1.5R": D("1.5"), "2R": D(2)}


def bars(minutes, span):
    b = {}
    for t in sorted(minutes):
        o, h, lo, c = minutes[t]
        k = t - t % span
        if k in b:
            x = b[k]
            x[1], x[2], x[3] = max(x[1], h), min(x[2], lo), c
        else:
            b[k] = [o, h, lo, c]
    return sorted(b.items())


def emas(bs, n):
    a, e, out = D(2) / D(n + 1), None, []
    for _, (o, h, lo, c) in bs:
        e = c if e is None else e + a * (c - e)
        out.append(e)
    return out


def candidates(minutes, use_1h=True):
    """every entry the rule makes (before one-at-a-time): (entry minute ms, entry price, stop)"""
    b5, b15, b1h = bars(minutes, TF["5m"]), bars(minutes, TF["15m"]), bars(minutes, TF["1h"])
    e15_20, e15_50, e1h = emas(b15, 20), emas(b15, 50), emas(b1h, 20)
    close15 = {t + TF["15m"]: i for i, (t, _) in enumerate(b15)}  # close time → index
    h_by_close = {t + TF["1h"]: i for i, (t, _) in enumerate(b1h)}
    ts = sorted(minutes)
    out, last15, last1h, armed = [], None, None, None
    for j, (t5, (o, h, lo, c)) in enumerate(b5):
        T = t5 + TF["5m"]
        if T in h_by_close:
            last1h = h_by_close[T]
        up = (last1h is not None and last1h >= 3 and b1h[last1h][1][3] > e1h[last1h] and e1h[last1h] > e1h[last1h - 3]) if use_1h else True
        if T in close15:
            i = close15[T]
            last15 = i
            bo, bh, bl, bc = b15[i][1]
            if up and bl <= e15_20[i] and bc > e15_50[i]:
                armed = {"until": T + 6 * TF["5m"], "low": min(bl, armed["low"]) if armed else bl}
                continue  # the 5M candle closing with the arming 15M candle is part of the pullback, not a trigger
        if not armed or last15 is None:
            continue
        if T > armed["until"]:
            armed = None
            continue
        armed["low"] = min(armed["low"], lo)
        if c < e15_50[last15]:
            armed = None
            continue
        if j >= 3 and c > max(b5[j - k][1][1] for k in (1, 2, 3)) and c > e15_20[last15] and up:
            nxt = next((x for x in ts[bisect(ts, T):bisect(ts, T) + 5] if x < T + TF["5m"]), None)
            if nxt is not None:
                p = minutes[nxt][0]
                stop = armed["low"] - p * BUF
                if p - stop >= p * MIN_RISK:
                    out.append((nxt, p, stop))
            armed = None
    return out, ts


def bisect(ts, t):
    import bisect as bs
    return bs.bisect_left(ts, t)


def run(minutes, ts, cands, tgt, start_ms):
    pos = {t: i for i, t in enumerate(ts)}
    trades, free = [], -1
    for t, p, stop in cands:
        if t < start_ms:
            continue
        k0 = pos[t]
        if k0 <= free:
            continue
        risk = p - stop
        tp = p + risk * TARGETS[tgt]
        hit = None
        for k in range(k0, len(ts)):
            o, h, lo, c = minutes[ts[k]]
            if lo <= stop:
                hit = (k, stop, False)
                break
            if h >= tp:
                hit = (k, tp, True)
                break
        if hit is None:
            continue
        r = (hit[1] - p - (p + hit[1]) * FEE) / risk
        trades.append({"t": t, "exit_k": hit[0], "won": hit[2], "r": float(r), "risk_pct": float(risk / p * 100)})
        free = hit[0]
    return trades


def summ(tr):
    n = len(tr)
    if not n:
        return {"trades": 0}
    r = [x["r"] for x in tr]
    gw, gl = sum(x for x in r if x > 0), -sum(x for x in r if x <= 0)
    return {"trades": n, "won_pct": round(100 * sum(x["won"] for x in tr) / n, 1), "avg_r": round(sum(r) / n, 3),
            "total_r": round(sum(r), 1), "pf": round(gw / gl, 2) if gl else None,
            "median_risk_pct": round(sorted(x["risk_pct"] for x in tr)[n // 2], 3)}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    out = {"rule": "REPORT §8.1", "pass_line": "1.5R: avg net R > 0 on gold, silver and natural gas, each >= 30 trades", "markets": {}}
    for mk in ("xau", "xag", "natgas"):
        minutes = minutes_of(mk)
        start = int(START[mk].timestamp() * 1000)
        cands, ts = candidates(minutes)
        ctrl, _ = candidates(minutes, use_1h=False)
        mid = start + (ts[-1] - start) // 2
        res = {}
        for tgt in TARGETS:
            tr = run(minutes, ts, cands, tgt, start)
            months = {}
            for x in tr:
                months.setdefault(datetime.fromtimestamp(x["t"] / 1000, UTC).strftime("%Y-%m"), []).append(x["r"])
            res[tgt] = {**summ(tr), "half1": summ([x for x in tr if x["t"] < mid]), "half2": summ([x for x in tr if x["t"] >= mid]),
                        "by_month_r": {k: round(sum(v), 1) for k, v in sorted(months.items())},
                        "control_no_1h": summ(run(minutes, ts, ctrl, tgt, start))}
            s = res[tgt]
            print(f"{mk:<7} {tgt:<5} {s.get('trades'):>4} trades won {s.get('won_pct')}% avg {s.get('avg_r')}R total {s.get('total_r')}R PF {s.get('pf')} "
                  f"risk~{s.get('median_risk_pct')}% | halves {s['half1'].get('avg_r')} / {s['half2'].get('avg_r')} | no-1H control: "
                  f"{s['control_no_1h'].get('trades')} · {s['control_no_1h'].get('avg_r')}R | {s['by_month_r']}")
        out["markets"][mk] = res
    p = {mk: out["markets"][mk]["1.5R"] for mk in out["markets"]}
    out["verdict"] = "PASS" if all(x["trades"] >= 30 and x["avg_r"] > 0 for x in p.values()) else "FAIL"
    print("VERDICT (pre-registered, 1.5R on all three):", out["verdict"])
    (HERE.parent / "results" / "mtf_buy.json").write_text(json.dumps(out, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
