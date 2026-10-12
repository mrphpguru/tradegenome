"""Phase 1 — Visual Market Map: every drawn value is an existing engine value; nothing can change the decision."""
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import market_map
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.market_map import (
    VISIBLE_CANDLES,
    Frame,
    build_market_map,
    draw_market_map,
    price_range,
    price_to_y,
    with_live,
)
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import ema
from bots.xau_screenshot.models import RoomReason
from bots.xau_screenshot.rules import evaluate

from market_helpers import series_with_forming, trend_bars
from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

D = Decimal
SCENARIOS = load_scenarios()


def engine_eval(ctx):
    return evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)


def level(chart, kind):
    found = [lv for lv in chart.levels if lv.kind == kind]
    return found[0] if found else None


@pytest.fixture
def buy_ctx():
    return ctx_at(at(18, 0, 20))


# --- Data integrity ----------------------------------------------------------------------------------


def test_candles_are_the_source_candles(buy_ctx):
    chart = build_market_map(buy_ctx)
    completed = buy_ctx.series.completed
    assert chart.candles == tuple(completed[-VISIBLE_CANDLES:])
    assert all(a is b for a, b in zip(chart.candles, completed[-VISIBLE_CANDLES:]))
    assert chart.forming is buy_ctx.series.forming


def test_ema5_equals_the_engine(buy_ctx):
    chart = build_market_map(buy_ctx)
    snap = buy_ctx.diagnostics.snapshot
    engine_values = ema([c.close for c in buy_ctx.series.completed])
    assert chart.ema[-1] == snap.completed_ema == engine_values[-1]
    assert list(chart.ema) == engine_values[-VISIBLE_CANDLES:]
    assert chart.live_ema == snap.live_ema and chart.live_price == snap.live_price
    assert level(chart, "live").price == snap.live_price


def test_swings_equal_the_engine(buy_ctx):
    chart = build_market_map(buy_ctx)
    d = buy_ctx.diagnostics
    facts = d.snapshot.facts
    assert chart.swing_high.price == d.last_highs[-1].price == D(str(facts.structure.recent_swing_high))
    assert chart.swing_low.price == d.last_lows[-1].price == D(str(facts.structure.recent_swing_low))
    assert chart.swing_high.opened_at == d.last_highs[-1].candle.opened_at
    assert level(chart, "swing_high").price == D("4134.63")


def test_sl_equals_the_engine(buy_ctx):
    chart = build_market_map(buy_ctx)
    assert level(chart, "sl").price == buy_ctx.evaluation.structural_sl == D("4114.64")
    assert level(chart, "sl").label == "SL = swing low 4114.64"  # same price as the swing low: drawn once
    assert level(chart, "swing_low") is None


def test_no_sl_line_when_engine_has_no_sl():
    ctx = build_context(SCENARIOS["candles_20261008_180217@20261007_1615"].series,
                        SCENARIOS["candles_20261008_180217@20261007_1615"].now)
    assert ctx.evaluation.structural_sl is None
    assert level(build_market_map(ctx), "sl") is None


def test_opposing_level_and_room_reference_come_from_engine(buy_ctx):
    chart = build_market_map(buy_ctx)
    d, e = buy_ctx.diagnostics, buy_ctx.evaluation
    assert level(chart, "opposing").price == d.room_level == D(str(d.snapshot.facts.levels.nearest_resistance))
    assert level(chart, "room_ref").price == d.room_close + D("1.00") == D("4137.23")
    assert chart.room_label == "Room YES: 1.52 points from close 4136.23 to resistance 4137.75 (needs 1.00)"
    assert e.room_points == D("1.52")


def test_bearish_room_reference_is_below_the_close():
    s = SCENARIOS["candles_20261008_180217@20261006_0715"]
    ctx = build_context(s.series, s.now)
    chart = build_market_map(ctx)
    d = ctx.diagnostics
    assert ctx.evaluation.signal.value == "SELL"
    assert level(chart, "room_ref").price == d.room_close - D("1.00")
    assert level(chart, "opposing").price == d.room_level and level(chart, "opposing").label.startswith("Support")


def test_breakout_has_no_opposing_line():
    series, now = series_with_forming(trend_bars(100), "1")
    ctx = build_context(series, now)
    assert ctx.evaluation.room_reason is RoomReason.BREAKOUT_NO_RESISTANCE
    chart = build_market_map(ctx)
    assert level(chart, "opposing") is None
    assert chart.room_label == "Room YES: no confirmed resistance in the last 96 bars"


def test_no_room_direction_draws_no_room_lines():
    s = SCENARIOS["candles_20261008_180217@20261008_1730"]
    ctx = build_context(s.series, s.now)
    chart = build_market_map(ctx)
    assert level(chart, "opposing") is None and level(chart, "room_ref") is None
    assert chart.room_label.startswith("Room UNCLEAR: no room direction")
    assert chart.structure_label == "Structure: TRANSITION  ◆ no direction"


