import json
import threading
import time

import pytest

from bots.xau_screenshot.coach.auto import AutoOptions, run_auto
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import (
    DECISION_COLOURS,
    CoachWindow,
    DesktopBridge,
    LiveNote,
    Stopped,
    build_view,
    candle_countdown,
    live_note,
    run_desktop,
)
from bots.xau_screenshot.coach.grading import Grade
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.market_data.candles import parse_candles, split_forming
from bots.xau_screenshot.rules import evaluate

from test_xau_coach_auto import World, at, market_as_of

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")


def ctx_at(now, live=None):
    r = market_as_of(now, live=live)
    return build_context(split_forming(parse_candles(r.payload), r.fetched_at), r.fetched_at)


# --- View model -----------------------------------------------------------------------------------


def test_buy_view_shows_all_six_rules_satisfied():
    ctx = ctx_at(at(18, 0, 20))
    view = build_view(ctx, rule_question(ctx))
    assert view.decision == "BUY" and view.colour == DECISION_COLOURS["BUY"]
    assert [r.ok for r in view.rules] == [True] * 6
    assert [r.value for r in view.rules] == ["BUYERS", "live ABOVE", "close ABOVE", "TRANSITION (BULLISH)",
                                            "YES (1.52 points, needs 1.00)", "4114.64"]
    assert view.sl == "4114.64" and view.phase == "E3" and view.context == "BREAKOUT ACCEPTANCE"
    assert view.coach == "All six rules currently support BUY."
    assert view.question == "Which rule would invalidate this BUY first? (1-6)"


def test_rule_2_only_failure_view():
    ctx = ctx_at(at(18, 2, 17), live=4129.82)
    view = build_view(ctx, rule_question(ctx))
    assert view.decision == "WAIT"
    assert [r.ok for r in view.rules] == [True, False, True, True, True, True]
    assert "Rule 2 currently fails" in view.coach


def test_unclear_control_view_marks_side_dependent_rules_unjudged():
    s = load_scenarios()["candles_20261008_180217@20261008_1730"]
    ctx = build_context(s.series, s.now)
    view = build_view(ctx, rule_question(ctx))
    assert [r.ok for r in view.rules] == [False, None, None, False, None, None]


@pytest.mark.parametrize("sid", list(load_scenarios())[::16])
def test_view_never_overrides_the_engine(sid):
    s = load_scenarios()[sid]
    ctx = build_context(s.series, s.now)
    engine = evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)
    view = build_view(ctx, rule_question(ctx))
    assert view.decision == engine.signal.value
    assert all(r.ok is not False for r in view.rules) == (engine.signal.value != "WAIT")


def test_live_note_flags_rule_2_flip():
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    note = live_note(before, after, at(18, 2, 17))
    assert note.changed
    assert note.title == "Live 18:02:17: decision now WAIT (was BUY)"
    assert "Rule 2 currently fails — live price is below EMA5." in note.body


def test_live_note_unchanged():
    before = ctx_at(at(18, 0, 20))
    note = live_note(before, ctx_at(at(18, 0, 30)), at(18, 0, 30))
    assert not note.changed and note.title.endswith("BUY unchanged")


# --- Presenter hook in the unchanged V2 loop -------------------------------------------------------


class Recorder:
    def __init__(self, answer):
        self.answer, self.calls = answer, []

    def message(self, text):
        self.calls.append(("message", text))

    def show_candle(self, ctx, question):
        self.calls.append(("candle", ctx.evaluation.signal.value))

    def get_answer(self, ctx, question):
        self.calls.append(("answer", question.prompt))
        return self.answer

    def show_grade(self, grade):
        self.calls.append(("grade", grade.score))

    def show_live(self, before, after, at_):
        self.calls.append(("live", after.evaluation.signal.value))


def _run_with(presenter, tmp_path, now=at(18, 0, 20)):
    w = World(now)
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    code = run_auto(opts, w.fetch, w.sleep, w.clock, w.ask, w.say, presenter=presenter)
    return code, w


def test_presenter_receives_candle_answer_grade_live_in_order(tmp_path):
    rec = Recorder((2, "live can cross"))
    code, w = _run_with(rec, tmp_path)
    kinds = [k for k, _ in rec.calls if k != "message"]
    assert code == 0 and kinds == ["candle", "answer", "grade", "live"]
    assert ("grade", 100) in rec.calls and w.out == []
    row = json.loads((tmp_path / "a.jsonl").read_text(encoding="utf-8"))
    assert row["answers"] == {"rule": 2, "text": "live can cross"} and row["decision"] == "BUY"


def test_presenter_skip_is_not_logged(tmp_path):
    rec = Recorder(None)
    _run_with(rec, tmp_path)
    assert not (tmp_path / "a.jsonl").exists()
    assert "grade" not in [k for k, _ in rec.calls]


