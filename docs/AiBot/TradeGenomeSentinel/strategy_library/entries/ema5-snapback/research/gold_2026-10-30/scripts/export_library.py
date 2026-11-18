"""Export the EMA5 snap-back runs into the strategy library (doc 48) — gold, development period only.

Reuses ema5_snapback.py's own load / ema / signals / simulate, so the library shows exactly what the backtest did.
Writes into the operational repo's library folder (main):
    docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/versions/0.1/
        chart.json                      3M candles + EMA(5) around every trade (union of windows, development only)
        runs/<run-id>/run.json          settings, costs, data fingerprint, code commit (measures added by the library build)
        runs/<run-id>/trades.json       every trade, with the C1 / C2 / C5 / C6 / C7 marks

    python -I export_library.py
then on main:  python -I -m bots.tradegenome_sentinel.library.build
"""
from __future__ import annotations

import hashlib
import json
import subprocess
import sys
from datetime import timedelta
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402

LIB = bt.OP / "docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/versions/0.1"
CACHE = bt.OP / "storage/bot-backtest/xau_usdt_1m.json"
BEFORE, AFTER = 20, 10  # 3M candles drawn before C1 and after the exit
PRIMARY = ("B1", "E1", D("10"), D("10"))
iso = lambda t: t.strftime("%Y-%m-%dT%H:%M:%SZ")
num = lambda x: format(x.normalize(), "f") if isinstance(x, D) else x


def git(*args):
    return subprocess.run(["git", "-C", str(bt.WT), *args], capture_output=True, text=True).stdout.strip()


