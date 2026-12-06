"""RSI 52/32 NIFTY · stop-loss + "no trade after 3:15 PM" test (PREREGISTRATION.md), from the v0.2 study's script:
the 0.1 backtest (imported unchanged) with the owner's real Kotak charges (config/option_charges.json), a stop at
k × the sold option's entry price (checked at each NSE close), re-entry on the next fresh RSI cross, and the 15:15
candle blocked in 2025–26.
Usage: python3 sl.py <data dir with nifty_m1.tsv + bhav.tsv> [runs]
"""
from __future__ import annotations

import json
import random
import sys
from datetime import date, timedelta
from pathlib import Path

import pandas as pd

HERE = Path(__file__).resolve().parent
# the 0.1 study's scripts: beside this folder (in the library entry) or under the library from the experiment branch
OLD = next(p for p in (HERE.parents[1] / "research_nifty_rsi_5232_2026-12-06/scripts",
                       HERE.parents[1] / "strategy_library/entries/rsi-5232-nifty/research/research_nifty_rsi_5232_2026-12-06/scripts")
           if p.exists())
sys.path.insert(0, str(OLD))
DATA = Path(sys.argv[1])
RUNS = int(sys.argv[2]) if len(sys.argv) > 2 else 100
sys.argv = [sys.argv[0], str(DATA)]  # the 0.1 modules read their data dir from argv[1]
import backtest as B  # noqa: E402
import check_signals as CS  # noqa: E402

# the owner's real Kotak charges (one owner: config/option_charges.json, newest version) replace the 0.1 estimate
_CFG = next(p / "config/option_charges.json" for p in HERE.parents if (p / "config/option_charges.json").exists())
_CH = max(json.loads(_CFG.read_text())["versions"], key=lambda v: v["from"])


def kotak_pts(day, price, sell):
    t = price * B.LOT
    x = {"brokerage": _CH["brokerage_per_order"], "exchange": _CH["exchange_txn_pct"] / 100 * t,
         "stt": (_CH["stt_sell_pct"] if sell else _CH["stt_buy_pct"]) / 100 * t, "sebi": _CH["sebi_pct"] / 100 * t,
         "stamp": (_CH["stamp_sell_pct"] if sell else _CH["stamp_buy_pct"]) / 100 * t}
    x["gst"] = _CH["gst_pct"] / 100 * sum(x[k] for k in _CH["gst_on"])
    return sum(x.values()) / B.LOT


B.charges_pts = kotak_pts

OUT = HERE.parent / "results"
DEV_END, CONF_START = B.DEV_END, B.CONF_START

EVENTS = {date.fromisoformat(x) for x in """
2022-02-01 2023-02-01 2024-02-01 2024-07-23 2025-02-01 2026-02-01 2024-06-04
2021-10-08 2021-12-08 2022-02-10 2022-04-08 2022-05-04 2022-06-08 2022-08-05 2022-09-30 2022-12-07
2023-02-08 2023-04-06 2023-06-08 2023-08-10 2023-10-06 2023-12-08 2024-02-08 2024-04-05 2024-06-07
2024-08-08 2024-10-09 2024-12-06 2025-02-07 2025-04-09 2025-06-06 2025-08-06 2025-10-01 2025-12-05
2026-02-06 2026-04-08 2026-06-05 2026-08-05 2026-10-07 2026-12-04""".split()}


# ---- signals (idea 1, idea 4) ---------------------------------------------------------------------------------------

def sig_levels(h, up=52, lo=32, confirm=1, daily=False):
    """Stop-and-reverse sides from the 1H RSI: beyond the level on `confirm` closes in a row; `daily` = only the day's
    last candle (labelled 15:30) counts."""
    r = h.rsi.iloc[100:]
    if daily:
        r = r[[t.time() == pd.Timestamp("15:30").time() for t in r.index]]
    pos, rows, run_up, run_lo = None, [], 0, 0
    for ts, v in r.items():
        run_up = run_up + 1 if v > up else 0
        run_lo = run_lo + 1 if v < lo else 0
        new = "CE" if run_lo >= confirm else "PE" if run_up >= confirm else None
        if new and new != pos:
            rows.append((ts, new))
            pos = new
    return rows


