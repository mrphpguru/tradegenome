"""The canonical ladder engine under rulebook v1.0 (the default `rules=`). Pure engine tests; prices in price points.

Bars are written in FAVOURABLE points from the entry S: (open, best, worst, close). For a SELL, best = lowest price
(S - best) and worst = highest (S - worst, worst being negative); BUY is the mirror. Every rule runs on both sides.
"""
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.backtest.ladder import (
    CLOSE_ALL,
    CLOSED,
    FIXED,
    INCOMPLETE,
    LIMIT,
    MANUAL,
    STRUCTURAL,
    TRAIL,
    WIDER,
    Bar,
    StopPolicyError,
    plan_stop,
    simulate,
)
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.rulebook import V1

D = Decimal
S = D("4000.00")
SIGNAL = datetime(2026, 3, 2, 10, 0, tzinfo=CHART_TZ)
ENTRY_AT = SIGNAL + timedelta(minutes=15)
MIN = timedelta(minutes=1)
BOTH = pytest.mark.parametrize("side", ["SELL", "BUY"])


def px(side, fav):
    return S - D(str(fav)) if side == "SELL" else S + D(str(fav))


class Candle15:
    def __init__(self, opened_at, o, h, l, c):  # noqa: E741
        self.opened_at, self.open, self.high, self.low, self.close = opened_at, o, h, l, c