def sha256(p):
    h = hashlib.sha256()
    with open(p, "rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def explain(m3, em, idx3, s, test):
    """the rule, step by step, with this trade's own numbers and how far each test cleared (points)"""
    short = s["side"] == "short"
    hhmm = lambda t: (t + bt.IST).strftime("%H:%M")
    r2 = lambda x: format(round(x, 2), "f")
    j = idx3[s["c5"]]
    c1, c2 = idx3[s["c1"]], idx3[s["c1"]] + 1
    steps = []
    for k, name in ((c1, "C1"), (c2, "C2")):
        b, e = m3[k][1], em[k]
        steps.append({"candle": name, "time": hhmm(m3[k][0]), "rule": "touches the EMA (low ≤ EMA ≤ high)",
                      "values": f"low {r2(b.low)} ≤ EMA {r2(e)} ≤ high {r2(b.high)}", "ok": True})
    away = []
    for k in range(c2 + 1, j):
        b, e = m3[k][1], em[k]
        clear = (b.low - e) if short else (e - b.high)
        away.append(clear)
        steps.append({"candle": "away", "time": hhmm(m3[k][0]),
                      "rule": "entirely above the EMA (low > EMA)" if short else "entirely below the EMA (high < EMA)",
                      "values": f"low {r2(b.low)} > EMA {r2(e)}" if short else f"high {r2(b.high)} < EMA {r2(e)}",
                      "margin": r2(clear), "ok": True})
    b5, e5 = m3[j][1], em[j]
    if test == "B1":
        mid, what = min(b5.open, b5.close) + abs(b5.close - b5.open) / 2, "body middle"
    else:
        mid, what = (b5.high + b5.low) / 2, "candle middle"
    cross = (e5 - mid) if short else (mid - e5)
    steps.append({"candle": "C5", "time": hhmm(m3[j][0]),
                  "rule": f"{what} back {'at or below' if short else 'at or above'} the EMA",
                  "values": f"{what} {r2(mid)} {'≤' if short else '≥'} EMA {r2(e5)}", "margin": r2(cross), "ok": True})
    b6 = m3[j + 1][1]
    brk = (b5.low - b6.close) if short else (b6.close - b5.high)
    steps.append({"candle": "C6", "time": hhmm(m3[j + 1][0]),
                  "rule": "closes below C5's low" if short else "closes above C5's high",
                  "values": f"close {r2(b6.close)} {'<' if short else '>'} C5 {'low' if short else 'high'} {r2(b5.low if short else b5.high)}",
                  "margin": r2(brk), "ok": True})
    steps.append({"candle": "C7", "time": hhmm(m3[j + 2][0]), "rule": f"{'sell' if short else 'buy'} at the open",
                  "values": f"open {r2(m3[j + 2][1].open)}", "ok": True})
    return steps, min(away), cross, brk


def run_id(test, entry, tp, sl):
    return f"{test}-{entry}-tp{num(tp)}-sl{num(sl)}".lower().replace(".", "_")


def main():
    m3, m1 = bt.load()
    em = bt.ema(m3)
    idx3 = {t: i for i, (t, _) in enumerate(m3)}
    script = "docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts/ema5_snapback.py"
    code = {"branch": "exp/ema5-snapback", "commit": git("log", "-1", "--format=%h", "--", script), "script": script,
            "exporter": "docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts/export_library.py",
            "uncommitted_changes": bool(git("status", "--porcelain", "--", script))}
    data = {"market": "xau", "instrument": "B-XAU_USDT", "source": "storage/bot-backtest/xau_usdt_1m.json (gated 1M cache, read only)",
            "sha256": sha256(CACHE), "m1_valid": len(m1), "m3_valid": len(m3), "series_builder": "lq-0.5"}
    period = {"name": "development", "from": iso(bt.DEV_FROM), "to": iso(bt.DEV_TO)}
    windows = set()
    n_runs = 0
    for test in ("B1", "B2"):
        sigs = bt.signals(m3, em, test)
        by_c5 = {(s["side"], s["c5"]): s for s in sigs}
        n_sig = sum(bt.DEV_FROM <= s["c7"] < bt.DEV_TO for s in sigs)
        for entry in ("E1", "E2"):
            for tp, sl in bt.SIZES:
                trades, skipped, nofill = bt.simulate(sigs, m1, entry, (tp, sl), D("0"))
                out = []
                for n, t in enumerate(trades, 1):
                    s = by_c5[(t["side"], t["signal_c5"])]
                    short = t["side"] == "short"
                    steps, away_min, c5_cross, c6_break = explain(m3, em, idx3, s, test)
                    marks = [{"time": iso(s["c1"]), "label": "C1"}, {"time": iso(s["c1"] + bt.STEP), "label": "C2"}]
                    marks += [{"time": iso(m3[k][0]), "label": "A"} for k in range(idx3[s["c1"]] + 2, idx3[s["c5"]])]
                    marks += [{"time": iso(s["c5"]), "label": "C5"}, {"time": iso(s["c6"]), "label": "C6"},
                              {"time": iso(s["c7"]), "label": "C7"}]
                    out.append({"id": f"T{n:03d}", "signal": f"{t['side']}-{s['c5']:%Y%m%dT%H%M}", "side": t["side"],
                                "entry_time": iso(t["entry_time"]), "exit_time": iso(t["exit_time"]),
                                "entry": num(t["entry"]), "exit": num(t["exit"]),
                                "stop": num(t["entry"] + sl if short else t["entry"] - sl),
                                "target": num(t["entry"] - tp if short else t["entry"] + tp),
                                "risk_pts": num(sl), "result": t["result"], "gross_pts": num(round(t["gross_pts"], 6)),
                                "fees_pts": num(round(t["fees_pts"], 6)), "net_pts": num(round(t["net_pts"], 6)),
                                "net_usd": num(round(t["net_usd"], 6)), "minutes": t["minutes"], "marks": marks,
                                "facts": {"away_candles": s["run"], "ema_at_c6": num(round(s["ema_c6"], 4)),
                                          "away_clearance_min_pts": num(round(away_min, 2)),
                                          "c5_cross_pts": num(round(c5_cross, 2)), "c6_break_pts": num(round(c6_break, 2))},
                                "explain": steps})
                    i_from = max(0, idx3[s["c1"]] - BEFORE)
                    exit_bar = t["exit_time"] - timedelta(minutes=1)
                    i_exit = idx3[s["c7"]]
                    while i_exit + 1 < len(m3) and m3[i_exit + 1][0] <= exit_bar:
                        i_exit += 1
                    i_to = i_exit
                    for k in range(i_exit + 1, min(i_exit + 1 + AFTER, len(m3))):
                        if m3[k][0] + bt.STEP > bt.DEV_TO:
                            break  # never draw a candle that closes inside the sealed validation period
                        i_to = k
                    windows.update(range(i_from, i_to + 1))
                sens = {}
                for slip in bt.SLIPS[1:]:
                    st, _, _ = bt.simulate(sigs, m1, entry, (tp, sl), slip)
                    sens[f"slippage {num(slip)}"] = {"trades": len(st), "wins": sum(x["result"] == "win" for x in st),
                                                     "total_net_usd": num(round(sum((x["net_usd"] for x in st), D(0)), 2))}
                rid = run_id(test, entry, tp, sl)
                body = "body ≥ 50 % across (B1)" if test == "B1" else "whole candle ≥ 50 % across (B2)"
                ent = "open of C7 (E1)" if entry == "E1" else "limit at the EMA during C7 (E2)"
                run = {"format": "tg-library-run/1", "id": rid, "entry": "ema5-snapback", "version": "0.1",
                       "title": f"{test} · {entry} · target {num(tp)} / stop {num(sl)}",
                       "created": "2026-10-30", "primary": (test, entry, tp, sl) == PRIMARY,
                       "market": "xau", "timeframe": "3M", "period": period,
                       "settings": {"body_test": test, "entry": entry, "target_pts": num(tp), "stop_pts": num(sl),
                                    "one_trade_at_a_time": True, "lots": num(bt.LOTS),
                                    "describe": f"{body}; entry at {ent}; target {num(tp)} / stop {num(sl)} points"},
                       "costs": {"fee_per_fill": num(bt.FEE), "slippage_pts": "0", "spread": "unknown, not included",
                                 "usd_per_point": num(bt.LOTS * bt.UNIT)},
                       "data": data, "code": code, "engines": {"series": "lq-0.5", "structure": None},
                       "counts": {"signals_in_period": n_sig, "skipped_one_at_a_time": skipped, "not_filled": nofill},
                       "sensitivity": sens, "chart": "../../chart.json"}
                d = LIB / "runs" / rid
                d.mkdir(parents=True, exist_ok=True)
                (d / "run.json").write_text(json.dumps(run, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
                (d / "trades.json").write_text(json.dumps({"format": "tg-library-trades/1", "trades": out}, indent=1,
                                                          ensure_ascii=False) + "\n", encoding="utf-8")
                n_runs += 1
                wins = sum(x["result"] == "win" for x in out)
                print(f"{rid:<24} trades {len(out):>3} wins {wins:>3} total ${round(sum((x['net_usd'] for x in trades), D(0)), 2)}", flush=True)
    candles = [[int(m3[i][0].timestamp()), float(m3[i][1].open), float(m3[i][1].high), float(m3[i][1].low),
                float(m3[i][1].close), round(float(em[i]), 4)] for i in sorted(windows)]
    chart = {"format": "tg-library-chart/1", "timeframe": "3M", "times": "UTC seconds, candle open",
             "columns": ["time", "open", "high", "low", "close", "ema5"], "indicators": [{"column": "ema5", "label": "EMA(5)"}],
             "note": f"{BEFORE} candles before C1 to {AFTER} after the exit; never past the development period",
             "candles": candles}
    (LIB / "chart.json").write_text(json.dumps(chart, separators=(",", ":")) + "\n", encoding="utf-8")
    print(f"{n_runs} runs, {len(candles)} chart candles → {LIB}")


if __name__ == "__main__":
    main()
