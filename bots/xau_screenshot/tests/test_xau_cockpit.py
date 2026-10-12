"""Phase 8 B1 — Senior Coach Cockpit (layout only) and the decision-time log facts (approved 2026-10-10).

The cockpit only places what the coach already shows. A live check never rewrites completed-candle content.
"""
import json
import threading
from datetime import timedelta

import pytest

from bots.xau_screenshot.coach.auto import AutoOptions, run_auto
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import (
    NO_NOTES,
    NO_QUESTION,
    DEFAULT_TAB,
    TABS,
    CoachWindow,
    DesktopBridge,
    build_id,
    build_view,
    live_note,
)
from bots.xau_screenshot.coach.grading import Grade
from bots.xau_screenshot.coach.location import NOT_APPLICABLE, learning_context
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.rules import evaluate

from test_xau_coach_auto import World, at, market_as_of
from test_xau_coach_desktop import ctx_at

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")

SCENARIOS = load_scenarios()
LONG_GRADE = Grade(0, [], ["Rule question"], ["You said Rule 5. Failing now: Rule 1 (Market control): market control "
                                              "is UNCLEAR; Rule 4 (Structure): structure is TRANSITION with no direction."],
                   ["Give me observable price evidence. (detected: will)"])


def all_ctx():
    return [build_context(s.series, s.now) for s in SCENARIOS.values()]


def engine(ctx):
    return evaluate(ctx.diagnostics.snapshot.facts, min_room=ctx.rules.rules.min_room, expected_candle=ctx.diagnostics.snapshot.expected_candle)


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


def completed_snapshot(win):
    """Everything the completed candle put on screen (text and colour), excluding the explicitly live parts."""
    labels = [win.header, win.decision, win.state, win.watch, win.seeing_note, win.candle, win.senior, win.entry,
              win.entry_note, win.journey_title, win.journey, win.changes, win.question]
    snap = [(w.cget("text"), str(w.cget("fg")), str(w.cget("bg"))) for w in labels]
    snap += [(m.cget("text"), str(m.cget("fg")), l.cget("text"), v.cget("text")) for m, l, v in win.seeing_rows]
    m = win.map_canvas
    snap.append(tuple(m.itemcget(i, "text") for i in m.find_all()
                      if m.type(i) == "text" and not m.itemcget(i, "text").startswith("LIVE")))
    snap.append(tuple(CoachWindow._canvas_texts(win.battle_canvas, ("title", "state", "distances", "explanation",
                                                                      "structure_line"))))
    return snap


# --- K1 · every component is in the main view or a clearly named tab -------------------------------------------------