def market(side, rows, flat_to=None):
    """1-minute bars from favourable-point rows, padded to whole 15-minute candles with flat bars at the last close."""
    rows = list(rows)
    while len(rows) % 15:
        last = rows[-1][3]
        rows.append((last, last, last, last))
    minutes, candles = {}, []
    for i, (o, best, worst, c) in enumerate(rows):
        t = ENTRY_AT + MIN * i
        hi, lo = (px(side, worst), px(side, best)) if side == "SELL" else (px(side, best), px(side, worst))
        minutes[t] = Bar(t, px(side, o), hi, lo, px(side, c))
    for k in range(len(rows) // 15):
        group = [minutes[ENTRY_AT + MIN * (k * 15 + m)] for m in range(15)]
        candles.append(Candle15(group[0].opened_at, group[0].open, max(b.high for b in group),
                                min(b.low for b in group), group[-1].close))
    return candles, minutes


def run(side, rows, structural=None, mode=CLOSE_ALL, ema=None, **kw):
    candles, minutes = market(side, rows)
    ema_at = (lambda t: None) if ema is None else (lambda t: px(side, ema[(t - ENTRY_AT) // timedelta(minutes=15)]))
    return simulate(side, SIGNAL, S, S, structural, candles, minutes, ema_at, mode, **kw)


def kinds(snap):
    return [e.kind for e in snap.events]


# --- ladder, fill timing, stops -----------------------------------------------------------------------------------------


@BOTH
def test_ladder_prices_and_states(side):
    snaps = run(side, [(0, 1, -1, 0)])
    first = snaps[0]
    assert [e.price for e in first.entries] == [px(side, 0), px(side, -3), px(side, -6)]  # 3.00 apart, adverse, from S
    assert [e.status for e in first.entries] == ["pending"] * 3 and first.filled_qty == 0  # nothing in the signal candle
    e1 = snaps[1].entries[0]
    assert (e1.status, e1.filled_at, e1.fill_price, e1.qty) == ("filled", ENTRY_AT, S, D("0.30"))
    assert [e.status for e in snaps[1].entries[1:]] == ["pending", "pending"]


@BOTH
def test_limit_entries_fill_at_their_exact_price_even_on_a_gap(side):
    snaps = run(side, [(0, 0, 0, 0), (-4, -4, -4, -4)])  # the second minute opens 4.00 adverse: past E2 (3.00)
    e2 = snaps[-1].entries[1]
    assert e2.status == "filled" and e2.fill_price == px(side, -3) and e2.filled_at == ENTRY_AT + MIN
    assert snaps[-1].average == (S + px(side, -3)) / 2


def test_fixed_is_the_default_policy_even_with_a_nearer_structural_stop():
    for side, structural in (("SELL", S + 4), ("BUY", S - 4)):
        plan = plan_stop(side, S, structural)
        assert (plan.policy, plan.selected, plan.selected_kind) == (FIXED, px(side, -10), "fixed")
        assert plan.structural == structural and plan.structural_note == "valid"  # shown, not used
    assert "missing" in plan_stop("SELL", S, None).structural_note and plan_stop("SELL", S, None).selected == S + 10
    assert "wrong side" in plan_stop("BUY", S, S + 1).structural_note


@pytest.mark.parametrize("side, e1, stop", [("BUY", "4197.76", "4187.76"), ("SELL", "4197.76", "4207.76")])
def test_ref_example_fixed_stop_is_e1_minus_or_plus_10(side, e1, stop):
    """ref2.png: BUY E1 4197.76, structural 4195.64 (2.12 away). The default stop is E1 ∓ 10.00, not the structural."""
    e1, stop = D(e1), D(stop)
    structural = D("4195.64") if side == "BUY" else D("4199.88")
    plan = plan_stop(side, e1, structural)
    assert (plan.selected, plan.distance, plan.risk_e1, plan.risk_max) == (stop, D("10.00"), D("3.0000"),
                                                                          D("6.3000"))  # 10+7+4 points x 0.30
    signal_close = D("4190.00")
    candles, minutes = [], {}
    snaps = simulate(side, SIGNAL, signal_close, e1, structural, candles, minutes, lambda t: None)
    first = snaps[0]
    assert first.active_stop == stop and first.stop_plan.policy == FIXED
    assert [e.status for e in first.entries] == ["pending"] * 3  # E2 / E3 are inside the 10.00 stop
    assert [e.price for e in first.entries] == ([e1, e1 - 3, e1 - 6] if side == "BUY" else [e1, e1 + 3, e1 + 6])
    assert f"Initial stop {stop} (Fixed 10.00 policy; 10.00 from Entry 1" in first.events[0].text


@BOTH
def test_structural_policy_uses_the_structural_stop_and_never_falls_back(side):
    plan = plan_stop(side, S, px(side, -4), STRUCTURAL)
    assert (plan.selected, plan.selected_kind, plan.distance) == (px(side, -4), "structural", D("4.00"))
    assert plan.risk_max == D("1.20") + D("0.30")  # E1 4.00 + E2 1.00 (E3 is beyond the stop)
    for bad in (None, px(side, 2), S):
        with pytest.raises(StopPolicyError, match="does not fall back"):
            plan_stop(side, S, bad, STRUCTURAL)


@BOTH
def test_wider_policy_takes_the_farther_valid_stop_and_says_risk_can_grow(side):
    far = plan_stop(side, S, px(side, -14), WIDER)
    assert (far.selected, far.selected_kind, far.distance) == (px(side, -14), "structural", D("14.00"))
    assert far.risk_max == (D(14) + D(11) + D(8)) * D("0.30") and "increase" in far.note
    near = plan_stop(side, S, px(side, -4), WIDER)
    assert (near.selected, near.selected_kind) == (px(side, -10), "fixed")
    with pytest.raises(StopPolicyError, match="Wider of fixed and structural stop unavailable"):
        plan_stop(side, S, None, WIDER)


@BOTH
def test_manual_policy_must_be_protective(side):
    plan = plan_stop(side, S, None, MANUAL, px(side, -7.5))
    assert (plan.selected, plan.selected_kind, plan.distance) == (px(side, -7.5), "manual", D("7.5"))
    for bad in (px(side, 1), S):
        with pytest.raises(StopPolicyError, match="not protective"):
            plan_stop(side, S, None, MANUAL, bad)
    with pytest.raises(StopPolicyError, match="enter a stop price"):
        plan_stop(side, S, None, MANUAL, None)
    with pytest.raises(StopPolicyError, match="enter a stop price"):
        run(side, [(0, 1, -1, 0)], policy=MANUAL)  # the engine refuses too: no replay without a valid stop


@BOTH
def test_entries_at_or_beyond_the_stop_are_cancelled(side):
    structural = px(side, -4)  # E3 (6.00) is beyond it, E2 (3.00) is not
    snaps = run(side, [(0, 1, -1, 0)], structural=structural, policy=STRUCTURAL)
    e2, e3 = snaps[0].entries[1:]
    assert e2.status == "pending" and e3.status == "cancelled" and e3.reason == "at or beyond the initial stop"
    assert snaps[0].active_stop == structural and snaps[0].stop_plan.selected_kind == "structural"
    on = run(side, [(0, 1, -1, 0)], policy=MANUAL, manual=px(side, -3))  # exactly at E2: cancelled
    assert [e.status for e in on[0].entries] == ["pending", "cancelled", "cancelled"]


@BOTH
def test_one_initial_stop_protects_every_filled_entry(side):
    """E2 and E3 fill; the stop is still the E1-based 10.00 stop and closes all 0.90 at that price."""
    snaps = run(side, [(0, 0, -6.5, -6.5), (-6.5, -6.5, -10, -10)])
    last = snaps[-1]
    assert last.status == CLOSED and all(e.status == "filled" for e in last.entries)
    assert last.active_stop == px(side, -10) and last.realized == -(D(10) + D(7) + D(4)) * D("0.30")


@BOTH
def test_stop_closes_everything_and_cancels_pending(side):
    snaps = run(side, [(0, 0, -3.5, -3.5), (-3.5, -3.5, -10.5, -10)])
    last = snaps[-1]
    assert last.status == CLOSED and last.open_qty == 0 and "Initial stop" in last.closed_by
    e1, e2, e3 = last.entries
    assert (e1.status, e2.status, e3.status) == ("filled", "filled", "filled")  # E3 at 6.00 filled before the 10.00 stop
    assert last.realized == D("0.30") * -10 + D("0.30") * -7 + D("0.30") * -4  # each lot closed at the stop
    snaps2 = run(side, [(0, 0, -10.5, -10)])  # straight to the stop: E2 and E3 fill first (adverse leg, level order)
    assert snaps2[-1].status == CLOSED and all(e.status == "filled" for e in snaps2[-1].entries)


@BOTH
def test_a_close_cancels_whatever_is_still_pending(side):
    snaps = run(side, [(0, 0, -1, 0), (0, 15.5, 0, 15)])  # E2/E3 never reached; +5 then TP2 close all
    assert [e.status for e in snaps[-1].entries] == ["filled", "cancelled", "cancelled"]
    assert snaps[-1].entries[1].reason == "the first profit was booked"


# --- milestones, rounding, P&L -------------------------------------------------------------------------------------------


@BOTH
def test_plus5_tp1_tp2_close_all_with_only_entry1(side):
    # each later minute stays clear of the moved stops (−5.00, then +5.00): touching a stop exactly counts as hit
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5.2), (5.2, 10.5, 5.2, 10), (10, 15.5, 10, 15)])
    last = snaps[-1]
    books = [e.text for e in last.events if e.kind == "book"]
    assert books[0].startswith("+5.00 reached: booked 0.09 (30% of 0.30)") and "reference entry frozen at" in books[0]
    assert books[1].startswith("TP1 +10.00 reached: booked 0.09")
    moves = [e.text for e in last.events if e.kind == "stop_move"]
    sign = "−" if side == "BUY" else "+"
    assert moves[0].startswith(f"Milestone 1 stop: proposed {px(side, -5)} (reference {S} {sign} 5.00), active "
                               f"{px(side, -10)}")
    assert moves[1].startswith(f"Milestone 2 stop: proposed {px(side, 5)} (reference {S} {'+' if side == 'BUY' else '−'} "
                               f"5.00), active {px(side, -5)}")
    assert last.reference == S and last.status == CLOSED and last.closed_by == "TP2 +15.00 reached — Close All"
    assert last.realized == D("0.09") * 5 + D("0.09") * 10 + D("0.12") * 15


@BOTH
def test_stop_moves_after_bookings(side):
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5)])
    assert snaps[-1].active_stop == px(side, -5) and snaps[-1].stop_label == "milestone 1 stop"  # reference − 5.00
    snaps = run(side, [(0, 0, 0, 0), (0, 10.5, 0, 9)])
    assert snaps[-1].active_stop == px(side, 5) and snaps[-1].stop_label == "milestone 2 stop"  # reference + 5.00


