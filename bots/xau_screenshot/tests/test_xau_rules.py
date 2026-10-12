import json
from datetime import datetime
from decimal import Decimal

import pytest

from bots.xau_screenshot.config import FIXTURE_DIR
from bots.xau_screenshot.models import (
    EmaPosition,
    MarketControl,
    RoomStatus,
    Signal,
    StructureState,
    VisionFacts,
)
from bots.xau_screenshot.rules import (
    candle_timestamp_matches,
    evaluate,
    expected_completed_candle_open,
)


def load(name: str) -> dict:
    return json.loads((FIXTURE_DIR / f"{name}.json").read_text(encoding="utf-8"))


def facts(data: dict) -> VisionFacts:
    return VisionFacts.from_json(json.dumps(data))


def with_changes(name: str, **paths) -> VisionFacts:
    data = load(name)
    for path, value in paths.items():
        node = data
        *parents, leaf = path.split("__")
        for key in parents:
            node = node[key]
        node[leaf] = value
    return facts(data)


# --- The six required cases -------------------------------------------------


def test_1_strong_bullish_setup_is_buy():
    result = evaluate(facts(load("bullish_strong")))
    assert result.control is MarketControl.BUYERS
    assert result.price_vs_ema is EmaPosition.ABOVE
    assert result.close_vs_ema is EmaPosition.ABOVE
    assert result.structure is StructureState.HH_HL
    assert result.room is RoomStatus.YES
    assert result.structural_sl == Decimal("4119.4")
    assert result.signal is Signal.BUY


def test_2_strong_bearish_setup_is_sell():
    result = evaluate(facts(load("bearish_strong")))
    assert result.control is MarketControl.SELLERS
    assert result.price_vs_ema is EmaPosition.BELOW
    assert result.close_vs_ema is EmaPosition.BELOW
    assert result.structure is StructureState.LH_LL
    assert result.room is RoomStatus.YES
    assert result.structural_sl == Decimal("4136.49")
    assert result.signal is Signal.SELL


def test_3_bullish_without_room_is_wait():
    result = evaluate(facts(load("bullish_no_room")))
    assert result.room is RoomStatus.NO
    assert result.room_points == Decimal("0.50")
    assert result.structural_sl == Decimal("4119.4")
    assert result.signal is Signal.WAIT


def test_4_price_above_but_close_not_above_ema_is_wait():
    result = evaluate(facts(load("close_below_ema")))
    assert result.price_vs_ema is EmaPosition.ABOVE
    assert result.close_vs_ema is EmaPosition.BELOW
    assert result.signal is Signal.WAIT


def test_5_unclear_chart_is_wait():
    result = evaluate(facts(load("unclear")))
    assert result.control is MarketControl.UNCLEAR
    assert result.price_vs_ema is EmaPosition.UNCLEAR
    assert result.close_vs_ema is EmaPosition.UNCLEAR
    assert result.structure is StructureState.UNCLEAR
    assert result.room is RoomStatus.UNCLEAR
    assert result.structural_sl is None
    assert result.signal is Signal.WAIT


def test_6_valid_e1_bullish_without_pullback_is_buy():
    result = evaluate(facts(load("bullish_e1_transition")))
    assert result.structure is StructureState.TRANSITION
    assert result.signal is Signal.BUY


# --- Each BUY condition is individually required ----------------------------


@pytest.mark.parametrize(
    "changes",
    [
        {"market_control": "UNCLEAR"},
        {"market_control": "SELLERS"},
        {"ema_5__price_vs_ema": "BELOW"},
        {"ema_5__price_vs_ema": "UNCLEAR"},
        {"ema_5__close_vs_ema": "UNCLEAR"},
        {"structure__state": "LH_LL"},
        {"structure__state": "UNCLEAR"},
        {"structure__recent_swing_low": None},
        {"levels__nearest_resistance": None, "levels__resistance_status": "UNCLEAR"},
        {"completed_candle__close": None},
        {"ema_5__visible": False},
        {"data_quality__ema_readable": False},
        {"data_quality__candle_readable": False},
        {"data_quality__structure_readable": False},
        {"data_quality__price_scale_readable": False},
        {"data_quality__chart_readable": False},
    ],
)
def test_buy_requires_every_condition(changes):
    assert evaluate(with_changes("bullish_strong", **changes)).signal is Signal.WAIT


@pytest.mark.parametrize(
    "changes",
    [
        {"ema_5__price_vs_ema": "ABOVE"},
        {"structure__recent_swing_high": None},
        {"levels__nearest_support": None, "levels__support_status": "UNCLEAR"},
        {"structure__state": "HH_HL"},
    ],
)
def test_sell_requires_every_condition(changes):
    assert evaluate(with_changes("bearish_strong", **changes)).signal is Signal.WAIT


