"""Step 4 "When to exit" on option legs (owner 21 Dec 2026): lock in profit, a stop on each leg, move the other legs to
cost, take half off, close N days before expiry. Same fake chain as the position tests."""
from __future__ import annotations

import pytest

from bots.tradegenome_sentinel.options import catalog, position
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import Fake, chart_trade, ms, straddle


def straddle(lots=1, **extra):
    legs = [{**lg, "lots": lots} for lg in catalog.template("short_straddle")["legs"]]
    return {"instrument": "options", "underlying": "nifty", "legs": legs, **extra}


def path(points):
    """A spot path through (hh, mm, price) points, flat between them."""
    def spot(t):
        px = points[0][2]
        for h, m, p in points:
            if t >= ms(h, m):
                px = p
        return px
    return spot


def test_a_leg_stop_closes_only_that_leg_and_the_other_runs_to_the_chart_exit():
    src = Fake(path([(9, 0, 26000.0), (11, 0, 26250.0)]))  # up 250: the sold call jumps, the sold put sinks
    r = position.run(straddle(leg_stop={"pct": 30}), chart_trade(ms(9, 20), ms(15, 15)), src)
    ce, pe = r["legs"]
    assert ce["stopped"] == "leg_stop" and ce["exit_ms"] == ms(11, 0) and ce["exit"] >= ce["entry"] * 1.3 - 1
    assert "parts" not in pe and pe["exit_ms"] == ms(15, 15) and r["exit_kind"] == "time"
    gross = sum((lg["entry"] - lg["exit"]) * lg["qty"] for lg in r["legs"])
    assert r["gross_inr"] == pytest.approx(gross, abs=0.05)


def test_others_to_cost_closes_the_put_when_it_comes_back_to_its_own_price():
    src = Fake(path([(9, 0, 26000.0), (11, 0, 26250.0), (13, 0, 25950.0)]))
    r = position.run(straddle(leg_stop={"pct": 30, "others_to_cost": True}), chart_trade(ms(9, 20), ms(15, 15)), src)
    ce, pe = r["legs"]
    assert ce["stopped"] == "leg_stop" and pe["stopped"] == "at_cost" and pe["exit"] >= pe["entry"]
    assert pe["exit_ms"] == ms(13, 0) and r["exit_kind"] == "leg_stops" and r["exit_ms"] == ms(13, 0)