@BOTH
def test_moved_stop_takes_effect_from_the_next_minute(side):
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5), (5, 10.5, 4, 4), (4, 4.5, 3, 3)])
    last = snaps[-1]
    assert "Milestone 2 stop" in last.closed_by and last.status == CLOSED
    stop_event = [e for e in last.events if e.kind == "stop"][0]
    assert stop_event.at == ENTRY_AT + MIN * 3  # not in the TP1 minute, which also traded below +5.00
    assert stop_event.text.startswith(f"Milestone 2 stop {px(side, 5)}") and \
        "already passed at the 1-minute open" in stop_event.text


@pytest.mark.parametrize(("adverse", "filled", "books"), [
    (-1, D("0.30"), (D("0.09"), D("0.09"), D("0.12"))),
    (-3.5, D("0.60"), (D("0.18"), D("0.18"), D("0.24"))),
    (-6.5, D("0.90"), (D("0.27"), D("0.27"), D("0.36"))),
])
def test_rounding_of_bookings(adverse, filled, books):
    snaps = run("SELL", [(0, 0, adverse, adverse), (adverse, 20, adverse, 15)])
    last = snaps[-1]
    assert sum((e.qty for e in last.entries if e.status == "filled"), D(0)) == filled
    booked = [e.text for e in last.events if e.kind in ("book", "close_all")]
    assert f"booked {books[0]}" in booked[0] and f"booked {books[1]}" in booked[1]
    assert booked[2].startswith(f"TP2 +15.00 reached — Close All: {books[2]} closed")
    assert V1.book_qty(filled, V1.m1_book_pct) == books[0]


