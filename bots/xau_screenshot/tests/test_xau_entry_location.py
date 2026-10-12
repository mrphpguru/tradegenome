"""Phase 6A — Entry Location / Chasing Coach (approved 2026-10-10). Descriptive facts only; ungraded decision."""
import json
import re
import threading
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import location as location_module
from bots.xau_screenshot.coach.auto import AutoOptions, parse_decision, run_auto
from bots.xau_screenshot.coach.battle import _returned, build_battle
from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES, render_compact, render_senior
from bots.xau_screenshot.coach.context import CoachContext, build_context
from bots.xau_screenshot.coach.desktop import (
    CANDLE_FONT,
    CANDLE_WIDTH,
    CoachWindow,
    DesktopBridge,
    build_view,
    run_desktop,
    senior_lines,
)
from bots.xau_screenshot.coach.grading import Grade, grade_rule_answer, log_attempt
from bots.xau_screenshot.coach.journey import build_journey
from bots.xau_screenshot.coach.location import (
    NOT_APPLICABLE,
    _structure,
    build_location,
    learning_context,
    location_lines,
    location_one_line,
    teaching_line,
)
from bots.xau_screenshot.coach.psychology import candle_psychology
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import Candle, CandleSeries
from bots.xau_screenshot.models import RoomReason, Signal
from bots.xau_screenshot.rules import evaluate

from test_xau_coach_auto import World, at, market_as_of
from test_xau_coach_desktop import ctx_at

SCENARIOS = load_scenarios()
D = Decimal
FORBIDDEN = FORBIDDEN_PHRASES + ("good entry", "bad entry", "too late", "safe", "unsafe", "extended", "take it",
                                 "chase now", "target", "will hold", "will break", "skip ")


def scen(t):
    for prefix in ("candles_20261008_180217", "candles_20261008_170505"):
        if f"{prefix}@{t}" in SCENARIOS:
            s = SCENARIOS[f"{prefix}@{t}"]
            return build_context(s.series, s.now)
    raise KeyError(t)


def all_ctx():
    return [build_context(s.series, s.now) for s in SCENARIOS.values()]


SIGNALS = [c for c in all_ctx() if c.evaluation.signal is not Signal.WAIT]


def find(pred):
    found = [c for c in SIGNALS if pred(c)]
    assert found, "no recorded signal matches"
    return found[0]


# --- 1-3. BUY / SELL / WAIT -------------------------------------------------------------------------------


def test_buy_entry_location_exact():
    ctx = ctx_at(at(18, 0, 20))
    assert ctx.evaluation.signal is Signal.BUY
    assert location_lines(ctx) == (
        "EMA path: EMA continuation observed at 17:45 (EMA cross 16:45, EMA retest 17:00)",
        "Price has moved 8.29 points since the EMA cross close 4127.94.",
        "Structure: close 1.60 points beyond the swing high 4134.63 (engine-counted break)",
        "Live 3.66 points from EMA5 · SL 4114.64 is 21.59 points away · room 1.52 points to 4137.75",
        teaching_line(Signal.BUY),
    )
    assert teaching_line(Signal.BUY) == ("System conditions are bullish. That does not mean you must enter here. "
                                         "Choosing not to chase is an entry-location decision, not a failure of the "
                                         "six-rule system.")


def test_sell_entry_location_exact():
    ctx = scen("20261008_0115")
    assert ctx.evaluation.signal is Signal.SELL
    loc = build_location(ctx)
    assert loc.structure == "Structure: close 1.66 points beyond the swing low 4108.52 (engine-counted break)"
    assert loc.distances == "Live 2.59 points from EMA5 · SL 4126.0 is 19.14 points away · room 3.59 points to 4103.27"
    assert loc.teaching.startswith("System conditions are bearish. That does not mean you must enter here.")


def test_wait_does_not_apply():
    ctx = scen("20261008_1730")
    assert ctx.evaluation.signal is Signal.WAIT
    assert build_location(ctx) is None
    assert location_lines(ctx) == (NOT_APPLICABLE,)
    assert NOT_APPLICABLE == "No valid engine setup: entry location does not apply."
    assert location_one_line(ctx) == "Location: no valid engine setup (does not apply)"


