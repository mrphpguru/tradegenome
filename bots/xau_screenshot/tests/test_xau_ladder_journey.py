"""Trade Journey Analysis: counts come from each trade's recorded engine events (bookings, TP2 execution, stop-first
touches, stop moves, the exit) — verified on crafted 1-minute paths whose journeys are known by construction, against an
independent touch counter, and reconciled with the engine's own state. Exit-reason totals are never used as counts."""
from dataclasses import replace
from datetime import timedelta
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.backtest import ladder_journey as J
from bots.xau_screenshot.backtest.history import SeriesCheck, Validation
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, STRUCTURAL, TRAIL
from bots.xau_screenshot.backtest.ladder_backtest import END_INCOMPLETE, LadderConfig, LadderData, run_points
from bots.xau_screenshot.backtest.ladder_inputs import verified_minutes
from bots.xau_screenshot.backtest.replay import Point
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook import V1
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

from test_xau_ladder_backtest import ENTRY_AT, MIN, TP_EMA, TP_ROWS, build, world  # noqa: F401

BOTH = pytest.mark.parametrize("side", ["BUY", "SELL"])
S = D("4000.00")


def run(side, rows, structural=None, policy=FIXED, tp2=CLOSE_ALL, ema=None, drop=(), version=BUILTIN):
    signal, candles, minutes, px = build(side, S, rows)
    emas = {} if ema is None else {c.opened_at: px(e) for c, e in zip(candles, ema)}
    valid = {c.opened_at for c in candles} - {ENTRY_AT + timedelta(minutes=15) * k for k in drop}
    data = LadderData([signal, *candles], Validation(SeriesCheck("15"), SeriesCheck("1"), valid=valid),
                      verified_minutes(minutes, valid), [Point(signal, Signal(side), S, None, structural)], emas,
                      "test", version=version)
    result = run_points(data, LadderConfig(policy, tp2))
    return result, minutes


def only(result):
    (trade,) = result.trades
    return J.trade_journey(trade)


def stages(result, side="ALL"):
    report = J.journey_report(result)
    assert report.problems == ()
    sr = next(s for s in report.sides if s.side == side)
    return {r.key: r for r in sr.rows}


def independent_touches(side, minutes, exit_at, stop):
    """Independent of the engine, for E1-only paths (reference = E1 = S): the milestones price reached in the minutes
    the trade was open — up to and including its exit minute, except a minute whose open already passed the stop."""
    sign = 1 if side == "BUY" else -1
    touched = set()
    for t in sorted(minutes):
        if t > exit_at:
            break
        bar = minutes[t]
        if (bar.open - stop) * sign <= 0:  # gapped through the stop at the open: closed before anything else
            break
        best = bar.high if side == "BUY" else bar.low
        fav = (best - S) * sign
        touched |= {k for k, pts in (("m1", 5), ("m2", 10), ("m3", 15)) if fav >= pts}
    return touched


# --- known journeys -----------------------------------------------------------------------------------------------------


@BOTH
def test_plus5_then_milestone_1_stop(side):
    result, minutes = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 5.2, -5, -5)])
    j = only(result)
    assert (j.booked, j.touched, j.exit_kind, j.stop_reached_be) == (("m1",), ("m1",), "stop", False)
    s = stages(result)
    assert (s["m1"].count, s["m1_stop1"].count, s["m2"].count, s["never"].count) == (1, 1, 0, 0)
    assert s["m1_stop1"].realized == j.realized == D("0.09") * 5 - D("0.21") * 5  # +0.45 booked, 0.21 out at −5.00
    assert s["m1_stop1"].conditional == "1/1 (100.0%)"
    assert set(j.touched) == independent_touches(side, minutes, j.trade.exit_at - MIN, j.trade.final.stop_plan.selected)


@BOTH
def test_tp1_then_milestone_2_stop_reaches_break_even(side):
    result, minutes = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 10.5, 5.2, 10), (10, 10, 4.9, 5)])
    j = only(result)
    assert j.booked == ("m1", "m2") and j.trade.exit_reason == "Milestone 2 stop"
    assert j.break_even == S and j.stop_reached_be  # +5.00 above the average entry
    s = stages(result)
    assert (s["m2"].count, s["m2_stop2"].count, s["m2_stop"].count, s["m2_m3"].count, s["be_stop"].count) == \
           (1, 1, 1, 0, 1)
    assert set(j.touched) == independent_touches(side, minutes, j.trade.exit_at - MIN, j.trade.final.stop_plan.selected)


@BOTH
def test_tp1_then_tp2_close_all_with_e2_filled(side):
    result, _ = run(side, TP_ROWS, ema=TP_EMA)
    j = only(result)
    f = j.trade.final
    assert j.booked == ("m1", "m2", "m3") and j.exit_kind == "close_all"
    assert j.break_even == f.reference == S - (1 if side == "BUY" else -1) * D("1.5")  # E1 + E2 average, frozen
    s = stages(result)
    assert (s["m2_m3"].count, s["m3_close"].count, s["m3"].conditional) == (1, 1, "1/1 (100.0%)")


@BOTH
def test_trail_after_tp2_then_ema_exit_and_then_a_stop(side):
    result, _ = run(side, TP_ROWS, tp2=TRAIL, ema=TP_EMA)
    assert stages(result)["m3_trail"].count == 1
    rows = TP_ROWS[:45] + [(16, 16, 2, 2)] * 15  # after TP2 (trail): through the stop at reference + 5.00 (S + 3.50)
    result, _ = run(side, rows, tp2=TRAIL, ema=[0, 4, 8, 0])
    j = only(result)
    assert j.booked == ("m1", "m2", "m3") and j.trade.exit_reason == "Milestone 2 stop after TP2 (Trail)"
    assert stages(result)["m3_stop"].count == 1


