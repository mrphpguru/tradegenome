"""Candle Read: Rule 1 explained with the candle's own numbers and what confirms next. Display only. Regression case:
13 October 11:45-12:15 (two red candles read UNCLEAR, then BUYERS), on the last 2 days of a recorded fetch."""
import json
from datetime import datetime, timedelta
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import candle_read as CR
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.market_data.candles import CandleSeries, parse_candles
from bots.xau_screenshot.market_data.structure import market_control
from bots.xau_screenshot.models import MarketControl

PACKAGE = Path(CR.__file__).resolve().parents[1]
CASE = json.loads((PACKAGE / "fixtures" / "early_watch" / "candles_20261013_123945.json").read_text(encoding="utf-8"))
FETCHED = datetime.fromisoformat(CASE["fetched_at"])
CANDLES = [c for c in parse_candles(CASE["response"]) if c.closes_at <= FETCHED][-192:]  # 2 days


def upto(hhmm):
    return [c for c in CANDLES if f"{c.opened_at:%H:%M}" <= hhmm or c.opened_at.date() < FETCHED.date()]


def test_1200_red_candle_is_unclear_and_says_by_how_much():
    lines = CR.control_lines(upto("12:00")[-1], upto("12:00")[-2])
    assert lines[0] == "Who won 12:00? UNCLEAR — closed 4191.70 at 51% of its range 4190.01–4193.28 (middle third)"
    assert lines[1] == ("SELLERS needs: red ✓ · close ≤ 4191.10 ✗ (missed by 0.60) · below previous close 4193.14 ✓")
    assert lines[2] == "Sellers pushed to 4190.01, buyers took 1.69 back."


def test_1215_buyers_with_every_part_passing():
    lines = CR.control_lines(upto("12:15")[-1], upto("12:15")[-2])
    assert lines[0].startswith("Who won 12:15? BUYERS — closed 4198.07 at 100%")
    assert lines[1] == "BUYERS needs: green ✓ · close ≥ 4195.95 ✓ · above previous close 4191.70 ✓"


def test_recent_rows_show_the_last_four_candles():
    rows = CR.recent_rows(upto("12:15"))
    assert [r[:5] for r in rows[1:]] == ["11:30", "11:45", "12:00", "12:15"]
    assert [r.split()[3:5] for r in rows[1:]] == [["bottom", "SELLERS"], ["middle", "UNCLEAR"], ["middle", "UNCLEAR"],
                                                  ["top", "BUYERS"]]


def test_watch_next_counts_an_earlier_confirmation_on_the_other_side():
    low, high = CR.watch_next(upto("12:15"))
    assert low.startswith("12:00 low 4190.01 → swing low at 12:45 if the next candle's low stays above it.")
    assert low.endswith("Rule 4 = HH/HL (bullish).")
    assert high.startswith("12:15 high 4198.07 → swing high at 13:00 if the next 2 candles' highs stay below it.")
    assert "lows 4156.16 → 4190.01 higher low" in high and high.endswith("Rule 4 = mixed (no direction).")


def test_zones_match_rule_1_exactly_on_every_candle():
    for prev, c in zip(CANDLES, CANDLES[1:]):
        z = CR.zones(c)
        if z is None:
            continue
        buyers = c.close > c.open and c.close >= z.top and c.close > prev.close
        sellers = c.close < c.open and c.close <= z.bottom and c.close < prev.close
        expected = MarketControl.BUYERS if buyers else MarketControl.SELLERS if sellers else MarketControl.UNCLEAR
        assert market_control([prev, c]) is expected, c.opened_at


def test_reads_only_the_candles_given():
    assert CR.candle_read(upto("12:00")) == CR.candle_read(list(upto("12:00")))
    assert "12:15" not in "\n".join(CR.candle_read(upto("12:00")))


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


def test_cockpit_tab_shows_the_read_without_growing_the_window(root):
    win = CoachWindow(root, DesktopBridge())
    cs = upto("12:00")
    now = cs[-1].closes_at + timedelta(seconds=20)
    ctx = build_context(CandleSeries(cs, None), now)
    view = build_view(ctx, rule_question(ctx))
    win.handle("candle", view)
    root.update_idletasks()
    height = root.winfo_reqheight()
    text = win.candle_read.get("1.0", "end")
    assert "close ≤ 4191.10 ✗ (missed by 0.60)" in text and "WHAT TO WATCH NEXT" in text
    assert "CANDLE READ" in win.copy_text()
    cs = upto("12:15")
    ctx = build_context(CandleSeries(cs, None), cs[-1].closes_at + timedelta(seconds=20))
    win.handle("candle", build_view(ctx, rule_question(ctx)))
    root.update_idletasks()
    assert "Who won 12:15? BUYERS" in win.candle_read.get("1.0", "end")
    assert root.winfo_reqheight() == height
