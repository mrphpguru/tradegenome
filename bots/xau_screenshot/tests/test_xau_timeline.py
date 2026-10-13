"""Stage 3 — Today's Timeline (approved 2026-10-10). Offline synthetic history behind a fake read-only endpoint."""
import hashlib
import json
import time
from datetime import timedelta

import pytest

from bots.xau_screenshot.backtest.history import validate
from bots.xau_screenshot.backtest.replay import WINDOW, replay
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.inspector import EXACT, reconstruct, simulate_outcome
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.coach.timeline import build_timeline, day_start
from bots.xau_screenshot.coach.timeline_view import BANNER, TimelineWindow
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import BAR

from test_xau_candle_inspector import Endpoint, market
from test_xau_coach_auto import at
from test_xau_coach_desktop import ctx_at

# Recorded fixtures were BUY/SELL under the retired 1.00 room; see conftest.signal_rules.
pytestmark = pytest.mark.usefixtures("signal_rules")


@pytest.fixture(scope="module")
def world():
    endpoint, first = market(3, 2)
    now = first + BAR * 372 + timedelta(minutes=7)
    # The trading day starts at 05:30 IST: history begins 22 candles later so the day's first candles still lack a
    # full window behind them (288 candles before the day start, as with the former IST-midnight start).
    cut = (first + BAR * 22).timestamp() * 1000
    endpoint = Endpoint([r for r in endpoint.rows["15"] if r["time"] >= cut],
                        [r for r in endpoint.rows["1"] if r["time"] >= cut])
    return endpoint, now


def build(world, log=None, endpoint=None):
    ep, now = world
    return build_timeline(now=now, get=endpoint or ep, log_path=log or REPO_ROOT / "no" / "such.jsonl")


def test_rows_are_todays_completed_candles_in_order(world):
    endpoint, now = world
    tl = build(world)
    start = day_start(now)
    assert tl.day == start and [r.candle.opened_at for r in tl.rows] == sorted(r.candle.opened_at for r in tl.rows)
    assert tl.rows[0].candle.opened_at == start and tl.rows[-1].candle.closes_at <= now
    assert len(tl.rows) == int((now - start) / BAR)


def test_decisions_are_the_stage1_replay_and_the_backtest(world):
    endpoint, now = world
    tl = build(world)
    v, candles, _ = validate(endpoint.rows["15"], endpoint.rows["1"])
    exact = [r for r in tl.rows if r.decision.status == EXACT]
    room = exact[0].decision.ctx.rules.rules.min_room  # one rule set for the whole timeline
    assert all(r.decision.ctx.rules == exact[0].decision.ctx.rules for r in exact)
    points = {p.candle.opened_at: p.signal for p in replay(candles, v.valid, min_room=room)}
    assert exact and all(r.decision.signal is points[r.candle.opened_at] for r in exact)
    for r in exact:
        assert r.decision.ctx.evaluation == reconstruct(tl.history, r.candle).ctx.evaluation


def test_early_candles_without_a_full_window_are_unavailable_not_guessed(world):
    tl = build(world)
    missing = [r for r in tl.rows if r.decision.status != EXACT]
    assert missing  # the synthetic history starts too late for the first candles of the day
    for r in missing:
        assert r.signal == "n/a" and r.outcome is None and r.outcome_text == "unavailable"
        assert f"of the {WINDOW} candles" in r.why


def test_wait_rows_list_blocking_rules_and_signals_have_outcomes(world):
    tl = build(world)
    waits = [r for r in tl.rows if r.signal == "WAIT"]
    signals = [r for r in tl.rows if r.signal in ("BUY", "SELL")]
    assert waits and signals
    assert all(r.outcome is None and r.outcome_text == "no trade (WAIT)" and r.why.startswith("Rule ") for r in waits)
    assert all(r.why == "all six rules hold" and r.outcome is not None for r in signals)


def test_one_shared_minute_request_gives_the_same_outcomes(world):
    endpoint, now = world
    counted = Endpoint(endpoint.rows["15"], endpoint.rows["1"])
    tl = build(world, endpoint=counted)
    assert [c[0] for c in counted.calls] == ["15", "1"]  # one history request + one 1m request for the whole day
    for r in (r for r in tl.rows if r.outcome is not None):
        alone = simulate_outcome(tl.history, r.decision, get=endpoint)
        key = lambda o: (o.status, o.note) + ((o.exit_reason, o.final.realized, o.exit_at)  # noqa: E731
                                              if o.final else ())
        assert key(alone) == key(r.outcome)


def test_overlaps_follow_the_one_position_rule(world):
    tl = build(world)
    open_until, opened = None, None
    for r in tl.rows:
        if r.outcome is None:
            assert r.overlaps is None
            continue
        decided = r.candle.closes_at + timedelta(seconds=20)
        if open_until is not None and decided < open_until:
            assert r.overlaps == opened
            continue
        assert r.overlaps is None
        opened = r.outcome.entry_at
        open_until = r.outcome.exit_at if r.outcome.resolved else now_max()


