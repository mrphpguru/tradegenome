"""The EMA buy 15M rule 1.0 mirrored for sells (owner 2026-11-01: "create same rule test for sell side, I think it
gives good result, just test in experiment"). REPORT §19.

Fixed before the run (the rule was chosen on the buy side; the sell side was never used to pick it):
  15M candles, EMA(34); gap = a candle whose LOW is more than 1 above the EMA; return = the first RED candle with
  ≥ 45 % of its body below the EMA (a close ≥ 0.25 above the last gap candle's high cancels); confirm = the next
  candle closes ≥ 0.35 below the return close; entry at the next open; stop = the highest high from the first gap
  candle to the confirm + 1 (void if not above the entry); skip if the stop is more than 4 × ATR(14) above the entry;
  exit: at 1R the stop moves to the entry, then at each 15M close down to the highest high of the last three candles.
  One trade at a time; skips and voids do not block.
  Pass line (pre-registered): average net R > 0 on gold AND on at least one of silver / natural gas, ≥ 30 trades each.
Reported beside it: the same with a 1R target, without the skip, the buy rule (same code, long side) and buy + sell.
Gold: history 19 Feb – 10 Oct + live recordings; silver / natural gas: history, point values scaled by price;
$ gold-equivalent (points × 4200 / median price × 0.40 lots).

    python sell_mirror.py      (writes ../results/sell_mirror.json)
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import START  # noqa: E402
from cap_study import market  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
SPAN = 900_000
ALPHA = D(2) / D(35)
FEE = ema5.FEE
IST_MS = 19_800_000


def prepare(minutes, s, gold):
    bars = ema5.m3_candles(minutes, SPAN)
    if not gold:  # silver / natural gas: no gold session filter (as the research's tf_compare candles)
        b = {}
        for t in sorted(minutes):
            o, h, lo, c = minutes[t]
            k = t - t % SPAN
            if k in b:
                x = b[k]
                x[1], x[2], x[3], x[4] = max(x[1], h), min(x[2], lo), c, x[4] + 1
            else:
                b[k] = [o, h, lo, c, 1]
        bars = [(k, tuple(v[:4])) for k, v in sorted(b.items()) if v[4] == 15]
    em = ema5.ema(bars, ALPHA)
    ready, _, _ = ema5.scan(bars, em, s, SPAN)
    idx = {t: i for i, (t, _) in enumerate(bars)}
    out = []
    for r in ready:
        ci = idx[r["conf_ms"]]
        rng = [bars[j][1][1] - bars[j][1][2] for j in range(max(0, ci - 13), ci + 1)]
        out.append((r, sum(rng) / len(rng)))
    lows = {bars[i][0]: min(bars[j][1][2] for j in range(i - 2, i + 1)) for i in range(2, len(bars))}
    highs = {bars[i][0]: max(bars[j][1][1] for j in range(i - 2, i + 1)) for i in range(2, len(bars))}
    return out, lows, highs


def walk(minutes, ts, k0, p, stop, short, levels, trail):
    risk = (stop - p) if short else (p - stop)
    tgt = p - risk if short else p + risk
    cur, armed = stop, False
    for k in range(k0, len(ts)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        if (h >= cur) if short else (lo <= cur):
            return cur, t
        if not armed and ((lo <= tgt) if short else (h >= tgt)):
            if not trail:
                return tgt, t
            armed = True
            cur = min(cur, p) if short else max(cur, p)
        if armed and (t + 60_000) % SPAN == 0:
            v = levels.get(t + 60_000 - SPAN)
            if v is not None and ((v < cur) if short else (v > cur)):
                cur = v
    return None


def run(minutes, ts, pos, sets, lows, highs, s, start, scale, side, skip, trail):
    short = side == "short"
    buf = D(s["stop_buffer"])
    out, busy = [], -1
    for r, atr in sets:
        e = r["entry_ms"]
        if r["side"] != side or e < start or e <= busy or e not in minutes:
            continue
        p = minutes[e][0]
        stop = r["setup_extreme"] + buf if short else r["setup_extreme"] - buf
        risk = (stop - p) if short else (p - stop)
        if risk <= 0 or (skip and risk > 4 * atr):
            continue
        res = walk(minutes, ts, pos[e], p, stop, short, highs if short else lows, trail)
        if res is None:
            continue
        x, t = res
        busy = t
        n = ((p - x) if short else (x - p)) - (p + x) * FEE
        out.append({"entry_ms": e, "exit_ms": t, "r": float(n / risk), "usd": float(n / scale * D("0.4")), "won": n > 0})
    return out


def summ(tr):
    if not tr:
        return {"trades": 0}
    eq = peak = dd = 0.0
    months = {}
    for t in sorted(tr, key=lambda x: x["exit_ms"]):
        eq += t["usd"]
        peak, dd = max(peak, eq), max(dd, peak - eq)
        k = datetime.fromtimestamp((t["entry_ms"] + IST_MS) / 1000, UTC).strftime("%Y-%m")
        months[k] = months.get(k, 0) + t["usd"]
    r = [t["r"] for t in tr]
    gw, gl = sum(x for x in r if x > 0), -sum(x for x in r if x <= 0)
    return {"trades": len(tr), "won_pct": round(100 * sum(t["won"] for t in tr) / len(tr), 1), "avg_r": round(sum(r) / len(r), 3),
            "pf": round(gw / gl, 2) if gl else None, "net_usd": round(eq, 2), "worst_month": round(min(months.values()), 2),
            "max_dd": round(dd, 2), "months_pos": f"{sum(v > 0 for v in months.values())}/{len(months)}",
            "months": {k: round(v, 2) for k, v in sorted(months.items())}}


VARIANTS = {"SELL rule (skip 4 ATR + trail)": ("short", True, True), "SELL 1R target + skip": ("short", True, False),
            "SELL trail, no skip": ("short", False, True), "SELL 1R target, no skip": ("short", False, False),
            "BUY rule 1.0 (reference)": ("long", True, True)}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    res = {}
    for mk in ("xau", "xag", "natgas"):
        m, s, scale = market(mk)
        ts = sorted(m)
        pos = {t: i for i, t in enumerate(ts)}
        sets, lows, highs = prepare(m, s, mk == "xau")
        start = int(START[mk].timestamp() * 1000)
        runs = {k: run(m, ts, pos, sets, lows, highs, s, start, scale, *v) for k, v in VARIANTS.items()}
        res[mk] = {k: summ(v) for k, v in runs.items()}
        res[mk]["BUY + SELL rules together"] = summ(runs["BUY rule 1.0 (reference)"] + runs["SELL rule (skip 4 ATR + trail)"])
        if mk == "xau":
            from bots.tradegenome_sentinel.instrument import profile as ip
            P = ip.get("xau").periods
            per = {}
            for name, (a, b) in (("development", P["development"]), ("validation", P["validation"]), ("holdout", P["holdout"])):
                lo, hi = int(a.timestamp() * 1000), int(b.timestamp() * 1000) if b else int(datetime(2026, 10, 11, tzinfo=UTC).timestamp() * 1000)
                per[name] = summ([t for t in runs["SELL rule (skip 4 ATR + trail)"] if lo <= t["entry_ms"] < hi])
            per["forward (live recordings)"] = summ([t for t in runs["SELL rule (skip 4 ATR + trail)"] if t["entry_ms"] >= int(datetime(2026, 10, 11, tzinfo=UTC).timestamp() * 1000)])
            res["xau_periods"] = per
    names = list(res["xau"])
    print("trades · won% · avg R · PF · net $ · worst month · max DD · months +   (gold | silver | natural gas)")
    for k in names:
        print(f"\n{k}")
        for mk, lab in (("xau", "gold"), ("xag", "silver"), ("natgas", "natgas")):
            v = res[mk][k]
            print(f"   {lab:<7} {v['trades']:>4} · {v.get('won_pct')}% · {v.get('avg_r', 0):+.3f}R · PF {v.get('pf')} · ${v.get('net_usd')} · {v.get('worst_month')} · {v.get('max_dd')} · {v.get('months_pos')}")
    print("\nGOLD sell rule by period:")
    for k, v in res["xau_periods"].items():
        print(f"   {k:<26} {v['trades']:>3} · {v.get('won_pct')}% · {v.get('avg_r', 0):+.3f}R · ${v.get('net_usd')}")
    print("\nGOLD by month: SELL rule | BUY rule | together")
    for k in res["xau"]["BUY + SELL rules together"]["months"]:
        print(f"   {k}  {res['xau']['SELL rule (skip 4 ATR + trail)']['months'].get(k, 0):>8} | {res['xau']['BUY rule 1.0 (reference)']['months'].get(k, 0):>8} | {res['xau']['BUY + SELL rules together']['months'][k]:>8}")
    g, x, n = (res[mk]["SELL rule (skip 4 ATR + trail)"] for mk in ("xau", "xag", "natgas"))
    ok = g["trades"] >= 30 and g["avg_r"] > 0 and any(v["trades"] >= 30 and v["avg_r"] > 0 for v in (x, n))
    res["verdict"] = "PASS" if ok else "FAIL"
    print("\nVERDICT (pre-registered):", res["verdict"])
    (OUT / "sell_mirror.json").write_text(json.dumps(res, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
