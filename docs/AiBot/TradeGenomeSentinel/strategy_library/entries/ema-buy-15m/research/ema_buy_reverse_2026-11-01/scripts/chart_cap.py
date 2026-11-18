"""15M EMA34 buy · A (current: no cap) vs B (skip setups whose stop is more than 4 × ATR) on one chart, all data
(owner 2026-11-01: "show skip 4 ATR on chart with all data with our current setup comparison, I want to see what you
are saying on the chart, how it is good"). Experiment only: results/chart_cap_all.html.

Both use the trail exit (REPORT §13/§14) and each picks its own trades one at a time (REPORT §15), so B can take a
setup A missed while it sat in a skipped trade. Every setup either variant traded is listed:
  both     traded by A and B
  skipped  traded by A, skipped by B (stop > 4 × ATR) — A's result is what B avoided (or missed)
  new      traded only by B (A was still in a trade B skipped)
  busy     traded only by A, B was in a "new" trade
ATR = mean 15M range of the 14 candles to the confirm candle. Gold history + live recordings, $ at 0.40 lots.

    python chart_cap.py [ATR multiple] [default month YYYY-MM | all]      (defaults: 4, all)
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
from cap_study import SPAN, market, setups  # noqa: E402
from chart_trail import trail  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
FEE, LOTS = ema5.FEE, ema5.LOTS
IST_MS = 19_800_000


def run(minutes, ts, pos, sets, lows, s, start, cap):
    out, busy = {}, -1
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
        if cap is not None and risk > D(str(cap)) * atr:
            continue
        res = trail(minutes, ts, pos, e, p, stop, p + risk, lows)
        if res["exit"] is None:
            continue
        busy = res["exit_ms"]
        n = res["exit"] - p - (p + res["exit"]) * FEE
        out[e] = {"exit": str(res["exit"]), "exit_ms": res["exit_ms"], "arm_ms": res["arm_ms"],
                  "steps": [(ms, str(v)) for ms, v in res["steps"]], "usd": round(float(n * LOTS), 2), "pts": str(round(n, 2))}
    return out


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    cap = float(sys.argv[1]) if len(sys.argv) > 1 else 4.0
    default_month = sys.argv[2] if len(sys.argv) > 2 else "all"
    m, s, _ = market("xau")
    ts = sorted(m)
    pos = {t: i for i, t in enumerate(ts)}
    sets, lows = setups(m, s, True)
    start = int(START["xau"].timestamp() * 1000)
    A = run(m, ts, pos, sets, lows, s, start, None)
    B = run(m, ts, pos, sets, lows, s, start, cap)
    buf = D(s["stop_buffer"])
    rows = []
    for r, atr in sets:
        e = r["entry_ms"]
        if e not in A and e not in B:
            continue
        p = m[e][0]
        stop = r["setup_extreme"] - buf
        risk = p - stop
        ratio = float(risk / atr)
        if e in A and e in B:
            cat = "both"
        elif e in A:
            cat = "skipped" if ratio > cap else "busy"
        else:
            cat = "new"
        rows.append({"entry_ms": e, "cat": cat, "entry": str(p), "stop": str(stop), "target": str(p + risk), "risk": str(round(risk, 2)),
                     "atr": str(round(atr, 2)), "ratio": round(ratio, 2), "limit": str(round(p - D(str(cap)) * atr, 2)),
                     "gap_ms": r["gap_ms"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "gaps": r["gaps"],
                     "a": A.get(e), "b": B.get(e)})
    def series(X):
        eq, pts = 0.0, []
        for e, v in sorted(X.items(), key=lambda kv: kv[1]["exit_ms"]):
            eq += v["usd"]
            pts.append({"time": v["exit_ms"] // 1000, "value": round(eq, 2)})
        return pts
    cs, em = None, None
    from tf_compare import candles
    ema5.ALPHA, ema5.STEP = D(2) / D(35), SPAN
    try:
        cs = candles(m, 15, True)
        em = ema5.ema(cs)
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    pad = start - 40 * SPAN
    data = {"cap": cap, "default_month": default_month,
            "candles": [{"time": t // 1000, "open": float(b[0]), "high": float(b[1]), "low": float(b[2]), "close": float(b[3])} for t, b in cs if t >= pad],
            "ema": [{"time": t // 1000, "value": float(round(e, 2))} for (t, _), e in zip(cs, em) if t >= pad],
            "trades": rows, "eqA": series(A), "eqB": series(B)}
    html = (HERE / "chart_cap_template.html").read_text(encoding="utf-8").replace("/*DATA*/null", json.dumps(data))
    p = OUT / "chart_cap_all.html"
    p.write_text(html, encoding="utf-8")
    cnt = {c: sum(x["cat"] == c for x in rows) for c in ("both", "skipped", "new", "busy")}
    print("written", p, cnt, "A $", round(sum(v["usd"] for v in A.values()), 2), "B $", round(sum(v["usd"] for v in B.values()), 2))
    for x in rows:
        if x["cat"] != "both":
            w = datetime.fromtimestamp((x["entry_ms"] + IST_MS) / 1000, UTC).strftime("%m-%d %H:%M")
            print(f"  {w}  {x['cat']:<7} stop {float(x['risk']):6.1f} pts = {x['ratio']:.1f} ATR · A {x['a']['usd'] if x['a'] else '—'} · B {x['b']['usd'] if x['b'] else '—'}")


if __name__ == "__main__":
    main()
