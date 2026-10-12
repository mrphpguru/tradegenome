"""History mode in the cockpit (2026-10-10): a past candle is shown in the cockpit itself, with ◀ Previous / Next ▶ /
● Live and Go to close time. Offline: synthetic history behind a fake read-only endpoint."""
import hashlib
import json
import time
from datetime import datetime, timedelta

import pytest

from bots.xau_screenshot.coach.context import completed_label
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view, live_note
from bots.xau_screenshot.coach.history_mode import HistorySession, parse_close
from bots.xau_screenshot.coach.inspector import fetch_history, reconstruct
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.config import CHART_TZ, REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR

from test_xau_candle_inspector import Endpoint, history_at, market
from test_xau_past_signals import chart_ctx

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")


@pytest.fixture(scope="module")
def world():
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)
    return endpoint, now, history_at(endpoint, now)


def session(world, log, counted=None):
    endpoint, now, _ = world
    ep = counted or endpoint
    return HistorySession(fetch=lambda t, bars: fetch_history(now=t, get=ep, bars=bars), clock=lambda: now, get=ep,
                          log_path=log)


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


def cockpit(root, world, tmp_path, log=None):
    endpoint, now, h = world
    win = CoachWindow(root, DesktopBridge())
    win.session = session(world, log or tmp_path / "none.jsonl")
    win._pop = lambda: win.__dict__.setdefault("pops", []).append(1)
    ctx = chart_ctx(h, now)
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    return win, ctx


def snapshot(win):
    c = win.map_canvas
    labels = [win.header, win.decision, win.state, win.watch, win.live_line, win.candle, win.senior, win.entry,
              win.journey_title, win.journey, win.changes]
    return ([w.cget("text") for w in labels] + [v.cget("text") for _, _, v in win.seeing_rows],
            [(c.type(i), tuple(c.coords(i)), c.gettags(i)) for i in c.find_all()])


# --- parsing and the session -------------------------------------------------------------------------------------------


def test_parse_close_formats_and_rounding():
    now = datetime(2026, 10, 10, 21, 50, tzinfo=CHART_TZ)
    assert parse_close("2026-10-09 10:30", now) == datetime(2026, 10, 9, 10, 30, tzinfo=CHART_TZ)
    assert parse_close("09-10-2026 10:37", now) == datetime(2026, 10, 9, 10, 30, tzinfo=CHART_TZ)  # rounded down
    assert parse_close("10:15", now) == datetime(2026, 10, 10, 10, 15, tzinfo=CHART_TZ)  # today
    with pytest.raises(ValueError, match="YYYY-MM-DD HH:MM"):
        parse_close("yesterday", now)


def test_session_fetches_once_while_stepping_and_matches_the_replay(world, tmp_path):
    endpoint, now, h = world
    counted = Endpoint(endpoint.rows["15"], endpoint.rows["1"])
    s = session(world, tmp_path / "x.jsonl", counted)
    target = h.completed[-30].opened_at
    for k in range(5):
        ins = s.inspect_at(target - BAR * k)
        assert ins.candle.opened_at == target - BAR * k
        expected = reconstruct(h, h.completed[-30 - k])
        assert ins.decision.ctx.evaluation == expected.ctx.evaluation
    assert [c[0] for c in counted.calls].count("15") == 1  # one read-only history request for all five steps
    assert s.history.fetched_at <= now  # never past now


def test_session_refetches_outside_the_range_and_reports_unavailable(world, tmp_path):
    endpoint, now, h = world
    s = session(world, tmp_path / "x.jsonl")
    early = h.completed[0].opened_at - BAR * 400  # before the synthetic market starts
    ins = s.inspect_at(early)
    assert ins.decision.status == "unavailable" and ins.decision.ctx is None


# --- the cockpit ---------------------------------------------------------------------------------------------------------


