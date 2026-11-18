"""EMA5 snap-back backtest (`ema5-snapback-0.1`, doc 47) — gold XAU-USDT, 3M, development period only.

READ ONLY: reads the operational repo's gated gold cache (storage/bot-backtest/xau_usdt_1m.json, found through this
worktree's git link) and writes only ../results/. Builds the 1M / 3M series with Sentinel's own builder (lq-0.5
session calendar). Never an order; not part of Sentinel's live logic; the Senior EMA Coach is not touched.

    python -I ema5_snapback.py

Grid: body test B1 (≥ 50 % of the body across the EMA) / B2 (the whole candle) × entry E1 (open of C7) / E2 (limit at
the EMA during C7) × (target, stop) ∈ {0.10/0.10, 1/1, 2/2, 4/4, 10/10, 11/10} points × slippage rows {0, 0.10, 0.25} per market fill.
"""
from __future__ import annotations

import csv
import json
import statistics as stx
import sys
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D
from pathlib import Path

R = Path(__file__).resolve().parents[1]
WT = next(q for q in R.parents if (q / "bots" / "tradegenome_sentinel").is_dir())  # the repo (moved under the live strategy, doc 81)
OP = WT if (WT / ".git").is_dir() else Path((WT / ".git").read_text(encoding="utf-8").split(":", 1)[1].strip()).parents[2]
sys.path.insert(0, str(WT))
sys.stdout.reconfigure(encoding="utf-8")

from bots.tradegenome_sentinel import definition, observer_mtf  # noqa: E402
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402

UTC = timezone.utc
IST = timedelta(hours=5, minutes=30)
GOLD = ip.get("xau")
DEV_FROM, DEV_TO = GOLD.periods["development"]  # 19 Feb – 24 Jun 2026 IST; validation and holdout stay sealed
FEE = GOLD.fee_rate  # 0.01 % per fill (confirmed)
LOTS, UNIT = D("0.40"), D("1")  # 0.40 lots × 1 XAU per CoinDCX contract (unit_contract_value 1.0, checked 2026-10-30)
# (target, stop) in points; owner 2026-10-30: "SL 10 points, target 10" (example: buy 3966, stop 3956, target 3977)
SIZES = [(D("0.10"), D("0.10")), (D("1"), D("1")), (D("2"), D("2")), (D("4"), D("4")), (D("10"), D("10")), (D("11"), D("10"))]
SLIPS = [D("0"), D("0.10"), D("0.25")]
ALPHA = D(2) / D(6)  # EMA(5)
STEP = timedelta(minutes=3)
OUT = R / "results"
OUT.mkdir(exist_ok=True)


def load():
    mk = lambda r: Bar(Timeframe.M1, datetime.fromtimestamp(r["time"] / 1000, UTC), D(str(r["open"])), D(str(r["high"])),
                       D(str(r["low"])), D(str(r["close"])), None)
    m1 = {b.opened_at: b for b in map(mk, json.loads((OP / "storage/bot-backtest/xau_usdt_1m.json").read_text())["rows"])}
    with definition.active(definition.LQ05):
        ser = observer_mtf.all_series(m1, max(m1) + timedelta(minutes=1), start=min(m1))
    m3 = [(e.opened_at, e.bar) for e in ser[Timeframe.M3].entries if e.valid]
    m1v = [(e.opened_at, e.bar) for e in ser[Timeframe.M1].entries if e.valid]
    return m3, m1v


def ema(bars):
    out, e = [], None
    for _, b in bars:
        e = b.close if e is None else e + ALPHA * (b.close - e)
        out.append(e)
    return out


def touches(b, e):
    return b.low <= e <= b.high


