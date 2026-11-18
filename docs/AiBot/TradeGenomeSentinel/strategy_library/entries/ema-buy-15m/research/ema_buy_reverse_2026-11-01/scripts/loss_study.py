"""15M EMA34 buy · the losing trades, deep (owner 2026-11-01: "analyse each trade; first the losing trades: can we
manage them, can we save them by an early exit, is there any pattern; deep analysis").

The trades are exactly REPORT §11's 15M EMA34 gold buys (one at a time from 19 Feb, history + live recordings). For
each trade the path is walked minute by minute from the entry minute (in full, as the live engine), giving:
  MFE  the best price reached before the exit, in R (risk = entry − stop)
  MAE  the worst price reached before the exit, in R
  the 15M candles after entry: close vs entry, close vs the EMA(34), time to exit.
Then exit-management variants on the SAME entries (the entry set is held fixed so the comparison is like for like):
the stop moved to entry after +x R, exits at a 15M close below the EMA / below the entry / below the confirm candle's
low, a time stop, a tighter stop. Each variant: avg R against the original risk, net $, losers saved, winners lost.
Then entry features, winners vs losers (tertile splits, small samples, descriptive). Then the variants on silver and
natural gas (stored history, point values scaled by price) as the cross-check: all gold data has been looked at many
times now, so a gold-only improvement proves nothing.

    python loss_study.py      (writes ../results/loss_study.json and loss_study_trades.csv)
"""
from __future__ import annotations

import csv
import json
import statistics as stt
import sys
from bisect import bisect_left
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, minutes_of, settings_for, tf_trend  # noqa: E402
from tf_compare import candles  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
N, LENGTH = 15, 34
SPAN = N * 60_000
IST_MS = 19_800_000
FEE = ema5.FEE


def build(minutes, s, start, gold):
    """the taken trades with their setup facts, as the grid counted them"""
    ema5.ALPHA, ema5.STEP = D(2) / D(LENGTH + 1), SPAN
    try:
        cs = candles(minutes, N, gold)
        em = ema5.ema(cs)
        ready, _, _ = ema5.scan(cs, em, s)
        out, busy = [], -1
        for r in ready:
            if r["side"] != "long" or r["entry_ms"] < start or r["entry_ms"] <= busy:
                continue
            tr = ema5.step_trade(ema5.open_trade(r, s, False), minutes)
            if tr["status"] not in ("win", "loss"):
                continue
            busy = tr["exit_ms"]
            out.append((r, tr))
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    return cs, em, out