def crosses(h, up=52, lo=32, blocked=lambda ts: False):
    """Every fresh RSI cross (above up → PE, below lo → CE). A cross on a blocked candle waits: it counts at the next
    unblocked candle if RSI is still beyond the level (the 'not after 3:15 PM' rule)."""
    rows, prev, pend = [], None, None
    for ts, v in h.rsi.iloc[100:].items():
        side = None
        if prev is not None:
            if v > up and (prev <= up or pend == "PE"):
                side = "PE"
            elif v < lo and (prev >= lo or pend == "CE"):
                side = "CE"
        if pend and side is None:
            pend = None  # RSI came back inside before an unblocked candle: the waiting signal is gone
        if side and blocked(ts):
            pend, side = side, None
        elif side:
            pend = None
            rows.append((ts, side))
        prev = v
    return rows


def to_days(rows, days, skip=frozenset()):
    """(candle time, side) → (trading day, side), as the 0.1 main() does; a signal whose candle day is in `skip` is dropped."""
    out, last = [], days[-1]
    for ts, s in rows:
        d0 = ts.date()
        if d0 in skip:
            continue
        d = d0
        while d not in days and d <= last:
            d = d + timedelta(days=1)
        if d in days:
            out.append((d, s))
    return out


# ---- the simulation with an exit hook (idea 3): 0.1's simulate, plus a check at each day's close ----------------------