# --- 4-7. EMA path -----------------------------------------------------------------------------------------


def test_e1_this_candle():
    assert build_location(scen("20261007_0245")).path == "EMA path: EMA cross this candle (EMA acceptance)"


def test_e2_observed():
    ctx = find(lambda c: build_location(c).path.startswith("EMA path: EMA retest observed"))
    j = build_journey(ctx)
    assert build_location(ctx).path.startswith(f"EMA path: EMA retest observed at {j.steps[1].opened_at:%H:%M}")


def test_e3_observed():
    assert build_location(scen("20261008_1745")).path == \
        "EMA path: EMA continuation observed at 17:45 (EMA cross 16:45, EMA retest 17:00)"


def test_no_new_phase_candles_since_e1():
    ctx = find(lambda c: build_location(c).path.startswith("EMA path: no new phase"))
    j = build_journey(ctx)
    assert re.fullmatch(rf"EMA path: no new phase; {j.since_e1} candles? since the EMA cross at {j.steps[0].opened_at:%H:%M}.*",
                        build_location(ctx).path)


# --- 8-12. Structural location -------------------------------------------------------------------------------


def test_inside_structure():
    assert build_location(scen("20261007_0245")).structure == (
        "Structure: inside the range, 18.59 points below the swing high 4187.4")


def test_beyond_swing_high_and_low():
    assert "beyond the swing high 4134.63" in build_location(scen("20261008_1745")).structure
    assert "beyond the swing low 4108.52" in build_location(scen("20261008_0115")).structure


def test_returned_inside_uses_the_battle_map_fact():
    ctx = scen("20261008_0815")  # previous candle closed above 4138.96
    assert _returned(ctx) == "above"
    assert _structure(build_battle(ctx), True, _returned(ctx)) == (
        "Structure: returned inside after the previous candle's break of 4138.96")


def test_no_opposing_level():
    ctx = find(lambda c: c.evaluation.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT))
    loc = build_location(ctx)
    assert "no opposing level in 96 bars" in loc.distances and loc.room_points is None and loc.opposing_level is None


# --- 13-15. Live closer, arithmetic, missing live -------------------------------------------------------------


def test_live_closer_to_ema_uses_one_fixed_reference():
    at_close = build_location(ctx_at(at(18, 0, 20)))
    assert at_close.live_closer_to_ema is False and at_close.closer is None  # live == close: not closer
    back = build_location(ctx_at(at(18, 0, 30), live=4134.0))
    assert back.live_closer_to_ema is True
    assert back.closer == "Live is closer to the completed-candle EMA5 than the close was."


def test_exact_pip_arithmetic():
    ctx = ctx_at(at(18, 0, 20))
    snap = ctx.diagnostics.snapshot
    loc = build_location(ctx)
    # exact price points, truncated to the 0.01 tick (no pip conversion)
    assert loc.close_ema_points == (D("4136.23") - snap.completed_ema).quantize(D("0.01"), "ROUND_DOWN") == D("5.49")
    assert loc.live_ema_points == (D("4136.23") - snap.live_ema).quantize(D("0.01"), "ROUND_DOWN") == D("3.66")
    assert (loc.live_sl_points, loc.moved_since_e1_points, loc.room_points) == (D("21.59"), D("8.29"), D("1.52"))
    assert build_location(scen("20261007_0245")).moved == "Price has moved 0.01 points since the EMA cross close 4168.81."


def test_missing_live_values_invent_nothing():
    s = SCENARIOS["candles_20261008_180217@20261008_1745"]
    ctx = build_context(CandleSeries(s.series.completed, None), s.now)
    assert ctx.diagnostics.snapshot.live_price is None
    assert ctx.evaluation.signal is Signal.WAIT  # Rule 2 cannot pass without a live price
    assert build_location(ctx) is None and learning_context(ctx, frozenset({1}))["location"] is None


# --- 16-17. No hindsight; forming candle only moves live facts ----------------------------------------------------


