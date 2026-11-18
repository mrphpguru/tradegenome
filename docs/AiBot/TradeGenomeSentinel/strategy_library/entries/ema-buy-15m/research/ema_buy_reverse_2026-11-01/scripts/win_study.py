"""15M EMA34 buy · the winning trades, deep (owner 2026-11-01: "now analyse the winning trades").

Same 110 gold trades as loss_study.py (REPORT §11 / §12), same entries held fixed. Questions:
  1. how far do winners run after the 1R target: the best price before the original stop is hit (5-day horizon)
  2. can a bigger target / a trail / half at 1R pay more than the 1R target
  3. winners dip first (§12.1): would a limit buy below the open, within a few candles, get a better price without
     missing too many winners
  4. how long winners take, and when they happen
Minute rules as before: the stop first in a minute, then targets; a moved stop applies from the next minute; 15M
close rules at a candle's last minute; 0.01 % per fill. Cross-check on silver and natural gas (price-scaled).

    python win_study.py      (writes ../results/win_study.json)
"""
from __future__ import annotations

import json
import statistics as stt
import sys
from datetime import UTC, datetime
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

from deep import MAIN, START, minutes_of, settings_for  # noqa: E402
from loss_study import IST_MS, SPAN, build  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
FEE = ema5.FEE
HORIZON = 5 * 1440  # minutes


def potential(minutes, ts, k0, p, stop):
    """best high in R before the stop is hit (or the horizon / data end)"""
    risk, best = p - stop, D(0)
    for k in range(k0, min(len(ts), k0 + HORIZON)):
        o, h, lo, c = minutes[ts[k]]
        if lo <= stop:
            break
        best = max(best, h - p)
    return float(best / risk)