@pytest.mark.parametrize("sid", list(SCENARIOS)[::9])
def test_map_values_match_engine_across_scenarios(sid):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    chart = build_market_map(ctx)
    e, d = ctx.evaluation, ctx.diagnostics
    assert chart.candles[-1] is s.series.completed[-1]
    assert chart.ema[-1] == d.snapshot.completed_ema
    if e.structural_sl is not None:
        assert level(chart, "sl").price == e.structural_sl
    else:
        assert level(chart, "sl") is None
    opposing = level(chart, "opposing")
    assert (opposing.price if opposing else None) == d.room_level


# --- The map can never generate or modify a decision ----------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::9])
def test_engine_result_identical_before_and_after_visualization(sid, root):
    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    before = engine_eval(ctx)
    chart = build_market_map(ctx)
    import tkinter as tk

    draw_market_map(tk.Canvas(root, width=440, height=700), chart, 440, 700)
    assert engine_eval(ctx) == before == ctx.evaluation
    assert build_view(ctx, rule_question(ctx)).decision == before.signal.value


def test_market_map_module_has_no_decision_code():
    source = Path(market_map.__file__).read_text(encoding="utf-8")
    for token in ("evaluate(", "from bots.xau_screenshot.rules", "Signal", "swing_highs(", "swing_lows(",
                  "support_resistance(", "ema_with_live(", "market_control("):
        assert token not in source, token


def test_with_live_moves_only_the_live_parts(buy_ctx):
    chart = build_market_map(buy_ctx)
    moved = with_live(chart, D("4129.82"), D("4130.43"))
    assert moved.candles == chart.candles and moved.ema == chart.ema
    assert [lv for lv in moved.levels if lv.kind != "live"] == [lv for lv in chart.levels if lv.kind != "live"]
    assert level(moved, "live").price == D("4129.82") and moved.live_ema == D("4130.43")


def test_live_note_carries_engine_live_values(buy_ctx):
    after = ctx_at(at(18, 2, 17), live=4129.82)
    note = live_note(buy_ctx, after, at(18, 2, 17))
    assert (note.live_price, note.live_ema) == (after.diagnostics.snapshot.live_price, after.diagnostics.snapshot.live_ema)


# --- Geometry ---------------------------------------------------------------------------------------------


def test_price_scale_is_monotonic_and_covers_every_level(buy_ctx):
    chart = build_market_map(buy_ctx)
    lo, hi = price_range(chart)
    frame = Frame(440, 700)
    assert all(lo < lv.price < hi for lv in chart.levels)
    assert price_to_y(hi, lo, hi, frame) == frame.top and price_to_y(lo, lo, hi, frame) == frame.plot_bottom
    assert price_to_y(D("4135"), lo, hi, frame) < price_to_y(D("4120"), lo, hi, frame)


def test_label_spread_never_overlaps():
    out = market_map._spread([100.0, 101.0, 103.0, 300.0, 99.5])
    ordered = sorted(out)
    assert all(b - a >= 13.0 for a, b in zip(ordered, ordered[1:]))


# --- Canvas ------------------------------------------------------------------------------------------------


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


def test_canvas_draws_every_element(root, buy_ctx):
    import tkinter as tk

    canvas = tk.Canvas(root, width=440, height=700)
    chart = build_market_map(buy_ctx)
    draw_market_map(canvas, chart, 440, 700)
    assert len(canvas.find_withtag("body")) == len(chart.candles)
    assert canvas.find_withtag("ema") and canvas.find_withtag("ema_live") and canvas.find_withtag("forming")
    for kind in ("live", "swing_high", "sl", "opposing", "room_ref"):
        assert canvas.find_withtag(f"level:{kind}"), kind
    assert canvas.itemcget(canvas.find_withtag("structure")[0], "text") == "Structure: TRANSITION  ▲ bullish break"
    assert canvas.find_withtag("swing_marker")


def test_live_line_is_drawn_at_the_live_price(root, buy_ctx):
    import tkinter as tk

    canvas = tk.Canvas(root, width=440, height=700)
    chart = build_market_map(buy_ctx)
    draw_market_map(canvas, chart, 440, 700)
    lo, hi = price_range(chart)
    _, y0, _, _ = canvas.coords(canvas.find_withtag("level:live")[0])
    assert y0 == pytest.approx(price_to_y(chart.live_price, lo, hi, Frame(440, 700)))


def test_empty_map(root):
    import tkinter as tk

    canvas = tk.Canvas(root, width=440, height=700)
    draw_market_map(canvas, None, 440, 700)
    assert canvas.find_withtag("empty")


def test_window_shows_map_and_moves_live_line(root, buy_ctx):
    win = CoachWindow(root, DesktopBridge())
    assert win.is_waiting and not win.map_canvas.find_all()
    win.handle("candle", build_view(buy_ctx, rule_question(buy_ctx)))
    first = win.map_canvas.coords(win.map_canvas.find_withtag("level:live")[0])[1]
    after = ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("live", live_note(buy_ctx, after, at(18, 2, 17)))
    moved = win.map_canvas.coords(win.map_canvas.find_withtag("level:live")[0])[1]
    assert moved > first  # lower price, lower on screen
    label = win.map_canvas.itemcget(win.map_canvas.find_withtag("label:live")[0], "text")
    assert label == "LIVE 4129.82"
    assert len(win.map_canvas.find_withtag("body")) == VISIBLE_CANDLES  # completed candles unchanged
