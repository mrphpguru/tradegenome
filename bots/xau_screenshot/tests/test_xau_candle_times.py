"""Completed-candle time display (bug fix 2026-10-10).

CoinDCX stamps each bar with its OPEN time; the engine and the log keep that. The coach names a completed candle by
its CLOSE time with the open–close span, and "next close" is the close of the following candle.
"""
import json
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.xau_screenshot.coach.auto import AutoOptions, run_auto
from bots.xau_screenshot.coach.coach import render_compact, render_senior
from bots.xau_screenshot.coach.context import build_context, completed_label, next_close
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import load_scenarios, rule_question
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle, parse_candles, split_forming
from bots.xau_screenshot.rules import expected_completed_candle_open

from test_xau_coach_auto import World, at, market_as_of


def ctx_at_time(now):
    r = market_as_of(now)
    return build_context(split_forming(parse_candles(r.payload), r.fetched_at), r.fetched_at)


def test_coindcx_time_is_the_open_time():
    """The bar stamped 18:00 is still forming at 18:00:20 — so `time` is when the bar opened."""
    r = market_as_of(at(18, 0, 20))
    series = split_forming(parse_candles(r.payload), r.fetched_at)
    assert series.forming.opened_at == at(18, 0) and series.completed[-1].opened_at == at(17, 45)
    assert series.completed[-1].closes_at == at(18, 0) == series.forming.opened_at


@pytest.mark.parametrize(
    ("now", "opened", "label", "following"),
    [
        (at(17, 59, 59), at(17, 30), "closed 17:45 (17:30–17:45)", at(18, 0)),
        (at(18, 0, 0), at(17, 45), "closed 18:00 (17:45–18:00)", at(18, 15)),
        (at(18, 0, 20), at(17, 45), "closed 18:00 (17:45–18:00)", at(18, 15)),
        (at(18, 14, 59), at(17, 45), "closed 18:00 (17:45–18:00)", at(18, 15)),
    ],
)
def test_candle_boundary_transitions(now, opened, label, following):
    ctx = ctx_at_time(now)
    latest = ctx.diagnostics.latest
    assert latest.opened_at == opened == expected_completed_candle_open(now)  # engine convention unchanged
    assert completed_label(latest) == label
    assert next_close(latest) == following
    assert latest.closes_at <= now < next_close(latest)  # the completed close has passed; the next one has not


def test_screenshot_case_0945_candle():
    """The reported screenshot: the 09:45 bar closed at 10:00, so the next close is 10:15 (not 10:00)."""
    c = Candle(datetime(2026, 10, 10, 9, 45, tzinfo=CHART_TZ), Decimal(1), Decimal(1), Decimal(1), Decimal(1))
    assert completed_label(c, with_date=True) == "closed 2026-10-10 10:00 (09:45–10:00)"
    assert f"{next_close(c):%H:%M}" == "10:15"


def test_midnight_rollover():
    c = Candle(datetime(2026, 10, 9, 23, 45, tzinfo=CHART_TZ), Decimal(1), Decimal(1), Decimal(1), Decimal(1))
    assert completed_label(c, with_date=True) == "closed 2026-10-10 00:00 (23:45–00:00)"
    assert next_close(c) == datetime(2026, 10, 10, 0, 15, tzinfo=CHART_TZ)


@pytest.mark.parametrize("sid", list(load_scenarios())[::10])
def test_next_close_is_always_the_following_candle(sid):
    s = load_scenarios()[sid]
    latest = s.series.completed[-1]
    assert latest.closes_at <= s.now < next_close(latest) == latest.closes_at + BAR


def test_desktop_header(root):
    ctx = ctx_at_time(at(18, 0, 20))
    view = build_view(ctx, rule_question(ctx))
    assert (view.candle, view.next_close) == ("closed 2026-10-08 18:00 (17:45–18:00)", "18:15")
    win = CoachWindow(root, DesktopBridge())
    win.handle("candle", view)
    assert win.header.cget("text") == "Completed candle closed 2026-10-08 18:00 (17:45–18:00)   ·   next close 18:15"


def test_console_labels():
    ctx = ctx_at_time(at(18, 0, 20))
    assert "Candle: closed 2026-10-08 18:00 (17:45–18:00), latest completed\n" in render_senior(ctx)
    assert "\nCandle: closed 18:00 (17:45–18:00)\n" in render_compact(ctx)


def test_log_keeps_the_engine_open_time(tmp_path):
    w = World(at(18, 0, 20), answers=["2"])
    run_auto(AutoOptions(once=True, state_path=tmp_path / "s.json", log_path=tmp_path / "a.jsonl"),
             w.fetch, w.sleep, w.clock, w.ask, w.say)
    row = json.loads((tmp_path / "a.jsonl").read_text(encoding="utf-8"))
    assert row["candle"] == at(17, 45).isoformat()  # unchanged: the log identifies a candle by its open time
    assert json.loads((tmp_path / "s.json").read_text(encoding="utf-8"))["last_candle"] == at(17, 45).isoformat()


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