def test_go_to_shows_the_candle_in_the_cockpit(root, world, tmp_path):
    endpoint, now, h = world
    win, live_ctx = cockpit(root, world, tmp_path)
    question = (win.question.cget("text"), [b.cget("state") for b in win.rule_buttons])
    target = h.completed[-12]
    win.go_to(target.opened_at, wait=True)
    replay = reconstruct(h, target)
    view = build_view(replay.ctx, None)
    assert win.mode == "history" and win.nav_status.cget("text") == "HISTORY — not live"
    assert win.header.cget("text") == f"HISTORICAL · Candle {completed_label(target, with_date=True)} · replayed, not live"
    assert win.decision.cget("text") == replay.signal.value
    assert [v.cget("text") for _, _, v in win.seeing_rows] == [r.value for r in view.seeing]
    assert win._chart.candles[-1].opened_at == target.opened_at  # the map ends at that candle: no future candles
    labels = [win.map_canvas.itemcget(i, "text") for i in win.map_canvas.find_withtag("level_label")]
    assert any(t.startswith("NEXT OPEN ") for t in labels) and not any(t.startswith("LIVE ") for t in labels)
    assert win.map_canvas.find_withtag("inspect_highlight")
    assert win.live_line.cget("text").startswith("WHAT HAPPENED NEXT")
    assert win.live_now.cget("text").startswith("Your answer then:")
    assert (win.question.cget("text"), [b.cget("state") for b in win.rule_buttons]) == question  # the live question


def test_buttons_step_and_live_returns_exactly(root, world, tmp_path):
    endpoint, now, h = world
    win, live_ctx = cockpit(root, world, tmp_path)
    before = snapshot(win)
    assert win.prev_button.cget("state") == "normal" and win.next_button.cget("state") == "disabled"
    assert win.live_button.cget("state") == "disabled"
    real = win.go_to
    win.go_to = lambda opened_at, history=None, wait=False, from_play=False: real(opened_at, history, True, from_play)
    win.prev_button.invoke()
    latest = live_ctx.series.completed[-1].opened_at
    assert win.mode == "history" and win._hist.candle.opened_at == latest - BAR
    win.prev_button.invoke()
    assert win._hist.candle.opened_at == latest - BAR * 2
    win.next_button.invoke()
    assert win._hist.candle.opened_at == latest - BAR
    win.next_button.invoke()
    assert win._hist.candle.opened_at == latest  # the newest completed candle, replayed
    win.next_button.invoke()  # past the newest candle: back to live
    assert win.mode == "live" and snapshot(win) == before
    win.prev_button.invoke()
    win.live_button.invoke()
    assert win.mode == "live" and snapshot(win) == before and win.live_button.cget("state") == "disabled"


def test_go_to_entry_and_errors(root, world, tmp_path):
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    target = h.completed[-20]
    calls = []
    real = win.go_to
    win.go_to = lambda opened_at, history=None, wait=False, from_play=False: (calls.append(opened_at),
                                                                             real(opened_at, history, True))
    win._clear_goto_hint()
    win.goto_entry.insert(0, f"{target.closes_at:%Y-%m-%d %H:%M}")
    win._go_to_entry()
    assert calls == [target.opened_at] and win._hist.candle.opened_at == target.opened_at
    win.goto_entry.delete(0, "end")
    win.goto_entry.insert(0, "not a time")
    win._go_to_entry()
    assert win.nav_status.cget("text").startswith("Use YYYY-MM-DD HH:MM")
    real(h.completed[-1].opened_at + BAR * 4, None, True)
    assert win.nav_status.cget("text") == "that candle has not closed yet"


def test_arrow_keys_step(root, world, tmp_path):
    win, live_ctx = cockpit(root, world, tmp_path)
    real = win.go_to
    win.go_to = lambda opened_at, history=None, wait=False, from_play=False: real(opened_at, history, True, from_play)

    class Key:
        widget = win.header

    win._arrow(Key(), 1)
    assert win.mode == "live"  # right arrow does nothing while live
    win._arrow(Key(), -1)
    assert win.mode == "history" and win._hist.candle.opened_at == live_ctx.series.completed[-1].opened_at - BAR

    class InEntry:
        widget = win.goto_entry

    win._arrow(InEntry(), -1)  # typing in the go-to box: arrows move the cursor, not the candle
    assert win._hist.candle.opened_at == live_ctx.series.completed[-1].opened_at - BAR


