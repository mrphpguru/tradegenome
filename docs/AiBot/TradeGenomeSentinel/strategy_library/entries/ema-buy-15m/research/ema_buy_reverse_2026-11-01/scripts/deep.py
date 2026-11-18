"""EMA buy on reverse · deep diagnosis (owner 2026-11-01: "not satisfied with the result, need to put more brain").

Step 1 of REPORT.md §7. Every gold "failed sell" (an EMA5 0.6 sell setup that reaches its setup stop before its 1R
target) from 19 Feb to 10 Oct 2026 — all gold data, IN-SAMPLE for this rule, used here to understand, not to prove.
The clean test is step 3: silver and natural gas, never read for this rule.

One code path for every market: 1M minutes → complete 3M candles (three minutes each) → alerts/ema5.py scan (rule
0.6, sells; the point thresholds scaled by the market's median price / 4200 so they mean the same share of price).
For each failed sell, the features at the moment price reaches the sell stop and the buy's outcome for three entry
mechanics × three targets (stop always = the sell's entry price; the entry minute's low at the stop = the stop):
  touch   buy at the sell stop when touched (the minute's open if above)                      — rule 0.1
  close   buy at the next 3M open after a 3M candle closes above the sell stop (within 3 candles of the
          touch; cancelled if the stop is reached first)
  retest  after the touch, a limit buy back at the sell stop within 10 3M candles (cancelled if price runs 1R
          above first, or falls to the stop)
Results in R (net points / risk, after 0.01 % per fill), so markets compare.

    python deep.py diagnose              gold buckets (writes ../results/deep_gold_events.csv)
    python deep.py test <market> <rule>  (step 3; the rule is fixed in REPORT.md §7 before this is run)
"""
from __future__ import annotations

import csv
import json
import statistics as stt
import sys
from datetime import UTC, datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
MAIN = Path(r"D:\laragon\www\tradegenome")
sys.path.insert(0, str(MAIN))

from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
FEE = D("0.0001")
STEP, MIN, HOUR = 180_000, 60_000, 3_600_000
FILES = {"xau": MAIN / "storage/bot-backtest/xau_usdt_1m.json",
         "xag": Path(r"D:\laragon\www\tg-silver\storage\bot-sentinel\instruments\xag\cache\xag_usdt_1m.json"),
         "natgas": MAIN / "storage/bot-sentinel/instruments/natgas/cache/natgas_usdt_1m.json"}
FROM = {"xau": datetime(2026, 2, 18, 18, 30, tzinfo=UTC)}  # gold: from the development start (warm-up before)
A20 = D(2) / D(21)


def minutes_of(market):
    rows = json.loads(FILES[market].read_text())["rows"]
    return {int(r["time"]): tuple(D(str(r[k])) for k in ("open", "high", "low", "close")) for r in rows}


def m3_of(minutes):
    b = {}
    for t in sorted(minutes):
        o, h, lo, c = minutes[t]
        k = t - t % STEP
        if k in b:
            x = b[k]
            x[1], x[2], x[3], x[4] = max(x[1], h), min(x[2], lo), c, x[4] + 1
        else:
            b[k] = [o, h, lo, c, 1]
    return [(k, tuple(v[:4])) for k, v in sorted(b.items()) if v[4] == 3]


def tf_trend(minutes, span):
    """bar open ms → (the previous closed bar of `span` ms closed above its EMA(20))"""
    closes = {}
    for t in sorted(minutes):
        closes[t - t % span] = minutes[t][3]
    out, e, prev = {}, None, None
    for h in sorted(closes):
        if prev is not None:
            out[h] = prev[0] > prev[1]
        e = closes[h] if e is None else e + A20 * (closes[h] - e)
        prev = (closes[h], e)
    return out


def settings_for(minutes):
    med = D(str(stt.median(float(v[3]) for v in list(minutes.values())[::50])))
    k = med / D(4200)
    q = lambda x: format((D(x) * k).quantize(D("0.00001")).normalize(), "f")
    s = ema5.settings_of(ema5.RULE_06) | {"min_gap": q("1"), "cancel": q("0.25"), "confirm": q("0.35"), "stop_buffer": q("1")}
    return s, k


def net_r(entry, exit_, risk):
    return (exit_ - entry - (entry + exit_) * FEE) / risk


def walk_buy(minutes, ts, k0, entry, stop, target, first_conservative=True):
    """(exit index, exit price, won) from minute index k0 (the fill minute: its low at the stop = the stop)"""
    o, h, lo, c = minutes[ts[k0]]
    if first_conservative and lo <= stop:
        return k0, stop, False
    for k in range(k0 + 1, len(ts)):
        o, h, lo, c = minutes[ts[k]]
        if lo <= stop:
            return k, stop, False
        if h >= target:
            return k, target, True
    return None


