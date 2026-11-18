"""EMA5 snap-back 0.5 (`ema5-snapback-0.5`, doc 47 §10.14) — gold XAU-USDT, 3M, development period only.

The owner's own rule, agreed on nine marked charts (28–29 Oct 2026). Sell (buy mirrored: below ↔ above, red ↔ green,
high ↔ low); each candle against its own EMA(5):
  1. watch while candles touch the EMA (low ≤ EMA ≤ high);
  2. gap: a candle whose low is more than GAP above the EMA arms a sell; any number of gap candles, the newest is the
     "last gap candle"; with no setup waiting, a gap below the EMA arms a buy (while a sell waits, a gap below is a
     waiting candle: the owner's 28 Oct ~09:18 "no trade"; the other reading is run beside the primary, §10.15);
  3. return candle: the first red candle with ≥ BODY of its body below the EMA (less, or green: wait);
     cancel while waiting: a candle closes ≥ BREAK above the last gap candle's high → back to 1;
  4. confirm: the next candle closes ≥ CONFIRM below the return candle's close, else the setup ends (a later candle
     never counts; the confirm candle may itself arm a new setup);
  5. sell 0.40 lots at the open of the candle after the confirm candle;
  6. stop 10 / target 10 points on 1M (both in one minute = loss), fee 0.01 % per fill, one trade at a time.

    python -I ema5_snapback_05.py            checks (the nine charts), then the settings grid and the library export
    python -I ema5_snapback_05.py --checks   checks only

Writes ../results_0_5/ and the strategy library version 0.5 (main). The 28–29 Oct candles are sealed-period data:
used only to check that the code says what the owner agreed, never as a result.
"""
from __future__ import annotations

import csv
import json
import sys
from collections import Counter
from datetime import datetime, timedelta, timezone
from decimal import Decimal as D
from itertools import product
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))

import ema5_snapback as bt  # noqa: E402
import export_library as ex  # noqa: E402
from ema5_snapback_02 import live_m3  # noqa: E402

UTC = timezone.utc
VER = "0.5"
GAPS = [D("0"), D("0.25"), D("0.5"), D("1")]
BODIES = [D("0.40"), D("0.45"), D("0.50")]
BREAKS = [D("0"), D("0.25"), D("0.5")]
CONFIRMS = [D("0.25"), D("0.35"), D("0.5")]
PRIMARY = (D("0"), D("0.45"), D("0.25"), D("0.35"))  # owner 2026-10-31 / 11-01 (doc 47 §10.14)
SIZE = (D("10"), D("10"))
OUT = HERE.parent / "results_0_5"
LIB = bt.OP / f"docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/versions/{VER}"
SCRIPT = "docs/AiBot/TradeGenomeSentinel/research_ema5_2026-10-30/scripts/ema5_snapback_05.py"


def share(b, e, short):
    """the part of the body on the trade's side of the EMA (short: below), 0 … 1"""
    top, bot = max(b.open, b.close), min(b.open, b.close)
    body = top - bot
    if not body:
        return D(0)
    return (min(top, e) - bot) / body if short else (top - max(bot, e)) / body