def test_milestones_are_measured_from_the_weighted_average_then_frozen():
    snaps = run("SELL", [(0, 0, -3.5, -3.5), (-3.5, 3.6, -3.5, 3.5)])  # avg = S + 1.5: +5 is S - 3.5
    last = snaps[-1]
    assert last.reference == S + D("1.5")
    assert any(e.kind == "book" and "at 3996.50" in e.text for e in last.events)


def test_pnl_average_and_exposure():
    snaps = run("SELL", [(0, 0, -3.5, -3.5), (-3.5, -2, -3.5, -2)])
    s = snaps[-1]
    assert s.average == D("4001.50") and s.open_qty == D("0.60") and s.pending_qty == D("0.30")
    assert s.unrealized == (S - (S + 2)) * D("0.30") + ((S + 3) - (S + 2)) * D("0.30")  # marked at the close S+2
    assert s.realized == 0 and s.combined == s.unrealized
    assert s.stop_result_filled == (S - (S + 10)) * D("0.30") + ((S + 3) - (S + 10)) * D("0.30")
    assert s.stop_result_pending == ((S + 6) - (S + 10)) * D("0.30")
    e1, e2, _ = s.entries
    assert (e1.open_qty, e2.open_qty, e1.realized) == (D("0.30"), D("0.30"), D(0))


def test_bookings_close_the_earliest_entries_first():
    snaps = run("SELL", [(0, 0, -3.5, -3.5), (-3.5, 3.6, -3.5, 4)])  # 0.60 filled; book 0.18 at S - 3.5
    e1, e2, _ = snaps[-1].entries
    assert e1.open_qty == D("0.12") and e2.open_qty == D("0.30")
    assert e1.realized == (S - (S - D("3.5"))) * D("0.18")


# --- trailing -------------------------------------------------------------------------------------------------------------


@BOTH
def test_trail_activates_at_tp2_and_exits_only_on_a_completed_close_across_ema(side):
    rows = [(0, 0, 0, 0)] + [(0, 15.5, 0, 15)] + [(15, 16, 14, 15)] * 13  # candle 1: TP2 → trail
    rows += [(15, 16, 10, 15)] * 15  # candle 2: trades back towards EMA intrabar, closes in favour
    rows += [(15, 15, 8, 8)] * 15  # candle 3: closes at +8, across EMA (+9) against the trade
    snaps = run(side, rows, mode=TRAIL, ema=[0, 12, 9])
    assert snaps[1].trailing and snaps[1].status == "open" and snaps[1].open_qty == D("0.12")
    assert snaps[2].status == "open"  # intrabar moves through EMA5 do not exit
    last = snaps[3]
    assert last.status == CLOSED and last.closed_by.startswith("Trail exit: completed 15-minute candle closed at")
    exit_event = [e for e in last.events if e.kind == "ema_exit"][0]
    assert "not a stop price" in exit_event.text and exit_event.at == ENTRY_AT + timedelta(minutes=45)
    assert last.active_stop == px(side, 5)  # the protective stop is unchanged while trailing (milestone 2 stop)


