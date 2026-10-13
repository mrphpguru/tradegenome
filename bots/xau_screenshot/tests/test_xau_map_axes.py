"""Market Map price / time grid and hover crosshair: display only, on the same scale as the candles. Last 2 days of
the 13 October 12:39 fetch."""
import json
from datetime import datetime, timedelta
from decimal import Decimal as D
from pathlib import Path

import pytest

from bots.xau_screenshot.coach import market_map as M
from bots.xau_screenshot.coach.context import build_context
from bots.xau_screenshot.coach.desktop import MAP_HEIGHT, MAP_WIDTH, CoachWindow, DesktopBridge, build_view
from bots.xau_screenshot.coach.questions import rule_question
from bots.xau_screenshot.market_data.candles import CandleSeries, parse_candles

PACKAGE = Path(M.__file__).resolve().parents[1]
CASE = json.loads((PACKAGE / "fixtures" / "early_watch" / "candles_20261013_123945.json").read_text(encoding="utf-8"))
FETCHED = datetime.fromisoformat(CASE["fetched_at"])
CANDLES = [c for c in parse_candles(CASE["response"]) if c.closes_at <= FETCHED][-192:]


def ctx():
    return build_context(CandleSeries(CANDLES, None), CANDLES[-1].closes_at + timedelta(seconds=20))


def test_price_ticks_are_round_inside_the_range_and_spaced():
    chart = M.build_market_map(ctx())
    lo, hi = M.price_range(chart)
    frame = M.Frame(MAP_WIDTH, MAP_HEIGHT)
    ticks = M.price_ticks(lo, hi, frame)
    assert ticks == [D(4160) + D(10) * k for k in range(6)]  # 4160 ... 4210
    ys = [M.price_to_y(t, lo, hi, frame) for t in ticks]
    assert min(a - b for a, b in zip(ys, ys[1:])) >= M.MIN_PRICE_GAP


def test_time_ticks_are_round_times_and_the_new_day_shows_its_date():
    wide = M.build_market_map(ctx(), 120)
    f = M.Frame(MAP_WIDTH, MAP_HEIGHT)
    slot = (f.plot_right - f.left) / (len(wide.candles) + 1)
    labels = [label for _, label in M.time_ticks(wide.candles, slot)]
    assert labels[-1] == "12:00" and all(len(lab) == 5 for lab in labels)
    assert [wide.candles[i].opened_at.strftime("%H:%M") for i in M.day_starts(wide.candles)] == ["05:30"]
    narrow = M.build_market_map(ctx(), 40)
    slot = (f.plot_right - f.left) / (len(narrow.candles) + 1)
    assert [label for _, label in M.time_ticks(narrow.candles, slot)] == ["04:00", "06:00", "08:00", "10:00", "12:00"]


def test_price_at_y_inverts_the_candle_scale():
    chart = M.build_market_map(ctx())
    lo, hi = M.price_range(chart)
    frame = M.Frame(MAP_WIDTH, MAP_HEIGHT)
    y = M.price_to_y(D("4198.07"), lo, hi, frame)
    assert abs(M.price_at_y(chart, MAP_WIDTH, MAP_HEIGHT, y) - D("4198.07")) <= D("0.01")
    assert M.price_at_y(chart, MAP_WIDTH, MAP_HEIGHT, frame.plot_bottom + 5) is None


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


def test_hover_shows_price_and_the_candle_then_clears(root, isolated_rulebook):
    win = CoachWindow(root, DesktopBridge())
    c = ctx()
    win.handle("candle", build_view(c, rule_question(c)))
    root.update_idletasks()
    canvas = win.map_canvas
    assert canvas.find_withtag("price_tick") and canvas.find_withtag("time_tick")
    chart = win._chart
    x, _, _, _, _ = M.candle_anchor(chart, MAP_WIDTH, MAP_HEIGHT, len(chart.candles) - 1)
    win._on_map_hover(type("E", (), {"x": x, "y": 200})())
    price = canvas.itemcget(canvas.find_withtag("hover_price")[0], "text")
    assert D(price) == M.price_at_y(chart, MAP_WIDTH, MAP_HEIGHT, 200)
    assert canvas.itemcget(canvas.find_withtag("hover_candle")[0], "text") == (
        "13 Oct 12:15–12:30 · Asia (Tokyo) · London Open Kill Zone\nO 4191.70  H 4198.07  L 4191.70  C 4198.07")
    assert canvas.find_withtag("kill_zone") and canvas.find_withtag("session_bar") and canvas.find_withtag("day_start")
    win._on_map_hover(type("E", (), {"x": x, "y": MAP_HEIGHT - 2})())
    assert not canvas.find_withtag("hover")