def signals(m3, em, gap, body, brk, conf, switch=False):
    """every confirmed setup, both sides, in time order; a break in the 3M series resets the watch.
    switch: a gap on the other side while waiting ends the setup and arms the other side (False = it is a waiting
    candle; the owner's 28 Oct ~09:18 "no trade" mark needs False, doc 47 §10.15)"""
    out, st, n = [], None, len(m3)
    i = 0
    while i < n - 2:
        t, b = m3[i]
        e = em[i]
        if i and t - m3[i - 1][0] != bt.STEP:
            st = None
        if st:
            short = st["side"] == "short"
            red_green = b.close < b.open if short else b.close > b.open
            if red_green and share(b, e, short) >= body:
                c = m3[i + 1][1]
                ok = (c.close <= b.close - conf) if short else (c.close >= b.close + conf)
                if ok and m3[i + 1][0] - t == bt.STEP and m3[i + 2][0] - m3[i + 1][0] == bt.STEP:
                    out.append({"side": st["side"], "c5": t, "c6": m3[i + 1][0], "c7": m3[i + 2][0],
                                "c7_open": m3[i + 2][1].open, "ema_c6": em[i + 1], "run": len(st["gaps"]),
                                "i": {"gaps": st["gaps"], "waits": st["waits"], "ret": i, "conf": i + 1, "entry": i + 2},
                                "ext": st["ext"], "share": share(b, e, short), "margin": abs(c.close - b.close)})
                st = None
                i += 1  # the confirm candle is read again below as a fresh candle (it may arm a new setup)
                continue
            if (b.low > e + gap) if short else (b.high < e - gap):
                st["ext"] = b.high if short else b.low
                st["gaps"].append(i)
                i += 1
                continue
            if switch and ((b.high < e - gap) if short else (b.low > e + gap)):
                st = None  # a gap on the other side ends this setup and arms the other side below
            elif (b.close >= st["ext"] + brk) if short else (b.close <= st["ext"] - brk):
                st = None
            else:
                st["waits"].append(i)
        if not st:
            if b.low > e + gap:
                st = {"side": "short", "ext": b.high, "gaps": [i], "waits": []}
            elif b.high < e - gap:
                st = {"side": "long", "ext": b.low, "gaps": [i], "waits": []}
        i += 1
    return out


def explain(m3, em, s, p):
    gap, body, brk, conf = p
    short = s["side"] == "short"
    hhmm = lambda q: (m3[q][0] + bt.IST).strftime("%H:%M")
    r2 = lambda x: format(round(x, 2), "f")
    i = s["i"]
    steps = []
    for q in i["gaps"]:
        b, e = m3[q][1], em[q]
        d = (b.low - e) if short else (e - b.high)
        steps.append({"candle": "gap", "time": hhmm(q), "rule": f"whole candle {'above' if short else 'below'} the EMA (gap > {ex.num(gap)})",
                      "values": f"{'low' if short else 'high'} {r2(b.low if short else b.high)} vs EMA {r2(e)} · gap {r2(d)}", "ok": True})
    for q in i["waits"]:
        b, e = m3[q][1], em[q]
        steps.append({"candle": "wait", "time": hhmm(q), "rule": "not a return candle; no cancel",
                      "values": f"{'below' if short else 'above'} EMA {round(share(b, e, short) * 100)} % · close {r2(b.close)}", "ok": True})
    q = i["ret"]
    b, e = m3[q][1], em[q]
    steps.append({"candle": "return", "time": hhmm(q),
                  "rule": f"{'red' if short else 'green'}, ≥ {round(body * 100)} % of the body {'below' if short else 'above'} the EMA",
                  "values": f"{round(s['share'] * 100)} % · close {r2(b.close)} · EMA {r2(e)}", "margin": r2((s["share"] - body) * 100) + " %", "ok": True})
    c = m3[i["conf"]][1]
    steps.append({"candle": "confirm", "time": hhmm(i["conf"]),
                  "rule": f"closes ≥ {ex.num(conf)} {'below' if short else 'above'} the return candle's close",
                  "values": f"close {r2(c.close)} vs {r2(b.close)} · {r2(s['margin'])}", "margin": r2(s["margin"] - conf), "ok": True})
    steps.append({"candle": "entry", "time": hhmm(i["entry"]), "rule": f"{'sell' if short else 'buy'} at the open",
                  "values": f"open {r2(s['c7_open'])}", "ok": True})
    return steps


