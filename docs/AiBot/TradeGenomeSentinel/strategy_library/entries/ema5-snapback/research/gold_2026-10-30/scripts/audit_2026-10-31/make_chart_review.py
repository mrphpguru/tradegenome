"""Chart review: the owner's marked screenshot beside our real 3M candles, every setup the candidate rule (0.4b, cand2.py)
sees in that window, and every owner mark, matched one by one (doc 47 §9).

    python -I make_chart_review.py <review folder in the library>

The review folder (strategy_library/entries/ema5-snapback/chart_reviews/<id>/) holds owner.png and owner_marks.json
(hand-written: window, marks with side / IST time / label / verdict). Writes review.json there. Sealed-period days:
used to pin down what the rule means, never as a result.
"""
import json
import sys
import os
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
ARGS = sys.argv[1:]
from cand2 import P, scan, v, bt  # noqa: E402

UTC = timezone.utc
IST = timedelta(hours=5, minutes=30)
FOLDER = Path(ARGS[0]).resolve()
OM = json.loads((FOLDER / "owner_marks.json").read_text(encoding="utf-8"))
LIVE = bt.OP / "storage/bot-sentinel/live/1m"


def ist_dt(s):  # "2026-10-29 05:30" IST → UTC datetime
    return datetime.strptime(s, "%Y-%m-%d %H:%M").replace(tzinfo=UTC) - IST


W0, W1 = ist_dt(OM["window"]["from"]), ist_dt(OM["window"]["to"])
days = sorted({(W0 + IST - timedelta(days=d)).strftime("%Y-%m-%d") for d in (0, 1, 2)} | {(W1 + IST + timedelta(days=1)).strftime("%Y-%m-%d")})
days = [d for d in days if (LIVE / f"{d}.jsonl").exists()]
m3 = v.live_m3(days)
em = bt.ema(m3)
rows = {}
for d in days:
    for line in open(LIVE / f"{d}.jsonl", encoding="utf-8"):
        r = json.loads(line)
        rows[r["t"]] = r
m1 = [rows[t] for t in sorted(rows)]
T = [x[0] for x in m3]
hm = lambda q: (T[q] + IST).strftime("%H:%M")
f2 = lambda x: float(round(x, 2))
iso = lambda t: t.strftime("%Y-%m-%dT%H:%M:%SZ")


def bar_index(t):
    return max(i for i, x in enumerate(T) if x <= t)


def exit_sim(t_in, entry, short, stop, target):
    """1M walk; both levels in one minute = loss. best / worst = furthest move for / against before the exit."""
    ms = int(t_in.timestamp() * 1000)
    best = worst = D(0)
    for r in m1:
        if r["t"] < ms:
            continue
        hi, lo = D(r["h"]), D(r["l"])
        hit_s = hi >= stop if short else lo <= stop
        hit_t = lo <= target if short else hi >= target
        if hit_s or hit_t:
            x = stop if hit_s else target
            pts = (entry - x) if short else (x - entry)
            net = pts - (entry + x) * bt.FEE
            return {"result": "loss" if hit_s else "win", "exit_time": iso(datetime.fromtimestamp(r["t"] / 1000, UTC) + timedelta(minutes=1)),
                    "exit": f2(x), "pts": f2(pts), "net_pts": f2(net), "net_usd": f2(net * bt.LOTS * bt.UNIT),
                    "minutes": (r["t"] - ms) // 60000 + 1, "best": f2(best), "worst": f2(worst),
                    "stop": f2(stop), "target": f2(target)}
        best = max(best, (entry - lo) if short else (hi - entry))
        worst = max(worst, (hi - entry) if short else (entry - lo))
    return {"result": "open", "stop": f2(stop), "target": f2(target), "best": f2(best), "worst": f2(worst)}


def window_move(t_in, entry, short, minutes=60):
    ms = int(t_in.timestamp() * 1000)
    seg = [r for r in m1 if ms <= r["t"] < ms + minutes * 60000]
    if not seg:
        return None
    best = max((entry - D(r["l"])) if short else (D(r["h"]) - entry) for r in seg)
    worst = max((D(r["h"]) - entry) if short else (entry - D(r["l"])) for r in seg)
    return {"minutes": minutes, "best": f2(best), "worst": f2(worst)}


def exits(t_in, entry, short, ext):
    a = exit_sim(t_in, entry, short, entry + 10 if short else entry - 10, entry - 10 if short else entry + 10)
    stop_b = ext + D("0.10") if short else ext - D("0.10")
    risk = abs(stop_b - entry)
    b = exit_sim(t_in, entry, short, stop_b, entry - 2 * risk if short else entry + 2 * risk)
    b["risk"] = f2(risk)
    return {"A": a, "B": b, "move60": window_move(t_in, entry, short)}


