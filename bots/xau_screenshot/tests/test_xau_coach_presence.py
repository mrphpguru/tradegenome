"""Senior-presence UI slice: language, watch-this, live-change message, waiting/active panels."""
import pytest

from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import (
    WAITING_HEADLINE,
    WAITING_LINE,
    WATCHING,
    CoachWindow,
    DesktopBridge,
    build_view,
    live_note,
    senior_lines,
    watch_this,
)
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.rules import evaluate

from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

SCENARIOS = load_scenarios()
PRESSURE = ("buy now", "sell now", "don't miss", "hurry", "act fast", "quick", "last chance")


def scen(sid):
    s = SCENARIOS[sid]
    return build_context(s.series, s.now)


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


def _label_texts(widget):
    out = []
    for child in widget.winfo_children():
        if child.winfo_class() == "Label":
            out.append(child.cget("text"))
        out.extend(_label_texts(child))
    return out


# --- Language --------------------------------------------------------------------------------------


def test_senior_buy_is_calm_and_names_the_sl():
    ctx = ctx_at(at(18, 0, 20))
    assert senior_lines(ctx) == (
        "All six rules currently support the bullish side.",
        # Phase 6A: the approved teaching line replaces the old second sentence
        "System conditions are bullish. That does not mean you must enter here. Choosing not to chase is an "
        "entry-location decision, not a failure of the six-rule system.",
    )
    assert watch_this(ctx).startswith("Rule 2 — live price 4136.23 vs EMA5 4132.56")
    assert "only rule that can change before the next close" in watch_this(ctx)


def test_senior_sell():
    ctx = scen("candles_20261008_180217@20261006_0715")
    assert ctx.evaluation.signal.value == "SELL"
    assert senior_lines(ctx)[0] == "All six rules currently support the bearish side."
    assert senior_lines(ctx)[1].startswith("System conditions are bearish. That does not mean you must enter here.")


def test_senior_rule_2_only_is_a_live_condition():
    ctx = ctx_at(at(18, 2, 17), live=4129.82)
    assert senior_lines(ctx)[0] == "The completed candle supports the bullish side, but live price is below EMA5 right now."
    assert watch_this(ctx).startswith("Rule 2 — Live price vs 5 EMA")


@pytest.mark.parametrize(
    ("sid", "senior", "watch"),
    [
        ("candles_20261008_180217@20261006_0430",
         ("Sellers are appearing, but structure has not turned bearish.",
          "One bearish candle is not enough to change the structural side."), "Rule 4"),
        ("candles_20261008_180217@20261006_0730",
         ("Buyers are appearing, but structure has not turned bullish.",
          "One bullish candle is not enough to change the structural side."), "Rule 4"),
        ("candles_20261008_180217@20261006_0445",
         ("Buyers controlled the candle, but it still closed below EMA5.",
          "The close has not accepted the bullish side of the 5 EMA yet."), "Rule 3"),
        ("candles_20261008_180217@20261006_0545",
         ("The bullish rules line up, but the opposing level at 4145.05 is only 0.55 points from the close (the rulebook needs 1.00).",
          "Room comes before entry."), "Rule 5"),
        ("candles_20261008_180217@20261007_1615",
         ("The bullish rules line up, but there is no valid structural swing low for the stop.",
          "No structural stop, no setup."), "Rule 6"),
        ("candles_20261008_180217@20261006_0530",
         ("Neither side controlled the completed candle; it closed at 63% of its range.",
          "No control, no decision."), "Rule 1"),
        # Phase 2: TRANSITION with no break direction is SIDEWAYS / NO COMMITMENT -> observation-time sentence
        ("candles_20261008_170505@20261006_0245", ("Swing highs and lows disagree and the close is inside both; neither side has structural commitment.",
          "This is observation time, not decision time."), "Rule 4"),
        ("candles_20261008_170505@20261006_0300", ("Swing highs and lows disagree and the close is inside both; neither side has structural commitment.",
          "This is observation time, not decision time."), "Rule 4"),
        ("candles_20261008_180217@20261006_0330", ("Swing highs and lows disagree and the close is inside both; neither side has structural commitment.",
          "This is observation time, not decision time."), "Rule 1"),
    ],
)
def test_senior_wait_situations_and_watch_agree(sid, senior, watch):
    ctx = scen(sid)
    assert ctx.evaluation.signal.value == "WAIT"
    assert senior_lines(ctx) == senior
    assert watch_this(ctx).startswith(watch + " —")


def test_sideways_is_observation_only():
    ctx = scen("candles_20261008_180217@20261006_0600")
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    assert ctx.observation and engine.signal.value == "WAIT" and ctx.evaluation == engine
    assert senior_lines(ctx) == ("Swing highs and lows disagree and the close is inside both; neither side has "
                                 "structural commitment.", "This is observation time, not decision time.")
    assert build_view(ctx, rule_question(ctx)).decision == "WAIT"


@pytest.mark.parametrize("sid", list(SCENARIOS)[::4])
def test_presence_text_never_predicts_pressures_or_overrides(sid):
    ctx = scen(sid)
    view = build_view(ctx, rule_question(ctx))
    text = " ".join([*view.senior, view.watch, *(r.value for r in view.seeing)]).lower()
    for phrase in FORBIDDEN_PHRASES + PRESSURE:
        assert phrase not in text, phrase
    if "observation time" in text:
        assert view.decision == "WAIT"
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    assert view.decision == engine.signal.value


# --- Completed vs live ----------------------------------------------------------------------------