def test_every_component_is_placed(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    main = [win.header, win.decision, win.state, win.watch, win.live_line, win.seeing, win.candle, win.senior,
            win.entry, win.entry_note, win.tabs]
    assert all(w.winfo_manager() for w in main)
    assert win.map_box.winfo_manager() and win.map_canvas.find_all() and win.battle_canvas.find_all()
    assert [win.tabs.tab(f, "text") for f in win.tabs.tabs()] == list(TABS)
    assert win.tabs.select() == str(win.tab_frames[DEFAULT_TAB]) and DEFAULT_TAB == "Why · Senior"
    assert all(w.master is win.tab_frames["Why · Senior"] for w in (win.senior, win.candle, win.entry, win.entry_note))
    assert win.journey.master is win.tab_frames["EMA Journey"] and win.journey_title.master is win.tab_frames["EMA Journey"]
    assert win.changes.master is win.tab_frames["What changed"]
    assert win.notes.master is win.tab_frames["Notes"] and win.live_banner.master is win.tab_frames["Notes"]
    action = [win.question, win.rule_row, win.decision_row, win.reason, win.result]
    assert all(w.master is win.action for w in action) and all(w.winfo_manager() for w in action)
    assert len(win.rule_buttons) == 6 and set(win.decision_buttons) == {"enter", "skip_location", "skip_other"}


def test_rules_grid_is_in_rule_order(root):
    win = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    cells = {int(c.grid_info()["row"]): c for c in win.seeing.grid_slaves()}  # one checklist row per rule
    numbers = [cells[r].grid_slaves(row=0, column=0)[0].cget("text") for r in range(6)]
    assert numbers == ["1", "2", "3", "4", "5", "6"]
    assert [p.cget("text") for p in win.rule_pills[:6]] and all(
        p.cget("text") in ("PASS", "FAIL", "—") for p in win.rule_pills[:6])
    labels = [win.seeing_rows[i][1].cget("text") for i in (0, 2, 3, 1, 4, 5)]
    assert labels == ["Control", "LIVE  Price vs EMA", "Close vs EMA", "Structure", "Room", "SL"]
    assert win.seeing_rows[6][1].cget("text") == "EMA phase / Context"


# --- K2 · BUY/SELL/WAIT and the six rules unchanged -------------------------------------------------------------------


@pytest.mark.parametrize("sid", list(SCENARIOS))
def test_view_decision_is_the_engine_decision(sid):
    ctx = build_context(SCENARIOS[sid].series, SCENARIOS[sid].now)
    e = engine(ctx)
    assert ctx.evaluation == e
    view = build_view(ctx, rule_question(ctx))
    assert view.decision == e.signal.value
    assert all(r.ok is not False for r in view.rules) == (e.signal.value != "WAIT")


def test_window_shows_the_engine_decision_and_keeps_it_after_live(root):
    win = CoachWindow(root, DesktopBridge())
    ctxs = all_ctx()
    for i, c in enumerate(ctxs[::4]):
        win.handle("candle", build_view(c, rule_question(c)))
        assert win.decision.cget("text") == engine(c).signal.value
        win.handle("live", live_note(c, ctxs[min(i * 4 + 1, len(ctxs) - 1)], c.diagnostics.latest.closes_at))
        assert win.decision.cget("text") == engine(c).signal.value


# --- K3 / K4 · completed content frozen; live parts update independently --------------------------------------------


def test_completed_content_is_byte_identical_after_a_decision_changing_live_check(root):
    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    frozen = completed_snapshot(win)
    live0 = win.live_line.cget("text")
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    assert completed_snapshot(win) == frozen
    assert win.live_line.cget("text") != live0
    assert win.live_now.winfo_manager() and win.live_now.cget("text").startswith("Now: WAIT — Rule 2 failing (live).")
    assert win.live_banner.cget("text").startswith("⚠ Senior:")
    assert win.notes.cget("text") != NO_NOTES and win.tabs.tab(win.tab_frames["Notes"], "text") == "Notes •"
    m = win.map_canvas
    assert any(m.itemcget(i, "text") == "LIVE 4129.82" for i in m.find_all() if m.type(i) == "text")


@pytest.mark.parametrize("step", [1, 3, 7])
def test_completed_content_frozen_across_scenarios(root, step):
    win = CoachWindow(root, DesktopBridge())
    ctxs = all_ctx()
    for i in range(0, len(ctxs) - step, 9):
        before, after = ctxs[i], ctxs[i + step]
        win.handle("candle", build_view(before, rule_question(before)))
        frozen = completed_snapshot(win)
        win.handle("live", live_note(before, after, before.diagnostics.latest.closes_at + timedelta(minutes=1)))
        assert completed_snapshot(win) == frozen, i


def test_unchanged_live_check_shows_no_now_line(root):
    win = CoachWindow(root, DesktopBridge())
    before = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("live", live_note(before, ctx_at(at(18, 0, 30)), at(18, 0, 30)))
    assert win.live_line.cget("text").startswith("LIVE NOW · live check 18:00:30 · Price vs EMA ABOVE")
    assert not win.live_now.winfo_manager() and win.live_now.cget("text") == ""
    assert win.live_banner.cget("text") == "Senior:  Live check 18:00:30: nothing changed. Decision BUY."


def test_live_flip_back_to_a_signal_is_shown_separately(root):
    win = CoachWindow(root, DesktopBridge())
    wait, buy = ctx_at(at(18, 2, 17), live=4129.82), ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(wait, rule_question(wait)))
    win.handle("live", live_note(wait, buy, at(18, 3, 0)))
    assert win.decision.cget("text") == "WAIT"
    assert win.live_now.cget("text") == "Now: BUY. Completed-candle decision above: WAIT (unchanged)."


