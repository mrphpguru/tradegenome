"""Phase 5 — Battle Map (approved 2026-10-10): the current battle from existing CoachContext facts only."""
from datetime import timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import battle as battle_module
from bots.xau_screenshot.coach.battle import (
    HEADLINE,
    short_live_line,
    watch_lines,
    CLOSED_ABOVE,
    CLOSED_BELOW,
    ENGINE_NOTE,
    INSIDE,
    RETURNED_INSIDE,
    TRADED_ABOVE,
    TRADED_BELOW,
    UNAVAILABLE,
    bar_prices,
    build_battle,
    draw_battle,
    points,
    price_to_x,
    with_live,
)
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES
from bots.xau_screenshot.coach.context import StructureContext, build_context, structure_context
from bots.xau_screenshot.coach.desktop import (
    BATTLE_HEIGHT,
    MAP_HEIGHT,
    CoachWindow,
    DesktopBridge,
    build_view,
    live_note,
)
from bots.xau_screenshot.coach.journey import build_journey
from bots.xau_screenshot.coach.market_map import build_market_map
from bots.xau_screenshot.coach.psychology import candle_psychology
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.rules import evaluate

from market_helpers import T0
from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

SCENARIOS = load_scenarios()
D = Decimal
REC = [sid for sid in SCENARIOS if sid.startswith("candles_20261008_180217@2026")]


def scen(t):
    s = SCENARIOS[f"candles_20261008_180217@{t}"]
    return build_context(s.series, s.now)


def first(state):
    for sid in REC:
        ctx = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
        if build_battle(ctx).state == state:
            return ctx
    raise AssertionError(f"no recorded scenario in state {state}")


def tiny(candles):
    last = candles[-1]
    forming = Candle(last.closes_at, last.close, last.close, last.close, last.close)
    return build_context(CandleSeries(candles, forming), last.closes_at + timedelta(seconds=1))


def bar(i, o, h, l, c):
    return Candle(T0 + i * BAR, D(str(o)), D(str(h)), D(str(l)), D(str(c)))


# --- Every state, with the approved wording -------------------------------------------------------------


def test_inside_range():
    b = build_battle(scen("20261008_1730"))
    assert b.state == INSIDE
    assert b.explanation == ("The completed close is inside the current structural range between the latest swing low "
                             "4114.64 and swing high 4134.63.",)
    assert b.structure_line == "The swings disagree and the close is inside both."
    assert b.distances == "close 4129.53: 5.10 pts below the swing high · 14.89 pts above the swing low"


def test_traded_above_closed_back_inside():
    b = build_battle(scen("20261008_1715"))
    assert b.state == TRADED_ABOVE
    assert b.explanation == ("Price traded above the swing high 4130.81 during the candle (high 4133.46), but the "
                             "completed close 4129.39 is back inside, 1.42 pts below it.",)


def test_traded_below_closed_back_inside():
    ctx = first(TRADED_BELOW)
    b = build_battle(ctx)
    d = ctx.diagnostics
    assert ctx.structure_context is StructureContext.BREAKDOWN_ATTEMPT
    assert d.latest.low < d.bearish_break_level <= d.latest.close
    assert b.explanation[0].startswith(f"Price traded below the swing low {d.bearish_break_level} during the candle")


def test_closed_above_swing_high():
    b = build_battle(scen("20261008_1745"))
    assert b.state == CLOSED_ABOVE
    assert b.explanation == (
        "The completed close 4136.23 is 1.60 pts above the latest swing high 4134.63; the engine counts this close as a break.",
        "The map now shows that swing high as the structural level below price. Nearest opposing level: 4137.75 (1.52 pts away).")
    assert b.structure_line == "TRANSITION: the swings disagree, and the close already broke the swing high."


def test_closed_below_swing_low():
    b = build_battle(scen("20261008_0115"))
    assert b.state == CLOSED_BELOW
    assert b.explanation[0] == ("The completed close 4106.86 is 1.66 pts below the latest swing low 4108.52; the engine "
                                "counts this close as a break.")
    assert b.explanation[1].endswith("Nearest opposing level: 4103.27 (3.59 pts away).")


