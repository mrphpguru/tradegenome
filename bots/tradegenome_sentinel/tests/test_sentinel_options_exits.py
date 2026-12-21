"""Step 4 "When to exit" on option legs (owner 21 Dec 2026): lock in profit, a stop on each leg, move the other legs to
cost, take half off, close N days before expiry. Same fake chain as the position tests."""
from __future__ import annotations

import pytest

from bots.tradegenome_sentinel.options import catalog, position
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import Fake, chart_trade, ms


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