def now_max():
    from datetime import datetime

    from bots.xau_screenshot.config import CHART_TZ

    return datetime.max.replace(tzinfo=CHART_TZ)


def test_answers_come_from_the_log_read_only(world, tmp_path):
    tl0 = build(world)
    target = next(r for r in tl0.rows if r.signal == "WAIT").candle
    log = tmp_path / "a.jsonl"
    log.write_text("junk\n" + json.dumps({"candle": target.opened_at.isoformat(), "decision": "WAIT",
                                         "answers": {"rule": 5}, "score": 100, "user_decision": "none"}) + "\n",
                   encoding="utf-8")
    before = log.read_bytes()
    tl = build(world, log)
    row = next(r for r in tl.rows if r.candle.opened_at == target.opened_at)
    assert row.answer.rule == 5 and row.answer_text == "Rule 5 ✓" and tl.answered == 1
    assert all(r.answer_text == "not answered" for r in tl.rows if r is not row)
    assert log.read_bytes() == before


def test_minute_request_failure_is_reported(world):
    endpoint, now = world

    class Half(Endpoint):
        def __call__(self, resolution, start, end):
            if resolution == "1":
                raise OSError("offline")
            return super().__call__(resolution, start, end)

    tl = build(world, endpoint=Half(endpoint.rows["15"], endpoint.rows["1"]))
    signals = [r for r in tl.rows if r.outcome is not None]
    assert signals and all(r.outcome.status == "unavailable" and "could not be fetched" in r.outcome.note
                           for r in signals)


# --- window -----------------------------------------------------------------------------------------------------------------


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


def test_window_rows_newest_first_and_summary(root, world):
    tl = build(world)
    win = TimelineWindow(root, builder=lambda: tl)
    win._deliver() if win.timeline is None else None
    for _ in range(200):
        root.update()
        if win.timeline is not None:
            break
        time.sleep(0.02)
    items = win.tree.get_children()
    assert len(items) == len(tl.rows) and items[0] == str(len(tl.rows) - 1)
    first = win.tree.item(items[0], "values")
    last = tl.rows[-1]
    assert first[1] == last.signal and first[0].startswith(f"{last.candle.closes_at:%H:%M}")
    assert win.summary.cget("text") == (f"{tl.day:%Y-%m-%d}: {len(tl.rows)} completed candles · {tl.count('BUY')} BUY · "
                                        f"{tl.count('SELL')} SELL · {tl.count('WAIT')} WAIT · {tl.answered} answered")
    assert "could not be reconstructed" in win.status.cget("text")
    assert BANNER.startswith("TODAY'S TIMELINE — historical replay")


def test_double_click_inspects_the_selected_candle(root, world):
    tl = build(world)
    seen = []
    win = TimelineWindow(root, on_inspect=seen.append, builder=lambda: tl)
    win.load(wait=True)
    assert win.inspect_button.cget("state") == "disabled"
    target = str(len(tl.rows) - 3)
    win.tree.selection_set(target)
    root.update()
    assert win.inspect_button.cget("state") == "normal"
    win.inspect_selected()
    assert seen == [tl.rows[int(target)].candle]


def test_builder_error_is_shown(root):
    def broken():
        raise OSError("network down")

    win = TimelineWindow(root, builder=broken)
    win.load(wait=True)
    assert win.status.cget("text") == "Could not build today's timeline: network down. Nothing was inferred."
    assert not win.tree.get_children()


def _coach_files():
    folder = REPO_ROOT / "storage" / "bot-coach"
    return {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(folder.glob("*")) if p.is_file()} \
        if folder.exists() else {}


def test_cockpit_today_button_reuses_the_day_history_and_changes_nothing_live(root, world):
    tl = build(world)
    coach = CoachWindow(root, DesktopBridge())
    ctx = ctx_at(at(18, 0, 20))
    coach.handle("candle", build_view(ctx, rule_question(ctx)))
    coach.handle("await_answer", None)
    root.update_idletasks()
    state = (coach.decision.cget("text"), coach.question.cget("text"), [b.cget("state") for b in coach.rule_buttons],
             root.winfo_reqheight())
    files = _coach_files()
    shown = []

    class Fake:
        def __init__(self, r):
            self.top = type("T", (), {"winfo_exists": lambda s: True})()

        def show_candle(self, candle, wait=False, history=None):
            shown.append((candle, history))

    coach.go_to = lambda opened_at, history=None, wait=False: shown.append((opened_at, history))
    coach.timeline_builder = lambda: tl
    assert coach.today_button.cget("text") == "Today"
    tw = coach.open_timeline()
    tw.load(wait=True)
    assert coach.open_timeline() is tw
    tw.tree.selection_set(str(len(tl.rows) - 2))
    tw.inspect_selected()
    assert shown == [(tl.rows[-2].candle.opened_at, tl.history)]  # shown in the cockpit, on the day's history
    root.update_idletasks()
    assert (coach.decision.cget("text"), coach.question.cget("text"), [b.cget("state") for b in coach.rule_buttons],
            root.winfo_reqheight()) == state
    assert state[-1] <= 900 and _coach_files() == files and coach.bridge._answers.empty()