def test_transition_needs_matching_direction():
    unclear_dir = with_changes("bullish_e1_transition", structure__transition_direction="UNCLEAR")
    bearish_dir = with_changes("bullish_e1_transition", structure__transition_direction="BEARISH")
    assert evaluate(unclear_dir).signal is Signal.WAIT
    assert evaluate(bearish_dir).signal is Signal.WAIT


def test_bearish_transition_supports_sell():
    result = evaluate(
        with_changes("bearish_strong", structure__state="TRANSITION", structure__transition_direction="BEARISH")
    )
    assert result.signal is Signal.SELL


def test_close_label_contradicting_numbers_is_unclear():
    result = evaluate(with_changes("bullish_strong", completed_candle__close=4128.00, completed_candle__high=4131.20))
    assert result.close_vs_ema is EmaPosition.UNCLEAR
    assert result.signal is Signal.WAIT


def test_close_equal_to_ema_is_unclear():
    result = evaluate(with_changes("bullish_strong", ema_5__value=4130.50))
    assert result.close_vs_ema is EmaPosition.UNCLEAR
    assert result.signal is Signal.WAIT


# --- Room and SL ------------------------------------------------------------


def test_room_uses_completed_close_and_price_points():
    result = evaluate(with_changes("bullish_strong", levels__nearest_resistance=4140.50))
    assert result.room_points == Decimal("10.00")
    assert result.room is RoomStatus.YES
    just_short = evaluate(with_changes("bullish_strong", levels__nearest_resistance=4140.49))
    assert just_short.room is RoomStatus.NO


def test_room_respects_the_rule_set_minimum():
    result = evaluate(facts(load("bullish_strong")), min_room=Decimal("20.00"))
    assert result.room_points == Decimal("16.5")
    assert result.room is RoomStatus.NO
    assert result.signal is Signal.WAIT


def test_room_unclear_when_close_missing_even_with_levels():
    result = evaluate(with_changes("bullish_strong", completed_candle__close=None))
    assert result.room is RoomStatus.UNCLEAR
    assert result.signal is Signal.WAIT


def test_resistance_below_close_is_unclear_not_yes():
    result = evaluate(with_changes("bullish_strong", levels__nearest_resistance=4129.00))
    assert result.room is RoomStatus.UNCLEAR


def test_swing_low_above_close_is_not_a_valid_sl():
    result = evaluate(with_changes("bullish_strong", structure__recent_swing_low=4131.00, structure__recent_swing_high=4136.49))
    assert result.structural_sl is None
    assert result.signal is Signal.WAIT


def test_sl_reported_even_when_signal_is_wait():
    result = evaluate(facts(load("bullish_no_room")))
    assert result.signal is Signal.WAIT
    assert result.structural_sl == Decimal("4119.4")


def test_sl_follows_structure_when_control_unclear():
    result = evaluate(with_changes("bearish_strong", market_control="UNCLEAR"))
    assert result.signal is Signal.WAIT
    assert result.structural_sl == Decimal("4136.49")


# --- Completed-candle timing ------------------------------------------------


def test_expected_completed_candle_open():
    assert expected_completed_candle_open(datetime(2026, 10, 8, 15, 35, 12)) == datetime(2026, 10, 8, 15, 15)
    assert expected_completed_candle_open(datetime(2026, 10, 8, 15, 30, 2)) == datetime(2026, 10, 8, 15, 15)
    assert expected_completed_candle_open(datetime(2026, 10, 8, 0, 5)) == datetime(2026, 10, 7, 23, 45)


def test_candle_timestamp_matching():
    expected = datetime(2026, 10, 8, 15, 15)
    assert candle_timestamp_matches("15:15", expected)
    assert candle_timestamp_matches("2026-10-08 15:15", expected)
    assert candle_timestamp_matches(None, expected)
    assert not candle_timestamp_matches("15:30", expected)
    assert not candle_timestamp_matches("garbage", expected)


def test_wrong_candle_cannot_confirm_signal():
    expected = datetime(2026, 10, 8, 15, 15)
    assert evaluate(facts(load("bullish_strong")), expected_candle=expected).signal is Signal.BUY
    forming = with_changes("bullish_strong", completed_candle__timestamp="15:30")
    result = evaluate(forming, expected_candle=expected)
    assert result.close_vs_ema is EmaPosition.UNCLEAR
    assert result.room is RoomStatus.UNCLEAR
    assert result.signal is Signal.WAIT
