"""Each leg on its own (owner 26 Dec 2026, mockup 126): a rule per leg (stop, target, trail, closing time), what the
others do when it stops, and entering the leg again. Same fake chain as the position tests."""
from __future__ import annotations

import pytest

from bots.tradegenome_sentinel.options import catalog, position
from bots.tradegenome_sentinel.tests.test_sentinel_options_exits import path, straddle
from bots.tradegenome_sentinel.tests.test_sentinel_options_position import Fake, chart_trade, ms

UP = [(9, 0, 26000.0), (11, 0, 26250.0)]  # the sold call jumps, the sold put sinks
STOP = {"unit": "pct", "value": 50}
AGAIN = {"how": "first_price", "times": 1, "until": "14:00"}


def day(points, position_, end=ms(15, 15)):
    p = position.run(position_, chart_trade(ms(9, 20), end), Fake(path(points)), path=True)
    assert p["gross_inr"] == pytest.approx(sum((lg["entry"] - lg["exit"]) * lg["qty"] * (1 if lg["side"] == "sell" else -1) for lg in p["legs"]), abs=0.5)
    return p


def own(p, **by):
    """The position with its own rule on legs n1, n2 …"""
    return {**p, "legs": [{**lg, **({"exit": by[f"n{i}"]} if f"n{i}" in by else {})} for i, lg in enumerate(p["legs"], 1)]}


def test_one_leg_loses_half_and_is_booked_while_the_other_continues():
    """Owner's example: "if any leg give lose by 50% book the lose and let the other leg continue"."""
    r = day(UP, straddle(leg_rules={"all": {"stop": STOP, "then": "stay"}}))
    ce, pe = r["legs"]
    assert ce["stopped"] == "leg_stop" and ce["exit"] >= ce["entry"] * 1.5 - 1 and ce["exit_ms"] == ms(11, 0)
    assert pe["exit_ms"] == ms(15, 15) and r["exit_kind"] == "time"


def test_the_older_leg_stop_gives_the_same_trade_as_the_same_rule_for_all():
    pts = [*UP, (13, 0, 25950.0)]
    for cost in (False, True):
        a = day(pts, straddle(leg_stop={"pct": 30, "others_to_cost": cost}))
        assert a == day(pts, straddle(leg_rules={"all": {"stop": {"unit": "pct", "value": 30}, "then": "to_cost" if cost else "stay"}}))


def test_each_leg_keeps_its_own_numbers():
    r = day(UP, own(straddle(), n1={"stop": {"unit": "pct", "value": 500}, "then": "stay"}, n2={"target": {"unit": "pts", "value": 20}, "then": "stay"}))
    ce, pe = r["legs"]
    assert ce["exit_ms"] == ms(15, 15) and pe["stopped"] == "leg_target" and pe["exit"] <= pe["entry"] - 20
    inr = day(UP, own(straddle(), n1={"stop": {"unit": "inr", "value": 6500}, "then": "stay"}))["legs"][0]
    assert inr["stopped"] == "leg_stop" and (inr["exit"] - inr["entry"]) * inr["qty"] >= 6500
    timed = day([(9, 0, 26000.0)], own(straddle(), n2={"at": "14:30", "then": "stay"}))["legs"]
    assert timed[1]["stopped"] == "leg_time" and timed[1]["exit_ms"] == ms(14, 30) and timed[0]["exit_ms"] == ms(15, 15)


def test_the_trail_starts_only_once_it_would_lock_in_a_profit():
    r = day([(9, 0, 26000.0), (10, 0, 25800.0), (12, 0, 25900.0)], own(straddle(), n1={"trail": {"unit": "pct", "value": 20}, "then": "stay"}))
    ce = r["legs"][0]
    assert ce["stopped"] == "leg_trail" and ce["exit"] < ce["entry"] and ce["exit_ms"] == ms(12, 0)
    up = day(UP, own(straddle(), n1={"trail": {"unit": "pct", "value": 20}, "then": "stay"}))["legs"][0]
    assert up["exit_ms"] == ms(15, 15)  # never in profit: the trail never starts


def test_a_stopped_leg_can_close_the_others_or_send_them_to_cost():
    r = day(UP, own(straddle(), n1={"stop": STOP, "then": "close"}))
    assert [lg["stopped"] for lg in r["legs"]] == ["leg_stop", "leg_close"] and r["exit_kind"] == "leg_close" and r["exit_ms"] == ms(11, 0)
    r = day([*UP, (13, 0, 25950.0)], own(straddle(), n1={"stop": STOP, "then": "to_cost"}))
    assert r["legs"][1]["stopped"] == "at_cost" and r["exit_kind"] == "leg_stops" and r["exit_ms"] == ms(13, 0)


def test_the_leg_enters_again_at_its_first_price_once_and_not_after_the_last_time():
    rule = {"stop": STOP, "then": "stay", "again": AGAIN}
    pts = [*UP, (12, 0, 25980.0), (12, 30, 26250.0), (13, 0, 25980.0)]
    r = day(pts, own(straddle(), n1=rule))
    ce = [lg for lg in r["legs"] if lg["n"] == 1]
    assert len(ce) == 2 and ce[1]["again"] == 1 and ce[1]["entry_ms"] == ms(12, 0) and ce[1]["entry"] <= ce[0]["entry"] and ce[1]["strike"] == ce[0]["strike"]
    assert ce[1]["stopped"] == "leg_stop" and ce[1]["exit_ms"] == ms(12, 30)  # stopped again: once a day is used up
    two = day(pts, own(straddle(), n1={**rule, "again": {**AGAIN, "times": 2}}))
    assert [lg["entry_ms"] for lg in two["legs"] if lg["n"] == 1] == [ms(9, 20), ms(12, 0), ms(13, 0)]
    assert two["charges_inr"] > r["charges_inr"]  # every new entry pays its charges
    late = day(pts, own(straddle(), n1={**rule, "again": {**AGAIN, "until": "11:30"}}))
    assert len(late["legs"]) == 2


