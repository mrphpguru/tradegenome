"""Final rule (§15.3/§17) + a break-even stop (owner 2026-11-01: "yes do and test and compare how it helps to increase
the profit" — after seeing 5 losers that were 20–29 pts up first but never reached 1R).

Final rule: 15M EMA34 mirrored setup, stop = setup low − 1, skip if stop > 4 × ATR, at 1R stop → entry then trail
under the last 3 candles' low. Added: once price is X above the entry (before 1R), the stop moves to the entry (+ lock).
The move applies from the next minute (a minute's low is checked before its high). X in points (gold; scaled by price
on the other markets), as a share of the stop (R), and in ATR. Each variant picks its own trades one at a time.

    python be_study.py      (writes ../results/be_study.json)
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

from deep import START  # noqa: E402
from cap_study import SPAN, market, setups  # noqa: E402
from bots.tradegenome_sentinel.alerts import ema5  # noqa: E402

OUT = HERE.parent / "results"
FEE = ema5.FEE
IST_MS = 19_800_000
CAP = D(4)


def walk(minutes, ts, k0, p, stop, target, lows, be, lock):
    cur, armed, moved = stop, False, False
    for k in range(k0, len(ts)):
        t = ts[k]
        o, h, lo, c = minutes[t]
        if lo <= cur:
            return cur, t, ("be" if moved and not armed else "trail" if armed else "stop")
        if not armed and h >= target:
            armed = True
            cur = max(cur, p)
        if be is not None and not moved and h >= p + be:
            moved = True
            cur = max(cur, p + lock)
        if armed and (t + 60_000) % SPAN == 0:
            ck = t + 60_000 - SPAN
            if ck in lows and lows[ck] > cur:
                cur = lows[ck]
    return None


def run(minutes, ts, pos, sets, lows, s, start, scale, var):
    unit, x, lock_pts = var
    out, busy = {}, -1
    buf = D(s["stop_buffer"])
    for r, atr in sets:
        e = r["entry_ms"]
        if e < start or e <= busy or e not in minutes:
            continue
        p = minutes[e][0]
        stop = r["setup_extreme"] - buf
        risk = p - stop
        if risk <= 0 or risk > CAP * atr:
            continue
        be = None if unit is None else D(str(x)) * (scale if unit == "pts" else risk if unit == "R" else atr)
        res = walk(minutes, ts, pos[e], p, stop, p + risk, lows, be, D(str(lock_pts)) * scale)
        if res is None:
            continue
        xp, xt, kind = res
        busy = xt
        n = xp - p - (p + xp) * FEE
        out[e] = {"usd": float(n / scale * D("0.4")), "pts": float(n / scale), "kind": kind, "exit_ms": xt}
    return out


def summ(tr, base=None):
    v = sorted(tr.items(), key=lambda kv: kv[1]["exit_ms"])
    if not v:
        return {"trades": 0}
    eq, peak, dd, months = 0.0, 0.0, 0.0, {}
    for e, t in v:
        eq += t["usd"]
        peak = max(peak, eq)
        dd = max(dd, peak - eq)
        k = datetime.fromtimestamp((e + IST_MS) / 1000, UTC).strftime("%Y-%m")
        months[k] = months.get(k, 0) + t["usd"]
    W = [t["pts"] for _, t in v if t["pts"] > 0]
    L = [t["pts"] for _, t in v if t["pts"] <= 0]
    out = {"trades": len(v), "won": len(W), "won_pct": round(100 * len(W) / len(v), 1), "net_usd": round(eq, 2),
           "avg_win": round(stt.mean(W), 2) if W else 0, "avg_loss": round(stt.mean(L), 2) if L else 0,
           "full_losses": sum(1 for _, t in v if t["kind"] == "stop"), "be_exits": sum(1 for _, t in v if t["kind"] == "be"),
           "worst_month": round(min(months.values()), 2), "max_dd": round(dd, 2),
           "months_pos": f"{sum(x > 0 for x in months.values())}/{len(months)}", "months": {k: round(x, 2) for k, x in sorted(months.items())}}
    if base is not None:  # the same entries in both: what the break-even did to them
        common = [e for e in tr if e in base]
        saved = [tr[e]["usd"] - base[e]["usd"] for e in common if base[e]["pts"] <= 0 and tr[e]["usd"] > base[e]["usd"] + 0.5]
        hurt = [tr[e]["usd"] - base[e]["usd"] for e in common if base[e]["pts"] > 0 and tr[e]["usd"] < base[e]["usd"] - 0.5]
        out |= {"losers_saved": len(saved), "saved_usd": round(sum(saved), 2), "winners_cut": len(hurt), "cut_usd": round(sum(hurt), 2)}
    return out


VARIANTS = {
    "final rule (no break-even)": (None, None, 0),
    "BE after +15 pts": ("pts", 15, 0),
    "BE after +20 pts": ("pts", 20, 0),
    "BE after +25 pts": ("pts", 25, 0),
    "BE after +30 pts": ("pts", 30, 0),
    "BE+2 after +20 pts": ("pts", 20, 2),
    "BE+2 after +25 pts": ("pts", 25, 2),
    "BE after +0.5R": ("R", 0.5, 0),
    "BE after +0.6R": ("R", 0.6, 0),
    "BE after +0.75R": ("R", 0.75, 0),
    "BE after +2 ATR": ("atr", 2, 0),
    "BE after +3 ATR": ("atr", 3, 0),
    "BE after +4 ATR": ("atr", 4, 0),
}


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    res = {}
    for mk in ("xau", "xag", "natgas"):
        m, s, scale = market(mk)
        ts = sorted(m)
        pos = {t: i for i, t in enumerate(ts)}
        sets, lows = setups(m, s, mk == "xau")
        start = int(START[mk].timestamp() * 1000)
        base = run(m, ts, pos, sets, lows, s, start, scale, VARIANTS["final rule (no break-even)"])
        res[mk] = {k: summ(run(m, ts, pos, sets, lows, s, start, scale, v) if v[0] else base, None if not v[0] else base) for k, v in VARIANTS.items()}
    g = res["xau"]
    print("GOLD · trades · won% · net $ · avg win / avg loss pts · full losses · BE exits · worst month · max DD · months+ · losers saved ($) · winners cut ($)")
    for k, v in g.items():
        print(f"  {k:<28} {v['trades']:>3} · {v['won_pct']:>5}% · ${v['net_usd']:>8} · {v['avg_win']:>6} / {v['avg_loss']:>7} · {v['full_losses']:>2} · {v['be_exits']:>2} · "
              f"{v['worst_month']:>7} · {v['max_dd']:>6} · {v['months_pos']} · {v.get('losers_saved', '—')} ({v.get('saved_usd', '')}) · {v.get('winners_cut', '—')} ({v.get('cut_usd', '')})")
    print("\nCROSS-CHECK · net gold-equivalent $ (max drawdown) · gold | silver | natgas")
    for k in VARIANTS:
        a, b, c = res["xau"][k], res["xag"][k], res["natgas"][k]
        print(f"  {k:<28} ${a['net_usd']:>8} ({a['max_dd']:>6}) | ${b['net_usd']:>8} ({b['max_dd']:>6}) | ${c['net_usd']:>8} ({c['max_dd']:>6})")
    print("\nGOLD by month · final vs BE +20 pts vs BE +25 pts vs BE +0.75R")
    for k in g["final rule (no break-even)"]["months"]:
        print(f"  {k}  " + "  ".join(f"{n[:16]:<16} {g[n]['months'].get(k, 0):>8}" for n in ("final rule (no break-even)", "BE after +20 pts", "BE after +25 pts", "BE after +0.75R")))
    (OUT / "be_study.json").write_text(json.dumps(res, indent=1), encoding="utf-8")


if __name__ == "__main__":
    main()