def signals(m3, em, test):
    """every C5 / C6 pair that completes the sequence (both directions); entry candle C7 must follow C6 directly"""
    t = [x[0] for x in m3]
    contiguous = lambda i, j: all(t[k + 1] - t[k] == STEP for k in range(i, j))
    out = []
    n = len(m3)
    for j in range(4, n - 2):  # j = C5
        b5, b6 = m3[j][1], m3[j + 1][1]
        for side in ("short", "long"):
            away = (lambda b, e: b.low > e) if side == "short" else (lambda b, e: b.high < e)
            k = j - 1
            while k >= 0 and away(m3[k][1], em[k]):
                k -= 1
            run = j - 1 - k  # away candles C3 … C(j-1)
            if run < 2 or k < 1:
                continue
            c2, c1 = k, k - 1
            if not (touches(m3[c2][1], em[c2]) and touches(m3[c1][1], em[c1])):
                continue
            if not contiguous(c1, j + 2):
                continue
            if test == "B1":
                mid = min(b5.open, b5.close) + abs(b5.close - b5.open) / 2
            else:
                mid = (b5.high + b5.low) / 2
            back = mid <= em[j] if side == "short" else mid >= em[j]
            if not back:
                continue
            conf = b6.close < b5.low if side == "short" else b6.close > b5.high
            if not conf:
                continue
            out.append({"side": side, "c1": t[c1], "c5": t[j], "c6": t[j + 1], "c7": t[j + 2], "run": run,
                        "ema_c6": em[j + 1], "c7_open": m3[j + 2][1].open})
    return sorted(out, key=lambda s: s["c7"])


def simulate(sigs, m1, entry, size, slip):
    tp_pts, sl_pts = size
    """one trade at a time; exits walked on 1M (both levels in one minute → loss); E2 = limit at the EMA during C7"""
    idx = {t: i for i, (t, _) in enumerate(m1)}
    trades, skipped, nofill, busy_until = [], 0, 0, None
    for s in sigs:
        if not (DEV_FROM <= s["c7"] < DEV_TO):
            continue
        if busy_until is not None and s["c7"] < busy_until:
            skipped += 1
            continue
        i0 = idx.get(s["c7"])
        if i0 is None:
            continue
        short = s["side"] == "short"
        if entry == "E1":
            fill_i, price = i0, s["c7_open"] + (-slip if short else slip)
        else:
            lim, fill_i, price = s["ema_c6"], None, None
            for k in range(i0, min(i0 + 3, len(m1))):  # the three minutes of C7
                b = m1[k][1]
                if (b.open >= lim) if short else (b.open <= lim):
                    fill_i, price = k, b.open  # already beyond the limit at the minute's open: filled at the open
                    break
                if (b.high >= lim) if short else (b.low <= lim):
                    fill_i, price = k, lim
                    break
            if fill_i is None:
                nofill += 1
                continue
        tp = price - tp_pts if short else price + tp_pts
        sl = price + sl_pts if short else price - sl_pts
        res, exit_i, exit_p = None, None, None
        for k in range(fill_i, len(m1)):
            b = m1[k][1]
            hit_sl = (b.high >= sl) if short else (b.low <= sl)
            hit_tp = (b.low <= tp) if short else (b.high >= tp)
            if entry == "E2" and k == fill_i and price == lim:
                hit_tp = False  # the minute of a limit fill: only the stop can be known to come after the fill
            if hit_sl:
                res, exit_i, exit_p = "loss", k, sl + (slip if short else -slip)
                break
            if hit_tp:
                res, exit_i, exit_p = "win", k, tp
                break
        if res is None:
            break  # open at the end of the data
        gross = (price - exit_p) if short else (exit_p - price)
        fees = (price + exit_p) * FEE
        net = gross - fees
        t_in, t_out = m1[fill_i][0], m1[exit_i][0] + timedelta(minutes=1)
        busy_until = t_out
        trades.append({"side": s["side"], "signal_c5": s["c5"], "entry_time": t_in, "exit_time": t_out, "entry": price,
                       "exit": exit_p, "result": res, "gross_pts": gross, "fees_pts": fees, "net_pts": net,
                       "net_usd": net * LOTS * UNIT, "minutes": (t_out - t_in).total_seconds() / 60, "run": s["run"]})
    return trades, skipped, nofill


def session(t):
    h = t.hour  # UTC: Asia 23–07, London 07–12, New York 12–21, other 21–23 (approximate, for grouping only)
    return "Asia" if h >= 23 or h < 7 else "London" if h < 12 else "New York" if h < 21 else "other"