def test_returned_inside_after_breakout_with_retrade():
    ctx = scen("20261008_0815")
    b = build_battle(ctx)
    assert b.state == RETURNED_INSIDE
    assert b.explanation == ("The previous candle closed above the swing high 4138.96; this candle traded above it again "
                             "(high 4147) but closed back inside at 4137.63, 1.33 pts below it.",)


def test_returned_inside_after_breakdown():
    found = [build_context(SCENARIOS[s].series, SCENARIOS[s].now) for s in REC]
    below = [c for c in found if build_battle(c).state == RETURNED_INSIDE and build_battle(c).explanation[0].startswith(
        "The previous candle closed below")]
    assert below
    c = below[0]
    assert c.previous.latest.close < c.diagnostics.bearish_break_level <= c.diagnostics.latest.close


# --- RETURNED INSIDE uses exact existing facts --------------------------------------------------------------


@pytest.mark.parametrize("sid", REC)
def test_returned_inside_matches_raw_previous_facts(sid):
    ctx = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
    b = build_battle(ctx)
    prev, d = ctx.previous, ctx.diagnostics
    before = structure_context(prev) if prev else None
    if b.state == RETURNED_INSIDE:
        assert before in (StructureContext.BREAKOUT_ACCEPTANCE, StructureContext.BREAKDOWN_ACCEPTANCE)
        if before is StructureContext.BREAKOUT_ACCEPTANCE:
            assert prev.bullish_break_level == d.bullish_break_level and d.latest.close <= d.bullish_break_level
        else:
            assert prev.bearish_break_level == d.bearish_break_level and d.latest.close >= d.bearish_break_level
    elif before is StructureContext.BREAKOUT_ACCEPTANCE and ctx.structure_context is StructureContext.INSIDE_STRUCTURE:
        assert prev.bullish_break_level != d.bullish_break_level  # a new swing is not "returned"


def test_new_swing_level_is_not_returned_inside():
    cases = []
    for sid in REC:
        ctx = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
        if ctx.previous and structure_context(ctx.previous) is StructureContext.BREAKOUT_ACCEPTANCE \
                and ctx.previous.bullish_break_level != ctx.diagnostics.bullish_break_level:
            cases.append(ctx)
    assert cases
    assert all(build_battle(c).state != RETURNED_INSIDE for c in cases)


# --- Missing levels -----------------------------------------------------------------------------------------


def test_both_swings_missing():
    candles = [bar(i, 100 + i, 101 + i, 99 + i, 100.5 + i) for i in range(6)]  # strictly rising: no swing high or low
    b = build_battle(tiny(candles))
    assert b.state == UNAVAILABLE and b.swing_high is None and b.swing_low is None
    assert b.explanation == ("Not enough confirmed swings to frame the battle: swing high and swing low unavailable.",)
    assert b.distances == "close 105.5: no confirmed swings to measure from"


def test_one_swing_missing_is_shown_unavailable_not_invented():
    highs = [101, 102, 105, 103, 102.5, 103.2, 103.4]
    candles = [bar(i, h - 1, h, 90 + 0.1 * i, h - 0.5) for i, h in enumerate(highs)]  # lows strictly rising: no swing low
    ctx = tiny(candles)
    b = build_battle(ctx)
    assert b.swing_high == D("105") and b.swing_low is None
    assert b.state == UNAVAILABLE
    assert "swing low unavailable" in b.explanation[0]
    assert ctx.diagnostics.bearish_break_level is None  # not replaced by a local low


# --- Live separation ------------------------------------------------------------------------------------------