@BOTH
def test_stop_touched_during_the_candle_wins_over_a_later_ema_close(side):
    rows = [(0, 0, 0, 0), (0, 15.5, 0, 15)] + [(15, 15, 14, 14)] * 13
    rows += [(14, 14, 2, 2)] + [(2, 2, 2, 2)] * 14  # hits the +5.00 stop, and the candle also closes across EMA5
    snaps = run(side, rows, mode=TRAIL, ema=[12, 9])
    last = snaps[-1]
    assert last.status == CLOSED and "Milestone 2 stop" in last.closed_by
    assert not any(e.kind == "ema_exit" for e in last.events)


@BOTH
def test_close_all_is_the_default_choice(side):
    snaps = run(side, [(0, 0, 0, 0), (0, 15.5, 0, 15)])
    assert snaps[-1].status == CLOSED and snaps[-1].closed_by == "TP2 +15.00 reached — Close All"


# --- ambiguity, gaps, data, horizon ----------------------------------------------------------------------------------------


@BOTH
def test_stop_and_milestone_in_one_minute_is_ambiguous_and_stop_first(side):
    snaps = run(side, [(0, 6, -10.5, 0)])
    last = snaps[-1]
    assert last.status == CLOSED and last.ambiguous == 1
    assert any(e.ambiguous and "stop assumed first" in e.text for e in last.events)
    assert not any(e.kind == "book" for e in last.events)


@BOTH
def test_entries_and_milestone_in_one_minute_are_ambiguous(side):
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, -3.5, 0)])
    assert snaps[-1].ambiguous == 1 and any("entries assumed first" in e.text for e in snaps[-1].events)


@BOTH
def test_gap_through_the_stop_fills_at_the_open(side):
    snaps = run(side, [(0, 0, -1, -1), (-12, -12, -12, -12)])
    stop = [e for e in snaps[-1].events if e.kind == "stop"][0]
    assert "filled at the open" in stop.text and f"closed at {px(side, -12)}" in stop.text


def test_missing_minute_or_candle_stops_the_replay():
    candles, minutes = market("SELL", [(0, 1, -1, 0)] * 30)
    del minutes[ENTRY_AT + timedelta(minutes=20)]
    snaps = simulate("SELL", SIGNAL, S, S, None, candles, minutes, lambda t: None)
    assert snaps[-1].status == INCOMPLETE and len(snaps) == 2  # candle 2 is not replayed
    assert "Unverified one-minute data" in snaps[-1].events[-1].text
    snaps = simulate("SELL", SIGNAL, S, S, None, [candles[1]], minutes, lambda t: None)
    assert snaps[-1].status == INCOMPLETE and "is missing" in snaps[-1].events[-1].text and len(snaps) == 1


def test_horizon_and_end_of_data():
    one_day = V1.with_values(replay_days=1)  # the replay window comes from the rule set
    snaps = run("SELL", [(0, 1, -1, 0)] * (15 * 100), rules=one_day)
    assert snaps[-1].status == LIMIT and len(snaps) == 97 and "1-day replay limit" in snaps[-1].events[-1].text
    snaps = run("SELL", [(0, 1, -1, 0)] * 30)
    assert snaps[-1].status == LIMIT and snaps[-1].events[-1].text.startswith("End of the verified history")


# --- determinism, no look-ahead ---------------------------------------------------------------------------------------------


def test_deterministic_and_no_look_ahead():
    rows = [(0, 1, -1, 0)] * 15 + [(0, 3, -2, 2)] * 15 + [(2, 6, 1, 5)] * 15 + [(5, 9, 4, 8)] * 15
    a, b = run("SELL", rows), run("SELL", rows)
    assert a == b
    changed = rows[:30] + [(-20, -20, -20, -20)] * 30  # the future becomes a crash
    c = run("SELL", changed)
    assert c[:3] == a[:3]  # snapshots 0-2 only depend on candles up to their own close


@BOTH
def test_touching_the_stop_exactly_counts_as_hit(side):
    snaps = run(side, [(0, 0, -10, -9)])  # the worst price equals the fixed stop
    assert snaps[-1].status == CLOSED and "Initial stop" in snaps[-1].closed_by