def test_no_hindsight():
    full = SCENARIOS["candles_20261008_180217@live"].series.completed
    for sid in [s for s in SCENARIOS if s.startswith("candles_20261008_180217@2026")][::15]:
        s = SCENARIOS[sid]
        cut = s.series.completed[-1].opened_at
        upto = [c for c in full if c.opened_at <= cut]
        nxt = next(c for c in full if c.opened_at > cut)
        again = build_context(CandleSeries(upto, Candle(nxt.opened_at, nxt.open, nxt.open, nxt.open, nxt.open)), s.now)
        assert build_location(again) == build_location(build_context(s.series, s.now))


def test_forming_candle_only_affects_live_facts():
    a = build_location(ctx_at(at(18, 0, 30)))
    b = build_location(ctx_at(at(18, 0, 30), live=4137.0))
    assert (a.path, a.structure, a.close_ema_points, a.room_points, a.e1_close) == \
           (b.path, b.structure, b.close_ema_points, b.room_points, b.e1_close)
    assert (a.live_ema_points, a.live_sl_points, a.moved_since_e1_points) != \
           (b.live_ema_points, b.live_sl_points, b.moved_since_e1_points)


# --- 18-23. Nothing else changes ---------------------------------------------------------------------------------


@pytest.mark.parametrize("i", range(0, len(SIGNALS), 3))
def test_engine_and_all_layers_unchanged(i):
    ctx = SIGNALS[i]
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    before = (ctx.market_state, build_journey(ctx), candle_psychology(ctx), build_battle(ctx), rule_question(ctx))
    build_location(ctx)
    learning_context(ctx, rule_question(ctx).accepted)
    assert ctx.evaluation == engine
    assert (ctx.market_state, build_journey(ctx), candle_psychology(ctx), build_battle(ctx), rule_question(ctx)) == before
    assert build_view(ctx, rule_question(ctx)).decision == engine.signal.value


def test_rule_question_unchanged():
    ctx = ctx_at(at(18, 0, 20))
    q = rule_question(ctx)
    assert q.prompt == "Which rule would invalidate this BUY first? (1-6)" and q.accepted == {2}
    assert grade_rule_answer(q, 2).score == 100 and grade_rule_answer(q, 5).score == 0


# --- 24-27. Decision is ungraded; bias; log ---------------------------------------------------------------------


class Presenter:
    def __init__(self, answer, decision):
        self.answer, self.decision, self.messages = answer, decision, []

    def message(self, text):
        self.messages.append(text)

    def show_candle(self, ctx, question):
        pass

    def get_answer(self, ctx, question):
        return self.answer

    def show_grade(self, grade):
        pass

    def show_live(self, before, after, at_):
        pass

    def get_decision(self, ctx):
        return self.decision


def _run(tmp_path, answer, decision, now=at(18, 0, 20)):
    w = World(now)
    p = Presenter(answer, decision)
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    run_auto(opts, w.fetch, w.sleep, w.clock, w.ask, w.say, presenter=p)
    path = tmp_path / "a.jsonl"
    rows = [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()] if path.exists() else []
    return rows, p


@pytest.mark.parametrize("choice", ["enter", "skip_location", "skip_other"])
def test_each_decision_is_logged_but_never_graded(tmp_path, choice):
    rows, _ = _run(tmp_path, (2, ""), (choice, ""))
    assert len(rows) == 1 and rows[0]["user_decision"] == choice
    assert rows[0]["score"] == 100 and rows[0]["mistakes"] == []  # only the rule answer is graded
    wrong, _ = _run(tmp_path / "w", (5, ""), (choice, ""))
    assert wrong[0]["score"] == 0 and wrong[0]["mistakes"] == ["Rule question"]


def test_decision_only_record_has_no_score(tmp_path):
    rows, _ = _run(tmp_path, None, ("skip_location", "already far from EMA5"))
    assert rows[0]["score"] is None and rows[0]["mistakes"] == [] and rows[0]["answers"]["rule"] is None
    assert rows[0]["decision_reasoning"] == "already far from EMA5"