def test_a_new_strike_is_picked_after_the_minutes():
    rule = {"stop": STOP, "then": "stay", "again": {"how": "new_strike", "minutes": 10, "times": 1, "until": "14:00"}}
    ce = [lg for lg in day(UP, own(straddle(), n1=rule))["legs"] if lg["n"] == 1]
    assert ce[1]["entry_ms"] == ms(11, 10) and ce[0]["strike"] == 26000.0 and ce[1]["strike"] == 26250.0 and ce[1]["expiry"] == ce[0]["expiry"]


def test_the_trade_waits_with_no_leg_open_only_while_one_may_still_enter():
    rule = {"stop": {"unit": "pct", "value": 50}, "at": "11:05", "then": "stay"}
    r = day(UP, own(straddle(), n1={"stop": STOP, "then": "stay", "again": AGAIN}, n2=rule))
    assert r["exit_kind"] == "legs_done" and r["exit_ms"] == ms(11, 5) and len(r["legs"]) == 2


def test_the_whole_trade_limit_counts_booked_legs_and_stops_new_entries():
    r = day([*UP, (12, 0, 25980.0)], own(straddle(exits=[{"kind": "loss_inr", "value": 2000}]), n1={"stop": STOP, "then": "stay", "again": AGAIN}))
    assert r["exit_kind"] == "loss_inr" and r["exit_ms"] == ms(11, 0) and len(r["legs"]) == 2


def test_an_open_paper_trade_waits_for_its_new_entry():
    p = own(straddle(), n1={"stop": STOP, "then": "stay", "again": AGAIN}, n2={"at": "11:05", "then": "stay"})

    class Now(Fake):
        def times(self, expiry, lo, hi):
            return [t for t in super().times(expiry, lo, hi) if t <= ms(11, 30)]
    r = position.run(p, chart_trade(ms(9, 20)), Now(path(UP)))
    assert r["status"] == "open" and r["exit_ms"] is None


def test_errors_and_words():
    ok = own(straddle(leg_rules={"sold": {"stop": STOP, "then": "stay", "again": AGAIN}}), n2={"then": "stay"})
    assert catalog.errors(ok, "nifty") == []
    assert catalog.exit_words(ok) == [
        "Sold option legs: stop at 50% against it, then the others stay open; enter again when its price is back at the first entry, at most 1 time a day, not after 14:00 IST",
        "Leg 2 on its own: no stop, it stays until the whole trade closes"]
    for bad in ({"stop": STOP}, {"then": "stay", "again": AGAIN}, {"stop": STOP, "then": "close", "again": AGAIN}, {"then": "stay", "at": "25:00"},
                {"then": "stay", "target": {"unit": "pct", "value": 120}}, {"then": "stay", "stop": {"unit": "pct", "value": True}}):
        assert len(catalog.errors(own(straddle(), n1=bad), "nifty")) == 1, bad


def test_the_story_tells_each_leg_close_and_the_new_entry():
    from bots.tradegenome_sentinel.strategies import ir_eval
    pts = [*UP, (12, 0, 25980.0)]
    pos = own(straddle(), n1={"stop": STOP, "then": "stay", "again": AGAIN})
    x = {**chart_trade(ms(9, 20), ms(15, 15)), "conf_ms": ms(9, 20)}
    p = position.run(pos, x, Fake(path(pts)), path=True)
    out = {"steps": [], "levels": [], "frame": {"from_ms": ms(9, 15), "to_ms": ms(15, 15)}, "lines": []}
    f = {t: (path(pts)(t),) * 4 for t in range(ms(9, 15), ms(15, 30), 60_000)}
    ir_eval._legs_story(out, {"position": pos, "name": "Test", "market": "nifty", "tz": "Asia/Kolkata"}, x, p, 15, None, f)
    assert [s["step"] for s in out["steps"]] == ["In the trade", "Leg stop", "Leg entered again", "Result"]
    assert len(out["legs"]["rows"]) == 3 and out["legs"]["rows"][2]["name"].endswith("again")
    assert out["legs"]["total"]["net"] == "2 legs, 1 entered again"


def test_reading_only_the_legs_strikes_gives_the_same_trade():
    """A closed test trade reads only its strikes (history.Chain.focus); a new strike has to be looked for on the whole
    chain, then read too."""
    class Focused(Fake):
        only = None

        def unfocus(self):
            self.only = None

        def focus(self, expiry, strikes, lo, hi, add=False):
            self.only = {float(k) for k in strikes} | (self.only or set() if add else set())

        def snapshot(self, at, expiry):
            s = super().snapshot(at, expiry)
            if s and self.only is not None:
                s.chain = {k: q for k, q in s.chain.items() if k in self.only}
            return s
    for how in ({"how": "new_strike", "minutes": 10}, {"how": "first_price"}):
        p = own(straddle(), n1={"stop": STOP, "then": "stay", "again": {**how, "times": 2, "until": "14:00"}})
        pts = [*UP, (12, 0, 25980.0), (13, 0, 26400.0)]
        got = position.run(p, chart_trade(ms(9, 20), ms(15, 15)), Focused(path(pts)))
        assert len(got["legs"]) > 2 and got == position.run(p, chart_trade(ms(9, 20), ms(15, 15)), Fake(path(pts)))