def test_new_candle_resets_the_live_parts(root):
    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    win.tabs.select(win.tab_frames["Notes"])
    nxt = ctx_at(at(18, 15, 20))
    win.handle("candle", build_view(nxt, rule_question(nxt)))
    assert win.live_line.cget("text").startswith("LIVE NOW · at analysis 18:15:20")
    assert not win.live_now.winfo_manager() and win.live_banner.cget("text") == ""
    assert win.notes.cget("text") == NO_NOTES and win.tabs.tab(win.tab_frames["Notes"], "text") == "Notes"
    assert win.tabs.select() == str(win.tab_frames[DEFAULT_TAB])


# --- Entry Location: live-derived values are labelled with their analysis time ----------------------------------------


def test_entry_card_labels_its_live_values_with_the_analysis_time(root):
    win = CoachWindow(root, DesktopBridge())
    buy = ctx_at(at(18, 0, 20))
    win.handle("candle", build_view(buy, rule_question(buy)))
    assert win.entry.cget("text").startswith("ENTRY LOCATION · continuation at 17:45")
    assert win.entry_note.winfo_manager()
    assert win.entry_note.cget("text") == ("Live values in this card are from the analysis at 18:00:20; "
                                           "live checks update LIVE NOW.")
    wait = SCENARIOS["candles_20261008_180217@20261008_1730"]
    c = build_context(wait.series, wait.now)
    win.handle("candle", build_view(c, rule_question(c)))
    assert win.entry.cget("text") == f"ENTRY LOCATION · {NOT_APPLICABLE}" and not win.entry_note.winfo_manager()


# --- K5 / K6 / K13 · question, decisions and action bar ---------------------------------------------------------------


def _visible(root, widget):
    root.update()
    top, bottom = root.winfo_rooty(), root.winfo_rooty() + root.winfo_height()
    return widget.winfo_ismapped() and top <= widget.winfo_rooty() and widget.winfo_rooty() + widget.winfo_height() <= bottom


def test_action_bar_visible_and_clickable_in_every_state(root):
    root.deiconify()
    bridge = DesktopBridge()
    win = CoachWindow(root, bridge)
    states = lambda: [b.cget("state") for b in win.rule_buttons + [win.skip_button]]  # noqa: E731
    decisions = lambda: [b.cget("state") for b in win.decision_buttons.values()]  # noqa: E731

    # waiting
    assert _visible(root, win.action) and win.question.cget("text") == NO_QUESTION
    assert set(states()) == {"disabled"} and not win.decision_row.winfo_manager()
    # question
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("await_answer", None)
    assert _visible(root, win.action) and _visible(root, win.rule_buttons[5]) and _visible(root, win.reason)
    assert set(states()) == {"normal"} and set(decisions()) == {"normal"}
    win.rule_buttons[1].invoke()
    assert bridge._answers.get_nowait() == (2, "")
    # graded
    win.handle("grade", LONG_GRADE)
    assert _visible(root, win.result) and _visible(root, win.decision_buttons["skip_other"])
    assert set(states()) == {"disabled"} and set(decisions()) == {"normal"} and win.reason.winfo_manager()
    # live update: the action bar is untouched
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    assert _visible(root, win.decision_buttons["enter"]) and set(decisions()) == {"normal"}
    win.decision_buttons["skip_location"].invoke()
    assert bridge._decisions.get_nowait() == ("skip_location", "")
    # decided
    win.handle("decision_done", ("skip_location", ""))
    assert _visible(root, win.action) and set(decisions()) == {"disabled"}
    assert win.result.cget("text").endswith("Your decision (ungraded): Skip — location")
    assert root.winfo_reqheight() <= 900


def test_question_prompt_and_grading_unchanged(root):
    win = CoachWindow(root, DesktopBridge())
    for c in all_ctx()[::16]:
        q = rule_question(c)
        win.handle("candle", build_view(c, q))
        assert win.question.cget("text") == q.prompt


# --- K9 · height ------------------------------------------------------------------------------------------------------