def events(market, start_ms=0, end_ms=None):
    minutes = minutes_of(market)
    ts = sorted(minutes)
    pos = {t: i for i, t in enumerate(ts)}
    m3 = m3_of(minutes)
    em = ema5.ema(m3)
    at3 = {t: i for i, (t, _) in enumerate(m3)}
    s, scale = settings_for(minutes)
    h1, h4 = tf_trend(minutes, HOUR), tf_trend(minutes, 4 * HOUR)
    ready, _, _ = ema5.scan(m3, em, s)
    out = []
    for r in ready:
        if r["side"] != "short" or r["entry_ms"] not in pos or r["entry_ms"] < start_ms or (end_ms and r["entry_ms"] >= end_ms):
            continue
        p = minutes[r["entry_ms"]][0]
        sx = r["setup_extreme"] + D(s["stop_buffer"])
        risk = sx - p
        if risk <= 0:
            continue
        low_seen, trig = p, None
        for k in range(pos[r["entry_ms"]], len(ts)):
            o, h, lo, c = minutes[ts[k]]
            if h >= sx:
                trig = k
                break
            if lo <= p - risk:
                break
            low_seen = min(low_seen, lo)
        if trig is None:
            continue
        t0 = ts[trig]
        c3 = t0 - t0 % STEP
        i3 = at3.get(c3)
        e = {"market": market, "sell_entry_ms": r["entry_ms"], "trigger_ms": t0, "p": p, "S": sx, "risk": risk,
             "risk_pct": float(risk / p * 100), "mins_to_break": (t0 - r["entry_ms"]) // MIN,
             "sell_mfe_r": float((p - low_seen) / risk), "session": session(t0),
             "h1_up": h1.get(t0 - t0 % HOUR), "h4_up": h4.get(t0 - t0 % (4 * HOUR)),
             "ema_dist_r": float((sx - em[i3 - 1]) / risk) if i3 else None,  # the last closed 3M candle's EMA (no look-ahead)
             "trig_close_above": bool(i3 is not None and m3[i3][1][3] > sx)}
        # the three entries
        e["entries"] = {}
        e["entries"]["touch"] = (trig, max(sx, minutes[t0][0]))
        e["entries"]["close"] = None
        if i3 is not None:
            for j in range(i3, min(i3 + 3, len(m3))):
                end_k = pos.get(m3[j][0] + STEP - MIN)
                if end_k is None:
                    break
                if min(minutes[ts[k]][2] for k in range(trig, end_k + 1)) <= p:
                    break
                if m3[j][1][3] > sx and j + 1 < len(m3) and m3[j + 1][0] in pos:
                    e["entries"]["close"] = (pos[m3[j + 1][0]], m3[j + 1][1][0])
                    break
        e["entries"]["retest"] = None
        lim_end = t0 + 10 * STEP
        for k in range(trig + 1, len(ts)):
            if ts[k] > lim_end:
                break
            o, h, lo, c = minutes[ts[k]]
            if lo <= p or h >= sx + risk:
                break
            if lo <= sx:
                e["entries"]["retest"] = (k, min(sx, o))
                break
        e["outcome"] = {}
        for name, ent in e["entries"].items():
            for tgt in ("1R", "1.5R", "2R"):
                if ent is None:
                    continue
                k, bp = ent
                rk = bp - p
                if rk <= 0:
                    continue
                m = {"1R": 1, "1.5R": D("1.5"), "2R": 2}[tgt]
                hit = walk_buy(minutes, ts, k, bp, p, bp + rk * m)
                if hit:
                    e["outcome"][f"{name} {tgt}"] = {"k": k, "exit_k": hit[0], "won": hit[2], "r": float(net_r(bp, hit[1], rk)),
                                                     "pts": float(hit[1] - bp - (bp + hit[1]) * FEE)}
        # acceptance exit: buy on the touch; if the trigger 3M candle closes back at or below the level, out at that close
        if i3 is not None:
            k, bp = e["entries"]["touch"]
            rk = bp - p
            end_k = pos.get(c3 + STEP - MIN)
            for tgt, m in (("1R", 1), ("1.5R", D("1.5"))):
                if rk <= 0 or end_k is None:
                    break
                tp = bp + rk * m
                res = None
                for kk in range(k, end_k + 1):
                    o, h, lo, c = minutes[ts[kk]]
                    if lo <= p:
                        res = (kk, p, False)
                        break
                    if kk > k and h >= tp:
                        res = (kk, tp, True)
                        break
                if res is None:
                    close = m3[i3][1][3]
                    if close <= sx:
                        res = (end_k, close, close > bp)
                    else:
                        hit = walk_buy(minutes, ts, end_k, bp, p, tp, first_conservative=False)
                        res = hit
                if res:
                    e["outcome"][f"touch+acc {tgt}"] = {"k": k, "exit_k": res[0], "won": res[2], "r": float(net_r(bp, res[1], rk)),
                                                        "pts": float(res[1] - bp - (bp + res[1]) * FEE), "scratch": res[0] == end_k and m3[i3][1][3] <= sx}
        out.append(e)
    return out, ts, scale