def test_live_never_changes_the_completed_battle():
    at_close = build_battle(ctx_at(at(18, 0, 20)))
    later = build_battle(ctx_at(at(18, 2, 17), live=4129.82))
    assert at_close.state == later.state == CLOSED_ABOVE
    assert at_close.explanation == later.explanation and at_close.distances == later.distances
    assert later.live_line == ("LIVE 4129.82 is back inside the range (4.81 pts below the swing high), while the "
                               "completed close remains above it.")
    moved = with_live(at_close, D("4129.82"), D("4130.43"))
    assert moved.state == at_close.state and moved.explanation == at_close.explanation and moved.live == D("4129.82")


@pytest.mark.parametrize(
    ("live", "line"),
    [
        ("4140.00", "LIVE 4140.00: above the swing high (not a completed close), 5.37 pts above it."),
        ("4110.00", "LIVE 4110.00: below the swing low (not a completed close), 4.64 pts below it."),
        ("4125.00", "LIVE 4125.00: inside the range, 9.63 pts below the swing high · 10.36 pts above the swing low."),
    ],
)
def test_live_lines(live, line):
    b = with_live(build_battle(scen("20261008_1730")), D(live), None)
    assert b.live_line == line


# --- Exact distances / engine values ---------------------------------------------------------------------------


def test_points_are_exact_and_truncated():
    assert points(D("4136.23"), D("4134.63")) == D("1.60")
    assert points(D("4129.539"), D("4134.63")) == D("5.09")  # 5.091 -> 5.09 (truncated, never rounded)
    assert points(D("4100"), D("4100")) == D("0.00")


@pytest.mark.parametrize("sid", REC[::7])
def test_values_are_existing_engine_values(sid):
    ctx = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
    b = build_battle(ctx)
    d, snap = ctx.diagnostics, ctx.diagnostics.snapshot
    assert b.swing_high == d.last_highs[-1].price == d.bullish_break_level
    assert b.swing_low == d.last_lows[-1].price == d.bearish_break_level
    assert (b.close, b.candle_high, b.candle_low) == (d.latest.close, d.latest.high, d.latest.low)
    assert (b.live, b.ema_close, b.ema_live) == (snap.live_price, snap.completed_ema, snap.live_ema)
    assert b.opposing == d.room_level
    chart_ref = [lv.price for lv in build_market_map(ctx).levels if lv.kind == "room_ref"]
    assert ([b.room_ref] if b.room_ref is not None else []) == chart_ref  # same as the Phase 1 map


def test_no_second_engine_in_battle_module():
    source = Path(battle_module.__file__).read_text(encoding="utf-8").split('"""', 2)[2]
    for token in ("swing_highs(", "swing_lows(", "support_resistance(", "ema(", "ema_by_index(", "evaluate(",
                  "market_control(", "phase_timeline(", "build_diagnostics("):
        assert token not in source, token


# --- No hindsight; nothing else changes -----------------------------------------------------------------------


def test_no_hindsight():
    full = SCENARIOS["candles_20261008_180217@live"].series.completed
    for sid in REC[::15]:
        s = SCENARIOS[sid]
        cut = s.series.completed[-1].opened_at
        upto = [c for c in full if c.opened_at <= cut]
        nxt = next(c for c in full if c.opened_at > cut)
        again = build_context(CandleSeries(upto, Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)), s.now)
        assert build_battle(again) == build_battle(build_context(s.series, s.now))