def test_height_within_900_in_every_state_for_every_scenario(root):
    win = CoachWindow(root, DesktopBridge())
    root.update_idletasks()
    assert root.winfo_reqheight() <= 900  # waiting
    ctxs = all_ctx()
    for i, c in enumerate(ctxs):
        after = ctxs[min(i + 1, len(ctxs) - 1)]
        steps = [("candle", build_view(c, rule_question(c))), ("grade", LONG_GRADE), ("decision_done", ("enter", "")),
                 ("live", live_note(c, after, c.diagnostics.latest.closes_at))]
        for kind, payload in steps:
            win.handle(kind, payload)
            root.update_idletasks()
            assert root.winfo_reqheight() <= 900, (kind, c.diagnostics.latest.opened_at)


# --- Identity (stale-window guard) ------------------------------------------------------------------------------------


def test_identity_shows_start_time_and_build(root):
    win = CoachWindow(root, DesktopBridge())
    assert win.identity.cget("text") == f"started {win.started:%H:%M:%S} · build {build_id()}"
    assert win.identity.master is win.copy_button.master  # in the title bar, outside the 900 px body
    win.build = "01-01 00:00"  # as if this window had started with older code
    win._check_build()
    assert win.identity.cget("text").endswith(f"newer code on disk ({build_id()}): restart")


# --- Decision-time log facts (backward compatible, append-only) --------------------------------------------------------


class Presenter:
    """Answers Rule 2, then decides at a chosen moment relative to the live check."""

    def __init__(self, decided_at=None, three=True):
        self.decided_at, self.three, self.live_at = decided_at, three, None

    def message(self, text):
        pass

    def show_candle(self, ctx, question):
        pass

    def get_answer(self, ctx, question):
        return 2, ""

    def show_grade(self, grade):
        pass

    def show_live(self, before, after, at_):
        self.live_at = at_

    def get_decision(self, ctx):
        if not self.three:
            return "enter", "near EMA5"
        return "enter", "near EMA5", self.decided_at


def _run(tmp_path, presenter, live=None, start=at(18, 0, 20)):
    def provider(world):
        return market_as_of(world.now, live=live if world.fetches[1:] else None)  # live price on the live check only

    w = World(start, provider=provider)
    opts = AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl")
    assert run_auto(opts, w.fetch, w.sleep, w.clock, w.ask, w.say, presenter=presenter) == 0
    return [json.loads(line) for line in (tmp_path / "a.jsonl").read_text(encoding="utf-8").splitlines()], w


def test_decision_before_the_live_check_uses_the_analysis_facts(tmp_path):
    rows, w = _run(tmp_path, Presenter(decided_at=at(18, 0, 19)))
    d = rows[-1]["decision_time"]
    assert d["facts_source"] == "analysis" and d["facts_at"] == at(18, 0, 20).isoformat()
    assert d["decided_at"] == at(18, 0, 19).isoformat()
    assert d["engine_decision"] == "BUY" and d["location"] == rows[-1]["context"]["location"]


def test_decision_after_the_live_check_uses_the_live_facts(tmp_path):
    p = Presenter(decided_at=at(18, 5, 0))
    rows, w = _run(tmp_path, p, live=4129.82)
    d = rows[-1]["decision_time"]
    assert d["facts_source"] == "live_check" and d["facts_at"] == p.live_at.isoformat()
    assert (d["live_price"], d["price_vs_ema"], d["engine_decision"]) == ("4129.82", "BELOW", "WAIT")
    assert d["location"] is None  # that fetch's engine decision is WAIT: nothing is filled in from another fetch
    assert rows[-1]["context"]["engine_decision"] == "BUY"  # the completed-candle snapshot is unchanged


def test_decision_without_a_timestamp_uses_the_loop_clock(tmp_path):
    rows, w = _run(tmp_path, Presenter(three=False))
    d = rows[-1]["decision_time"]
    assert d["decided_at"] == w.now.isoformat() and d["facts_source"] == "live_check"
    assert rows[-1]["user_decision"] == "enter" and rows[-1]["decision_reasoning"] == "near EMA5"


