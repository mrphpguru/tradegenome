"""Simulator mode in the cockpit (Checkpoint B): the panel only displays the pure engine's snapshots."""
import hashlib
import threading
import time
from datetime import timedelta
from decimal import Decimal

D = Decimal

import pytest

from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, MANUAL, STRUCTURAL, TRAIL, WIDER, simulate
from bots.xau_screenshot.coach import simulator
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.coach.simulator import SimulationData, SimulationRun, run_simulation
from bots.xau_screenshot.coach.simulator_view import STATUS_TEXT, entry_unrealized, q, usdt_note
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.models import Signal

from test_xau_candle_inspector import first_with
from test_xau_history_mode import cockpit, world  # noqa: F401 — the synthetic cockpit fixtures
from test_xau_ladder import ENTRY_AT, S, SIGNAL, market, px


def crafted_run(side="BUY", rows=None, gap=False, structural=None):
    """A run that books +5, TP1, reaches TP2 (Trail continues), from the ladder test market."""
    rows = rows or ([(0, 0, -3.5, -3.5)] + [(-3.5, 6, -3.5, 5.6)] + [(5.6, 6, 5.6, 6)] * 13  # E2 fills, +5
                    + [(6, 11, 6, 10.6)] + [(10.6, 11, 10.6, 11)] * 14  # TP1
                    + [(11, 16, 11, 15.6)] + [(15.6, 16, 15.6, 16)] * 14  # TP2
                    + [(16, 17, 15, 16)] * 15 + [(16, 16, 9, 9)] * 15)  # trail: close across EMA in candle 5
    candles, minutes = market(side, rows)
    if gap:
        for m in range(15):
            minutes.pop(ENTRY_AT + BAR * 2 + timedelta(minutes=m), None)
    emas = {c.opened_at: px(side, e) for c, e in zip(candles, [0, 4, 8, 12, 12, 10])}
    signal = Candle(SIGNAL, S, S, S, S)
    context = [Candle(SIGNAL - BAR * k, S, S + 1, S - 1, S) for k in range(5, 0, -1)] + [signal]
    data = SimulationData(side, signal, ENTRY_AT, S, structural, candles, minutes, emas, context, ENTRY_AT,
                          ENTRY_AT, "test", ["15-minute history: test", "One-minute data: test"])
    runs = {m: simulate(side, SIGNAL, S, S, structural, candles, minutes, data.ema_at, m) for m in (CLOSE_ALL, TRAIL)}
    return SimulationRun(data, runs)


def start(root, world, tmp_path, run):  # noqa: F811
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    buy, _ = first_with(h, Signal.BUY)
    win.go_to(buy.opened_at, wait=True)
    win.simulator_runner = lambda signal_open, version=None: run
    panel = win.enter_simulator(wait=True)
    return win, panel, buy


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


def shown(panel):
    cells = [[c.cget("text") for c in row] for row in panel.entry_cells]
    log = panel.log.get("1.0", "end-1c")
    chart = [(panel.chart.type(i), tuple(panel.chart.coords(i))) for i in panel.chart.find_all()]
    return cells, panel.progress.cget("text"), panel.block.cget("text"), panel.pnl.cget("text"), log, chart


# --- entering and leaving -------------------------------------------------------------------------------------------------


def test_simulate_button_only_for_historical_buy_and_sell(root, world, tmp_path):  # noqa: F811
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    assert not win.sim_button.winfo_manager()  # live
    buy, _ = first_with(h, Signal.BUY)
    wait, _ = first_with(h, Signal.WAIT)
    win.go_to(buy.opened_at, wait=True)
    assert win.sim_button.winfo_manager() and win.sim_button.cget("text") == "Simulate trade ▸"
    win.go_to(wait.opened_at, wait=True)
    assert not win.sim_button.winfo_manager() and win.enter_simulator() is None and win.mode == "history"


def test_enter_shows_the_panel_and_keeps_the_live_question(root, world, tmp_path):  # noqa: F811
    run = crafted_run()
    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    win.handle("await_answer", None)
    question = (win.question.cget("text"), [b.cget("state") for b in win.rule_buttons])
    buy, _ = first_with(h, Signal.BUY)
    win.go_to(buy.opened_at, wait=True)
    win.simulator_runner = lambda signal_open, version=None: run
    panel = win.enter_simulator(wait=True)
    assert win.mode == "simulator" and panel.frame.winfo_manager() and not win.active.winfo_manager()
    assert (win.question.cget("text"), [b.cget("state") for b in win.rule_buttons]) == question
    assert panel.current().index == 0 and [c.cget("text") for c in (r[3] for r in panel.entry_cells)] == ["pending"] * 3
    root.update_idletasks()
    assert root.winfo_reqheight() <= 900


