from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.xau_screenshot import harness
from bots.xau_screenshot.config import CHART_TZ, MARKET_FIXTURE_DIR
from bots.xau_screenshot.market_data.candles import (
    BAR,
    Candle,
    CandleSeries,
    ema,
    ema_with_live,
    parse_candles,
    split_forming,
)
from bots.xau_screenshot.market_data.coindcx_client import CandleResponse, MarketDataError
from bots.xau_screenshot.market_data.facts_builder import build_facts
from bots.xau_screenshot.market_data.structure import (
    Swing,
    market_control,
    market_structure,
    support_resistance,
    swing_highs,
    swing_lows,
)
from bots.xau_screenshot.models import (
    EmaPosition,
    MarketControl,
    RoomStatus,
    Signal,
    StructureState,
    TransitionDirection,
)
from bots.xau_screenshot.rules import evaluate

from market_helpers import D, T0, bar, series_with_forming, trend_bars

# --- Parsing and forming-candle removal ---------------------------------------


def _payload(rows):
    return {"s": "ok", "data": rows}


def _row(epoch_s: int, o, h, l, c):
    return {"open": o, "high": h, "low": l, "close": c, "volume": 1, "time": epoch_s * 1000}


def test_parse_sorts_and_deduplicates():
    t = int(T0.timestamp())
    candles = parse_candles(
        _payload([_row(t + 900, 2, 3, 1, 2.5), _row(t, 1, 2, 0.5, 1.5), _row(t + 900, 2, 3, 1, 2.6)])
    )
    assert [c.opened_at for c in candles] == [T0, T0 + BAR]
    assert candles[1].close == D("2.6")
    assert candles[0].opened_at.utcoffset() == timedelta(hours=5, minutes=30)


@pytest.mark.parametrize(
    "payload",
    [
        {"s": "error", "data": []},
        {"s": "ok"},
        _payload([{"open": 1}]),
        _payload([_row(0, 5, 4, 1, 2)]),
    ],
)
def test_parse_rejects_bad_payloads(payload):
    with pytest.raises(MarketDataError):
        parse_candles(payload)


def test_forming_candle_is_removed():
    bars = [bar(0, 1, 2, 0.5, 1.5), bar(1, 1.5, 2, 1, 1.8), bar(2, 1.8, 2.2, 1.7, 2.0)]
    series = split_forming(bars, T0 + 2 * BAR + timedelta(minutes=7))
    assert series.completed == bars[:2]
    assert series.forming == bars[2]


def test_bar_completes_exactly_at_its_close_time():
    bars = [bar(0, 1, 2, 0.5, 1.5), bar(1, 1.5, 2, 1, 1.8)]
    series = split_forming(bars, T0 + BAR)
    assert series.completed == bars[:1]
    assert series.forming == bars[1]


# --- EMA5 ------------------------------------------------------------------


def test_ema5_hand_computed():
    values = ema([D(x) for x in (1, 2, 3, 4, 5, 6, 7)])
    assert [round(v, 10) for v in values] == [D(3), D(4), D(5)]


def test_ema5_matches_independent_float_implementation():
    closes = [c.close for c in trend_bars(120)]
    expected = float(sum(closes[:5]) / 5)
    for close in closes[5:]:
        expected = (2 / 6) * float(close) + (4 / 6) * expected
    assert float(ema(closes)[-1]) == pytest.approx(expected, abs=1e-9)


def test_ema_needs_length_bars():
    assert ema([D(1)] * 4) == []


def test_live_ema_is_one_step_toward_live_price():
    assert round(ema_with_live(D(3), D(6)), 10) == D(4)


def test_ema_unreadable_without_warmup():
    series, now = series_with_forming(trend_bars(41), "1")
    snapshot = build_facts(series, now)
    assert snapshot.facts.data_quality.ema_readable is False
    assert evaluate(snapshot.facts, expected_candle=snapshot.expected_candle).signal is Signal.WAIT


# --- Swings ------------------------------------------------------------------


def test_swing_needs_two_bars_each_side_strictly():
    highs = [1, 2, 5, 3, 4, 6, 4, 3]
    bars = [bar(i, h - 0.5, h, h - 1, h - 0.5) for i, h in enumerate(highs)]
    assert [s.index for s in swing_highs(bars)] == [2, 5]


def test_equal_high_is_not_a_swing():
    highs = [1, 2, 5, 5, 2, 1]
    bars = [bar(i, h - 0.5, h, h - 1, h - 0.5) for i, h in enumerate(highs)]
    assert swing_highs(bars) == []


def test_swing_low_and_unconfirmed_tail():
    lows = [5, 4, 1, 4, 5, 3, 0]
    bars = [bar(i, l + 0.5, l + 1, l, l + 0.5) for i, l in enumerate(lows)]
    assert [s.index for s in swing_lows(bars)] == [2]


