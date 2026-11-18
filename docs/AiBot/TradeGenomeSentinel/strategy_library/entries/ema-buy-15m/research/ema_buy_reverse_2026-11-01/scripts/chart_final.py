"""EMA buy · the final candidate rule on a chart, with every setup it skipped and why (owner 2026-11-01: "keep 4 ATR
skip, show final rule chart, can it be possible to see the skipped trades due to this so I can understand the reasons
properly"). Experiment only: results/chart_final_all.html.

Final rule (REPORT §15.3, owner kept the 4-ATR skip on 2026-11-01): 15M candles, EMA(34), the mirrored 0.6 setup
(gap > 1 below the EMA, green return ≥ 45 % above, cancel 0.25, confirm 0.35), entry at the next open, stop = setup
low − 1, SKIP if the stop is more than 4 × ATR below the entry (ATR = mean high−low of the 14 15M candles up to the
confirm), exit: at 1R the stop moves to the entry, then trails under the lowest low of the last three 15M candles.
One trade at a time; a skipped setup does not block later ones.

Every setup the rule saw is listed:
  taken    traded
  skip     stop > 4 × ATR: with the candle that made the setup low, the 14 ATR candles, and the result it would have
           had if taken (the same trail exit, run on its own)
  busy     a trade was open (shown on request)

    python chart_final.py [ATR multiple] [default month YYYY-MM | all]      (defaults: 4, 2026-10)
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
from chart_trail import trail  # noqa: E402
from tf_compare import candles  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
N, LENGTH = 15, 34
SPAN = N * 60_000
FEE, LOTS = ema5.FEE, ema5.LOTS
IST_MS = 19_800_000


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    cap = D(sys.argv[1]) if len(sys.argv) > 1 else D(4)
    default_month = sys.argv[2] if len(sys.argv) > 2 else "2026-10"
    m, s, _ = market("xau")
    ts = sorted(m)
    pos = {t: i for i, t in enumerate(ts)}
    start = int(START["xau"].timestamp() * 1000)
    ema5.ALPHA, ema5.STEP = D(2) / D(LENGTH + 1), SPAN
    try:
        cs = candles(m, N, True)
        em = ema5.ema(cs)
        ready, _, _ = ema5.scan(cs, em, s)
    finally:
        ema5.ALPHA, ema5.STEP = D(2) / D(6), 180_000
    cidx = {t: i for i, (t, _) in enumerate(cs)}
    lows = {cs[i][0]: min(cs[j][1][2] for j in range(i - 2, i + 1)) for i in range(2, len(cs))}
    buf = D(s["stop_buffer"])
    rows, busy = [], -1
    for r in ready:
        e = r["entry_ms"]
        if r["side"] != "long" or e < start or e not in m:
            continue
        p = m[e][0]
        stop = r["setup_extreme"] - buf
        risk = p - stop
        if risk <= 0:
            continue
        ci = cidx[r["conf_ms"]]
        a0 = max(0, ci - 13)
        rng = [cs[j][1][1] - cs[j][1][2] for j in range(a0, ci + 1)]
        atr = sum(rng) / len(rng)
        gi = cidx[r["gap_ms"]]
        low_i = min(range(gi, ci + 1), key=lambda j: cs[j][1][2])
        res = trail(m, ts, pos, e, p, stop, p + risk, lows)
        if res["exit"] is None:
            continue
        n = res["exit"] - p - (p + res["exit"]) * FEE
        if e <= busy:
            cat = "busy"
        elif risk > cap * atr:
            cat = "skip"
        else:
            cat = "taken"
            busy = res["exit_ms"]
        lr = (cs[low_i][1][1] - cs[low_i][1][2]) / atr
        # why the stop is wide, for the reader (descriptive buckets, not part of the rule)
        why = "spike" if lr >= D("2.5") else "quiet" if risk <= 35 else "deep"
        rows.append({"entry_ms": e, "cat": cat, "why": why, "entry": str(p), "stop": str(stop), "target": str(p + risk), "risk": str(round(risk, 2)),
                     "atr": str(round(atr, 2)), "ratio": round(float(risk / atr), 2), "limit": str(round(p - cap * atr, 2)),
                     "atr_from": cs[a0][0], "atr_to": cs[ci][0], "low_ms": cs[low_i][0], "setup_low": str(r["setup_extreme"]),
                     "low_range_atr": round(float((cs[low_i][1][1] - cs[low_i][1][2]) / atr), 2),
                     "gap_ms": r["gap_ms"], "ret_ms": r["ret_ms"], "conf_ms": r["conf_ms"], "gaps": r["gaps"],
                     "exit": str(res["exit"]), "exit_ms": res["exit_ms"], "arm_ms": res["arm_ms"],
                     "steps": [(ms, str(v)) for ms, v in res["steps"]], "usd": round(float(n * LOTS), 2), "pts": str(round(n, 2))})
    pad = start - 40 * SPAN
    eq, curve = 0.0, []
    for x in sorted((x for x in rows if x["cat"] == "taken"), key=lambda x: x["exit_ms"]):
        eq += x["usd"]
        curve.append({"time": x["exit_ms"] // 1000, "value": round(eq, 2)})
    data = {"cap": float(cap), "default_month": default_month, "trades": rows, "eq": curve,
            "candles": [{"time": t // 1000, "open": float(b[0]), "high": float(b[1]), "low": float(b[2]), "close": float(b[3])} for t, b in cs if t >= pad],
            "ema": [{"time": t // 1000, "value": float(round(e, 2))} for (t, _), e in zip(cs, em) if t >= pad]}
    html = (HERE / "chart_final_template.html").read_text(encoding="utf-8").replace("/*DATA*/null", json.dumps(data))
    p = OUT / "chart_final_all.html"
    p.write_text(html, encoding="utf-8")
    tk = [x for x in rows if x["cat"] == "taken"]
    sk = [x for x in rows if x["cat"] == "skip"]
    print("written", p)
    print(f"taken {len(tk)} · won {sum(x['usd'] > 0 for x in tk)} · ${sum(x['usd'] for x in tk):.2f}")
    print(f"skipped {len(sk)} · would have won {sum(x['usd'] > 0 for x in sk)} · would have made ${sum(x['usd'] for x in sk):.2f} (each on its own)")
    print(f"busy {sum(x['cat'] == 'busy' for x in rows)}")
    for x in sk:
        w = datetime.fromtimestamp((x["entry_ms"] + IST_MS) / 1000, UTC).strftime("%m-%d %H:%M")
        print(f"  skip {w}  stop {float(x['risk']):6.1f} pts · ATR {float(x['atr']):5.1f} · {x['ratio']:.1f}× · low candle {x['low_range_atr']:.1f}× ATR · if taken ${x['usd']}")


if __name__ == "__main__":
    main()