def session(ms):
    h = datetime.fromtimestamp(ms / 1000, UTC).hour
    return "Asia" if h >= 23 or h < 7 else "London" if h < 12 else "New York" if h < 21 else "other"


def one_at_a_time(evs, key, keep=lambda e: True):
    tr, free = [], -1
    for e in sorted(evs, key=lambda e: e["trigger_ms"]):
        o = e["outcome"].get(key)
        if not o or not keep(e) or o["k"] <= free:
            continue
        tr.append((e, o))
        free = o["exit_k"]
    return tr


def summary(tr):
    n = len(tr)
    if not n:
        return "n=0"
    r = [o["r"] for _, o in tr]
    w = sum(o["won"] for _, o in tr)
    gw, gl = sum(x for x in r if x > 0), -sum(x for x in r if x <= 0)
    return f"n={n:<4} won {100 * w / n:5.1f}%  avg {sum(r) / n:+.3f}R  total {sum(r):+6.1f}R  PF {gw / gl if gl else float('inf'):.2f}"


def bucket(evs, key, feat, edges_or_values, label):
    print(f"\n  {label}  ({key}, every event on its own)")
    for name, test in edges_or_values:
        sel = [e["outcome"][key] for e in evs if key in e["outcome"] and test(e[feat])]
        if not sel:
            continue
        n, w = len(sel), sum(o["won"] for o in sel)
        print(f"    {name:<22} n={n:<4} won {100 * w / n:5.1f}%  avg {sum(o['r'] for o in sel) / n:+.3f}R")


def diagnose():
    sys.stdout.reconfigure(encoding="utf-8")
    evs, ts, _ = events("xau", int(FROM["xau"].timestamp() * 1000))
    mid = int(datetime(2026, 6, 24, tzinfo=UTC).timestamp() * 1000)
    halves = [("Feb–Jun (falling)", [e for e in evs if e["trigger_ms"] < mid]), ("Jun–Oct (mixed/rising)", [e for e in evs if e["trigger_ms"] >= mid])]
    print(f"gold failed sells: {len(evs)}")
    print("\n== entry × target, one buy at a time ==")
    for key in [f"{a} {b}" for a in ("touch", "close", "retest") for b in ("1R", "1.5R", "2R")]:
        print(f"  {key:<12} all: {summary(one_at_a_time(evs, key))}   |  " + "  |  ".join(f"{h}: {summary(one_at_a_time(x, key))}" for h, x in halves))
    for key in ("touch 1R", "close 1R"):
        for hname, x in [("ALL", evs)] + halves:
            print(f"\n==== buckets · {key} · {hname} ====")
            bucket(x, key, "mins_to_break", [("break ≤ 6 min", lambda v: v <= 6), ("7–15", lambda v: 7 <= v <= 15), ("16–45", lambda v: 16 <= v <= 45), ("> 45", lambda v: v > 45)], "how fast the sell failed")
            bucket(x, key, "sell_mfe_r", [("sell never moved (<0.25R)", lambda v: v < 0.25), ("0.25–0.6R", lambda v: 0.25 <= v < 0.6), ("≥ 0.6R first", lambda v: v >= 0.6)], "how far the sell went first")
            bucket(x, key, "trig_close_above", [("3M closed above", lambda v: v), ("3M closed back below", lambda v: not v)], "acceptance above the level")
            bucket(x, key, "h1_up", [("1H up", lambda v: v is True), ("1H down", lambda v: v is False)], "1H trend")
            bucket(x, key, "h4_up", [("4H up", lambda v: v is True), ("4H down", lambda v: v is False)], "4H trend")
            bucket(x, key, "session", [(s, (lambda s: lambda v: v == s)(s)) for s in ("Asia", "London", "New York", "other")], "session")
            bucket(x, key, "risk_pct", [("risk < 0.2 %", lambda v: v < 0.2), ("0.2–0.35 %", lambda v: 0.2 <= v < 0.35), ("≥ 0.35 %", lambda v: v >= 0.35)], "stop size")
            bucket(x, key, "ema_dist_r", [("level < 0.5R above EMA", lambda v: v is not None and v < 0.5), ("0.5–1R", lambda v: v is not None and 0.5 <= v < 1), ("≥ 1R", lambda v: v is not None and v >= 1)], "level vs EMA")
    with open(OUT / "deep_gold_events.csv", "w", newline="", encoding="utf-8") as fh:
        cols = ["trigger_ms", "risk_pct", "mins_to_break", "sell_mfe_r", "session", "h1_up", "h4_up", "ema_dist_r", "trig_close_above", "touch 1R", "close 1R"]
        w = csv.writer(fh)
        w.writerow(cols)
        for e in evs:
            w.writerow([e[c] for c in cols[:9]] + [e["outcome"].get(k, {}).get("r") for k in cols[9:]])


