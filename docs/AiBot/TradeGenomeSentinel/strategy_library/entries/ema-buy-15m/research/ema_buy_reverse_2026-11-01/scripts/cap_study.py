"""15M EMA34 buy · a cap on oversized stops (owner 2026-11-01: "yes test the stop cap, we can not give the whole
month's $" — after the 11 Sep trade lost 99.9 points on a spike-low setup stop).

Two ways, several cap sizes, both exits (1R and the §13 trail), one trade at a time per variant (a skipped or shorter
trade frees later setups, so each variant picks its own trades):
  skip   no trade when the setup stop (setup low − 1) is more than the cap below the entry
  cap    trade it, the stop at entry − cap (the target 1 × the capped risk; the trail arms at that 1R)
Caps in points (gold) and in ATR multiples (ATR = mean 15M range of the 14 candles to the confirm), ATR caps carry
to other markets. Results in gold-equivalent $: points × (4200 / the market's median price) × 0.40 lots, so silver
and natural gas read on the same scale. Per variant: trades, won %, net $, worst trade, worst month, max drawdown,
months positive.

    python cap_study.py      (writes ../results/cap_study.json)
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
from tf_compare import candles  # noqa: E402
from chart_trail import trail  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
N, LENGTH = 15, 34
SPAN = N * 60_000
FEE = ema5.FEE
IST_MS = 19_800_000


def fixed(minutes, ts, k0, p, stop, tgt):
    for k in range(k0, len(ts)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        if lo <= stop:
            return {"exit": stop, "exit_ms": t}
        if h >= tgt:
            return {"exit": tgt, "exit_ms": t}
    return None


def setups(minutes, s, gold):
    ema5.ALPHA, ema5.STEP = D(2) / D(LENGTH + 1), SPAN
    try:
        cs = candles(minutes, N, gold)
        em = ema5.ema(cs)
        ready, _, _ = ema5.scan(cs, em, s)
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    cidx = {t: i for i, (t, _) in enumerate(cs)}
    lows = {cs[i][0]: min(cs[j][1][2] for j in range(i - 2, i + 1)) for i in range(2, len(cs))}
    out = []
    for r in ready:
        if r["side"] != "long":
            continue
        i = cidx[r["conf_ms"]]
        rng = [cs[j][1][1] - cs[j][1][2] for j in range(max(0, i - 13), i + 1)]
        out.append((r, sum(rng) / len(rng)))
    return out, lows


def run(minutes, ts, pos, sets, lows, s, start, mode, cap, unit, exit_, scale):
    trades, busy = [], -1
    buf = D(s["stop_buffer"])
    for r, atr in sets:
        e = r["entry_ms"]
        if e < start or e <= busy or e not in minutes:
            continue
        p = minutes[e][0]
        stop = r["setup_extreme"] - buf
        risk = p - stop
        if risk <= 0:
            continue
        if cap is not None:
            lim = D(str(cap)) * (atr if unit == "atr" else scale)
            if risk > lim:
                if mode == "skip":
                    continue
                stop, risk = p - lim, lim
        tgt = p + risk
        res = fixed(minutes, ts, pos[e], p, stop, tgt) if exit_ == "1R" else trail(minutes, ts, pos, e, p, stop, tgt, lows)
        if res is None or res["exit"] is None:
            continue
        busy = res["exit_ms"]
        n = res["exit"] - p - (p + res["exit"]) * FEE
        trades.append({"entry_ms": e, "usd": float(n / scale * D("0.4")), "won": n > 0, "risk": float(risk / scale)})
    return trades


def summ(tr):
    if not tr:
        return {"trades": 0}
    eq, peak, dd = 0.0, 0.0, 0.0
    months = {}
    for t in tr:
        eq += t["usd"]
        peak = max(peak, eq)
        dd = max(dd, peak - eq)
        m = datetime.fromtimestamp((t["entry_ms"] + IST_MS) / 1000, UTC).strftime("%Y-%m")
        months[m] = months.get(m, 0) + t["usd"]
    return {"trades": len(tr), "won_pct": round(100 * sum(t["won"] for t in tr) / len(tr), 1), "net_usd": round(eq, 2),
            "worst_trade": round(min(t["usd"] for t in tr), 2), "worst_month": round(min(months.values()), 2),
            "max_dd": round(dd, 2), "months_pos": f"{sum(v > 0 for v in months.values())}/{len(months)}",
            "max_risk_pts": round(max(t["risk"] for t in tr), 1), "months": {k: round(v, 2) for k, v in sorted(months.items())}}


VARIANTS = [("no cap", None, None, None)] + \
    [(f"skip > {c} pts", "skip", c, "pts") for c in (40, 50, 60, 75)] + \
    [(f"cap at {c} pts", "cap", c, "pts") for c in (40, 50, 60, 75)] + \
    [(f"skip > {c} ATR", "skip", c, "atr") for c in (4, 5, 6, 8)] + \
    [(f"cap at {c} ATR", "cap", c, "atr") for c in (4, 5, 6, 8)]


def market(mk):
    if mk == "xau":
        hist = minutes_of("xau")
        live = ema5.recent_minutes(datetime.now(UTC), days=(datetime.now(UTC) - datetime(2026, 10, 10, tzinfo=UTC)).days + 2,
                                   root=MAIN / "storage/bot-sentinel/live/1m")
        m = {**live, **hist}
        s, scale = ema5.settings_of(ema5.RULE_06), D(1)
    else:
        m = minutes_of(mk)
        s, scale = settings_for(m)
    return m, s | {"sells": False, "buys": True}, scale


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    out = {}
    for mk in ("xau", "xag", "natgas"):
        m, s, scale = market(mk)
        ts = sorted(m)
        pos = {t: i for i, t in enumerate(ts)}
        sets, lows = setups(m, s, mk == "xau")
        start = int(START[mk].timestamp() * 1000)
        if mk == "xau":
            risks = sorted(float(r["setup_extreme"] and (m[r["entry_ms"]][0] - r["setup_extreme"] + 1)) for r, _ in sets if r["entry_ms"] >= start and r["entry_ms"] in m)
            print(f"GOLD setup stop sizes (pts): median {stt.median(risks):.1f} · 75% {risks[3 * len(risks) // 4]:.1f} · 90% {risks[9 * len(risks) // 10]:.1f} · max {risks[-1]:.1f}")
        out[mk] = {}
        for ex in ("1R", "trail"):
            for name, mode, cap, unit in VARIANTS:
                out[mk][f"{ex} · {name}"] = summ(run(m, ts, pos, sets, lows, s, start, mode, cap, unit, ex, scale))
        if mk == "xau":
            print("\nGOLD · trades · won% · net $ · worst trade · worst month · max drawdown · months + · biggest stop")
            for k, v in out[mk].items():
                print(f"  {k:<24} {v['trades']:>3} · {v['won_pct']:>5}% · ${v['net_usd']:>8} · {v['worst_trade']:>7} · {v['worst_month']:>7} · {v['max_dd']:>6} · {v['months_pos']} · {v['max_risk_pts']}")
    print("\nCROSS-CHECK · net gold-equivalent $ · gold | silver | natgas   (worst month)")
    for k in out["xau"]:
        a, b, c = out["xau"][k], out["xag"][k], out["natgas"][k]
        print(f"  {k:<24} ${a['net_usd']:>8} ({a['worst_month']:>7}) | ${b['net_usd']:>8} ({b['worst_month']:>7}) | ${c['net_usd']:>8} ({c['worst_month']:>7})")
    print("\nGOLD by month · no cap vs skip > 5 ATR vs cap at 5 ATR (trail)")
    for k in out["xau"]["trail · no cap"]["months"]:
        print(f"  {k}  " + "  ".join(f"{n} {out['xau'][f'trail · {n}']['months'].get(k, 0):>8}" for n in ("no cap", "skip > 50 pts", "skip > 5 ATR", "cap at 5 ATR")))
    (OUT / "cap_study.json").write_text(json.dumps(out, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
