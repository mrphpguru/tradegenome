"""EMA5 snap-back 0.2 / 0.3 (`ema5-snapback-0.2`, doc 47 §7; `ema5-snapback-0.3`, doc 47 §8) — gold XAU-USDT, 3M,
development period only. 0.3 = 0.2 + the away run is at most 5 candles (a longer run is rejected, not cut short).

Same data, costs, entry (E1, open of C7) and trade handling as 0.1 (ema5_snapback.py: load / ema / simulate reused);
only the signal rule changes:
  C1, C2 touch the EMA (C2 does not itself close X beyond it) → 2+ candles closing at least X beyond the EMA (the wick
  may touch) → 0..T turn candles closing beyond it by less than X → C5 closes back at or across the EMA (or, the
  comparison test: ≥ 50 % of the body back across) → C6 closes beyond C5's low / high → sell / buy at the open of C7;
  and the EMA moved at least R points from C2 to its extreme before C5.

    python -I ema5_snapback_02.py --version 0.3            checks (owner examples fire, 0.1 trade 1 does not), then the runs
    python -I ema5_snapback_02.py --version 0.3 --checks   checks only

Writes ../results_<version>/ and the strategy library version <version> (main). The 30 Oct 2026 example candles are in the sealed
period: used only to check that the rule says what the owner means, never as a result.
"""
from __future__ import annotations

import csv
import json
import sys
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import export_library as ex  # noqa: E402
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe  # noqa: E402

UTC = timezone.utc
X, T, N = D("1.0"), 2, 2  # owner 2026-10-30 (doc 47 §7.7): away distance, most turn candles, fewest away candles
RS = [D("2"), D("3"), D("4")]  # EMA move; 3 is the owner's value, 2 and 4 beside it
SIZES = [(D("10"), D("10")), (D("11"), D("10"))]
TESTS = {"close": "C5 closes back at or across the EMA", "body": "C5 has ≥ 50 % of its body back across the EMA (0.1's B1)"}
PRIMARY = ("close", D("3"), D("10"), D("10"))
MAX_AWAY = {"0.2": None, "0.3": 5}  # owner 2026-10-30: 0.2 caught long trend runs; at most 5 away candles
VER = sys.argv[sys.argv.index("--version") + 1] if "--version" in sys.argv else "0.2"
if VER not in MAX_AWAY:
    raise SystemExit(f"--version must be one of {sorted(MAX_AWAY)}")
OUT = HERE.parent / f"results_{VER.replace('.', '_')}"
LIB = bt.OP / f"docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/versions/{VER}"


def beyond(b, e, short):
    """how far the close is beyond the EMA on the side the move went (short: above)"""
    return (b.close - e) if short else (e - b.close)


def signals(m3, em, r, c5test):
    """every completed sequence of the chosen version, both sides; C1 … C7 contiguous 3M candles; one signal per C5"""
    t = [x[0] for x in m3]
    n = len(m3)
    out = {}
    for k in range(1, n - 4):  # k = C2
        for side in ("short", "long"):
            short = side == "short"
            c1, c2 = k - 1, k
            if not (bt.touches(m3[c1][1], em[c1]) and bt.touches(m3[c2][1], em[c2])):
                continue
            if beyond(m3[c2][1], em[c2], short) >= X:
                continue  # C2 itself would be an away candle: the run starts earlier
            a = k + 1
            while a < n and beyond(m3[a][1], em[a], short) >= X:
                a += 1
            away = list(range(k + 1, a))
            if len(away) < N or (MAX_AWAY[VER] is not None and len(away) > MAX_AWAY[VER]):
                continue
            p, turns = a, []
            while p < n and D(0) < beyond(m3[p][1], em[p], short) < X:
                turns.append(p)
                p += 1
            j = p  # C5
            if len(turns) > T or j + 2 >= n:
                continue
            b5, e5 = m3[j][1], em[j]
            if c5test == "close":
                back = b5.close <= e5 if short else b5.close >= e5
            else:
                mid = min(b5.open, b5.close) + abs(b5.close - b5.open) / 2
                back = mid <= e5 if short else mid >= e5
            if not back:
                continue
            ext = max(em[c2:j]) if short else min(em[c2:j])
            move = (ext - em[c2]) if short else (em[c2] - ext)
            if move < r:
                continue
            b6 = m3[j + 1][1]
            if not (b6.close < b5.low if short else b6.close > b5.high):
                continue
            if any(t[q + 1] - t[q] != bt.STEP for q in range(c1, j + 2)):
                continue
            key = (side, t[j])
            if key not in out:
                out[key] = {"side": side, "c1": t[c1], "c5": t[j], "c6": t[j + 1], "c7": t[j + 2], "run": len(away),
                            "turns": len(turns), "ema_move": move, "ema_c6": em[j + 1], "c7_open": m3[j + 2][1].open,
                            "i": {"c1": c1, "c2": c2, "away": away, "turns": turns, "c5": j}}
    return sorted(out.values(), key=lambda s: s["c7"])


