from datetime import datetime

import pytest

from bots.xau_screenshot import harness
from bots.xau_screenshot.config import CHART_TZ, MARKET_FIXTURE_DIR
from bots.xau_screenshot.market_data.candles import CandleSeries, parse_candles, split_forming
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics, format_diagnostics
from bots.xau_screenshot.models import Direction, RoomStatus, Signal, StructureState, TransitionDirection
from bots.xau_screenshot.rules import evaluate

from market_helpers import D, T0, series_with_forming, trend_bars

FIXTURE_1802 = MARKET_FIXTURE_DIR / "candles_20261008_180217.json"


def _replay(path, now: datetime | None = None):
    response = CandleResponse.from_file(path)
    now = now or response.fetched_at
    candles = [c for c in parse_candles(response.payload) if c.opened_at <= now]
    return build_diagnostics(split_forming(candles, now), now)


def _swings(details):
    return [(f"{s.candle.opened_at:%H:%M}", s.price) for s in details]


def test_1750_widening_range_is_transition_without_direction():
    """The 2026-10-08 17:50 state reviewed by hand: HH + LL, close inside both break levels."""
    d = _replay(FIXTURE_1802, datetime(2026, 10, 8, 17, 50, tzinfo=CHART_TZ))
    assert f"{d.latest.opened_at:%H:%M}" == "17:30"
    assert d.latest.close == D("4129.53")
    assert d.previous.close == D("4129.39")
    assert _swings(d.last_highs) == [("15:30", D("4130.81")), ("17:00", D("4134.63"))]
    assert _swings(d.last_lows) == [("13:15", D("4123.18")), ("16:00", D("4114.64"))]
    assert [f"{s.candle.opened_at:%H:%M}" for s in d.used_swings] == ["13:15", "15:30", "16:00", "17:00"]
    assert d.high_comparison == "HIGHER_HIGH"
    assert d.low_comparison == "LOWER_LOW"
    assert d.evaluation.structure is StructureState.TRANSITION
    assert d.evaluation.transition_direction is TransitionDirection.UNCLEAR
    assert (d.bullish_break_level, d.broke_above) == (D("4134.63"), False)
    assert (d.bearish_break_level, d.broke_below) == (D("4114.64"), False)
    assert d.snapshot.facts.levels.nearest_support == 4123.18
    assert d.snapshot.facts.levels.nearest_resistance == 4130.81
    assert d.room_direction is None
    assert d.room_distance is None
    assert d.evaluation.room is RoomStatus.UNCLEAR
    assert d.sl_candidate is None
    assert d.evaluation.signal is Signal.WAIT


def test_1802_bullish_transition_break():
    d = _replay(FIXTURE_1802)
    assert d.evaluation.transition_direction is TransitionDirection.BULLISH
    assert d.broke_above is True
    assert d.room_direction is Direction.BULLISH
    assert d.room_direction_source == "market control (BUYERS)"
    assert (d.room_level, d.room_close) == (D("4137.75"), D("4136.23"))
    assert d.room_distance == D("1.52")
    assert d.evaluation.room_points == D("1.52")  # price points (the old setting called this "152 pips")
    assert d.evaluation.room is RoomStatus.NO  # below the rulebook's 10.00
    assert d.sl_candidate == d.evaluation.structural_sl == D("4114.64")


def test_swing_neighbours_are_the_two_bars_each_side():
    d = _replay(FIXTURE_1802)
    high = d.last_highs[-1]
    assert [f"{c.opened_at:%H:%M}" for c in high.before] == ["16:30", "16:45"]
    assert [f"{c.opened_at:%H:%M}" for c in high.after] == ["17:15", "17:30"]
    assert all(high.price > c.high for c in high.before + high.after)


def test_room_direction_falls_back_to_structure_when_control_unclear():
    completed = trend_bars(81)
    last = completed[-1]
    flat = completed[:-1] + [type(last)(last.opened_at, last.open, last.close + D("5"), last.low, last.close)]
    series, now = series_with_forming(flat, "1")
    d = build_diagnostics(series, now)
    assert d.snapshot.facts.market_control.value == "UNCLEAR"
    assert d.room_direction is Direction.BULLISH
    assert d.room_direction_source == "structure (HH_HL)"


@pytest.mark.parametrize("path", sorted(MARKET_FIXTURE_DIR.glob("candles_*.json")), ids=lambda p: p.stem)
def test_diagnostics_never_disagree_with_the_engine(path):
    response = CandleResponse.from_file(path)
    series = split_forming(parse_candles(response.payload), response.fetched_at)
    d = build_diagnostics(series, response.fetched_at)
    assert d.evaluation == evaluate(d.snapshot.facts, expected_candle=d.snapshot.expected_candle)
    if d.evaluation.room_points is not None:
        assert d.room_distance == d.evaluation.room_points


def test_synthetic_trend_diagnostics():
    series, now = series_with_forming(trend_bars(81), "1")
    d = build_diagnostics(series, now)
    assert (d.high_comparison, d.low_comparison) == ("HIGHER_HIGH", "HIGHER_LOW")
    assert d.room_distance == D("2.3")
    assert d.sl_candidate == D("4035.7")


def test_diagnostics_with_no_data_do_not_crash():
    d = build_diagnostics(CandleSeries([], None), T0)
    assert d.latest is None and d.room_direction is None
    assert "1. Latest completed candle:  n/a" in format_diagnostics(d)


def test_format_lists_all_seventeen_items():
    text = format_diagnostics(_replay(FIXTURE_1802))
    for n in range(1, 18):
        assert f"\n{n}. " in text
    assert (
        "16. Room:                    NO\n"
        "    Room reason:             OPPOSING_LEVEL\n"
        "    Room points:             1.52  (resistance 4137.75 - close 4136.23 = 1.52)\n"
        "    Resistance:              4137.75\n"
    ) in text


def test_verbose_keeps_normal_output_unchanged(capsys):
    assert harness.main(["--candles-file", str(FIXTURE_1802)]) == 0
    plain = capsys.readouterr()
    assert harness.main(["--candles-file", str(FIXTURE_1802), "--verbose"]) == 0
    verbose = capsys.readouterr()
    assert verbose.out == plain.out
    assert len(verbose.out.strip().splitlines()) == 7
    assert "--- diagnostics ---" in verbose.err
    assert "--- diagnostics ---" not in plain.err