def test_engine_is_pure_and_isolated():
    import ast
    from pathlib import Path

    import bots.xau_screenshot.backtest.ladder as ladder

    tree = ast.parse(Path(ladder.__file__).read_text(encoding="utf-8"))
    modules = {n.module for n in ast.walk(tree) if isinstance(n, ast.ImportFrom)} | \
              {a.name for n in ast.walk(tree) if isinstance(n, ast.Import) for a in n.names}
    # the rule set's pure model only (no rulebook storage or any other I/O)
    assert modules <= {"__future__", "collections.abc", "dataclasses", "datetime", "decimal",
                       "bots.xau_screenshot.rulebook.builtin", "bots.xau_screenshot.rulebook.model"}, modules
    snaps = run("SELL", [(0, 5.5, -1, 5)])
    assert all(isinstance(x, Decimal) for s in snaps for x in (s.realized, s.unrealized, s.open_qty))


# --- rulebook: every rule comes from the rule set; D1 stops never loosen ----------------------------------------------


@BOTH
def test_regression_initial_stop_4197_76(side):
    plan = plan_stop(side, D("4197.76"), None)
    assert plan.selected == (D("4187.76") if side == "BUY" else D("4207.76")) and plan.title == "Fixed 10.00"


@BOTH
def test_every_rule_comes_from_the_rule_set(side):
    r = V1.with_values(initial_stop=D("12.00"), e2_offset=D("2.00"), e3_offset=D("4.00"), e1_qty=D("0.50"),
                       m1_points=D("4.00"), m1_book_pct=D("40"), m1_stop=D("-3.00"))
    snaps = run(side, [(0, 0, 0, 0), (0, 4.5, 0, 4)], rules=r)
    first, last = snaps[0], snaps[-1]
    assert first.stop_plan.selected == px(side, -12) and first.stop_plan.title == "Fixed 12.00"
    assert [e.price for e in first.entries] == [S, px(side, -2), px(side, -4)]
    assert first.entries[0].qty == D("0.50")
    assert any(e.kind == "book" and e.text.startswith("+4.00 reached: booked 0.20 (40% of 0.50)") for e in last.events)
    assert last.active_stop == px(side, -3)


@pytest.mark.parametrize("policy", [STRUCTURAL, MANUAL])
@BOTH
def test_d1_a_tighter_initial_stop_is_kept_at_milestone_1(side, policy):
    """Structural / manual stop 3.00 from E1 is tighter than reference − 5.00: it stays, and both levels are logged."""
    level = px(side, -3)
    kw = {"structural": level} if policy == STRUCTURAL else {"manual": level}
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5), (5, 6, 0, 5)], policy=policy, **kw)
    last = snaps[-1]
    keep = [e for e in last.events if e.kind == "stop_keep"]
    assert len(keep) == 1 and keep[0].text.startswith(f"Milestone 1 stop: proposed {px(side, -5)}")
    assert f"active {level} — the active stop is as or more protective, so it stays at {level}" in keep[0].text
    assert not any(e.kind == "stop_move" for e in last.events)
    assert last.active_stop == level and last.stop_label == "initial stop" and last.status == LIMIT  # end of data


@pytest.mark.parametrize("policy", [STRUCTURAL, MANUAL])
@BOTH
def test_d1_milestone_2_still_tightens_after_a_kept_stop(side, policy):
    level = px(side, -3)
    kw = {"structural": level} if policy == STRUCTURAL else {"manual": level}
    snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5), (5, 10.5, 5, 10)], policy=policy, **kw)
    last = snaps[-1]
    assert [e.kind for e in last.events if e.kind in ("stop_keep", "stop_move")] == ["stop_keep", "stop_move"]
    assert last.active_stop == px(side, 5) and last.stop_label == "milestone 2 stop"


@BOTH
def test_d1_fixed_and_wider_policies_always_tighten(side):
    for policy, structural in ((FIXED, None), (WIDER, px(side, -3))):
        snaps = run(side, [(0, 0, 0, 0), (0, 5.5, 0, 5)], structural=structural, policy=policy)
        assert snaps[-1].active_stop == px(side, -5) and snaps[-1].stop_label == "milestone 1 stop"