def explain(m3, em, s, c5test):
    short = s["side"] == "short"
    hhmm = lambda q: (m3[q][0] + bt.IST).strftime("%H:%M")
    r2 = lambda x: format(round(x, 2), "f")
    side_word = "above" if short else "below"
    steps = []
    for q, name in ((s["i"]["c1"], "C1"), (s["i"]["c2"], "C2")):
        b, e = m3[q][1], em[q]
        steps.append({"candle": name, "time": hhmm(q), "rule": "touches the EMA (low ≤ EMA ≤ high)",
                      "values": f"low {r2(b.low)} ≤ EMA {r2(e)} ≤ high {r2(b.high)}", "ok": True})
    for n_, q in enumerate(s["i"]["away"], 1):
        b, e = m3[q][1], em[q]
        steps.append({"candle": f"A{n_}", "time": hhmm(q), "rule": f"closes at least {X} {side_word} the EMA",
                      "values": f"close {r2(b.close)} vs EMA {r2(e)}", "margin": r2(beyond(b, e, short) - X), "ok": True})
    for q in s["i"]["turns"]:
        b, e = m3[q][1], em[q]
        steps.append({"candle": "turn", "time": hhmm(q), "rule": f"closes {side_word} the EMA by less than {X} (EMA flattens)",
                      "values": f"close {r2(b.close)} vs EMA {r2(e)} ({r2(beyond(b, e, short))})", "ok": True})
    steps.append({"candle": "EMA", "time": "", "rule": f"EMA {'rises' if short else 'falls'} at least R points from C2 to its {'top' if short else 'bottom'}",
                  "values": f"moved {r2(s['ema_move'])} points", "ok": True})
    j = s["i"]["c5"]
    b5, e5 = m3[j][1], em[j]
    if c5test == "close":
        steps.append({"candle": "C5", "time": hhmm(j), "rule": f"closes at or {'below' if short else 'above'} the EMA",
                      "values": f"close {r2(b5.close)} vs EMA {r2(e5)}", "margin": r2(-beyond(b5, e5, short)), "ok": True})
    else:
        mid = min(b5.open, b5.close) + abs(b5.close - b5.open) / 2
        steps.append({"candle": "C5", "time": hhmm(j), "rule": f"body middle at or {'below' if short else 'above'} the EMA",
                      "values": f"body middle {r2(mid)} vs EMA {r2(e5)}", "margin": r2((e5 - mid) if short else (mid - e5)), "ok": True})
    b6 = m3[j + 1][1]
    lvl = b5.low if short else b5.high
    steps.append({"candle": "C6", "time": hhmm(j + 1), "rule": f"closes {'below' if short else 'above'} C5's {'low' if short else 'high'}",
                  "values": f"close {r2(b6.close)} vs {r2(lvl)}", "margin": r2((lvl - b6.close) if short else (b6.close - lvl)), "ok": True})
    steps.append({"candle": "C7", "time": hhmm(j + 2), "rule": f"{'sell' if short else 'buy'} at the open",
                  "values": f"open {r2(m3[j + 2][1].open)}", "ok": True})
    return steps