def test_no_decision_logs_decision_time_none(tmp_path):
    s = SCENARIOS["candles_20261008_180217@20261008_1730"]  # WAIT candle: no ungraded decision is asked
    rows, _ = _run(tmp_path, Presenter(decided_at=at(17, 50)), start=s.now)
    assert rows[-1]["user_decision"] == "none" and rows[-1]["decision_time"] is None
    ctx = build_context(s.series, s.now)
    assert rows[-1]["context"] == learning_context(ctx, rule_question(ctx).accepted)


def test_old_records_stay_readable_and_untouched(tmp_path):
    v2 = {"timestamp": "2026-10-09T12:25:00+05:30", "scenario": "live@20261009_1210", "answers": {"rule": 2, "text": ""},
          "score": 100, "mistakes": [], "candle": "2026-10-09T12:10:00+05:30", "decision": "WAIT",
          "question": "Which rule is blocking a signal right now? (1-6)", "bias": []}
    p6a = v2 | {"context": {"engine_decision": "WAIT", "location": None}, "user_decision": "none",
                "decision_reasoning": "", "decision_bias": []}
    log = tmp_path / "a.jsonl"
    old = json.dumps(v2) + "\n" + json.dumps(p6a) + "\n"
    log.write_text(old, encoding="utf-8")
    rows, _ = _run(tmp_path, Presenter(decided_at=at(18, 0, 19)))
    raw = log.read_text(encoding="utf-8")
    assert raw.startswith(old) and len(rows) == 3  # append-only: earlier lines byte-identical
    assert "decision_time" not in rows[0] and "decision_time" not in rows[1]  # nothing backfilled
    assert set(rows[2]) == set(p6a) | {"decision_time"}
    for row in rows:  # what the existing records promise is still there in every shape
        assert {"timestamp", "candle", "decision", "answers", "score", "mistakes", "bias"} <= set(row)


def test_bridge_stamps_the_decision_click_time():
    clock = {"now": at(18, 1, 5)}
    bridge = DesktopBridge(clock=lambda: clock["now"])
    ctx = ctx_at(at(18, 0, 20))
    out = {}
    t = threading.Thread(target=lambda: out.setdefault("d", bridge.get_decision(ctx)))
    t.start()
    bridge.submit_decision("skip_other", "  far  ")
    t.join(timeout=2)
    assert out["d"] == ("skip_other", "far", at(18, 1, 5))


# --- K8 / K12 · no second analysis, no new claims ---------------------------------------------------------------------


def test_cockpit_window_computes_no_market_facts():
    import ast
    import inspect

    import bots.xau_screenshot.coach.desktop as desktop

    tree = ast.parse(inspect.getsource(desktop.CoachWindow))
    called = {n.func.id if isinstance(n.func, ast.Name) else n.func.attr for n in ast.walk(tree) if isinstance(n, ast.Call)}
    for name in ("evaluate", "build_context", "build_facts", "build_diagnostics", "ema", "pips", "split_forming",
                 "parse_candles", "build_location", "build_battle", "build_market_map", "build_journey",
                 "candle_psychology", "senior_lines", "watch_this", "rule_failures", "Decimal"):
        assert name not in called, name
    source = inspect.getsource(desktop)
    assert "market_data" not in source and "from bots.xau_screenshot.rules" not in source


def test_new_cockpit_wording_has_no_prediction_or_advice(root):
    from bots.xau_screenshot.coach.coach import FORBIDDEN_PHRASES

    win = CoachWindow(root, DesktopBridge())
    before, after = ctx_at(at(18, 0, 20)), ctx_at(at(18, 2, 17), live=4129.82)
    win.handle("candle", build_view(before, rule_question(before)))
    win.handle("live", live_note(before, after, at(18, 2, 17)))
    added = " ".join([NO_QUESTION, NO_NOTES, win.live_line.cget("text"), win.live_now.cget("text"),
                      win.seeing_note.cget("text"), win.entry_note.cget("text"), win.identity.cget("text")]).lower()
    for phrase in FORBIDDEN_PHRASES + ("buy now", "sell now", "hurry", "target", "probab", "expect", "predict"):
        assert phrase not in added, phrase