def test_wait_candles_get_no_decision_step(tmp_path):
    asked = []

    class P(Presenter):
        def get_decision(self, ctx):
            asked.append(ctx)
            return ("enter", "")

    w = World(at(17, 30, 20))
    run_auto(AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl"),
             w.fetch, w.sleep, w.clock, w.ask, w.say, presenter=P((1, ""), None))
    assert asked == []
    row = json.loads((tmp_path / "a.jsonl").read_text(encoding="utf-8"))
    assert row["user_decision"] == "none" and row["context"]["location"] is None


def test_bias_detection_on_decision_reasoning(tmp_path):
    rows, p = _run(tmp_path, (2, ""), ("enter", "I think it will go higher"))
    assert rows[0]["decision_bias"] == ["i think", "will"]
    assert any("Give me observable price evidence." in m for m in p.messages)


def test_old_records_remain_readable_and_untouched(tmp_path):
    path = tmp_path / "attempts.jsonl"
    old = ('{"timestamp": "2026-10-09T12:25:19+05:30", "scenario": "live@20261009_1200", "answers": {"rule": 2, '
           '"text": ""}, "score": 100, "mistakes": [], "candle": "2026-10-09T12:00:00+05:30", "decision": "BUY", '
           '"question": "Which rule would invalidate this BUY first? (1-6)", "bias": []}\n')
    path.write_text(old, encoding="utf-8")
    log_attempt("live@x", {"rule": 2, "text": ""}, Grade(100, ["Rule question"], [], []), path,
                extra={"context": learning_context(ctx_at(at(18, 0, 20)), frozenset({2})), "user_decision": "none"})
    lines = path.read_text(encoding="utf-8").splitlines()
    assert lines[0] + "\n" == old  # append-only: the old record is byte-identical
    first, second = (json.loads(x) for x in lines)
    assert "context" not in first and second["context"]["engine_decision"] == "BUY"


def test_learning_context_exact_and_deterministic():
    ctx = ctx_at(at(18, 0, 20))
    a = learning_context(ctx, rule_question(ctx).accepted)
    assert a == learning_context(ctx, rule_question(ctx).accepted)
    json.dumps(a)
    assert a == {
        "accepted_rules": [2],
        "failing_rules": [],
        "engine_decision": "BUY",
        "market_state": "TRANSITION",
        "journey": {"direction": "BULLISH", "this_candle": "E3", "since_e1": 4,
                    "e1": "2026-10-08T16:45:00+05:30", "e2": "2026-10-08T17:00:00+05:30",
                    "e3": "2026-10-08T17:45:00+05:30"},
        "battle_state": "CLOSED ABOVE SWING HIGH",
        "psychology": {"control": "BUYERS", "previous_control": "UNCLEAR", "relation": None},
        "location": {"close_ema_pips": 549, "live_ema_pips": 366, "live_sl_pips": 2159, "room_pips": 152,
                     "room_reason": "OPPOSING_LEVEL", "opposing_level": "4137.75", "e1_close": "4127.94",
                     "moved_since_e1_pips": 829, "live_closer_to_ema": False},
    }


def test_wait_context_records_failing_rules():
    ctx = scen("20261008_1730")
    c = learning_context(ctx, rule_question(ctx).accepted)
    assert c["accepted_rules"] == [1, 4] and c["failing_rules"] == [1, 4] and c["location"] is None


@pytest.mark.parametrize(("raw", "parsed"), [("e", ("enter", "")), ("l price moved far", ("skip_location", "price moved far")),
                                            ("o", ("skip_other", "")), ("", None), ("x", None)])
def test_console_decision_parsing(raw, parsed):
    assert parse_decision(raw) == parsed


# --- Wording / source checks ---------------------------------------------------------------------------------------


@pytest.mark.parametrize("i", range(0, len(SIGNALS), 2))
def test_no_judgment_vocabulary(i):
    ctx = SIGNALS[i]
    loc = build_location(ctx)
    text = " ".join((*loc.lines, *loc.desktop_lines(), loc.one_line())).lower()
    for phrase in FORBIDDEN:
        assert phrase not in text, phrase