def test_live_candle_and_live_check_while_browsing(root, world, tmp_path):
    endpoint, now, h = world
    win, live_ctx = cockpit(root, world, tmp_path)
    win.go_to(h.completed[-10].opened_at, wait=True)
    history_view = snapshot(win)
    note = live_note(live_ctx, live_ctx, now + timedelta(minutes=1))
    win.handle("live", note)  # the toast still appears; the history view is not overwritten
    assert win.mode == "history" and snapshot(win) == history_view and win._live_notes == [note]
    toasts = [w for w in root.winfo_children() if w.winfo_class() == "Toplevel"]
    assert toasts
    win.go_live()
    assert win.live_banner.cget("text").startswith("Senior:")  # the note is applied once live is shown again
    win.go_to(h.completed[-10].opened_at, wait=True)
    pops = len(win.pops)
    later = now + BAR
    ctx2 = chart_ctx(history_at(endpoint, later), later)
    win.handle("candle", build_view(ctx2, rule_question(ctx2)))  # a new live candle always comes back live
    assert win.mode == "live" and len(win.pops) == pops + 1 and win.header.cget("text").startswith("Completed candle")


def test_unavailable_candle_is_explicit(root, world, tmp_path):
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    win.go_to(h.completed[0].opened_at, wait=True)
    assert win.decision.cget("text") == "UNAVAILABLE" and win.state.cget("text").startswith("Not reconstructed:")
    assert win._chart is None and win.mode == "history"


def test_history_view_fits_900_and_changes_nothing_live(root, world, tmp_path):
    endpoint, now, h = world
    log = tmp_path / "a.jsonl"
    log.write_text(json.dumps({"candle": h.completed[-6].opened_at.isoformat(), "decision": "WAIT",
                               "answers": {"rule": 4}, "score": 0, "user_decision": "none"}) + "\n", encoding="utf-8")
    before = log.read_bytes()
    folder = REPO_ROOT / "storage" / "bot-coach"
    files = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    win, _ = cockpit(root, world, tmp_path, log)
    win.handle("await_answer", None)
    for k in range(2, 40, 3):
        win.go_to(h.completed[-k].opened_at, wait=True)
        root.update_idletasks()
        assert root.winfo_reqheight() <= 900, k
    win.go_to(h.completed[-6].opened_at, wait=True)
    assert win.live_now.cget("text").startswith("Your answer then: Rule 4 ✗")
    assert log.read_bytes() == before and win.bridge._answers.empty() and win.bridge._decisions.empty()
    after = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    assert after == files


def test_history_loads_off_the_ui_thread(root, world, tmp_path):
    import threading

    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    gate = threading.Event()
    slow = session(world, tmp_path / "x.jsonl")
    inner = slow.inspect_at

    def slow_inspect(opened_at, version=None):
        gate.wait(5)
        return inner(opened_at, version)

    slow.inspect_at = slow_inspect
    win.session = slow
    start = time.monotonic()
    win.go_to(h.completed[-8].opened_at)
    assert time.monotonic() - start < 0.5 and win.nav_status.cget("text") == "loading history…"
    gate.set()
    end = time.monotonic() + 10
    while time.monotonic() < end and win.mode != "history":
        root.update()
        time.sleep(0.02)
    assert win.mode == "history" and win._hist.candle.opened_at == h.completed[-8].opened_at


def test_detail_tabs_have_a_fixed_height_that_never_clips_the_journey(root):
    from bots.xau_screenshot.coach.context import build_context
    from bots.xau_screenshot.coach.desktop import TAB_HEIGHT
    from bots.xau_screenshot.coach.questions import load_scenarios

    win = CoachWindow(root, DesktopBridge())
    for s in list(load_scenarios().values())[::4]:
        c = build_context(s.series, s.now)
        win.handle("candle", build_view(c, rule_question(c)))
        root.update_idletasks()
        assert win.journey_title.winfo_reqheight() + win.journey.winfo_reqheight() + 2 <= TAB_HEIGHT
    assert all(int(f.cget("height")) == TAB_HEIGHT for f in win.tab_frames.values())