def simulate(events, ch, spot, rolls, exit_rule=None, allow=None):
    """0.1's B.simulate with one addition: after the day's prices, `exit_rule(pos, day_pnl, state)` may close the
    position (both legs at that day's close, why = 'take_profit' / 'lock'); then flat until the next signal."""
    if exit_rule is None and allow is None:
        return B.simulate("d30", events, ch, spot, rolls)[0]
    # run day by day: wrap B.simulate's loop by splitting events at exits — simplest exact way is to re-implement the
    # loop with the same helpers (copied from 0.1, unchanged except the marked block)
    legs, pos, last_px, stats = [], None, {}, {"no_strike": 0, "stale_exit": 0, "rolls": 0}
    ev_by_day = {}
    for d, s in events:
        ev_by_day.setdefault(d, []).append(s)
    start = events[0][0] if events else None
    trade_no = 0
    st = {}

    def px_or_last(d, leg):
        p = ch.price(d, leg["e"], leg["k"], leg["typ"])
        if p is None:
            stats["stale_exit"] += 1
            return last_px.get((leg["e"], leg["k"], leg["typ"]), 0.0)
        return p

    def close_leg(d, leg, why):
        p = px_or_last(d, leg)
        role = leg["role"]
        sign = 1 if role == "sold" else -1
        gross = sign * (leg["open_px"] - p)
        cost = 2 * B.SLIP[role] + B.charges_pts(leg["open_day"], leg["open_px"], role == "sold") + B.charges_pts(d, p, role != "sold")
        legs.append({**{k: leg[k] for k in ("trade", "side", "role", "typ", "e", "k", "open_day", "open_px")},
                     "close_day": d, "close_px": p, "why": why, "gross": round(gross, 2), "cost": round(cost, 2), "net": round(gross - cost, 2)})
        return gross

    def open_pos(d, side, rolled, keep_trade=None):
        nonlocal trade_no
        typ = side
        sp = spot.get(d)
        if sp is None:
            return None
        k = e = None
        for skip in (0, 1):
            e = B.quarterly_after(ch, d, skip)
            k = B.choose("d30", ch, d, e, typ, sp) if e else None
            if k is not None:
                break
        if k is None:
            stats["no_strike"] += 1
            return None
        he = B.hedge_expiry(ch, d, rolled)
        hk = k + B.HEDGE_GAP if typ == "CE" else k - B.HEDGE_GAP
        got = B.hedge_pick(ch, d, he, hk, typ) if he else None
        sp_px = ch.price(d, e, k, typ)
        if got is None or sp_px is None:
            stats["no_strike"] += 1
            return None
        hk, hp = got
        if keep_trade is None:
            trade_no += 1
        t = keep_trade or trade_no
        return {"side": side, "realised": 0.0,
                "legs": [{"trade": t, "side": side, "role": "sold", "typ": typ, "e": e, "k": k, "open_day": d, "open_px": sp_px},
                         {"trade": t, "side": side, "role": "hedge", "typ": typ, "e": he, "k": hk, "open_day": d, "open_px": hp}]}

    for d in ch.days:
        if start is None or d < start:
            continue
        for lg in (pos or {}).get("legs", []):
            p = ch.price(d, lg["e"], lg["k"], lg["typ"])
            if p is not None:
                last_px[(lg["e"], lg["k"], lg["typ"])] = p
        if pos and d in rolls:
            sold, hedge = pos["legs"][0], pos["legs"][-1]
            if sold["e"].year == d.year and sold["e"].month == d.month:
                done = sum(close_leg(d, lg, "roll") for lg in pos["legs"])
                carry = pos["realised"] + done
                new = open_pos(d, pos["side"], True, keep_trade=sold["trade"])
                if new:
                    new["realised"] = carry
                pos = new
            elif hedge["role"] == "hedge" and (hedge["e"].year, hedge["e"].month) <= (d.year, d.month):
                pos["realised"] += close_leg(d, hedge, "hedge_roll")
                he = B.hedge_expiry(ch, d, True)
                got = B.hedge_pick(ch, d, he, hedge["k"], hedge["typ"]) if he else None
                if got is not None:
                    pos["legs"][1] = {**hedge, "e": he, "k": got[0], "open_day": d, "open_px": got[1]}
                else:
                    pos["legs"] = [sold]
        for s in ev_by_day.get(d, []):
            if pos and pos["side"] == s:
                continue
            if pos:
                for lg in pos["legs"]:
                    close_leg(d, lg, "signal")
                pos = None
            st = {}
            if allow is not None and not allow(d, s):  # an entry filter (diagnosis part 2): stay flat until the next signal
                continue
            pos = open_pos(d, s, d >= next((r for r in sorted(rolls) if r.year == d.year and r.month == d.month), date.max))
        # ---- the idea-3 exit (the only addition): at the day's close ----
        if pos and pos["legs"][0]["open_day"] != d:
            open_pnl = 0.0
            ok = True
            for lg in pos["legs"]:
                p = ch.price(d, lg["e"], lg["k"], lg["typ"])
                if p is None:
                    ok = False
                    break
                open_pnl += (lg["open_px"] - p) if lg["role"] == "sold" else (p - lg["open_px"])
            if ok and exit_rule is not None and exit_rule(pos, pos["realised"] + open_pnl, st, ch, d):
                for lg in pos["legs"]:
                    close_leg(d, lg, exit_rule.why)
                pos = None
    if pos:
        for lg in pos["legs"]:
            close_leg(ch.days[-1], lg, "open_at_end")
    return legs


def take_profit(frac):
    def rule(pos, pnl, st, ch, d):
        sold = pos["legs"][0]
        p = ch.price(d, sold["e"], sold["k"], sold["typ"])
        return p is not None and p <= frac * sold["open_px"]
    rule.why = f"take_profit_{int(frac * 100)}"
    return rule


def stop(mult):
    def rule(pos, pnl, st, ch, d):
        sold = pos["legs"][0]
        p = ch.price(d, sold["e"], sold["k"], sold["typ"])
        return p is not None and p >= mult * sold["open_px"]
    rule.why = f"stop_{mult}x"
    return rule


def lock(arm=40.0):
    def rule(pos, pnl, st, ch, d):
        if pnl >= arm:
            st["armed"] = True
        return bool(st.get("armed")) and pnl <= 0
    rule.why = f"lock_{int(arm)}"
    return rule


# ---- run ------------------------------------------------------------------------------------------------------------