def test_no_second_engine_indicator_or_threshold():
    source = Path(location_module.__file__).read_text(encoding="utf-8").split('"""', 2)[2]
    for token in ("swing_highs(", "swing_lows(", "support_resistance(", "ema_by_index(", "evaluate(",
                  "market_control(", "phase_timeline(", "atr", "volatility", "ratio", "reward", "risk"):
        assert token not in source.lower(), token
    assert not re.search(r"(?<![\w.])ema\(", source)  # no call to the EMA function itself
    import ast

    tree = ast.parse(Path(location_module.__file__).read_text(encoding="utf-8"))
    compared = {node.value for cmp in ast.walk(tree) if isinstance(cmp, ast.Compare)
                for node in ast.walk(cmp) if isinstance(node, ast.Constant) and isinstance(node.value, (int, float))
                and not isinstance(node.value, bool)}
    assert compared <= {1}, compared  # no numeric threshold in any comparison (== 1 is pip/pips, candle/candles grammar)


def test_console_outputs():
    ctx = ctx_at(at(18, 0, 20))
    senior = render_senior(ctx)
    assert ("\nEntry location:\nEMA path: EMA continuation observed at 17:45 (EMA cross 16:45, EMA retest 17:00)\n"
            in senior)
    assert teaching_line(Signal.BUY) in senior
    compact = render_compact(ctx)
    assert ("  Location: EMA continuation observed at 17:45 (EMA cross 16:45, EMA retest 17:00) · close 1.60 points "
            "beyond the swing high") in compact
    assert senior_lines(ctx) == ("All six rules currently support the bullish side.", teaching_line(Signal.BUY))


# --- 28-29. Desktop: <= 900 px, decision row, popup / new-candle behaviour -------------------------------------------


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


def test_desktop_fits_900_in_every_state(root):
    import tkinter.font as tkfont

    font = tkfont.Font(root=root, font=CANDLE_FONT)
    win = CoachWindow(root, DesktopBridge())
    grade = Grade(0, [], ["Rule question"], ["You said Rule 5. Rules 1, 3, 4, 5 and 6 come from the completed candle and "
                                             "cannot change until the next close; Rule 2 (live price vs EMA5) is live."],
                  ["Give me observable price evidence. (detected: will)"])
    for ctx in all_ctx()[::3]:
        view = build_view(ctx, rule_question(ctx))
        assert all(font.measure(line) <= CANDLE_WIDTH for line in view.entry), view.entry
        for step in ("candle", "grade", "decision_done"):
            win.handle(step, view if step == "candle" else grade if step == "grade" else ("enter", ""))
            root.update_idletasks()
            assert root.winfo_reqheight() <= 900, (step, ctx.diagnostics.latest.opened_at)


def test_desktop_decision_row_only_on_signals(root):
    win = CoachWindow(root, DesktopBridge())
    buy = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(buy, rule_question(buy)))
    assert win.decision_row.winfo_manager() and win.decision_buttons["enter"].cget("state") == "normal"
    assert win.entry.cget("text").startswith("ENTRY LOCATION · continuation at 17:45")
    wait = scen("20261008_1730")
    win.handle("candle", build_view(wait, rule_question(wait)))
    assert not win.decision_row.winfo_manager()
    assert win.entry.cget("text") == f"ENTRY LOCATION · {NOT_APPLICABLE}"


def test_desktop_decision_click_reaches_bridge_with_reasoning(root):
    bridge = DesktopBridge()
    win = CoachWindow(root, bridge)
    buy = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(buy, rule_question(buy)))
    win._clear_hint()
    win.reason.insert(0, "far from EMA5")
    win.decision_buttons["skip_location"].invoke()
    assert bridge._decisions.get_nowait() == ("skip_location", "far from EMA5")
    assert win.decision_buttons["enter"].cget("state") == "disabled"


def test_popup_raises_and_beeps_on_every_new_candle(root, monkeypatch):
    win = CoachWindow(root, DesktopBridge())
    calls = []
    monkeypatch.setattr(root, "bell", lambda: calls.append("bell"))
    monkeypatch.setattr(root, "lift", lambda *a: calls.append("lift"))
    monkeypatch.setattr(root, "deiconify", lambda: calls.append("deiconify"))
    for t in ("20261008_1730", "20261008_1745"):
        c = scen(t)
        win.handle("candle", build_view(c, rule_question(c)))
    assert calls.count("bell") == 2 and calls.count("lift") == 2 and calls.count("deiconify") == 2
    assert root.attributes("-topmost") in (1, True)