@BOTH
def test_a_touch_in_the_stop_first_minute_is_a_touch_not_a_booking(side):
    # one minute spans the initial stop (−10) and +5.00: adverse first → stopped, +5.00 touched but never booked
    result, minutes = run(side, [(0, 0, 0, 0), (0, 5.5, -10.5, -10)])
    j = only(result)
    amb = [e for e in j.trade.final.events if e.kind == "ambiguous"]
    assert amb and amb[0].touched == ("m1",)
    assert (j.booked, j.touched, j.trade.exit_reason) == ((), ("m1",), "Initial stop")
    s = stages(result)
    assert (s["t1"].count, s["m1"].count, s["t1x"].count, s["never"].count) == (1, 0, 1, 1)
    assert set(j.touched) == independent_touches(side, minutes, j.trade.exit_at - MIN, j.trade.final.stop_plan.selected)


@BOTH
def test_a_gap_through_the_stop_touches_nothing_after_the_open(side):
    result, minutes = run(side, [(0, 0, 0, 0), (-11, 20, -11, 20)])  # opens beyond the stop, then rallies past +15
    j = only(result)
    assert j.trade.gap_fill and j.touched == () and j.booked == ()
    assert independent_touches(side, minutes, j.trade.exit_at - MIN, j.trade.final.stop_plan.selected) == set()


@BOTH
def test_d1_kept_initial_stop_then_hit_after_plus5(side):
    sign = 1 if side == "BUY" else -1
    result, _ = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5), (5, 5, -3.5, -3.5)], structural=S - sign * 3,
                    policy=STRUCTURAL)
    j = only(result)
    assert j.booked == ("m1",) and j.trade.exit_reason == "Initial stop" and not j.stop_reached_be
    s = stages(result)
    assert (s["m1_init"].count, s["m1_stop1"].count) == (1, 0)


@BOTH
def test_stop_exit_exactly_at_break_even(side):
    """A rule set whose milestone 1 stop is the reference itself (offset 0.00): the exit is a stop at break-even."""
    at_be = Version("test-be", V1.with_values(m1_stop=D("0.00")), None, "", None, "test")
    result, _ = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 5.2, -1, -1)], version=at_be)
    j = only(result)
    assert j.stop_reached_be and j.exit_stop_level == j.break_even == S
    s = stages(result)
    assert (s["be_stop"].count, s["be_stop_exit"].count, s["be_exit"].count) == (1, 1, 0)  # +0.45 booked: not 0.00
    assert j.realized == D("0.45")


def test_exit_at_break_even_means_exactly_zero_realized():
    stage = next(s for s in J.STAGES if s.key == "be_exit")
    fake = lambda r: J.TradeJourney(None, (), (), S, False, "stop", None)  # noqa: E731
    zero = replace(fake(0), trade=type("T", (), {"final": type("F", (), {"realized": D("0.0000")})()})())
    tiny = replace(fake(0), trade=type("T", (), {"final": type("F", (), {"realized": D("0.0001")})()})())
    assert stage.test(zero) and not stage.test(tiny)


@BOTH
def test_incomplete_trades_are_reported_separately(side):
    result, _ = run(side, TP_ROWS, ema=TP_EMA, drop=(1,))  # +5.00 booked, then an unverified candle
    trade = result.trades[0]
    assert trade.end == END_INCOMPLETE
    report = J.journey_report(result)
    sr = report.sides[0]
    assert sr.closed == 0 and all(r.count == 0 for r in sr.rows)
    end, n, booked, realized, mark = next(row for row in sr.open_rows if row[0] == END_INCOMPLETE)
    assert (n, booked[0], realized, mark) == (1, "m1 1", trade.final.realized, trade.final.unrealized)


# --- counts come from events, never from exit reasons; reconciliation -----------------------------------------------------


def test_milestone_counts_do_not_depend_on_exit_reasons():
    result, _ = run("BUY", [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 10.5, 5.2, 10), (10, 10, 4.9, 5)])
    trade = result.trades[0]
    relabelled = replace(result, trades=[replace(trade, exit_reason="something else")])
    a, b = stages(result), stages(relabelled)
    for key in ("t1", "m1", "t2", "m2", "t3", "m3", "be_stop"):
        assert a[key].count == b[key].count


def test_reconciliation_flags_events_that_disagree_with_the_engine_state():
    result, _ = run("BUY", TP_ROWS, ema=TP_EMA)
    trade = result.trades[0]
    events = tuple(replace(e, milestone=None) if e.milestone == "m2" else e for e in trade.final.events)
    broken = replace(trade, final=replace(trade.final, events=events))
    problems = J.check([J.trade_journey(broken)])
    assert problems and "snapshot marks" in problems[0]


def test_world_run_reconciles_and_its_identities_hold(world):  # noqa: F811
    _, _, data, _ = world
    for tp2 in (CLOSE_ALL, TRAIL):
        result = run_points(data, LadderConfig(FIXED, tp2))
        report = J.journey_report(result)
        assert report.problems == ()
        for sr in report.sides:
            s = {r.key: r.count for r in sr.rows}
            # a closed trade either never booked +5.00 (then only the initial stop can close it) or booked it
            assert s["m1"] + s["never"] == sr.closed
            assert s["m2"] <= s["m1"] <= s["t1"] and s["m3"] <= s["m2"] and s["t1"] == s["m1"] + s["t1x"]
            assert s["m1_stop1"] + s["m1_init"] + s["m2"] == s["m1"]
            assert s["m2_stop"] + s["m2_m3"] == s["m2"]
        text = J.report_text(report)
        assert "Rule set: v1.0 · " in text and ("TP2 Close All" in text or "TP2 Trail" in text)
        assert "Reconciliation with the engine's state: consistent (every trade)" in text