# --- Structure ----------------------------------------------------------------


def _closing_at(close) -> list[Candle]:
    return [bar(0, close, close, close, close)]


def test_hh_hl():
    reading = market_structure(_closing_at(105), [Swing(1, D(100)), Swing(5, D(110))], [Swing(3, D(90)), Swing(7, D(95))])
    assert reading.state is StructureState.HH_HL
    assert reading.recent_swing_high == D(110)
    assert reading.recent_swing_low == D(95)


def test_lh_ll():
    reading = market_structure(_closing_at(95), [Swing(1, D(110)), Swing(5, D(100))], [Swing(3, D(95)), Swing(7, D(90))])
    assert reading.state is StructureState.LH_LL


@pytest.mark.parametrize(
    ("close", "direction"),
    [(111, TransitionDirection.BULLISH), (89, TransitionDirection.BEARISH), (100, TransitionDirection.UNCLEAR)],
)
def test_transition_direction_from_completed_close_break(close, direction):
    reading = market_structure(_closing_at(close), [Swing(1, D(105)), Swing(5, D(110))], [Swing(3, D(95)), Swing(7, D(90))])
    assert reading.state is StructureState.TRANSITION
    assert reading.transition_direction is direction


def test_equal_swings_are_transition():
    reading = market_structure(_closing_at(100), [Swing(1, D(110)), Swing(5, D(110))], [Swing(3, D(90)), Swing(7, D(95))])
    assert reading.state is StructureState.TRANSITION


def test_too_few_swings_is_unclear():
    reading = market_structure(_closing_at(100), [Swing(5, D(110))], [Swing(3, D(90)), Swing(7, D(95))])
    assert reading.state is StructureState.UNCLEAR
    assert reading.recent_swing_high == D(110)


# --- Market control ------------------------------------------------------------


@pytest.mark.parametrize(
    ("prev_close", "o", "h", "l", "c", "expected"),
    [
        (100, 100, 106, 99, 105, MarketControl.BUYERS),
        (100, 100, 103, 97, 101, MarketControl.BUYERS),  # close exactly at the 2/3 mark
        (100, 100, 103, 97, 100.99, MarketControl.UNCLEAR),  # just below upper third / not above prev
        (106, 100, 106, 99, 105, MarketControl.UNCLEAR),  # bullish, upper third, but below prev close
        (100, 100, 101, 94, 95, MarketControl.SELLERS),
        (100, 100, 103, 97, 99, MarketControl.SELLERS),  # close exactly at the 1/3 mark
        (94, 100, 101, 94, 95, MarketControl.UNCLEAR),  # bearish, lower third, but above prev close
        (100, 100, 102, 98, 100, MarketControl.UNCLEAR),  # doji
        (100, 100, 100, 100, 100, MarketControl.UNCLEAR),  # zero range
    ],
)
def test_market_control(prev_close, o, h, l, c, expected):
    candles = [bar(0, prev_close, prev_close, prev_close, prev_close), bar(1, o, h, l, c)]
    assert market_control(candles) is expected


# --- Support / resistance ----------------------------------------------------------


def test_nearest_levels_around_completed_close():
    candles = [bar(i, 100, 100, 100, 100) for i in range(200)]
    highs = [Swing(150, D(110)), Swing(180, D(104)), Swing(190, D(99))]
    lows = [Swing(160, D(90)), Swing(185, D(97)), Swing(195, D(101))]
    assert support_resistance(candles, highs, lows) == (D(97), D(104))


def test_levels_outside_96_bar_lookback_are_ignored():
    candles = [bar(i, 100, 100, 100, 100) for i in range(200)]
    assert support_resistance(candles, [Swing(103, D(101))], [Swing(103, D(99))]) == (None, None)
    assert support_resistance(candles, [Swing(104, D(101))], [Swing(104, D(99))]) == (D(99), D(101))


# --- Pipeline: market data -> facts -> unchanged six-rule engine --------------------


# The synthetic trend's nearest opposing level is ~8.6 points away: below the rulebook's 10.00 room. Pipeline tests
# that exercise the other five rules use a rule set whose room the trend satisfies (SMALL_ROOM).
SMALL_ROOM = D("1.00")


def _run(completed: list[Candle], live_offset: str, min_room: D = SMALL_ROOM):
    series, now = series_with_forming(completed, live_offset)
    snapshot = build_facts(series, now)
    return snapshot, evaluate(snapshot.facts, min_room=min_room, expected_candle=snapshot.expected_candle)


def test_pipeline_trend_under_the_canonical_room_is_wait():
    _, result = _run(trend_bars(81), "1", min_room=D("10.00"))
    assert result.room is RoomStatus.NO and result.room_points < D("10.00")
    assert result.signal is Signal.WAIT