def test_lock_in_profit_waits_for_the_level_then_closes_on_the_fall_back():
    src = Fake(path([(9, 0, 26000.0), (12, 0, 26000.0), (14, 0, 26180.0)]), iv=0.14)
    plain = position.run(straddle(), chart_trade(ms(9, 20), ms(12, 0)), src)
    reach = plain["gross_inr"] * 0.8  # decay alone reaches it by noon
    r = position.run(straddle(exits=[{"kind": "lock_inr", "value": round(reach), "keep": 0.01}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["exit_kind"] == "lock_inr" and r["exit_ms"] == ms(14, 0)
    never = position.run(straddle(exits=[{"kind": "lock_inr", "value": 10 ** 6, "keep": 0.01}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert never["exit_kind"] == "time"  # never reached: the lock never arms


def test_half_off_closes_half_the_lots_once_and_pays_charges_on_each_part():
    src = Fake(lambda t: 26000.0)
    r = position.run(straddle(lots=2, exits=[{"kind": "half_inr", "value": 1}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    for lg in r["legs"]:
        assert [p["why"] for p in lg["parts"]] == ["half", "exit"] and [p["qty"] for p in lg["parts"]] == [65, 65]
    one = position.run(straddle(lots=2), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["charges_inr"] > one["charges_inr"]  # two closing orders a leg


def test_close_days_before_expiry_closes_on_the_first_capture_of_that_day():
    src = Fake(lambda t: 26000.0)  # captures on 14 Dec only; the legs expire 15 Dec
    r = position.run(straddle(exits=[{"kind": "before_expiry_days", "value": 1}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["exit_kind"] == "before_expiry_days" and r["exit_ms"] == ms(9, 25)
    r = position.run(straddle(exits=[{"kind": "before_expiry_days", "value": 2}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["exit_kind"] == "before_expiry_days"  # already past that day: out at once
    p = straddle(exits=[{"kind": "before_expiry_days", "value": 1}])
    p["legs"] = [{**lg, "expiry": {"rule": "week", "n": 1}} for lg in p["legs"]]  # 22 Dec: the 21st is not today
    assert position.run(p, chart_trade(ms(9, 20), ms(15, 15)), src)["exit_kind"] == "time"


def test_exit_words_and_errors_for_the_new_exits():
    p = straddle(exits=[{"kind": "lock_inr", "value": 1500, "keep": 500}], leg_stop={"pct": 30, "others_to_cost": True})
    assert catalog.errors(p, "nifty") == []
    assert catalog.exit_words(p) == ["Once the profit reaches ₹1500, out if it falls back to ₹500",
                                     "Each option leg out when its price moves 30% against it; then the legs still open are out back at their own price"]
    assert "take half off needs 2 or more lots on every leg" in "; ".join(catalog.errors(straddle(exits=[{"kind": "half_inr", "value": 9}]), "nifty"))


def test_a_money_exit_says_how_far_apart_the_stored_prices_were():
    """Owner's first live backtest (21 Dec 2026): losses closed past ₹2,000. The limit is checked on each stored chain
    price, so a move between two of them closes past it; the trade carries that step for the page to say so."""
    src = Fake(path([(9, 0, 26000.0), (10, 30, 26400.0)]), gap={ms(10, 25)})  # one capture missing before the jump
    r = position.run(straddle(exits=[{"kind": "loss_inr", "value": 2000}]), chart_trade(ms(9, 20), ms(15, 15)), src)
    assert r["exit_kind"] == "loss_inr" and r["exit_ms"] == ms(10, 30) and r["check_gap_min"] == 10
    assert r["net_inr"] < -2000  # past the limit: the jump came between two stored prices, plus charges
    plain = position.run(straddle(), chart_trade(ms(9, 20), ms(15, 15)), Fake(lambda t: 26000.0))
    assert plain["check_gap_min"] is None


def test_a_monday_expiry_is_left_on_the_last_trading_day_before_it():
    """Owner 27 Dec 2026 (natural gas): "hold before expiry 1 day". 24 Aug 2026 is a Monday: out on Friday 21, never on the Monday."""
    from datetime import date
    from bots.tradegenome_sentinel.options import expiries
    assert expiries.close_day(date(2026, 8, 24), 1) == date(2026, 8, 21)
    assert expiries.close_day(date(2026, 8, 24), 1, lambda d: d != date(2026, 8, 21)) == date(2026, 8, 20)  # that Friday a holiday
    assert expiries.close_day(date(2026, 9, 23), 2) == date(2026, 9, 21) and expiries.close_day(date(2026, 9, 23), 0) == date(2026, 9, 23)


def test_a_position_without_a_clock_is_held_to_the_day_before_expiry_one_trade_at_a_time():
    from datetime import date, datetime, timedelta
    from bots.tradegenome_sentinel.options import history
    from bots.tradegenome_sentinel.strategies import ir_eval
    exps = [date(2026, 8, 24), date(2026, 9, 23), date(2026, 10, 23)]
    at = lambda d, h, m=0: int(datetime(d.year, d.month, d.day, h, m, tzinfo=history.IST).timestamp() * 1000)  # noqa: E731
    days = [d for i in range(60) if (d := date(2026, 8, 3) + timedelta(days=i)).weekday() < 5]  # to 1 Oct
    minutes = {at(d, 9) + i * 60_000: (280.0, 281.0, 279.0, 280.0) for d in days for i in range(120)}
    leg = lambda kind: {"side": "sell", "kind": kind, "strike": {"rule": "premium", "inr": 4}, "expiry": {"rule": "month", "n": 0}, "lots": 2}  # noqa: E731
    ir = {"tf": "15m", "tz": "Asia/Kolkata", "market": "mcx_natgas", "days": ["mon", "tue", "wed", "thu", "fri"], "side": "both", "max_trades_per_day": 1,
          "setup": [{"id": "t", "block": "at_time", "params": {"tf": "15m", "after_min": 60}, "window": {"session": "mcx_session"}}],
          "entry": {"block": "order", "params": {"type": "close"}}, "stop": {"block": "stop", "params": {"at": "none"}}, "target": {"block": "target", "params": {"kind": "none"}},
          "exit": [], "position": {"instrument": "options", "underlying": "mcx_natgas", "size": "NATGASMINI", "legs": [leg("CE"), leg("PE")],
                                   "exits": [{"kind": "before_expiry_days", "value": 1}]}}
    got = ir_eval.past_ir(ir, minutes, positions=True, expiries=lambda d: [e for e in exps if e >= d])["setups"]
    day = lambda x: history.ist_day(x).isoformat()  # noqa: E731
    ends = {day(x["entry_ms"]): x["exit_ms"] and day(x["exit_ms"]) for x in got}
    assert ends["2026-08-03"] == ends["2026-08-20"] == "2026-08-21" and not {"2026-08-21", "2026-08-24", "2026-09-22", "2026-09-23"} & set(ends), "no start on its last day or the expiry"
    assert ends["2026-08-25"] == "2026-09-22" and ends["2026-09-24"] is None, "still open when the data ends"

    def priced(rule, rows, stop_on=()):
        """price_rows with run() told the day each trade closes: the day before expiry, or at once on a stop day."""
        keep, position.run = position.run, lambda _p, x, *_a, **_k: {"opened": True, "status": "win", "net_inr": 1.0, "exit_ms": x["entry_ms"] + 60_000 if day(x["entry_ms"]) in stop_on else x["exit_ms"]}
        try:
            return [day(x["entry_ms"]) for x in position.price_rows(rule, rows, None)]
        finally:
            position.run = keep
    assert priced(ir, got) == ["2026-08-03", "2026-08-25", "2026-09-24"], "one trade at a time"
    assert priced(ir, got, {"2026-08-03", "2026-08-04"})[:4] == ["2026-08-03", "2026-08-04", "2026-08-05", "2026-08-25"], "a stop frees the rule: the next start is the next day's"
    to_expiry = {**ir, "position": {**ir["position"], "exits": []}}
    rows = ir_eval.past_ir(to_expiry, minutes, positions=True, expiries=lambda d: [e for e in exps if e >= d])["setups"]
    assert rows[0]["exit_ms"] and day(rows[0]["exit_ms"]) == "2026-08-24", "without a day before: to the expiry itself"
    clock = {**ir, "exit": [{"block": "time_exit", "params": {"at": "10:30"}}]}
    rows = ir_eval.past_ir(clock, minutes, positions=True, expiries=lambda d: [e for e in exps if e >= d])["setups"]
    assert len(priced(clock, rows)) == len(days), "a rule with a clock exit is as before"


def test_the_story_of_a_trade_held_for_weeks_opens_and_stays_small():
    """T40 27 Dec 2026: the first held trade's story said "No trade of this rule has its signal candle there"."""
    import importlib.util
    from pathlib import Path
    from bots.tradegenome_sentinel.strategies import bench
    keep = position.chain_for, bench.front_future
    spec = importlib.util.spec_from_file_location("story_stand_in", Path(__file__).resolve().parents[3] / "tests/e2e/story_stand_in.py")
    m = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(m)
    try:
        out = m.held()["result"]
    finally:
        position.chain_for, bench.front_future = keep
    play, text = out["story"]["play"], {s["step"]: s["text"] for s in out["story"]["steps"]}
    assert [s["when"] for s in play["steps"]] == ["14 Dec 09:40", "28 Dec 09:15"] and text["Result"].startswith("before expiry at 28 Dec 09:15 IST")
    assert "in 14 days" in text["Result"] and play["thin"]
    money = out["story"]["charts"][0]
    assert 200 < len(money["points"]) <= position.PATH_ROWS + 10 and money["title"] == "Your money, from start to end"
    assert money["table"]["rows"][-1][0].startswith("24 Dec") or money["table"]["rows"][-1][0].startswith("25 Dec")


def test_a_thinned_path_keeps_the_worst_the_best_and_every_change():
    path = [{"ms": i * 60_000, "net_inr": -500 if i == 1501 else 900 if i == 2222 else i % 7, "px": {1: 1.0} if i > 3000 else {1: 1.0, 2: 2.0}, "stop": {}} for i in range(5000)]
    got = position.thin({"path": path, "net_inr": 5})
    ms = [r["ms"] // 60_000 for r in got["path"]]
    assert {0, 1501, 2222, 3000, 3001, 4998, 4999} <= set(ms) and ms == sorted(ms) and len(ms) <= position.PATH_ROWS + 10 and got["path_step_min"] == 10
    assert position.thin({"path": path[:1600]})["path"] == path[:1600], "a day of prices is left as it is"


def test_a_very_wide_quote_is_no_price():
    """T40 27 Dec 2026: Mon 17 Aug 09:00 the 265 put stood at 1.15 / 29.90 (last 12.75), a minute later at 12.10 / 12.15; the test
    had closed a trade at 29.90."""
    from bots.tradegenome_sentinel.options import pricing
    q = lambda b, a, last=None: {"bid": b, "ask": a, "ltp": last}  # noqa: E731
    fill = lambda x, sell=False, u="mcx_natgas": pricing.test_fill(x, sell, u)  # noqa: E731
    assert fill(q(1.15, 29.9, 12.75)) == fill(q(1.25, 18.6, 4.6)) == fill(q(1.15, 29.9, 12.75), True) == (None, "wide")
    assert fill(q(None, 29.9, 12.75)) == (None, "wide") and fill(q(None, 0.1, 0.05)) == (0.1, "ask"), "one side only: against the last price"
    for ok in (q(12.1, 12.15, 12.15), q(0.05, 0.1), q(0.15, 0.55), q(3.2, 4.8, 0.05), q(3.15, 4.2)):  # real quotes of the owner's ₹4 strikes
        assert fill(ok)[1] == "ask", ok
    assert fill(q(100, 104, 90), u="nifty") == (104.0, "ask") and fill(q(40, 90, 60), u="nifty") == (None, "wide")


def test_a_stop_and_the_day_before_expiry_wait_for_a_real_price():
    src, bad = Fake(lambda t: 26000.0), ms(9, 31)
    first = src.snapshot

    def snapshot(at, expiry):
        s = first(at, expiry)
        if s is not None and at == bad:
            for k in s.chain:
                s.chain[k] = {kind: {**(v or {}), "bid": 1.0, "ask": 900.0} for kind, v in s.chain[k].items()}
        return s
    src.snapshot = snapshot
    rule = {"stop": {"unit": "pct", "value": 25}, "then": "to_cost"}
    pos = straddle()
    for lg in pos["legs"]:
        lg["exit"] = rule
    calm = position.run(pos, chart_trade(ms(9, 20), ms(15, 15)), src)
    assert calm["opened"] and not any(lg.get("stopped") for lg in calm["legs"]) and max(lg["exit"] for lg in calm["legs"]) < 900