def test_unanswered_question_skips_when_the_next_candle_is_due():
    clock = {"now": at(18, 0, 20)}
    bridge = DesktopBridge(clock=lambda: clock["now"], close_delay=20)
    ctx = ctx_at(at(18, 0, 20))
    out = {}
    t = threading.Thread(target=lambda: out.update(a=bridge.get_answer(ctx, rule_question(ctx)),
                                                   d=bridge.get_decision(ctx)))
    t.start()
    clock["now"] = at(18, 15, 21)  # 17:45 candle: the next candle (18:00) is due at 18:15:20
    t.join(timeout=3)
    assert out == {"a": None, "d": None}
    events = []
    while not bridge.events.empty():
        events.append(bridge.events.get_nowait())
    assert ("message", "No answer before the next candle closed; skipped.") in events


def test_display_error_does_not_stop_the_desktop_loop(tmp_path):
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    seen = {}

    def ready(win):
        original = win.show
        state = {"failed": False}

        def flaky_show(view):
            if not state["failed"]:
                state["failed"] = True
                original(view)
                raise RuntimeError("draw failed")
            return original(view)

        win.show = flaky_show

        def click():
            if win.rule_buttons[1].cget("state") == "normal":
                seen["status"] = win.status.cget("text")
                win.rule_buttons[1].invoke()
                win.decision_buttons["skip_other"].invoke()
            else:
                r.after(50, click)

        r.after(50, click)
        r.after(15000, r.destroy)

    now = at(18, 0, 20)
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    code = run_desktop(opts, lambda: market_as_of(now), lambda: now, root=r, exit_when_done=True, on_ready=ready)
    assert code == 0
    assert "Display error (candle)" in seen["status"]
    row = json.loads((tmp_path / "a.jsonl").read_text(encoding="utf-8"))
    assert row["user_decision"] == "skip_other" and row["score"] == 100


# --- Phase 6A correction: live_closer_to_ema uses exact |distances| to the completed-candle EMA5 -------------------

from bots.xau_screenshot.coach.location import live_closer_to_ema  # noqa: E402

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")


@pytest.mark.parametrize(
    ("close", "ema", "live", "expected"),
    [
        ("100", "90", "95", True),    # |95-90| = 5  < |100-90| = 10
        ("100", "90", "105", False),  # 15 > 10
        ("100", "90", "80", False),   # 10 = 10 -> equal is not closer
        ("100", "90", "100", False),  # equal distances
        ("100", "90", "90", True),    # 0 < 10
    ],
)
def test_live_closer_to_ema_hand_calculated(close, ema, live, expected):
    assert live_closer_to_ema(D(close), D(ema), D(live)) is expected


@pytest.mark.parametrize(("close", "ema", "live"), [(None, "90", "95"), ("100", None, "95"), ("100", "90", None)])
def test_live_closer_to_ema_unavailable(close, ema, live):
    to_d = lambda v: None if v is None else D(v)  # noqa: E731
    assert live_closer_to_ema(to_d(close), to_d(ema), to_d(live)) is None


def test_live_closer_to_ema_uses_exact_distances_not_whole_pips():
    # close 0.009 from EMA, live 0.001 from EMA: both truncate to 0 whole pips, but live is strictly closer.
    assert live_closer_to_ema(D("4130.009"), D("4130"), D("4130.001")) is True
    # mirror side of the EMA: |4129.995-4130| = 0.005 < |4130.009-4130| = 0.009
    assert live_closer_to_ema(D("4130.009"), D("4130"), D("4129.995")) is True


def test_build_location_flag_equals_the_formula():
    for live in (None, 4134.0, 4136.23, 4140.0):
        ctx = ctx_at(at(18, 0, 30), live=live)
        loc = build_location(ctx)
        if loc is None:
            continue
        snap, close = ctx.diagnostics.snapshot, ctx.diagnostics.latest.close
        expected = abs(snap.live_price - snap.completed_ema) < abs(close - snap.completed_ema)
        assert loc.live_closer_to_ema is expected
        assert (loc.closer is not None) is expected