# --- Bridge (threading, no display) -----------------------------------------------------------------


def test_bridge_returns_the_clicked_rule():
    bridge, out = DesktopBridge(), {}
    ctx = ctx_at(at(18, 0, 20))
    t = threading.Thread(target=lambda: out.setdefault("a", bridge.get_answer(ctx, rule_question(ctx))))
    t.start()
    assert bridge.events.get(timeout=2) == ("await_answer", None)
    bridge.submit(2, "  live price  ")
    t.join(timeout=2)
    assert out["a"] == (2, "live price")


def test_bridge_skip_returns_none():
    bridge, out = DesktopBridge(), {}
    ctx = ctx_at(at(18, 0, 20))
    t = threading.Thread(target=lambda: out.setdefault("a", bridge.get_answer(ctx, rule_question(ctx))))
    t.start()
    bridge.events.get(timeout=2)
    bridge.skip()
    t.join(timeout=2)
    assert out["a"] is None


def test_bridge_stop_interrupts_waiting_and_sleeping():
    bridge, errors = DesktopBridge(), []
    ctx = ctx_at(at(18, 0, 20))

    def wait_answer():
        try:
            bridge.get_answer(ctx, rule_question(ctx))
        except Stopped:
            errors.append("answer")

    def long_sleep():
        try:
            bridge.sleep(600)
        except Stopped:
            errors.append("sleep")

    threads = [threading.Thread(target=wait_answer), threading.Thread(target=long_sleep)]
    for t in threads:
        t.start()
    start = time.monotonic()
    bridge.stop()
    for t in threads:
        t.join(timeout=2)
    assert sorted(errors) == ["answer", "sleep"] and time.monotonic() - start < 2


# --- Real window (skipped where no display is available) ----------------------------------------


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


def test_window_rule_buttons_submit_answer(root):
    bridge = DesktopBridge()
    win = CoachWindow(root, bridge)
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    assert win.decision.cget("text") == "BUY"
    assert all(b.cget("state") == "disabled" for b in win.rule_buttons)
    win.handle("await_answer", None)
    win._clear_hint()  # what clicking into the box does
    win.reason.insert(0, "live can flip")
    win.rule_buttons[1].invoke()
    assert bridge._answers.get_nowait() == (2, "live can flip")
    assert all(b.cget("state") == "disabled" for b in win.rule_buttons)
    win.handle("grade", Grade(100, ["Rule question"], [], ["Rule 2 is live."]))
    assert win.result.cget("text").startswith("Score: 100/100")


def test_window_skip_and_toast(root):
    bridge = DesktopBridge()
    win = CoachWindow(root, bridge)
    win.handle("await_answer", None)
    win.skip_button.invoke()
    assert bridge._answers.get_nowait() == "skip"
    win.handle("live", LiveNote("Live 18:02:17: decision now WAIT (was BUY)", "Live 4129.82 vs EMA5 4130.43: BELOW", True))
    assert "decision now WAIT" in win.status.cget("text")
    toasts = [w for w in root.winfo_children() if w.winfo_class() == "Toplevel"]
    assert len(toasts) == 1


def test_run_desktop_end_to_end_with_button_click(tmp_path):
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    clicked = []

    def click_when_ready(win):
        def check():
            if win.rule_buttons[1].cget("state") == "normal":
                win.rule_buttons[1].invoke()
                win.decision_buttons["enter"].invoke()  # Phase 6A: BUY candle also asks the ungraded decision
                clicked.append(True)
            else:
                r.after(50, check)

        r.after(50, check)
        r.after(15000, r.destroy)  # watchdog

    now = at(18, 0, 20)
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    code = run_desktop(opts, lambda: market_as_of(now), lambda: now, root=r, exit_when_done=True,
                       on_ready=click_when_ready)
    assert code == 0 and clicked == [True]
    row = json.loads((tmp_path / "a.jsonl").read_text(encoding="utf-8"))
    assert row["answers"]["rule"] == 2 and row["score"] == 100 and row["decision"] == "BUY"


def test_candle_countdown_uses_utc_aligned_boundaries():
    from datetime import datetime, timezone

    now = datetime(2026, 10, 12, 21, 7, 30, tzinfo=timezone.utc)  # forming: 4H 20:00, 1H 21:00, 15M 21:00 (UTC)
    assert candle_countdown(now, 240) == "closes in 2:52:30"
    assert candle_countdown(now, 60) == "closes in 52:30"
    assert candle_countdown(now, 15) == "closes in 07:30"
    assert candle_countdown(now.replace(minute=15, second=0), 15) == "closes in 15:00"