# ---- checks: the nine owner charts (doc 47 §10), entries agreed 28 Oct 04:30 → 29 Oct 18:00 IST --------------------
WANT = [("short" if x[0] == "S" else "long", x[1:]) for x in (
    "L10-28 05:21", "S10-28 05:51", "L10-28 08:45", "L10-28 14:51", "L10-28 15:12", "L10-28 17:39", "S10-28 18:06",
    "L10-28 20:21", "S10-29 00:27", "S10-29 01:48", "L10-29 02:12", "S10-29 02:33", "S10-29 05:36", "S10-29 07:09",
    "S10-29 07:42", "L10-29 08:24", "S10-29 08:36", "L10-29 09:09", "S10-29 09:27", "L10-29 10:15", "S10-29 10:30",
    "S10-29 11:03", "S10-29 12:48", "L10-29 13:36", "S10-29 14:09", "S10-29 14:51")]
NOT = [("short", "10-29 04:57"), ("long", "10-29 04:42"), ("long", "10-29 07:24"), ("short", "10-29 13:51"),
       ("short", "10-29 15:54"), ("short", "10-29 15:57"), ("short", "10-29 16:54"), ("short", "10-28 14:33")]


def checks():
    m3 = live_m3(["2026-10-27", "2026-10-28", "2026-10-29"])
    em = bt.ema(m3)
    lo, hi = datetime(2026, 10, 27, 23, 0, tzinfo=UTC), datetime(2026, 10, 29, 12, 30, tzinfo=UTC)
    got = {(s["side"], (s["c7"] + bt.IST).strftime("%m-%d %H:%M")) for s in signals(m3, em, *PRIMARY) if lo <= s["c7"] < hi}
    miss, extra = set(WANT) - got, got - set(WANT)
    bad = got & set(NOT)
    ok = not miss and not extra and not bad
    print(f"check nine charts: {'PASS' if ok else 'FAIL'} ({len(got)} entries, want {len(WANT)})"
          + (f" missing {sorted(miss)}" if miss else "") + (f" extra {sorted(extra)}" if extra else "")
          + (f" owner-rejected taken {sorted(bad)}" if bad else ""))
    return ok


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    if not checks():
        raise SystemExit("checks failed: the code does not match doc 47 §10.14; nothing run")
    if "--checks" in sys.argv:
        return
    m3, m1 = bt.load()
    em = bt.ema(m3)
    OUT.mkdir(exist_ok=True)
    code = {"branch": "exp/ema5-snapback", "commit": ex.git("log", "-1", "--format=%h", "--", SCRIPT) or "uncommitted",
            "script": SCRIPT, "uncommitted_changes": bool(ex.git("status", "--porcelain", "--", SCRIPT))}
    data = {"market": "xau", "instrument": "B-XAU_USDT", "source": "storage/bot-backtest/xau_usdt_1m.json (gated 1M cache, read only)",
            "sha256": ex.sha256(ex.CACHE), "m1_valid": len(m1), "m3_valid": len(m3), "series_builder": "lq-0.5"}
    period = {"name": "development", "from": ex.iso(bt.DEV_FROM), "to": ex.iso(bt.DEV_TO)}
    days = (bt.DEV_TO - bt.DEV_FROM).days
    rows, keep = [], {}
    f2 = lambda x: float(round(x, 2))
    for p in [*product(GAPS, BODIES, BREAKS, CONFIRMS), (*PRIMARY, True)]:
        sigs = signals(m3, em, *p)
        n_sig = sum(bt.DEV_FROM <= s["c7"] < bt.DEV_TO for s in sigs)
        trades, skipped, _ = bt.simulate(sigs, m1, "E1", SIZE, D("0"))
        row = {"gap": str(p[0]), "body": str(p[1]), "break": str(p[2]), "confirm": str(p[3]),
               "other_side_gap": "switches" if len(p) > 4 else "waits", "signals": n_sig,
               "signals_per_day": round(n_sig / days, 1), "skipped": skipped}
        for side in ("all", "short", "long"):
            tr = [x for x in trades if side == "all" or x["side"] == side]
            w = sum(x["result"] == "win" for x in tr)
            net = sum((x["net_usd"] for x in tr), D(0))
            gw = sum((x["net_usd"] for x in tr if x["net_usd"] > 0), D(0))
            gl = -sum((x["net_usd"] for x in tr if x["net_usd"] < 0), D(0))
            peak = dd = run = D(0)
            for x in tr:
                run += x["net_usd"]
                peak = max(peak, run)
                dd = max(dd, peak - run)
            row |= {f"{side}_trades": len(tr), f"{side}_win_pct": f2(D(100) * w / len(tr)) if tr else None,
                    f"{side}_net_usd": f2(net), f"{side}_pf": f2(gw / gl) if gl else None, f"{side}_max_dd_usd": f2(dd)}
        rows.append(row)
        if p == PRIMARY:
            keep = {"sigs": sigs, "trades": trades, "skipped": skipped, "n_sig": n_sig}
        print(f"{'switch ' if len(p) > 4 else ''}gap {p[0]:<4} body {p[1]} break {p[2]:<4} confirm {p[3]:<4} trades {row['all_trades']:>4} "
              f"win {row['all_win_pct']}% ${row['all_net_usd']:>8} | sells {row['short_trades']:>4} {row['short_win_pct']}% "
              f"${row['short_net_usd']:>8} | buys {row['long_trades']:>4} {row['long_win_pct']}% ${row['long_net_usd']:>8}", flush=True)
    with open(OUT / "grid.csv", "w", newline="", encoding="utf-8") as fh:
        wr = csv.DictWriter(fh, fieldnames=list(rows[0]))
        wr.writeheader()
        wr.writerows(rows)
    (OUT / "results.json").write_text(json.dumps({"version": f"ema5-snapback-{VER}", "spec": "docs/AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md §10.14",
                                                  "period": period, "exit": "stop 10 / target 10, 1M, both in one minute = loss",
                                                  "one_trade_at_a_time": True, "primary": [str(x) for x in PRIMARY], "data": data,
                                                  "code": code, "grid": rows}, indent=1), encoding="utf-8")

    # library: the primary run only (the grid is in results_0_5/grid.csv)
    sigs, trades = keep["sigs"], keep["trades"]
    by_c5 = {(s["side"], s["c5"]): s for s in sigs}
    idx3 = {t: i for i, (t, _) in enumerate(m3)}
    out, windows = [], set()
    tp, sl = SIZE
    for n_, t_ in enumerate(trades, 1):
        s = by_c5[(t_["side"], t_["signal_c5"])]
        short = t_["side"] == "short"
        i = s["i"]
        marks = [{"time": ex.iso(m3[q][0]), "label": "G"} for q in i["gaps"]]
        marks += [{"time": ex.iso(m3[q][0]), "label": "W"} for q in i["waits"]]
        marks += [{"time": ex.iso(m3[i["ret"]][0]), "label": "R"}, {"time": ex.iso(m3[i["conf"]][0]), "label": "C"},
                  {"time": ex.iso(m3[i["entry"]][0]), "label": "E"}]
        out.append({"id": f"T{n_:03d}", "signal": f"{t_['side']}-{s['c5']:%Y%m%dT%H%M}", "side": t_["side"],
                    "entry_time": ex.iso(t_["entry_time"]), "exit_time": ex.iso(t_["exit_time"]),
                    "entry": ex.num(t_["entry"]), "exit": ex.num(t_["exit"]),
                    "stop": ex.num(t_["entry"] + sl if short else t_["entry"] - sl),
                    "target": ex.num(t_["entry"] - tp if short else t_["entry"] + tp), "risk_pts": ex.num(sl),
                    "result": t_["result"], "gross_pts": ex.num(round(t_["gross_pts"], 6)),
                    "fees_pts": ex.num(round(t_["fees_pts"], 6)), "net_pts": ex.num(round(t_["net_pts"], 6)),
                    "net_usd": ex.num(round(t_["net_usd"], 6)), "minutes": t_["minutes"], "marks": marks,
                    "facts": {"gap_candles": s["run"], "wait_candles": len(i["waits"]),
                              "return_body_pct": round(float(s["share"]) * 100), "confirm_margin_pts": ex.num(round(s["margin"], 2))},
                    "explain": explain(m3, em, s, PRIMARY)})
        i_exit = idx3[s["c7"]]
        exit_bar = t_["exit_time"] - timedelta(minutes=1)
        while i_exit + 1 < len(m3) and m3[i_exit + 1][0] <= exit_bar:
            i_exit += 1
        i_to = i_exit
        for q in range(i_exit + 1, min(i_exit + 1 + ex.AFTER, len(m3))):
            if m3[q][0] + bt.STEP > bt.DEV_TO:
                break  # never draw a candle that closes inside the sealed validation period
            i_to = q
        windows.update(range(max(0, i["gaps"][0] - ex.BEFORE), i_to + 1))
    g, bo, br, co = PRIMARY
    rid = f"gap{ex.num(g)}-body{ex.num(bo * 100)}-break{ex.num(br)}-confirm{ex.num(co)}-tp10-sl10"
    run = {"format": "tg-library-run/1", "id": rid, "entry": "ema5-snapback", "version": VER,
           "title": f"gap > {ex.num(g)} · body ≥ {ex.num(bo * 100)} % · cancel {ex.num(br)} · confirm {ex.num(co)} · 10 / 10",
           "created": "2026-11-01", "primary": True, "market": "xau", "timeframe": "3M", "period": period,
           "settings": {"min_gap_pts": ex.num(g), "return_body_share": ex.num(bo), "cancel_break_pts": ex.num(br),
                        "confirm_margin_pts": ex.num(co), "entry": "open of the candle after the confirm candle",
                        "target_pts": "10", "stop_pts": "10", "one_trade_at_a_time": True, "lots": ex.num(bt.LOTS),
                        "describe": "gap candle → return candle in the trade's colour with the body share beyond the EMA → "
                                    "next candle closes beyond it by the confirm margin → enter at the next open; target 10 / stop 10"},
           "costs": {"fee_per_fill": ex.num(bt.FEE), "slippage_pts": "0", "spread": "unknown, not included",
                     "usd_per_point": ex.num(bt.LOTS * bt.UNIT)},
           "data": data, "code": code, "engines": {"series": "lq-0.5", "structure": None},
           "counts": {"signals_in_period": keep["n_sig"], "skipped_one_at_a_time": keep["skipped"], "not_filled": 0},
           "sensitivity": {}, "chart": "../../chart.json"}
    d = LIB / "runs" / rid
    d.mkdir(parents=True, exist_ok=True)
    (d / "run.json").write_text(json.dumps(run, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    (d / "trades.json").write_text(json.dumps({"format": "tg-library-trades/1", "trades": out}, separators=(",", ":"),
                                              ensure_ascii=False) + "\n", encoding="utf-8")
    candles = [[int(m3[i][0].timestamp()), float(m3[i][1].open), float(m3[i][1].high), float(m3[i][1].low),
                float(m3[i][1].close), round(float(em[i]), 4)] for i in sorted(windows)]
    (LIB / "chart.json").write_text(json.dumps({"format": "tg-library-chart/1", "timeframe": "3M", "times": "UTC seconds, candle open",
                                                "columns": ["time", "open", "high", "low", "close", "ema5"],
                                                "indicators": [{"column": "ema5", "label": "EMA(5)"}],
                                                "note": f"{ex.BEFORE} candles before the first gap candle to {ex.AFTER} after the exit; never past the development period",
                                                "candles": candles}, separators=(",", ":")) + "\n", encoding="utf-8")
    print(f"primary {rid}: {len(trades)} trades, sides {dict(Counter(x['side'] for x in trades))}; {len(candles)} chart candles → {LIB}")


if __name__ == "__main__":
    main()