def main():
    ch = B.Chains(DATA / "bhav.tsv")
    h = CS.hourly()
    h["rsi"] = CS.rsi(h.close)
    spot = B.spot_close(h)
    rolls = B.roll_days(ch)
    days = ch.days
    dayset = set(days)
    prev_day = {days[i]: days[i - 1] for i in range(1, len(days))}
    before_events = {prev_day[e] for e in EVENTS if e in prev_day}
    last = lambda ts: ts.time() == pd.Timestamp("15:30").time()  # noqa: E731 - the 15:15–15:30 candle
    t25 = lambda ts: last(ts) and ts.date() >= date(2025, 1, 1)  # noqa: E731
    ev_all = to_days(crosses(h), days)
    ev_t = to_days(crosses(h, blocked=t25), days)
    ev_t_all = to_days(crosses(h, blocked=last), days)
    V = {
        "0.1": (to_days(sig_levels(h), days), None),
        "0.1 (fresh crosses)": (ev_all, None),
        "V1 stop 2x": (ev_all, stop(2.0)),
        "V1 stop 1.5x": (ev_all, stop(1.5)),
        "V1 stop 2.5x": (ev_all, stop(2.5)),
        "V2 no 3:15 in 2025-26": (ev_t, None),
        "V2-all no 3:15 every year": (ev_t_all, None),
        "V3 stop 2x + no 3:15": (ev_t, stop(2.0)),
    }
    out = {"charges": _CH["id"], "variants": {}}
    rng = random.Random(20261206)
    for name, (ev, rule) in V.items():
        legs = simulate(ev, ch, spot, rolls, rule)
        pd.DataFrame(legs).to_csv(OUT / f"trades_{name.split()[0]}.csv", index=False)
        r = {"signals": len(ev), "dev": B.summarise(legs, hi=DEV_END), "conf": B.summarise(legs, lo=CONF_START), "all": B.summarise(legs),
             "y2026": B.summarise(legs, lo=date(2026, 1, 1)), "stops": sorted({str(x["close_day"]) for x in legs if str(x["why"]).startswith("stop")})}
        if name == "0.1":
            base_legs = pd.DataFrame(legs)
        if r["stops"]:  # what each stopped trade made in 0.1 (same sold option opened the same day)
            L = pd.DataFrame(legs)
            st = L[L.why.astype(str).str.startswith("stop")].groupby("trade").agg(open_day=("open_day", "min"), side=("side", "first"), net=("net", "sum"))
            bt = base_legs.groupby("trade").agg(open_day=("open_day", "min"), side=("side", "first"), net=("net", "sum"))
            m = st.merge(bt, on=["open_day", "side"], how="left", suffixes=("_stop", "_0.1"))
            r["stopped_trades"] = {"n": int(len(m)), "with_stop": round(float(m.net_stop.sum()), 1),
                                   "same_trades_in_0.1": round(float(m["net_0.1"].sum()), 1), "matched": int(m["net_0.1"].notna().sum())}
        devs, confs = [], []
        for _ in range(RUNS):
            evr = [(d, rng.choice(["PE", "CE"])) for d, _ in ev]
            lr = simulate(evr, ch, spot, rolls, rule)
            devs.append(B.summarise(lr, hi=DEV_END)["net"])
            confs.append(B.summarise(lr, lo=CONF_START)["net"])
        q = lambda xs, p: round(sorted(xs)[int(p * (len(xs) - 1))], 1)  # noqa: E731
        r["random"] = {"runs": RUNS, "dev_median": q(devs, .5), "dev_p90": q(devs, .9), "conf_median": q(confs, .5), "conf_p90": q(confs, .9)}
        out["variants"][name] = r
        print(f"{name:28s} trades {r['all']['trades']:4d} all {r['all']['net']:8.1f} dev {r['dev']['net']:8.1f} conf {r['conf']['net']:8.1f} "
              f"2026 {r['y2026']['net']:7.1f} fall {r['all']['deepest_fall']:8.1f} win {r['all']['win_pct']:5.1f}% nobest3 {r['all']['net_without_best3']:7.1f} "
              f"stops {len(r['stops'])} coin p90 all? dev {r['random']['dev_p90']:6.1f} conf {r['random']['conf_p90']:6.1f} {r.get('stopped_trades', '')}", flush=True)
        if name == "0.1":
            assert abs(r["all"]["net"] - 685.2) < 0.3 and r["all"]["trades"] == 173, f"0.1 does not reproduce: {r['all']}"
    (OUT / "summary.json").write_text(json.dumps(out, indent=1, default=str))


if __name__ == "__main__":
    main()