def test_pipeline_bullish_trend_is_buy():
    snapshot, result = _run(trend_bars(81), "1")
    assert snapshot.facts.market_control is MarketControl.BUYERS
    assert result.price_vs_ema is EmaPosition.ABOVE
    assert result.close_vs_ema is EmaPosition.ABOVE
    assert result.structure is StructureState.HH_HL
    assert result.room is RoomStatus.YES
    assert result.structural_sl == D("4035.7")
    assert result.signal is Signal.BUY


def test_pipeline_bearish_trend_is_sell():
    snapshot, result = _run(trend_bars(81, bullish=False), "-1")
    assert snapshot.facts.market_control is MarketControl.SELLERS
    assert result.structure is StructureState.LH_LL
    assert result.structural_sl == D("3964.3")
    assert result.signal is Signal.SELL


def test_pipeline_live_price_below_ema_blocks_buy():
    _, result = _run(trend_bars(81), "-3")
    assert result.price_vs_ema is EmaPosition.BELOW
    assert result.close_vs_ema is EmaPosition.ABOVE
    assert result.signal is Signal.WAIT


def _with_last_close(bars: list[Candle], close: str) -> list[Candle]:
    last = bars[-1]
    c = D(close)
    return bars[:-1] + [Candle(last.opened_at, last.open, c + D("0.3"), last.low, c)]


def test_pipeline_room_boundary_is_the_rule_set_minimum_in_points():
    base = trend_bars(81)
    resistance = D("4044.3")
    exact, result = _run(_with_last_close(base, str(resistance - D("1.00"))), "1")
    assert exact.facts.levels.nearest_resistance == float(resistance)
    assert result.room_points == D("1.00")
    assert result.room is RoomStatus.YES
    assert result.signal is Signal.BUY

    _, short = _run(_with_last_close(base, str(resistance - D("0.99"))), "1")
    assert short.room_points == D("0.99")
    assert short.room is RoomStatus.NO
    assert short.signal is Signal.WAIT


def test_pipeline_without_forming_bar_cannot_read_live_price():
    completed = trend_bars(81)
    snapshot = build_facts(CandleSeries(completed, None), completed[-1].closes_at + timedelta(minutes=5))
    assert snapshot.facts.ema_5.price_vs_ema is EmaPosition.UNCLEAR
    assert evaluate(snapshot.facts, expected_candle=snapshot.expected_candle).signal is Signal.WAIT


def test_pipeline_stale_data_is_wait():
    completed = trend_bars(81)
    series, now = series_with_forming(completed, "1")
    snapshot = build_facts(series, now + timedelta(hours=1))
    assert snapshot.facts.data_quality.candle_readable is False
    result = evaluate(snapshot.facts, expected_candle=snapshot.expected_candle)
    assert result.room is RoomStatus.UNCLEAR
    assert result.signal is Signal.WAIT


def test_pipeline_no_data_is_wait():
    snapshot = build_facts(CandleSeries([], None), T0)
    assert evaluate(snapshot.facts).signal is Signal.WAIT


# --- Recorded real CoinDCX responses ------------------------------------------------

RECORDED = sorted(MARKET_FIXTURE_DIR.glob("candles_*.json"))


@pytest.mark.parametrize("path", RECORDED, ids=lambda p: p.stem)
def test_recorded_response_replays_deterministically(path: Path):
    response = CandleResponse.from_file(path)
    series = split_forming(parse_candles(response.payload), response.fetched_at)
    assert series.forming is not None
    assert all(c.closes_at <= response.fetched_at for c in series.completed)
    first = build_facts(series, response.fetched_at)
    second = build_facts(series, response.fetched_at)
    assert first == second
    assert first.facts.data_quality.candle_readable is True


def test_recorded_20261008_170505_snapshot(capsys):
    path = MARKET_FIXTURE_DIR / "candles_20261008_170505.json"
    assert harness.main(["--candles-file", str(path)]) == 0
    assert capsys.readouterr().out.strip() == (
        "Control: BUYERS\n"
        "5 EMA: ABOVE\n"
        "Candle close: ABOVE EMA\n"
        "Structure: LH/LL\n"
        "Room: NO\n"
        "Structural SL: 4114.64\n"
        "SIGNAL: WAIT"
    )


def test_market_data_failure_is_wait(capsys, tmp_path):
    bad = tmp_path / "candles_bad.json"
    bad.write_text('{"fetched_at": "2026-10-08T17:05:05+05:30", "response": {"s": "error"}}', encoding="utf-8")
    assert harness.main(["--candles-file", str(bad)]) == 0
    assert capsys.readouterr().out.strip().endswith("SIGNAL: WAIT")