def case_of(s):
    short, a0, k = s["short"], s["a0"], s["c5"]
    bey = lambda q: v.beyond(m3[q][1], em[q], short)
    side_w, back_w = ("above", "below") if short else ("below", "above")
    steps, marks = [], []
    run = list(range(a0, a0 + s["run"]))
    for n, q in enumerate(run, 1):
        steps.append({"candle": f"A{n}", "time": hm(q), "ok": True, "rule": f"closes ≥ {P['X']} {side_w} the EMA",
                      "values": f"close {m3[q][1].close} · EMA {f2(em[q])} · {f2(bey(q)):+} pts"})
        marks.append({"time": iso(T[q]), "label": "A"})
    if s["run"] < P["N"]:
        steps.append({"candle": "Run", "ok": False, "rule": f"at least {P['N']} away candles", "values": f"only {s['run']}"})
    turns = list(range(a0 + s["run"], k))
    for q in turns:
        steps.append({"candle": "turn", "time": hm(q), "ok": len(turns) <= P["T"], "rule": f"closes within {P['M']} of the EMA (pause)",
                      "values": f"close {m3[q][1].close} · EMA {f2(em[q])} · {f2(bey(q)):+} pts"})
        marks.append({"time": iso(T[q]), "label": "T"})
    out = {"side": "short" if short else "long", "run_from": iso(T[a0]), "c5_time": iso(T[k]) if k < len(T) else None,
           "steps": steps, "marks": marks, "rule_says": "no-trade" if "no" in s else "trade", "reason": s.get("no", "")}
    if "c5m" in s:
        b5, b6 = m3[k][1], m3[k + 1][1]
        col = "red" if b5.close < b5.open else "green" if b5.close > b5.open else "doji"
        want = "red" if short else "green"
        steps.append({"candle": "C5", "time": hm(k), "ok": s["c5m"] >= P["M"] and col == want,
                      "rule": f"first close ≥ {P['M']} {back_w} the EMA, {want} candle",
                      "values": f"close {b5.close} · EMA {f2(em[k])} · {f2(s['c5m'])} {back_w} · {col}",
                      "margin": f2(s["c5m"] - P["M"])})
        steps.append({"candle": "EMA", "time": "", "ok": s["move"] >= P["R"], "rule": f"EMA moved ≥ {P['R']} pts during the run",
                      "values": f"moved {f2(s['move'])} pts"})
        steps.append({"candle": "C6", "time": hm(k + 1), "ok": s["c6m"] >= P["C6M"],
                      "rule": f"closes ≥ {P['C6M']} {back_w} C5's close",
                      "values": f"close {b6.close} vs C5 close {b5.close} · {f2(s['c6m']):+} pts", "margin": f2(s["c6m"] - P["C6M"])})
        marks += [{"time": iso(T[k]), "label": "C5"}, {"time": iso(T[k + 1]), "label": "C6"}]
    if out["rule_says"] == "trade":
        e = s["entry"]
        steps.append({"candle": "C7", "time": hm(k + 2), "ok": True, "rule": f"{'sell' if short else 'buy'} at the open", "values": f"open {e}"})
        out.update(entry={"time": iso(s["t7"]), "price": f2(e)}, exits=exits(s["t7"], e, short, s["ext"]))
        # one candle earlier: at C6's open, i.e. on C5's close, without waiting for C6 to confirm
        e6 = m3[k + 1][1].open
        out["early"] = {"note": "one candle earlier: at C6's open (on C5's close, no wait for C6)", "time": iso(T[k + 1]),
                        "price": f2(e6), "exits": exits(T[k + 1], e6, short, s["ext"])}
    elif "c5m" in s and k + 2 < len(T):
        # what would have happened without waiting: entry at C6's open (and at C7's open if C6 was the only failure)
        hi = max(m3[q][1].high for q in range(a0, k + 1)) if short else min(m3[q][1].low for q in range(a0, k + 1))
        out["if_entered"] = {"note": f"not a rule trade ({s['no']}); if {'sold' if short else 'bought'} anyway at C6's open",
                             "time": iso(T[k + 1]), "price": f2(m3[k + 1][1].open),
                             "exits": exits(T[k + 1], m3[k + 1][1].open, short, hi)}
    lo_t = run[0] if run else k
    out["focus"] = {"from": iso(T[max(0, lo_t - 6)]), "to": iso(T[min(len(T) - 1, k + 22)])}
    return out


