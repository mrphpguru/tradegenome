"""Coaching acceptance under the canonical rulebook v1.0 — no test rule set (conftest.signal_rules is NOT used).

Real recorded CoinDCX candles (fixtures/market): a BUY whose measured room is 10.71 points (just above Rule 5's 10.00),
a SELL with 12.12 points, and a WAIT where only Rule 5 fails at 9.68 points (just below). Deterministic: recorded
data, the built-in v1.0, a fresh temporary rulebook store."""
from decimal import Decimal as D

import pytest

from bots.xau_screenshot.coach.context import build_context, rule_failures
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view, senior_lines
from bots.xau_screenshot.coach.location import build_location
from bots.xau_screenshot.coach.market_map import build_market_map
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.models import RoomReason, RoomStatus, Signal
from bots.xau_screenshot.rulebook import BUILTIN_ID, V1, current
from bots.xau_screenshot.rules import evaluate

BUY_10_71 = "candles_20261008_180217@20261006_1415"
SELL_12_12 = "candles_20261008_180217@20261006_2145"
WAIT_9_68 = "candles_20261008_180217@20261006_1445"
SCENARIOS = load_scenarios()


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.destroy()


def ctx_of(sid):
    s = SCENARIOS[sid]
    return build_context(s.series, s.now)  # the active version: nothing activated = the built-in v1.0


def test_the_canonical_rule_set_is_in_force():
    active = current()
    assert active.version.id == BUILTIN_ID and active.warning is None and active.version.rules == V1
    assert V1.min_room == D("10.00")


@pytest.mark.parametrize("sid, side, room, rule5_text", [
    (BUY_10_71, Signal.BUY, D("10.71"), "YES (10.71 points, needs 10.00)"),
    (SELL_12_12, Signal.SELL, D("12.12"), "YES (12.12 points, needs 10.00)"),
])
def test_v1_signal_with_measured_room_above_10_points(sid, side, room, rule5_text, root):
    ctx = ctx_of(sid)
    e = ctx.evaluation
    assert ctx.rules.id == BUILTIN_ID and ctx.rules.rules.min_room == D("10.00")
    assert (e.signal, e.room, e.room_reason, e.room_points) == (side, RoomStatus.YES, RoomReason.OPPOSING_LEVEL, room)
    assert rule_failures(e) == []
    view = build_view(ctx, rule_question(ctx))
    assert view.decision == side.value and all(r.ok for r in view.rules)
    assert any(row.value == rule5_text for row in view.seeing)
    assert senior_lines(ctx)[0].startswith("All six rules currently support the")
    chart = build_market_map(ctx)
    ref = next(lv for lv in chart.levels if lv.kind == "room_ref")
    close = ctx.diagnostics.room_close
    assert ref.price == (close + D("10.00") if side is Signal.BUY else close - D("10.00"))
    assert chart.room_label.endswith("(needs 10.00)") and f"{room} points" in chart.room_label
    assert build_location(ctx) is not None  # the entry location (BUY/SELL only) applies
    win = CoachWindow(root, DesktopBridge())
    win.handle("candle", view)
    root.update_idletasks()
    assert win.decision_row.winfo_manager() and win.decision_buttons["enter"].cget("state") == "normal"
    assert win.entry.cget("text").startswith("ENTRY LOCATION · ")


def test_v1_room_of_9_68_points_blocks_the_signal_on_rule_5_only(root):
    ctx = ctx_of(WAIT_9_68)
    e = ctx.evaluation
    assert (e.signal, e.room, e.room_points) == (Signal.WAIT, RoomStatus.NO, D("9.68"))
    assert [n for n, _ in rule_failures(e)] == [5]
    view = build_view(ctx, rule_question(ctx))
    assert [r.number for r in view.rules if r.ok is False] == [5]
    assert any("only 9.68 points from the close (the rulebook needs 10.00)" in line for line in senior_lines(ctx))
    win = CoachWindow(root, DesktopBridge())
    win.handle("candle", view)
    root.update_idletasks()
    assert not win.decision_row.winfo_manager()  # no BUY/SELL decision is offered


def test_rule_5_threshold_is_inclusive_at_the_rule_set_minimum():
    """The same recorded BUY: a minimum equal to its measured room passes; one tick more fails (the logic is
    `distance >= minimum`; v1.0's minimum is 10.00)."""
    d = ctx_of(BUY_10_71).diagnostics
    facts, candle = d.snapshot.facts, d.snapshot.expected_candle
    assert evaluate(facts, min_room=D("10.71"), expected_candle=candle).signal is Signal.BUY
    blocked = evaluate(facts, min_room=D("10.72"), expected_candle=candle)
    assert blocked.signal is Signal.WAIT and blocked.room is RoomStatus.NO
    assert evaluate(facts, min_room=V1.min_room, expected_candle=candle).signal is Signal.BUY