# ---- checks: the owner's examples (doc 47 §7.5) fire, 0.1's trade 1 does not -------------------------------------
def live_m3(days):
    rows = [json.loads(line) for d in days for line in open(bt.OP / f"storage/bot-sentinel/live/1m/{d}.jsonl")]
    b = {}
    for r in rows:
        k = r["t"] // 180000 * 180000
        o, h, lo, c = (D(r[x]) for x in ("o", "h", "l", "c"))
        b[k] = [b[k][0], max(b[k][1], h), min(b[k][2], lo), c, b[k][4] + 1] if k in b else [o, h, lo, c, 1]
    return [(datetime.fromtimestamp(k / 1000, UTC), Bar(Timeframe.M3, datetime.fromtimestamp(k / 1000, UTC), *v[:4], None))
            for k, v in sorted(b.items()) if v[4] == 3]


def ist(y, mo, d, h, mi):
    return datetime(y, mo, d, h, mi, tzinfo=UTC) - bt.IST


def checks(m3_dev=None, em_dev=None):
    ok = True
    m3 = live_m3(["2026-10-29", "2026-10-30"])
    em = bt.ema(m3)
    sig = signals(m3, em, D("3"), "close")
    want = [("example 1 (ref1)", "short", ist(2026, 10, 30, 6, 6), ist(2026, 10, 30, 6, 21), D("4016.60")),
            ("example 2 (ref2)", "short", ist(2026, 10, 30, 14, 9), ist(2026, 10, 30, 14, 33), D("4000.69"))]
    for name, side, c1, c5, entry in want:
        hit = [s for s in sig if s["c5"] == c5 and s["side"] == side]
        good = bool(hit) and hit[0]["c1"] == c1 and hit[0]["c7_open"] == entry
        ok &= good
        print(f"check {name}: {'PASS' if good else 'FAIL'}"
              + (f" (C1 {(hit[0]['c1'] + bt.IST):%H:%M}, C5 {(hit[0]['c5'] + bt.IST):%H:%M}, sell {hit[0]['c7_open']}, "
                 f"away {hit[0]['run']}, turns {hit[0]['turns']}, EMA +{round(hit[0]['ema_move'], 2)})" if hit else " (no signal)"))
    if m3_dev is not None:
        t1 = datetime(2026, 2, 20, 3, 24, tzinfo=UTC)  # 0.1 trade 1's C5 (08:54 IST)
        near = [s for t_ in ("close", "body") for r in RS for s in signals(m3_dev, em_dev, r, t_)
                if abs((s["c5"] - t1).total_seconds()) <= 1800]
        good = not near
        ok &= good
        print(f"check 0.1 trade 1 (20 Feb 08:54 IST) gives no {VER} signal: {'PASS' if good else 'FAIL'}")
    return ok


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if "--checks" in sys.argv:
        raise SystemExit(0 if checks() else 1)
    m3, m1 = bt.load()
    em = bt.ema(m3)
    if not checks(m3, em):
        raise SystemExit("checks failed: the rule does not match doc 47 §7.5; nothing run")
    OUT.mkdir(exist_ok=True)
    idx3 = {t: i for i, (t, _) in enumerate(m3)}
    script = "docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts/ema5_snapback_02.py"
    code = {"branch": "exp/ema5-snapback", "commit": ex.git("log", "-1", "--format=%h", "--", script) or "uncommitted",
            "script": script, "uncommitted_changes": bool(ex.git("status", "--porcelain", "--", script))}
    data = {"market": "xau", "instrument": "B-XAU_USDT", "source": "storage/bot-backtest/xau_usdt_1m.json (gated 1M cache, read only)",
            "sha256": ex.sha256(ex.CACHE), "m1_valid": len(m1), "m3_valid": len(m3), "series_builder": "lq-0.5"}
    period = {"name": "development", "from": ex.iso(bt.DEV_FROM), "to": ex.iso(bt.DEV_TO)}
    res = {"version": f"ema5-snapback-{VER}", "spec": "docs/AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md §7" + (" + §8" if VER == "0.3" else ""),
           "settings": {"X": str(X), "T": T, "N": N, "max_away": MAX_AWAY[VER]}, "runs": {}}
    windows = set()
    for c5test in TESTS:
        for r in RS:
            sigs = signals(m3, em, r, c5test)
            n_sig = sum(bt.DEV_FROM <= s["c7"] < bt.DEV_TO for s in sigs)
            by_c5 = {(s["side"], s["c5"]): s for s in sigs}
            for tp, sl in SIZES:
                sens = {}
                for slip in bt.SLIPS:
                    tr, sk, _ = bt.simulate(sigs, m1, "E1", (tp, sl), slip)
                    res["runs"][f"{c5test}·R={r}·tp={tp}·sl={sl}·slip={slip}"] = bt.summary(tr, sk, 0, n_sig)
                    if slip:
                        sens[f"slippage {ex.num(slip)}"] = {"trades": len(tr), "wins": sum(x["result"] == "win" for x in tr),
                                                            "total_net_usd": ex.num(round(sum((x["net_usd"] for x in tr), D(0)), 2))}
                trades, skipped, _ = bt.simulate(sigs, m1, "E1", (tp, sl), D("0"))
                out = []
                for n_, t_ in enumerate(trades, 1):
                    s = by_c5[(t_["side"], t_["signal_c5"])]
                    short = t_["side"] == "short"
                    i = s["i"]
                    marks = [{"time": ex.iso(m3[i["c1"]][0]), "label": "C1"}, {"time": ex.iso(m3[i["c2"]][0]), "label": "C2"}]
                    marks += [{"time": ex.iso(m3[q][0]), "label": "A"} for q in i["away"]]
                    marks += [{"time": ex.iso(m3[q][0]), "label": "T"} for q in i["turns"]]
                    marks += [{"time": ex.iso(s["c5"]), "label": "C5"}, {"time": ex.iso(s["c6"]), "label": "C6"},
                              {"time": ex.iso(s["c7"]), "label": "C7"}]
                    out.append({"id": f"T{n_:03d}", "signal": f"{t_['side']}-{s['c5']:%Y%m%dT%H%M}", "side": t_["side"],
                                "entry_time": ex.iso(t_["entry_time"]), "exit_time": ex.iso(t_["exit_time"]),
                                "entry": ex.num(t_["entry"]), "exit": ex.num(t_["exit"]),
                                "stop": ex.num(t_["entry"] + sl if short else t_["entry"] - sl),
                                "target": ex.num(t_["entry"] - tp if short else t_["entry"] + tp), "risk_pts": ex.num(sl),
                                "result": t_["result"], "gross_pts": ex.num(round(t_["gross_pts"], 6)),
                                "fees_pts": ex.num(round(t_["fees_pts"], 6)), "net_pts": ex.num(round(t_["net_pts"], 6)),
                                "net_usd": ex.num(round(t_["net_usd"], 6)), "minutes": t_["minutes"], "marks": marks,
                                "facts": {"away_candles": s["run"], "turn_candles": s["turns"],
                                          "ema_move_pts": ex.num(round(s["ema_move"], 2))},
                                "explain": explain(m3, em, s, c5test)})
                    i_exit = idx3[s["c7"]]
                    exit_bar = t_["exit_time"] - timedelta(minutes=1)
                    while i_exit + 1 < len(m3) and m3[i_exit + 1][0] <= exit_bar:
                        i_exit += 1
                    i_to = i_exit
                    for q in range(i_exit + 1, min(i_exit + 1 + ex.AFTER, len(m3))):
                        if m3[q][0] + bt.STEP > bt.DEV_TO:
                            break  # never draw a candle that closes inside the sealed validation period
                        i_to = q
                    windows.update(range(max(0, i["c1"] - ex.BEFORE), i_to + 1))
                rid = f"{c5test}-r{ex.num(r)}-tp{ex.num(tp)}-sl{ex.num(sl)}"
                run = {"format": "tg-library-run/1", "id": rid, "entry": "ema5-snapback", "version": VER,
                       "title": f"C5 {c5test} · EMA move ≥ {ex.num(r)} · target {ex.num(tp)} / stop {ex.num(sl)}",
                       "created": "2026-10-30", "primary": (c5test, r, tp, sl) == PRIMARY, "market": "xau", "timeframe": "3M",
                       "period": period,
                       "settings": {"c5_test": c5test, "ema_move_pts": ex.num(r), "away_close_pts": ex.num(X),
                                    "max_turn_candles": T, "min_away_candles": N, "max_away_candles": MAX_AWAY[VER], "entry": "E1", "target_pts": ex.num(tp),
                                    "stop_pts": ex.num(sl), "one_trade_at_a_time": True, "lots": ex.num(bt.LOTS),
                                    "describe": f"{TESTS[c5test]}; EMA move ≥ {ex.num(r)}; away closes ≥ {ex.num(X)}"
                                                + (f", {N}–{MAX_AWAY[VER]} away candles" if MAX_AWAY[VER] else "")
                                                + f"; ≤ {T} turn candles; entry at open of C7; target {ex.num(tp)} / stop {ex.num(sl)} points"},
                       "costs": {"fee_per_fill": ex.num(bt.FEE), "slippage_pts": "0", "spread": "unknown, not included",
                                 "usd_per_point": ex.num(bt.LOTS * bt.UNIT)},
                       "data": data, "code": code, "engines": {"series": "lq-0.5", "structure": None},
                       "counts": {"signals_in_period": n_sig, "skipped_one_at_a_time": skipped, "not_filled": 0},
                       "sensitivity": sens, "chart": "../../chart.json"}
                d = LIB / "runs" / rid
                d.mkdir(parents=True, exist_ok=True)
                (d / "run.json").write_text(json.dumps(run, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
                (d / "trades.json").write_text(json.dumps({"format": "tg-library-trades/1", "trades": out}, separators=(",", ":"),
                                                          ensure_ascii=False) + "\n", encoding="utf-8")
                tot = round(sum((x["net_usd"] for x in trades), D(0)), 2)
                w = sum(x["result"] == "win" for x in trades)
                print(f"{rid:<22} signals {n_sig:>3} trades {len(trades):>3} wins {w:>3} "
                      f"({(100 * w / len(trades)) if trades else 0:.1f} %) total ${tot}", flush=True)
                if c5test == "close" and r == D("3"):
                    with open(OUT / f"trades_close_r3_tp{tp}_sl{sl}.csv", "w", newline="", encoding="utf-8") as fh:
                        wr = csv.writer(fh)
                        wr.writerow(["side", "signal_c5_ist", "entry_ist", "exit_ist", "entry", "exit", "result", "net_pts", "net_usd", "minutes", "ema_move"])
                        for x in trades:
                            s = by_c5[(x["side"], x["signal_c5"])]
                            wr.writerow([x["side"], (x["signal_c5"] + bt.IST).strftime("%Y-%m-%d %H:%M"),
                                         (x["entry_time"] + bt.IST).strftime("%Y-%m-%d %H:%M"), (x["exit_time"] + bt.IST).strftime("%Y-%m-%d %H:%M"),
                                         x["entry"], x["exit"], x["result"], round(x["net_pts"], 3), round(x["net_usd"], 3), x["minutes"],
                                         round(s["ema_move"], 2)])
    (OUT / "results.json").write_text(json.dumps(res, indent=1, default=str), encoding="utf-8")
    candles = [[int(m3[i][0].timestamp()), float(m3[i][1].open), float(m3[i][1].high), float(m3[i][1].low),
                float(m3[i][1].close), round(float(em[i]), 4)] for i in sorted(windows)]
    (LIB / "chart.json").write_text(json.dumps({"format": "tg-library-chart/1", "timeframe": "3M", "times": "UTC seconds, candle open",
                                                "columns": ["time", "open", "high", "low", "close", "ema5"],
                                                "indicators": [{"column": "ema5", "label": "EMA(5)"}],
                                                "note": f"{ex.BEFORE} candles before C1 to {ex.AFTER} after the exit; never past the development period",
                                                "candles": candles}, separators=(",", ":")) + "\n", encoding="utf-8")
    print(f"{len(candles)} chart candles → {LIB}")


if __name__ == "__main__":
    main()