def walk(minutes, ts, k0, p, stop, target, cmap, rules):
    """one trade under one management: (exit price, exit ms, kind). Minute order: stop first, then target, then the
    15M close rules at a candle's last minute; a moved stop applies from the next minute."""
    risk = p - stop
    be_at = rules.get("be")
    tight = rules.get("tight")
    cur = p - risk * D(str(tight)) if tight else stop
    n_closed = 0
    for k in range(k0, len(ts)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        if lo <= cur:
            return cur, t, "stop" if cur < p else "be"
        if h >= target:
            return target, t, "target"
        if be_at is not None and h >= p + risk * D(str(be_at)) and cur < p:
            cur = p + rules.get("be_lock", D(0)) * risk
        if (t + 60_000) % SPAN == 0:
            ck = t + 60_000 - SPAN
            if ck in cmap:
                cc, ce = cmap[ck]
                n_closed += 1
                if rules.get("ema_exit") and cc < ce - D(str(rules.get("ema_buf", 0))) * risk:
                    return cc, t, "ema"
                if rules.get("entry_exit") is not None and n_closed <= rules.get("entry_n", 999) and cc < p - risk * D(str(rules["entry_exit"])):
                    return cc, t, "entry"
                if rules.get("conf_low") is not None and cc < rules["conf_low"]:
                    return cc, t, "conf"
                if rules.get("time") and n_closed >= rules["time"]:
                    return cc, t, "time"
    return None


def net(p, x):
    return x - p - (p + x) * FEE


VARIANTS = {
    "baseline (stop, 1R target)": {},
    "stop → entry after +0.5R": {"be": 0.5},
    "stop → entry after +0.75R": {"be": 0.75},
    "stop → entry +0.25R after +0.75R": {"be": 0.75, "be_lock": D("0.25")},
    "exit: 15M close below EMA": {"ema_exit": True},
    "exit: 15M close below EMA − 0.25R": {"ema_exit": True, "ema_buf": 0.25},
    "exit: 15M close below entry (any)": {"entry_exit": 0},
    "exit: 1st 15M candle closes below entry": {"entry_exit": 0, "entry_n": 1},
    "exit: first 2 candles close < entry − 0.25R": {"entry_exit": 0.25, "entry_n": 2},
    "exit: 15M close below confirm-candle low": {"conf_low": True},
    "time stop 4 candles (1h)": {"time": 4},
    "time stop 8 candles (2h)": {"time": 8},
    "time stop 16 candles (4h)": {"time": 16},
    "tighter stop 0.5R (target unchanged)": {"tight": 0.5},
    "tighter stop 0.75R (target unchanged)": {"tight": 0.75},
}


def study(minutes, s, start, gold, lots):
    cs, em, trades = build(minutes, s, start, gold)
    ts = sorted(minutes)
    pos = {t: i for i, t in enumerate(ts)}
    cmap = {t: (b[3], e) for (t, b), e in zip(cs, em)}
    cidx = {t: i for i, (t, _) in enumerate(cs)}
    h1 = tf_trend(minutes, 3_600_000)
    h4 = tf_trend(minutes, 4 * 3_600_000)
    rows = []
    for r, tr in trades:
        p, stop, tgt = D(tr["entry"]), D(tr["stop"]), D(tr["target"])
        risk = p - stop
        k0, kx = pos[tr["entry_ms"]], pos[tr["exit_ms"]]
        hi = max(minutes[ts[k]][1] for k in range(k0, kx + 1))
        lo = min(minutes[ts[k]][2] for k in range(k0, kx + 1))
        i = cidx[tr["entry_ms"] - SPAN]  # the confirm candle (entry = next candle's open)
        conf = cs[i][1]
        rng = [cs[j][1][1] - cs[j][1][2] for j in range(max(0, i - 13), i + 1)]
        atr = sum(rng) / len(rng)
        # the 15M candles after entry until exit
        path, below_ema, below_entry, first_close_r = [], 0, 0, None
        j = cidx.get(tr["entry_ms"])
        while j is not None and j < len(cs) and cs[j][0] <= tr["exit_ms"]:
            t, (o, h, l_, c) = cs[j]
            if t + SPAN - 60_000 <= tr["exit_ms"] or t + SPAN <= tr["exit_ms"]:
                cr = float((c - p) / risk)
                if first_close_r is None:
                    first_close_r = cr
                path.append(round(cr, 2))
                below_ema += c < em[j]
                below_entry += c < p
            j += 1
        hour = datetime.fromtimestamp((tr["entry_ms"] + IST_MS) / 1000, UTC)
        rows.append({
            "entry_ms": tr["entry_ms"], "when": hour.strftime("%m-%d %H:%M"), "won": tr["status"] == "win",
            "r": float(D(tr["net_pts"]) / risk), "net_pts": float(tr["net_pts"]), "net_usd": float(D(tr["net_pts"]) * lots),
            "entry": float(p), "stop": float(stop), "target": float(tgt), "risk_pts": float(risk),
            "mfe_r": float((hi - p) / risk), "mae_r": float((p - lo) / risk),
            "minutes": (tr["exit_ms"] - tr["entry_ms"]) // 60_000 + 1,
            "first_close_r": first_close_r, "closes": path, "closes_below_ema": below_ema, "closes_below_entry": below_entry,
            # entry features (all known at the entry candle's open)
            "gaps": r["gaps"], "waits": r["waits"], "share": float(r["share"]),
            "margin_r": float(r["margin"] / risk), "risk_atr": float(risk / atr),
            "entry_ema_r": float((p - em[i]) / risk), "slope_atr": float((em[i] - em[max(0, i - 8)]) / atr),
            "depth_atr": float((em[cidx[r["gap_ms"]]] - D(str(r["setup_extreme"]))) / atr),
            "setup_candles": (tr["entry_ms"] - r["gap_ms"]) // SPAN,
            "conf_body_atr": float((conf[3] - conf[0]) / atr), "trend20_atr": float((conf[3] - cs[max(0, i - 20)][1][3]) / atr),
            "h1_up": bool(h1.get(tr["entry_ms"] - tr["entry_ms"] % 3_600_000, False)),
            "h4_up": bool(h4.get(tr["entry_ms"] - tr["entry_ms"] % (4 * 3_600_000), False)),
            "hour_ist": hour.hour, "weekday": hour.strftime("%a"),
        })
    # management variants on the same entries
    var = {}
    for name, rules in VARIANTS.items():
        res = []
        for (r, tr), row in zip(trades, rows):
            p, stop, tgt = D(tr["entry"]), D(tr["stop"]), D(tr["target"])
            ru = dict(rules)
            if ru.get("conf_low"):
                ru["conf_low"] = cs[cidx[tr["entry_ms"] - SPAN]][1][2]
            w = walk(minutes, ts, pos[tr["entry_ms"]], p, stop, tgt, cmap, ru)
            if w is None:
                continue
            x, t, kind = w
            n_ = net(p, x)
            res.append({"won0": row["won"], "r0": row["r"], "r": float(n_ / (p - stop)), "pts": n_, "kind": kind})
        n = len(res)
        rr = [x["r"] for x in res]
        gw, gl = sum(x for x in rr if x > 0), -sum(x for x in rr if x <= 0)
        var[name] = {"trades": n, "won_pct": round(100 * sum(x["r"] > 0 for x in res) / n, 1), "avg_r": round(sum(rr) / n, 3),
                     "net_usd": round(float(sum(x["pts"] for x in res)) * float(lots), 2), "pf": round(gw / gl, 2) if gl else None,
                     "losers_saved": sum(1 for x in res if not x["won0"] and x["r"] > x["r0"] + 0.05),
                     "losers_saved_r": round(sum(x["r"] - x["r0"] for x in res if not x["won0"]), 1),
                     "winners_hurt": sum(1 for x in res if x["won0"] and x["r"] < x["r0"] - 0.05),
                     "winners_hurt_r": round(sum(x["r"] - x["r0"] for x in res if x["won0"]), 1),
                     "exits": {k: sum(x["kind"] == k for x in res) for k in sorted({x["kind"] for x in res})}}
    return rows, var


def tert(rows, key):
    xs = sorted(rows, key=lambda x: x[key])
    n = len(xs)
    cuts = [xs[n // 3][key], xs[2 * n // 3][key]]
    out = []
    for lo, hi, lab in ((None, cuts[0], "low"), (cuts[0], cuts[1], "mid"), (cuts[1], None, "high")):
        g = [x for x in rows if (lo is None or x[key] >= lo) and (hi is None or x[key] < hi)]
        if g:
            out.append({"bucket": lab, "range": f"{'' if lo is None else round(lo, 2)}–{'' if hi is None else round(hi, 2)}",
                        "n": len(g), "won_pct": round(100 * sum(x["won"] for x in g) / len(g)), "avg_r": round(sum(x["r"] for x in g) / len(g), 2)})
    return out


def groups(rows, key):
    out = []
    for v in sorted({x[key] for x in rows}, key=str):
        g = [x for x in rows if x[key] == v]
        out.append({"bucket": str(v), "n": len(g), "won_pct": round(100 * sum(x["won"] for x in g) / len(g)), "avg_r": round(sum(x["r"] for x in g) / len(g), 2)})
    return out


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    rows, var = study(gold, s, int(START["xau"].timestamp() * 1000), True, ema5.LOTS)
    W, L = [x for x in rows if x["won"]], [x for x in rows if not x["won"]]
    print(f"GOLD 15M EMA34: {len(rows)} trades · {len(W)} won · {len(L)} lost · avg R {sum(x['r'] for x in rows) / len(rows):+.3f} · ${sum(x['net_usd'] for x in rows):.2f}")

    def bucket(xs, key, edges):
        out = []
        for a, b in zip(edges, edges[1:]):
            out.append(sum(1 for x in xs if a <= x[key] < b))
        return out
    E = [0, 0.25, 0.5, 0.75, 1.01]
    print("\nLOSERS · best price before the stop (MFE, R):", dict(zip(["<0.25", "0.25–0.5", "0.5–0.75", "≥0.75"], bucket(L, "mfe_r", E))))
    print("WINNERS · worst price before the target (MAE, R):", dict(zip(["<0.25", "0.25–0.5", "0.5–0.75", "≥0.75"], bucket(W, "mae_r", E))))
    print(f"median minutes to exit: losers {stt.median(x['minutes'] for x in L)} · winners {stt.median(x['minutes'] for x in W)}")
    print(f"1st 15M close below entry: losers {sum(1 for x in L if x['first_close_r'] is not None and x['first_close_r'] < 0)}/{len(L)} · winners {sum(1 for x in W if x['first_close_r'] is not None and x['first_close_r'] < 0)}/{len(W)}")
    print(f"any 15M close below EMA before exit: losers {sum(1 for x in L if x['closes_below_ema'])}/{len(L)} · winners {sum(1 for x in W if x['closes_below_ema'])}/{len(W)}")
    print("\nEXIT MANAGEMENT (same entries) · trades · won% · avg R · net $ · PF · losers saved (ΔR) · winners hurt (ΔR)")
    for k, v in var.items():
        print(f"  {k:<44} {v['trades']:>3} · {v['won_pct']:>5}% · {v['avg_r']:+.3f} · ${v['net_usd']:>8} · PF {v['pf']} · "
              f"{v['losers_saved']} ({v['losers_saved_r']:+}) · {v['winners_hurt']} ({v['winners_hurt_r']:+}) · {v['exits']}")
    feats = {"gaps": "gap candles", "setup_candles": "setup length (candles)", "share": "return body % above EMA",
             "margin_r": "confirm margin (R)", "risk_atr": "stop size (ATR)", "risk_pts": "stop size (points)",
             "entry_ema_r": "entry above EMA (R)", "slope_atr": "EMA slope 8 candles (ATR)", "depth_atr": "gap depth below EMA (ATR)",
             "conf_body_atr": "confirm body (ATR)", "trend20_atr": "move over 20 candles (ATR)"}
    split = {}
    print("\nENTRY FEATURES · tertiles: n · won% · avg R")
    for k, lab in feats.items():
        split[k] = tert(rows, k)
        print(f"  {lab:<28} " + " | ".join(f"{b['bucket']} {b['range']}: {b['n']} · {b['won_pct']}% · {b['avg_r']:+}" for b in split[k]))
    for k, lab in (("h1_up", "1H above EMA20"), ("h4_up", "4H above EMA20"), ("weekday", "weekday")):
        split[k] = groups(rows, k)
        print(f"  {lab:<28} " + " | ".join(f"{b['bucket']}: {b['n']} · {b['won_pct']}% · {b['avg_r']:+}" for b in split[k]))
    ses = [("Asia 03:30–12:30", 3, 12), ("Europe 12:30–18:00", 12, 18), ("US 18:00–03:30", 18, 27)]
    for x in rows:
        hh = x["hour_ist"] + (24 if x["hour_ist"] < 3 else 0)
        x["session"] = next(n for n, a, b in ses if a <= hh < b)
    split["session"] = groups(rows, "session")
    print(f"  {'session (IST hour)':<28} " + " | ".join(f"{b['bucket']}: {b['n']} · {b['won_pct']}% · {b['avg_r']:+}" for b in split["session"]))
    print("\nEVERY LOSER (IST): entry · stop pts · MFE · MAE-before · minutes · 15M closes in R")
    for x in L:
        print(f"  {x['when']}  {x['entry']:.2f} risk {x['risk_pts']:.1f} · MFE {x['mfe_r']:.2f}R · {x['minutes']:>4} min · 1H {'up' if x['h1_up'] else 'dn'} · closes {x['closes'][:10]}")
    cross = {}
    for mk in ("xag", "natgas"):
        m = minutes_of(mk)
        sx, k = settings_for(m)
        sx = sx | {"sells": False, "buys": True}
        _, v = study(m, sx, int(START[mk].timestamp() * 1000), False, D(1))
        cross[mk] = v
    print("\nCROSS-CHECK · avg R: gold | silver | natgas")
    for k in VARIANTS:
        print(f"  {k:<44} {var[k]['avg_r']:+.3f} | {cross['xag'][k]['avg_r']:+.3f} ({cross['xag'][k]['trades']}) | {cross['natgas'][k]['avg_r']:+.3f} ({cross['natgas'][k]['trades']})")
    (OUT / "loss_study.json").write_text(json.dumps({"gold_variants": var, "cross": cross, "splits": split, "trades": rows}, indent=1, default=str), encoding="utf-8")
    with open(OUT / "loss_study_trades.csv", "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=[k for k in rows[0] if k != "closes"])
        w.writeheader()
        for x in rows:
            w.writerow({k: v for k, v in x.items() if k != "closes"})


if __name__ == "__main__":
    main()
