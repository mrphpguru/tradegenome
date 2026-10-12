"""The cockpit scrolls when the screen is shorter than its content (the question bar and CURRENT BATTLE stay docked
and visible), and the Market Map zooms between 15 and 120 completed candles — display only: the decision, the rule
rows and every completed-candle fact are unchanged by either."""
from types import SimpleNamespace

import pytest

from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import ZOOM_STEPS, CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.market_map import VISIBLE_CANDLES
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question

SCENARIOS = list(load_scenarios().values())


@pytest.fixture
def root():
    tk = pytest.importorskip("tkinter")
    try:
        r = tk.Tk()
    except tk.TclError:
        pytest.skip("no display")
    r.withdraw()
    yield r
    r.update()
    r.destroy()


def _show(win, s):
    c = build_context(s.series, s.now)
    view = build_view(c, rule_question(c))
    win.handle("candle", view)
    return c, view


def _wheel(win, widget, up: bool):
    win._on_wheel(SimpleNamespace(widget=widget, delta=120 if up else -120))


def test_wheel_over_the_map_zooms_between_15_and_120_candles_and_changes_no_decision(root):
    win = CoachWindow(root, DesktopBridge())
    c, view = _show(win, SCENARIOS[-1])
    rules = [(m.cget("text"), l.cget("text"), v.cget("text")) for m, l, v in win.seeing_rows]
    assert len(win._chart.candles) == VISIBLE_CANDLES and win.zoom_label.cget("text") == "40 candles"
    for _ in range(10):
        _wheel(win, win.map_canvas, up=True)  # zoom in
    assert win.map_visible == ZOOM_STEPS[0] == 15 and len(win._chart.candles) == 15
    for _ in range(10):
        _wheel(win, win.map_canvas, up=False)  # zoom out
    assert win.map_visible == ZOOM_STEPS[-1] == 120
    assert len(win._chart.candles) == min(120, len(c.series.completed))
    assert win._chart.candles[-1] == c.series.completed[-1]  # always ends at the shown candle
    assert win.decision.cget("text") == view.decision
    assert [(m.cget("text"), l.cget("text"), v.cget("text")) for m, l, v in win.seeing_rows] == rules
    win.zoom_in_button.invoke()
    assert win.map_visible == 90 and win.zoom_label.cget("text") == "90 candles"


def test_zoom_is_kept_for_the_next_candle_and_keeps_the_live_marker(root):
    win = CoachWindow(root, DesktopBridge())
    c, _ = _show(win, SCENARIOS[-2])
    win.zoom_map(1)  # 60
    win.handle("live", live_note(c, build_context(SCENARIOS[-1].series, SCENARIOS[-1].now),
                                 c.diagnostics.latest.closes_at))
    live = win._chart.levels
    win.zoom_map(1)  # 90 — the live line survives the rebuild
    assert win.map_visible == 90 and [lv for lv in win._chart.levels if lv.kind == "live"] == \
        [lv for lv in live if lv.kind == "live"]
    _show(win, SCENARIOS[-1])
    assert len(win._chart.candles) == min(90, len(SCENARIOS[-1].series.completed))


def test_the_simulator_ignores_zoom(root):
    win = CoachWindow(root, DesktopBridge())
    _show(win, SCENARIOS[-1])
    win.mode = "simulator"
    win.zoom_map(-1)
    assert win.map_visible == VISIBLE_CANDLES


def test_short_window_scrolls_while_the_question_bar_and_battle_stay_docked(root):
    root.deiconify()
    win = CoachWindow(root, DesktopBridge())
    _show(win, SCENARIOS[-1])
    root.geometry("1110x620")
    root.update()
    assert win.action.master is win.dock and win.battle_canvas.master is win.dock
    region = [int(float(x)) for x in str(win.body_canvas.cget("scrollregion")).split()]
    assert region[3] == win.body.winfo_reqheight() > win.body_canvas.winfo_height()
    top = root.winfo_rooty() + root.winfo_height()
    for widget in (win.action, win.battle_canvas):  # visible without scrolling
        assert widget.winfo_ismapped() and widget.winfo_rooty() + widget.winfo_height() <= top
    before = win.body_canvas.yview()[0]
    _wheel(win, win.decision, up=False)
    root.update()
    assert win.body_canvas.yview()[0] > before
    _wheel(win, win.map_canvas, up=True)  # over the map the wheel zooms, it does not scroll
    assert win.map_visible == 30