def test_seeing_rows_separate_live_from_completed():
    ctx = ctx_at(at(18, 0, 20))
    view = build_view(ctx, rule_question(ctx))
    rows = view.seeing
    assert [r.label for r in rows] == ["Control", "Structure", "Price vs EMA", "Close vs EMA", "Room", "SL",
                                      "EMA phase / Context"]
    assert [r.live for r in rows] == [False, False, True, False, False, False, False]
    assert rows[2].value.startswith("ABOVE  (4136.23 vs 4132.56)")
    assert rows[3].value.startswith("ABOVE  (4136.23 vs 4130.73)")
    assert rows[6].value == "EMA continuation / BREAKOUT ACCEPTANCE"
    assert view.next_close == "18:15"


def test_live_change_senior_message():
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    assert live_note(before, after, at(18, 2, 17)).senior == (
        "⚠ Senior:\n"
        "The completed candle hasn't changed.\n"
        "Live price crossed EMA5 (now below), so Rule 2 is now failing.\n"
        "Decision changed: BUY → WAIT."
    )
    back = live_note(after, before, at(18, 3, 0)).senior
    assert "now above), so Rule 2 is now satisfied." in back and "Decision changed: WAIT → BUY." in back


def test_live_note_carries_the_engine_decision_and_live_row():
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    note = live_note(before, after, at(18, 2, 17))
    assert (note.decision, note.previous_decision) == ("WAIT", "BUY")
    engine = evaluate(after.diagnostics.snapshot.facts, min_room=after.rules.rules.min_room, expected_candle=after.diagnostics.snapshot.expected_candle)
    assert note.decision == engine.signal.value
    assert (note.live_value, note.live_ok) == ("BELOW  (4129.82 vs 4130.43)", False)
    assert note.senior_now == senior_lines(after) and note.watch_now == watch_this(after)


def test_live_unchanged_senior_message():
    before = ctx_at(at(18, 0, 20))
    note = live_note(before, ctx_at(at(18, 0, 30)), at(18, 0, 30))
    assert not note.changed
    assert note.senior == "Senior:\nLive check 18:00:30: nothing changed. Decision BUY."


# --- Panels ---------------------------------------------------------------------------------------


def test_window_waiting_panel(root):
    win = CoachWindow(root, DesktopBridge())
    assert win.is_waiting
    texts = _label_texts(win.waiting)
    assert WAITING_HEADLINE in texts and WAITING_LINE in texts
    assert all(f"•  {item}" in texts for item in WATCHING)
    assert "🧠 SENIOR EMA COACH" in _label_texts(root)


def test_window_active_panel_hierarchy(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    assert not win.is_waiting
    texts = _label_texts(win.active)
    for section in ("SIX RULE CHECKLIST (v1.0 — unchanged)", "CURRENT DECISION (15M)", "WATCH THIS"):
        assert section in texts
    assert "Why · Senior" in [win.tabs.tab(f, "text") for f in win.tabs.tabs()]  # SENIOR: the default detail tab
    assert "QUESTION" in _label_texts(win.action)  # Phase 8 B1: the question lives in the docked action bar
    assert win.decision.cget("text") == "BUY"
    assert win.senior.cget("text").startswith("All six rules currently support the bullish side.")
    assert win.watch.cget("text").startswith("Rule 2 —")
    assert win.question.cget("text") == "Which rule would invalidate this BUY first? (1-6)"
    assert win.seeing_rows[2][1].cget("text") == "LIVE  Price vs EMA"
    assert win.header.cget("text") == "Completed candle closed 2026-10-08 18:00 (17:45–18:00)   ·   next close 18:15"


def test_window_live_change_banner_and_toast(root):
    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    assert win.live_banner.cget("text").startswith("⚠ Senior:  The completed candle hasn't changed.")
    # Phase 8 B1 contract: the completed candle's decision, rows, SENIOR and WATCH THIS stay as shown ...
    assert win.decision.cget("text") == "BUY"
    assert win.seeing_rows[2][0].cget("text") == "✓"
    assert win.seeing_rows[2][2].cget("text") == "ABOVE  (4136.23 vs 4132.56)"
    assert [win.seeing_rows[i][2].cget("text") for i in (0, 1, 4, 5)] == [
        "BUYERS", "TRANSITION (BULLISH)", "YES (1.52 points, needs 1.00)", "4114.64"]
    assert win.seeing_rows[3][2].cget("text").startswith("ABOVE  (4136.23 vs 4130.73)")
    assert win.senior.cget("text").startswith("All six rules currently support the bullish side.")
    assert win.watch.cget("text").startswith("Rule 2 — live price 4136.23")
    # ... and the live evaluation is shown separately: LIVE NOW, plus its SENIOR / WATCH view in the Notes tab
    assert win.live_line.cget("text") == (
        "LIVE NOW · live check 18:02:17 · Price vs EMA BELOW  (4129.82 vs 4130.43) · Rule 2 ✗")
    assert win.live_now.cget("text") == (
        "Now: WAIT — Rule 2 failing (live). Completed-candle decision above: BUY (unchanged).")
    notes = win.notes.cget("text")
    assert ("Senior (live evaluation): The completed candle supports the bullish side, but live price is below "
            "EMA5 right now.") in notes
    assert "Watch (live evaluation): Rule 2 — Live price vs 5 EMA" in notes
    toast = [w for w in root.winfo_children() if w.winfo_class() == "Toplevel"][0]
    assert any("Decision changed: BUY → WAIT." in t for t in _label_texts(toast))