def summary(trades, skipped, nofill, n_sig):
    w = [t for t in trades if t["result"] == "win"]
    streak = worst = 0
    for t in trades:
        streak = streak + 1 if t["result"] == "loss" else 0
        worst = max(worst, streak)
    tot = sum((t["net_pts"] for t in trades), D(0))
    by = defaultdict(list)
    for t in trades:
        by[session(t["entry_time"])].append(t)
    f2 = lambda x: float(round(x, 2))
    return {"signals_in_period": n_sig, "trades": len(trades), "skipped_one_at_a_time": skipped, "e2_not_filled": nofill,
            "wins": len(w), "win_pct": f2(D(100) * len(w) / len(trades)) if trades else None,
            "avg_net_pts": f2(tot / len(trades)) if trades else None, "total_net_pts": f2(tot),
            "total_net_usd_0_40_lots": f2(tot * LOTS * UNIT), "avg_fees_pts": f2(sum((t["fees_pts"] for t in trades), D(0)) / len(trades)) if trades else None,
            "worst_losing_streak": worst, "median_minutes_in_trade": stx.median(t["minutes"] for t in trades) if trades else None,
            "by_session": {k: {"trades": len(v), "win_pct": f2(D(100) * sum(t["result"] == "win" for t in v) / len(v)),
                               "net_usd": f2(sum((t["net_pts"] for t in v), D(0)) * LOTS * UNIT)} for k, v in sorted(by.items())}}


def main():
    m3, m1 = load()
    em = ema(m3)
    print(f"3M candles {len(m3)}, 1M {len(m1)}; development {DEV_FROM:%Y-%m-%d} → {DEV_TO:%Y-%m-%d}", flush=True)
    res = {"version": "ema5-snapback-0.1", "spec": "docs/AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md",
           "data": {"cache": "storage/bot-backtest/xau_usdt_1m.json (operational repo, read only)", "m3": len(m3), "m1": len(m1),
                    "development": [DEV_FROM.isoformat(), DEV_TO.isoformat()]},
           "costs": {"fee_per_fill": str(FEE), "lots": str(LOTS), "usd_per_point": str(LOTS * UNIT), "spread": "unknown, not included"},
           "runs": {}}
    for test in ("B1", "B2"):
        sigs = signals(m3, em, test)
        n_sig = sum(DEV_FROM <= s["c7"] < DEV_TO for s in sigs)
        print(test, "signals in development:", n_sig, Counter(s["side"] for s in sigs if DEV_FROM <= s["c7"] < DEV_TO), flush=True)
        for entry in ("E1", "E2"):
            for size in SIZES:
                for slip in SLIPS:
                    trades, skipped, nofill = simulate(sigs, m1, entry, size, slip)
                    key = f"{test}·{entry}·tp={size[0]}·sl={size[1]}·slip={slip}"
                    res["runs"][key] = summary(trades, skipped, nofill, n_sig)
                    if slip == 0:
                        s = res["runs"][key]
                        print(f"  {key:<30} trades {s['trades']:>4} win {s['win_pct']}% avg net {s['avg_net_pts']} pts "
                              f"total ${s['total_net_usd_0_40_lots']} worst streak {s['worst_losing_streak']}", flush=True)
                    if test == "B1" and entry == "E1" and slip == 0:
                        with open(OUT / f"trades_B1_E1_tp{size[0]}_sl{size[1]}.csv", "w", newline="", encoding="utf-8") as fh:
                            wr = csv.writer(fh)
                            wr.writerow(["side", "signal_c5_ist", "entry_ist", "exit_ist", "entry", "exit", "result", "net_pts", "net_usd", "minutes"])
                            for t in trades:
                                wr.writerow([t["side"], (t["signal_c5"] + IST).strftime("%Y-%m-%d %H:%M"), (t["entry_time"] + IST).strftime("%Y-%m-%d %H:%M"),
                                             (t["exit_time"] + IST).strftime("%Y-%m-%d %H:%M"), t["entry"], t["exit"], t["result"],
                                             round(t["net_pts"], 3), round(t["net_usd"], 3), t["minutes"]])
    (OUT / "results.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")
    print("written", OUT / "results.json")


if __name__ == "__main__":
    main()