def test_battle_strip_says_next_open_in_history_mode(root, world, tmp_path):
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    live_texts = [win.battle_canvas.itemcget(i, "text") for i in win.battle_canvas.find_withtag("live_line")]
    win.go_to(h.completed[-9].opened_at, wait=True)
    texts = [win.battle_canvas.itemcget(i, "text") for i in win.battle_canvas.find_withtag("live_line")]
    assert texts and all(not t.startswith("LIVE ") for t in texts) and any(t.startswith("NEXT OPEN ") for t in texts)
    win.go_live()
    assert [win.battle_canvas.itemcget(i, "text") for i in win.battle_canvas.find_withtag("live_line")] == live_texts


# --- auto-play -------------------------------------------------------------------------------------------------------------


def playing_cockpit(root, world, tmp_path):
    win, live_ctx = cockpit(root, world, tmp_path)
    real = win.go_to
    win.go_to = lambda opened_at, history=None, wait=False, from_play=False: real(opened_at, history, True, from_play)
    win.play_interval_ms = 20
    return win, live_ctx


def run_for(root, seconds):
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        root.update()
        time.sleep(0.005)


def test_play_is_only_available_in_history_mode(root, world, tmp_path):
    win, _ = playing_cockpit(root, world, tmp_path)
    assert win.play_button.cget("state") == "disabled" and win.play_speed.get() == "2 s"
    win.start_play()
    assert not win.playing and win.nav_status.cget("text").startswith("go to a candle first")


def test_play_steps_forward_one_candle_at_a_time_until_stop(root, world, tmp_path):
    endpoint, now, h = world
    win, _ = playing_cockpit(root, world, tmp_path)
    start = h.completed[-20].opened_at
    win.go_to(start)
    seen = []
    render = win._render_history
    win._render_history = lambda ins: (seen.append(ins.candle.opened_at), render(ins))
    win.play_button.invoke()
    assert win.playing and win.play_button.cget("text") == "■ Stop" and win.nav_status.cget("text") == "PLAYING — not live"
    for _ in range(400):
        root.update()
        time.sleep(0.005)
        if len(seen) >= 3:
            break
    win.play_button.invoke()  # Stop
    assert not win.playing and win.play_button.cget("text") == "▶ Play"
    assert seen[:3] == [start + BAR * k for k in (1, 2, 3)]  # one candle per tick, in order, none skipped
    at_stop = win._hist.candle.opened_at
    run_for(root, 0.2)
    assert win._hist.candle.opened_at == at_stop and win.mode == "history"  # stopped means stopped


def test_play_reaches_the_newest_candle_and_returns_live(root, world, tmp_path):
    endpoint, now, h = world
    win, live_ctx = playing_cockpit(root, world, tmp_path)
    win.go_to(live_ctx.series.completed[-3].opened_at)
    win.start_play()
    for _ in range(600):
        root.update()
        time.sleep(0.005)
        if win.mode == "live":
            break
    assert win.mode == "live" and not win.playing and win.header.cget("text").startswith("Completed candle")


def test_manual_navigation_and_live_candles_stop_play(root, world, tmp_path):
    endpoint, now, h = world
    win, live_ctx = playing_cockpit(root, world, tmp_path)
    win.go_to(h.completed[-25].opened_at)
    win.start_play()
    win.manual_step(-1)
    assert not win.playing
    win.start_play()
    win.go_to(h.completed[-25].opened_at)  # a manual jump (map click, Go to, timeline)
    assert not win.playing
    win.start_play()
    later = now + BAR
    ctx2 = chart_ctx(history_at(endpoint, later), later)
    win.handle("candle", build_view(ctx2, rule_question(ctx2)))  # a new live candle
    assert not win.playing and win.mode == "live" and win._play_job is None


def test_play_stops_on_a_history_error(root, world, tmp_path):
    endpoint, now, h = world
    win, _ = playing_cockpit(root, world, tmp_path)
    win.go_to(h.completed[-25].opened_at)
    win.start_play()

    def broken(opened_at, version=None):
        raise OSError("network down")

    win.session.inspect_at = broken
    run_for(root, 0.3)
    assert not win.playing and win.nav_status.cget("text") == "history unavailable: network down"