START = {"xau": datetime(2026, 2, 18, 18, 30, tzinfo=UTC), "xag": datetime(2026, 2, 1, tzinfo=UTC),
         "natgas": datetime(2026, 4, 8, tzinfo=UTC)}
RULE_02 = ("touch 1R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5)


def test():
    """REPORT §7.3: rule 0.2 once on silver and natural gas; gold from the same code as the check."""
    sys.stdout.reconfigure(encoding="utf-8")
    key, keep = RULE_02
    res = {}
    for mk in ("xau", "xag", "natgas"):
        evs, ts, scale = events(mk, int(START[mk].timestamp() * 1000))
        tr = one_at_a_time(evs, key, keep)
        base = one_at_a_time(evs, key)
        r = [o["r"] for _, o in tr]
        months = {}
        for e, o in tr:
            months.setdefault(datetime.fromtimestamp(e["trigger_ms"] / 1000, UTC).strftime("%Y-%m"), []).append(o["r"])
        res[mk] = {"trades": len(tr), "avg_r": round(sum(r) / len(r), 3) if r else None, "total_r": round(sum(r), 1),
                   "won_pct": round(100 * sum(o["won"] for _, o in tr) / len(tr), 1) if tr else None, "scale": float(scale),
                   "by_month_r": {k: round(sum(v), 1) for k, v in sorted(months.items())},
                   "without_near_ema": summary(base)}
        print(f"{mk:<7} rule 0.2: {summary(tr)} | months {res[mk]['by_month_r']} | same entry without 'near EMA': {summary(base)} | scale {float(scale):.4f}")
    g = res["xau"]
    assert g["trades"] == 101 and g["avg_r"] == 0.11, "gold check does not match REPORT §7.1"
    for mk in ("xag", "natgas"):
        x = res[mk]
        res[mk]["verdict"] = "PASS" if x["trades"] >= 30 and (x["avg_r"] or 0) > 0 else "FAIL"
    print("VERDICT silver (primary):", res["xag"]["verdict"], "· natural gas (transfer):", res["natgas"]["verdict"])
    (OUT / "test_rule02_silver_natgas.json").write_text(json.dumps(res, indent=1), encoding="utf-8")


RULES = {
    "0.1 touch 1R + 1H up": ("touch 1R", lambda e: e["h1_up"] is True),
    "touch 1R": ("touch 1R", lambda e: True),
    "touch+acc 1R": ("touch+acc 1R", lambda e: True),
    "touch 1R · near EMA": ("touch 1R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5),
    "touch+acc 1R · near EMA": ("touch+acc 1R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5),
    "touch+acc 1.5R · near EMA": ("touch+acc 1.5R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5),
    "touch+acc 1R · near EMA · 1H down": ("touch+acc 1R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5 and e["h1_up"] is False),
    "touch+acc 1R · near EMA · slow > 45m": ("touch+acc 1R", lambda e: e["ema_dist_r"] is not None and e["ema_dist_r"] < 0.5 and e["mins_to_break"] > 45),
}


def combos():
    sys.stdout.reconfigure(encoding="utf-8")
    evs, ts, _ = events("xau", int(FROM["xau"].timestamp() * 1000))
    mid = int(datetime(2026, 6, 24, tzinfo=UTC).timestamp() * 1000)
    a = [e for e in evs if e["trigger_ms"] < mid]
    b = [e for e in evs if e["trigger_ms"] >= mid]
    bucket(evs, "touch 1R", "ema_dist_r", [("level < 0.5R above EMA", lambda v: v is not None and v < 0.5), ("≥ 0.5R", lambda v: v is not None and v >= 0.5)], "level vs EMA (last closed candle)")
    for name, (key, keep) in RULES.items():
        print(f"{name:<38} ALL {summary(one_at_a_time(evs, key, keep))} | Feb–Jun {summary(one_at_a_time(a, key, keep))} | Jun–Oct {summary(one_at_a_time(b, key, keep))}")


if __name__ == "__main__":
    if sys.argv[1:2] == ["diagnose"]:
        diagnose()
    elif sys.argv[1:2] == ["combos"]:
        combos()
    elif sys.argv[1:2] == ["test"]:
        test()