recs = [s for s in scan(m3, em, why=True)
        if s["run"] >= P["N"] and W0 <= T[s["a0"]] <= W1 and ("c5m" in s or "no" not in s)]
cases = [case_of(s) for s in recs]
for c, s in zip(cases, recs):
    c["_a0"], c["_k"] = s["a0"], s["c5"]

for m in OM["marks"]:
    t = bar_index(ist_dt(m["time"]))
    hit = [c for c in cases if c["side"] == m["side"] and c["_a0"] <= t <= c["_k"] + 3]
    if hit:
        c = hit[0]
    else:  # the owner sees a setup the rule does not even start: show the nearest candidate the rule looked at
        near = [s for s in scan(m3, em, why=True) if ("short" if s["short"] else "long") == m["side"] and s["a0"] <= t <= s["c5"] + 3]
        c = case_of(near[0]) if near else {"side": m["side"], "steps": [], "marks": [], "rule_says": "no-trade",
                                            "reason": "no run of away candles before this point",
                                            "focus": {"from": iso(T[t - 15]), "to": iso(T[min(len(T) - 1, t + 15)])}}
        c["_a0"], c["_k"] = (near[0]["a0"], near[0]["c5"]) if near else (t, t)
        cases.append(c)
    c["owner"] = m

for c in cases:
    o = c.get("owner")
    ow = o["verdict"] if o else None
    rule_trade = c["rule_says"] == "trade"
    if ow is None:
        c["agree"] = None
        c["summary"] = "Rule trade you did not mark" if rule_trade else "Both skip (rule looked, no trade)"
    elif ow.startswith("trade"):
        c["agree"] = rule_trade
        c["summary"] = "Both trade" if rule_trade else "You trade, the rule does not"
    else:
        c["agree"] = not rule_trade
        c["summary"] = "Both: no trade" if not rule_trade else "Rule trades, you said no trade"

cases.sort(key=lambda c: (c["_k"], c["side"]))
for n, c in enumerate(cases, 1):
    c["n"] = n
    c.pop("_a0"), c.pop("_k")

lo, hi = bar_index(W0 - timedelta(minutes=30)), bar_index(W1 + timedelta(hours=2))
doc = {
    "format": "tg-library-chart-review/1", "id": FOLDER.name, "entry": "ema5-snapback", "title": OM["title"],
    "image": (FOLDER / "owner.png").relative_to(bt.OP / "docs/AiBot/TradeGenomeSentinel/strategy_library").as_posix(),
    "window": {"from": iso(W0), "to": iso(W1)}, "period": OM.get("period", "holdout"),
    "rule_version": "0.4b (candidate, doc 47 §9.6)",
    "rule": {
        "short": [f"Run: {P['N']}+ candles in a row close ≥ {P['X']} above the EMA(5) (3M).",
                  f"Pause: up to {P['T']} candles close within {P['M']} of the EMA.",
                  f"C5: first candle closing ≥ {P['M']} below the EMA, and red. Else: no trade.",
                  f"EMA rose ≥ {P['R']} pts during the run.",
                  f"C6: closes ≥ {P['C6M']} below C5's close. Else: setup over.",
                  "Entry: sell at C7's open."],
        "long": "Mirror: run below the EMA, C5 green closing ≥ 0.5 above, C6 ≥ 0.5 above C5's close, buy at C7's open.",
        "exits": {"A": "Stop 10, target 10 (points).",
                  "B": "Stop 0.10 beyond the setup's extreme (highest high of the run → C6 for a sell), target 2× that risk."},
        "notes": "Both levels inside one 1M candle = loss. Fees 0.01 % per fill; 0.40 lots. Times IST.",
    },
    "params": {k: str(x) for k, x in P.items()},
    "owner_marks": OM["marks"],
    "candles": [[int(T[q].timestamp()), f2(m3[q][1].open), f2(m3[q][1].high), f2(m3[q][1].low), f2(m3[q][1].close), f2(em[q])]
                for q in range(lo, hi + 1)],
    "cases": cases,
}
(FOLDER / "review.json").write_text(json.dumps(doc, ensure_ascii=False, indent=1), encoding="utf-8")
print(f"{len(cases)} cases → {FOLDER / 'review.json'}")
for c in cases:
    o = c.get("owner")
    print(c["n"], c["side"], (c.get("c5_time") or "")[11:16], c["rule_says"], c.get("reason", ""), "| owner:", o["verdict"] if o else "-", "|", c["summary"],
          "| A:", c.get("exits", {}).get("A", {}).get("result", "-"), "B:", c.get("exits", {}).get("B", {}).get("result", "-"))