def manage(minutes, ts, k0, p, stop, cmap, lows, cfg):
    """units: [(weight, target R or None)]; be: stop → entry once a unit's target is hit (or +be_at R);
    trail: 'ema' (exit the rest on a 15M close below the EMA) / 'low3' (stop = lowest low of the last 3 closed
    candles), active once the stop is at entry. Returns (R against the original risk, exit kind) or None."""
    risk = p - stop
    units = [[w, (p + risk * D(str(t))) if t is not None else None, None] for w, t in cfg["units"]]
    cur, trailing = stop, False
    be_at = cfg.get("be_at")
    last = None
    for k in range(k0, min(len(ts), k0 + HORIZON * 4)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        last = c
        if lo <= cur:
            for u in units:
                if u[2] is None:
                    u[2] = cur
            break
        hit = False
        for u in units:
            if u[2] is None and u[1] is not None and h >= u[1]:
                u[2], hit = u[1], True
        if all(u[2] is not None for u in units):
            break
        if (hit and cfg.get("be")) or (be_at is not None and h >= p + risk * D(str(be_at))):
            if cur < p:
                cur = p
            trailing = True
        if trailing and (t + 60_000) % SPAN == 0:
            ck = t + 60_000 - SPAN
            if ck in cmap:
                if cfg.get("trail") == "ema" and cmap[ck][0] < cmap[ck][1]:
                    for u in units:
                        if u[2] is None:
                            u[2] = cmap[ck][0]
                    break
                if cfg.get("trail") == "low3" and ck in lows:
                    cur = max(cur, lows[ck])
    else:
        return None
    if any(u[2] is None for u in units):
        return None
    r = sum(D(str(w)) * (x - p - (p + x) * FEE) for w, _, x in units) / risk
    return float(r)


EXITS = {
    "1R target (baseline)": {"units": [(1, 1)]},
    "1.5R target": {"units": [(1, 1.5)]},
    "2R target": {"units": [(1, 2)]},
    "3R target": {"units": [(1, 3)]},
    "half 1R, half 2R (stop → entry at 1R)": {"units": [(0.5, 1), (0.5, 2)], "be": True},
    "half 1R, half trail EMA close": {"units": [(0.5, 1), (0.5, None)], "be": True, "trail": "ema"},
    "half 1R, half trail 3-candle low": {"units": [(0.5, 1), (0.5, None)], "be": True, "trail": "low3"},
    "all: after 1R trail EMA close": {"units": [(1, None)], "be_at": 1, "trail": "ema"},
    "all: after 1R trail 3-candle low": {"units": [(1, None)], "be_at": 1, "trail": "low3"},
}


def limit_entry(minutes, ts, pos, tr, f, n_candles):
    """a limit buy at open − f·risk, live for n candles from the entry candle; cancelled if the original target is
    reached first. Stop and target levels unchanged. → (net points, filled) or None if never resolved."""
    p0, stop, tgt = D(tr["entry"]), D(tr["stop"]), D(tr["target"])
    L = p0 - (p0 - stop) * D(str(f))
    k0, end = pos[tr["entry_ms"]], tr["entry_ms"] + n_candles * SPAN
    fill = None
    for k in range(k0, len(ts)):
        t = ts[k]
        if t >= end:
            return D(0), False
        o, h, lo, c = minutes[t]
        if lo <= L:
            fill = (k, min(o, L))
            break
        if h >= tgt:
            return D(0), False
    k, p = fill
    o, h, lo, c = minutes[ts[k]]
    if lo <= stop:
        return stop - p - (p + stop) * FEE, True
    for j in range(k + 1, len(ts)):
        o, h, lo, c = minutes[ts[j]]
        if lo <= stop:
            return stop - p - (p + stop) * FEE, True
        if h >= tgt:
            return tgt - p - (p + tgt) * FEE, True
    return None


def study(minutes, s, start, gold, lots):
    cs, em, trades = build(minutes, s, start, gold)
    ts = sorted(minutes)
    pos = {t: i for i, t in enumerate(ts)}
    cmap = {t: (b[3], e) for (t, b), e in zip(cs, em)}
    lows = {cs[i][0]: min(cs[j][1][2] for j in range(i - 2, i + 1)) for i in range(2, len(cs))}
    rows = []
    for r, tr in trades:
        p, stop = D(tr["entry"]), D(tr["stop"])
        risk = p - stop
        k0, kx = pos[tr["entry_ms"]], pos[tr["exit_ms"]]
        mae = float((p - min(minutes[ts[k]][2] for k in range(k0, kx + 1))) / risk)
        when = datetime.fromtimestamp((tr["entry_ms"] + IST_MS) / 1000, UTC)
        rows.append({"when": when.strftime("%m-%d %H:%M"), "won": tr["status"] == "win", "risk_pts": float(risk),
                     "r": float((D(tr["exit"]) - p - (p + D(tr["exit"])) * FEE) / risk),
                     "pot_r": potential(minutes, ts, k0, p, stop), "mae_r": mae,
                     "minutes": (tr["exit_ms"] - tr["entry_ms"]) // 60_000 + 1})
    ex = {}
    for name, cfg in EXITS.items():
        rr = []
        for (r, tr) in trades:
            x = manage(minutes, ts, pos[tr["entry_ms"]], D(tr["entry"]), D(tr["stop"]), cmap, lows, cfg)
            if x is not None:
                rr.append(x)
        gw, gl = sum(x for x in rr if x > 0), -sum(x for x in rr if x <= 0)
        ex[name] = {"trades": len(rr), "won_pct": round(100 * sum(x > 0 for x in rr) / len(rr), 1), "avg_r": round(sum(rr) / len(rr), 3),
                    "total_r": round(sum(rr), 1), "pf": round(gw / gl, 2) if gl else None}
    lim = {}
    for f in (0.15, 0.25, 0.4):
        for n in (2, 4, 8):
            got, wf, lf, miss_w = [], 0, 0, 0
            for (r, tr), row in zip(trades, rows):
                x = limit_entry(minutes, ts, pos, tr, f, n)
                if x is None:
                    continue
                pts, filled = x
                risk0 = D(tr["entry"]) - D(tr["stop"])
                got.append(float(pts / risk0))
                if filled:
                    wf += row["won"]
                    lf += not row["won"]
                elif row["won"]:
                    miss_w += 1
            filled_r = [g for g in got if g != 0]
            lim[f"limit −{f}R, {n} candles"] = {"filled": len(filled_r), "winners_filled": wf, "losers_filled": lf, "winners_missed": miss_w,
                                                 "won_pct_filled": round(100 * sum(g > 0 for g in filled_r) / len(filled_r), 1) if filled_r else None,
                                                 "total_r": round(sum(got), 1), "avg_r_per_setup": round(sum(got) / len(got), 3),
                                                 "net_usd": round(sum(got[i] * rows[i]["risk_pts"] for i in range(len(got))) * float(lots), 2) if len(got) == len(rows) else None}
    return rows, ex, lim


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    hist = minutes_of("xau")
    live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                               root=MAIN / "storage/bot-sentinel/live/1m")
    gold = {**live, **hist}
    s = ema5.settings_of(ema5.RULE_06) | {"sells": False, "buys": True}
    rows, ex, lim = study(gold, s, int(START["xau"].timestamp() * 1000), True, ema5.LOTS)
    W = [x for x in rows if x["won"]]
    E = [0, 1, 1.5, 2, 3, 99]
    lab = ["<1R", "1–1.5R", "1.5–2R", "2–3R", "≥3R"]
    cnt = lambda xs: dict(zip(lab, [sum(1 for x in xs if a <= x["pot_r"] < b) for a, b in zip(E, E[1:])]))
    print(f"GOLD 15M EMA34: {len(rows)} trades, {len(W)} won")
    print("ALL trades · best price before the stop (5 days):", cnt(rows))
    print("WINNERS · best price before the stop:", cnt(W), "· median", round(stt.median(x["pot_r"] for x in W), 2), "R")
    mins = sorted(x["minutes"] for x in W)
    print("WINNERS · minutes to target: median", stt.median(mins), "· quartiles", mins[len(mins) // 4], mins[3 * len(mins) // 4],
          "· within 1h", sum(m <= 60 for m in mins), "· within 4h", sum(m <= 240 for m in mins), "· >1 day", sum(m > 1440 for m in mins))
    print("WINNERS · dip before target (MAE):", dict(zip(["<0.15", "0.15–0.25", "0.25–0.4", "0.4–0.6", "≥0.6"],
          [sum(1 for x in W if a <= x["mae_r"] < b) for a, b in zip([0, .15, .25, .4, .6], [.15, .25, .4, .6, 9])])))
    print("\nEXITS (same entries) · trades · won% · avg R · total R · PF")
    for k, v in ex.items():
        print(f"  {k:<40} {v['trades']:>3} · {v['won_pct']:>5}% · {v['avg_r']:+.3f} · {v['total_r']:+6.1f} · PF {v['pf']}")
    print("\nLIMIT ENTRY below the open (stop/target levels unchanged) · fills · winners filled / missed · losers filled · won% · total R (orig. risk) · net $")
    for k, v in lim.items():
        print(f"  {k:<24} {v['filled']:>3} · W {v['winners_filled']}/{v['winners_missed']} missed · L {v['losers_filled']} · {v['won_pct_filled']}% · {v['total_r']:+.1f}R · ${v['net_usd']}")
    print("\nEVERY WINNER (IST): risk pts · dip first · minutes · best before stop")
    for x in W:
        print(f"  {x['when']}  risk {x['risk_pts']:5.1f} · dip {x['mae_r']:.2f}R · {x['minutes']:>5} min · best {x['pot_r']:.2f}R")
    cross = {}
    for mk in ("xag", "natgas"):
        m = minutes_of(mk)
        sx, _ = settings_for(m)
        r2, e2, l2 = study(m, sx | {"sells": False, "buys": True}, int(START[mk].timestamp() * 1000), False, D(1))
        cross[mk] = {"exits": e2, "limit": l2, "potential_all": cnt(r2), "potential_winners": cnt([x for x in r2 if x["won"]])}
        print(f"\n{mk.upper()} best before stop · all {cnt(r2)} · winners {cnt([x for x in r2 if x['won']])}")
    print("\nCROSS-CHECK exits · avg R gold | silver | natgas")
    for k in EXITS:
        print(f"  {k:<40} {ex[k]['avg_r']:+.3f} | {cross['xag']['exits'][k]['avg_r']:+.3f} | {cross['natgas']['exits'][k]['avg_r']:+.3f}")
    print("CROSS-CHECK limit · total R gold | silver | natgas (baseline total R: gold "
          f"{ex['1R target (baseline)']['total_r']} | silver {cross['xag']['exits']['1R target (baseline)']['total_r']} | natgas {cross['natgas']['exits']['1R target (baseline)']['total_r']})")
    for k in lim:
        print(f"  {k:<24} {lim[k]['total_r']:+.1f} | {cross['xag']['limit'][k]['total_r']:+.1f} | {cross['natgas']['limit'][k]['total_r']:+.1f}")
    (OUT / "win_study.json").write_text(json.dumps({"gold": {"exits": ex, "limit": lim, "trades": rows}, "cross": cross}, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main()