def test_back_returns_to_the_history_candle(root, world, tmp_path):  # noqa: F811
    win, panel, buy = start(root, world, tmp_path, crafted_run())
    panel.exit()
    assert win.mode == "history" and win._hist.candle.opened_at == buy.opened_at
    assert win.active.winfo_manager() and not panel.frame.winfo_manager()
    assert win.header.cget("text").startswith("HISTORICAL")


def test_a_live_candle_leaves_the_simulator(root, world, tmp_path):  # noqa: F811
    from test_xau_candle_inspector import history_at
    from test_xau_past_signals import chart_ctx

    endpoint, now, h = world
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    panel.start_play()
    later = now + BAR
    ctx2 = chart_ctx(history_at(endpoint, later), later)
    win.handle("candle", build_view(ctx2, rule_question(ctx2)))
    assert win.mode == "live" and not panel.frame.winfo_manager() and win.active.winfo_manager()
    assert not panel.playing and win.header.cget("text").startswith("Completed candle")


# --- the replay ------------------------------------------------------------------------------------------------------------


def test_previous_next_reset_are_deterministic(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    states = []
    for k in range(len(panel.snapshots())):
        panel.reset()
        for _ in range(k):
            panel.next_button.invoke()
        states.append(shown(panel))
    panel.reset()
    for _ in range(len(states) - 1):
        panel.move(1, manual=True)
    for k in range(len(states) - 1, -1, -1):
        assert shown(panel) == states[k]  # the same state whichever way the trader arrived
        panel.prev_button.invoke()


def test_the_panel_shows_exactly_the_snapshot(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    for _ in range(3):
        panel.move(1)
        snap = panel.current()
        for row, e in zip(panel.entry_cells, snap.entries):
            assert row[1].cget("text") == q(e.price) and row[3].cget("text").startswith(e.status)
        assert sum(entry_unrealized(snap, e) for e in snap.entries) == snap.unrealized  # the engine's own total
        assert f"Realized {q(snap.realized, '0.0001')}" in panel.pnl.cget("text")
        assert f"combined gross {q(snap.combined, '0.0001')} point-lots" in panel.pnl.cget("text")
        assert f"Active stop {q(snap.active_stop)}" in panel.block.cget("text")
        assert panel.progress.cget("text").startswith(f"Step {snap.index} of ")


def test_chart_never_shows_a_later_candle(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    for _ in range(len(panel.snapshots())):
        snap = panel.current()
        assert max(c.opened_at for c in panel.chart_candles(snap)) <= max(snap.candle_open, SIGNAL)
        panel.move(1)


def test_tp2_choice_and_play_pauses_at_tp2(root, world, tmp_path):  # noqa: F811
    run = crafted_run()
    win, panel, _ = start(root, world, tmp_path, run)
    a, b = run.snapshots(CLOSE_ALL), run.snapshots(TRAIL)
    tp2 = next(i for i, s in enumerate(b) if s.milestones[2].done)
    assert a[:tp2] == b[:tp2] and a[tp2].status == "closed" and b[tp2].trailing
    panel.speed.set("1 s")
    import bots.xau_screenshot.coach.simulator_view as view

    view.SPEEDS["1 s"] = 10
    try:
        panel.start_play()
        end = time.monotonic() + 5
        while time.monotonic() < end and panel.playing:
            root.update()
            time.sleep(0.005)
    finally:
        view.SPEEDS["1 s"] = 1000
    assert not panel.playing and panel.index == tp2 and "choose Close All or Trail" in panel.notice.cget("text")
    panel.mode_buttons[TRAIL].invoke()
    assert panel.current().trailing and "Trail active" in panel.notice.cget("text")
    panel.move(10, manual=True)
    last = panel.current()
    assert last.closed_by.startswith("Trail exit") and "not a stop price" in panel.log.get("1.0", "end")
    panel.mode_buttons[CLOSE_ALL].invoke()
    assert panel.current().closed_by == "TP2 +15.00 reached — Close All"


def test_incomplete_and_still_open_are_labelled(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run(gap=True))
    panel.move(99, manual=True)
    assert STATUS_TEXT["incomplete"] in panel.progress.cget("text")
    assert "Unverified one-minute data" in panel.log.get("1.0", "end")
    run = crafted_run(rows=[(0, 1, -1, 0)] * 30)
    win, panel, _ = start(root, world, tmp_path, run)
    panel.move(99, manual=True)
    assert STATUS_TEXT["limit"] in panel.progress.cget("text") and "still open" in panel.log.get("1.0", "end")


def test_ambiguity_is_marked_in_the_log(root, world, tmp_path):  # noqa: F811
    run = crafted_run(rows=[(0, 6, -10.5, 0)])
    win, panel, _ = start(root, world, tmp_path, run)
    panel.move(1, manual=True)
    ranges = panel.log.tag_ranges("ambiguous")
    assert ranges and "stop assumed first" in panel.log.get(ranges[0], ranges[1])
    assert "ambiguous 1-minute candles so far: 1" in panel.quality.cget("text")


def test_usdt_is_labelled_as_an_unverified_illustration(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    text = panel.usdt.cget("text")
    note = usdt_note(panel.run.rules)
    assert "(illustrative)" in text and note in text and "unverified convention" in note and "not reconciled" in note
    assert "point-lots (price points × lots)" in panel.pnl.cget("text")


# --- loading -------------------------------------------------------------------------------------------------------------


def test_loading_runs_off_the_ui_thread_and_errors_are_shown(root, world, tmp_path):  # noqa: F811
    gate = threading.Event()
    run = crafted_run()

    def slow(signal_open, version=None):
        gate.wait(5)
        return run

    endpoint, now, h = world
    win, _ = cockpit(root, world, tmp_path)
    buy, _ = first_with(h, Signal.BUY)
    win.go_to(buy.opened_at, wait=True)
    win.simulator_runner = slow
    t0 = time.monotonic()
    panel = win.enter_simulator()
    assert time.monotonic() - t0 < 0.5 and panel.title.cget("text").startswith("Loading")
    gate.set()
    end = time.monotonic() + 5
    while time.monotonic() < end and panel.run is None:
        root.update()
        time.sleep(0.01)
    assert panel.run is run

    def broken(signal_open, version=None):
        raise simulator.LoaderError("One-minute history could not be fetched (HTTP Error 429).")

    panel.runner = broken
    panel.start(buy.opened_at, wait=True)
    assert panel.title.cget("text") == "Simulation unavailable: One-minute history could not be fetched (HTTP Error 429)."


def test_end_to_end_with_the_loader_and_live_isolation(root, world, tmp_path):  # noqa: F811
    endpoint, now, h = world
    simulator.clear_caches()
    folder = REPO_ROOT / "storage" / "bot-coach"
    files = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    win, _ = cockpit(root, world, tmp_path)
    buy, _ = first_with(h, Signal.BUY)
    win.go_to(buy.opened_at, wait=True)
    win.simulator_runner = lambda signal_open, version=None: run_simulation(signal_open, get=endpoint, now=now,
                                                                            cache_dir=tmp_path, version=version)
    panel = win.enter_simulator(wait=True)
    snaps = panel.snapshots()
    assert snaps and snaps[0].side == "BUY" and panel.run.data.entry_price == snaps[0].entries[0].price
    for _ in range(len(snaps)):
        panel.move(1)
        root.update_idletasks()
        assert root.winfo_reqheight() <= 900
    assert win.bridge._answers.empty() and win.bridge._decisions.empty()
    after = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in folder.glob("*") if p.is_file()} \
        if folder.exists() else {}
    assert after == files
    simulator.clear_caches()


# --- the stop policy ---------------------------------------------------------------------------------------------------


def chart_items(panel, tag):
    return [panel.chart.coords(i) for i in panel.chart.find_withtag(tag)]


def test_fixed_stop_is_the_default_and_shown_before_the_replay(root, world, tmp_path):  # noqa: F811
    run = crafted_run(structural=S - D("2.12"))  # ref2.png: the structural stop 2.12 below E1
    win, panel, _ = start(root, world, tmp_path, run)
    assert panel.policy.get() == FIXED and panel.current().index == 0
    block = panel.block.cget("text")
    assert block.startswith(f"Initial stop {q(S - 10)} · Fixed 10.00 policy · 10.00 from E1 · at the stop -3.00 "
                            "(E1 only) / -6.30 (all active entries)")
    assert f"structural {q(S - D('2.12'))} (valid)" in block
    assert [r[3].cget("text") for r in panel.entry_cells] == ["pending"] * 3
    assert "Fixed 10.00 policy" in panel.log.get("1.0", "end")


def test_switching_policy_changes_the_stop_and_returns_to_step_0(root, world, tmp_path):  # noqa: F811
    run = crafted_run(structural=S - D("4.00"))
    win, panel, _ = start(root, world, tmp_path, run)
    panel.move(2, manual=True)
    panel.policy_buttons[STRUCTURAL].invoke()
    snap = panel.current()
    assert panel.index == 0 and snap.active_stop == S - 4 and snap.stop_plan.policy == STRUCTURAL
    assert [r[3].cget("text") for r in panel.entry_cells][2].startswith("cancelled (at or beyond the initial stop)")
    panel.policy_buttons[WIDER].invoke()
    assert panel.current().active_stop == S - 10 and "(chose fixed)" in panel.block.cget("text")
    assert "can increase the stop distance" in panel.block.cget("text")
    panel.policy_buttons[FIXED].invoke()
    assert panel.current() is run.snapshots(CLOSE_ALL)[0]  # the precomputed default run


def test_structural_policy_without_a_structural_stop_is_refused_not_replaced(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run(structural=None))
    for policy in (STRUCTURAL, WIDER):
        panel.policy.set(policy)
        panel.policy_changed()  # called directly: a Tk button callback would swallow an exception
        assert panel.snapshots() == [] and panel.progress.cget("text").startswith("No replay")
        assert "does not fall back" in panel.notice.cget("text") and "none is substituted" in panel.block.cget("text")
        assert panel.next_button.cget("state") == "disabled" and not chart_items(panel, "level_label")[1:]
        assert chart_items(panel, "candle")  # the signal candle and its context are still drawn


def test_manual_stop_is_validated(root, world, tmp_path):  # noqa: F811
    win, panel, _ = start(root, world, tmp_path, crafted_run())
    for text, why in (("abc", "is not a price"), (str(S + 1), "not protective"), ("", "enter a stop price")):
        panel.manual_entry.delete(0, "end")
        panel.manual_entry.insert(0, text)
        panel.apply_manual()
        assert panel.policy.get() == MANUAL and why in panel.notice.cget("text") and panel.snapshots() == []
    panel.manual_entry.delete(0, "end")
    panel.manual_entry.insert(0, str(S - D("7.50")))
    panel.apply_manual()
    snap = panel.current()
    assert snap.active_stop == S - D("7.50") and panel.block.cget("text").startswith(
        f"Initial stop {q(S - D('7.50'))} · Manual policy · 7.50 from E1")


# --- the chart ------------------------------------------------------------------------------------------------------------


def test_chart_shows_ema_swings_and_the_current_step_from_known_candles_only(root, world, tmp_path):  # noqa: F811
    run = crafted_run(structural=S - 2)
    win, panel, _ = start(root, world, tmp_path, run)
    assert chart_items(panel, "signal_candle") and not chart_items(panel, "current_candle")
    labels = [panel.chart.itemcget(i, "text") for i in panel.chart.find_withtag("level_label")]
    assert any(t.startswith("structural (signal)") for t in labels)
    assert any(t.startswith("+5.00 (plan)") for t in labels) and any("initial stop" in t for t in labels)
    for _ in range(len(panel.snapshots()) - 1):
        panel.move(1, manual=True)
        snap = panel.current()
        known = panel.chart_candles(snap)
        ema = chart_items(panel, "ema")
        n = sum(run.data.emas.get(c.opened_at) is not None for c in known[-60:])  # EMA of drawn candles only
        assert (len(ema[0]) == 2 * n) if n >= 2 else not ema
        (cur,) = chart_items(panel, "current_candle")
        right_edge = cur[2]
        assert all(pt[0] <= right_edge for pt in chart_items(panel, "candle"))  # nothing after the step
        assert all(max(pt[0::2]) <= right_edge for pt in chart_items(panel, "swing_marker"))
    assert "later candles hidden" in panel.chart.itemcget(panel.chart.find_withtag("legend")[0], "text")