@pytest.mark.parametrize("sid", list(SCENARIOS)[::4])
def test_engine_and_coach_outputs_unchanged(sid, root):
    import tkinter as tk

    s = SCENARIOS[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    before = (ctx.market_state, build_journey(ctx), candle_psychology(ctx))
    draw_battle(tk.Canvas(root, width=440, height=BATTLE_HEIGHT), build_battle(ctx), 440, BATTLE_HEIGHT)
    assert ctx.evaluation == engine
    assert (ctx.market_state, build_journey(ctx), candle_psychology(ctx)) == before
    assert build_view(ctx, rule_question(ctx)).decision == engine.signal.value


# --- Vocabulary -----------------------------------------------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS)[::3])
def test_no_prediction_or_forbidden_concepts(sid):
    b = build_battle(build_context(SCENARIOS[sid].series, SCENARIOS[sid].now))
    shown = (HEADLINE[b.state], *(w for _, w in watch_lines(b)), short_live_line(b) or "")
    text = " ".join((*b.explanation, b.structure_line, b.distances, b.live_line or "", ENGINE_NOTE, *shown)).lower()
    for phrase in FORBIDDEN_PHRASES + ("approaching", "near ", "strong", "weak", "liquidity", "order block", "fair value",
                                       "fibonacci", "vwap", "smart money", "target", "will ", "expect", "likely", "enter",
                                       "buy ", "sell "):
        assert phrase not in text, phrase


# --- Drawing and layout ------------------------------------------------------------------------------------------------


def test_strip_draws_every_element_at_its_price(root):
    import tkinter as tk

    b = build_battle(ctx_at(at(18, 2, 17), live=4129.82))
    canvas = tk.Canvas(root, width=440, height=BATTLE_HEIGHT)
    draw_battle(canvas, b, 440, BATTLE_HEIGHT)
    for tag in ("range", "swing:high", "swing:low", "close", "live", "ema", "ema_live", "opposing", "room_ref",
                "headline", "watch", "live_line", "state", "state_pill", "legend"):
        assert canvas.find_withtag(tag), tag
    assert canvas.itemcget(canvas.find_withtag("state")[0], "text") == CLOSED_ABOVE
    prices = bar_prices(b)
    lo, hi = min(prices), max(prices)
    pad = max((hi - lo) * D("0.04"), D("0.05"))
    expect = price_to_x(b.swing_high, lo - pad, hi + pad, 14.0, 440 - 14.0)
    assert canvas.coords(canvas.find_withtag("swing:high")[0])[0] == pytest.approx(expect)


def test_strip_fits_its_height_in_every_scenario(root):
    import tkinter as tk

    canvas = tk.Canvas(root, width=440, height=BATTLE_HEIGHT)
    for sid in SCENARIOS:
        b = build_battle(build_context(SCENARIOS[sid].series, SCENARIOS[sid].now))
        for live in (b.live, None if b.swing_high is None else b.swing_high + D("5")):
            draw_battle(canvas, with_live(b, live, b.ema_live), 440, BATTLE_HEIGHT)
            assert max(canvas.bbox(i)[3] for i in canvas.find_all()) <= BATTLE_HEIGHT, sid


def test_window_stays_900_and_column_height_unchanged(root):
    from bots.xau_screenshot.coach.desktop import CONTEXT_HEIGHT

    assert MAP_HEIGHT + BATTLE_HEIGHT + CONTEXT_HEIGHT <= 780  # map column + context band: the old column budget
    source = Path(battle_module.__file__).parent.joinpath("desktop.py").read_text(encoding="utf-8")
    assert 'root.geometry("1110x900")' in source
    win = CoachWindow(root, DesktopBridge())
    ctx = scen("20261008_1745")
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.update_idletasks()
    assert root.winfo_reqheight() <= 900


def test_live_update_moves_only_the_live_marker(root):
    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    c = win.battle_canvas
    close0, live0 = c.coords(c.find_withtag("close")[0]), c.coords(c.find_withtag("live")[0])
    state0 = c.itemcget(c.find_withtag("state")[0], "text")
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    assert c.itemcget(c.find_withtag("state")[0], "text") == state0 == CLOSED_ABOVE
    assert c.coords(c.find_withtag("live")[0]) != live0
    assert "back inside the range" in c.itemcget(c.find_withtag("live_line")[0], "text")
    assert len(close0) == len(c.coords(c.find_withtag("close")[0]))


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


def test_strip_reads_in_one_glance():
    b = build_battle(ctx_at(at(18, 2, 17), live=4129.82))
    assert HEADLINE[b.state] == "Closed above the swing high: upside break."
    kinds = [k for k, _ in watch_lines(b)]
    assert kinds[0] == "high" and f"above {b.swing_high}" in watch_lines(b)[0][1]
    assert short_live_line(b).startswith("LIVE 4129.82: back inside the range")
