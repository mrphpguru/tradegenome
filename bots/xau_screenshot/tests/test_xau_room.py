import json
from decimal import Decimal

import pytest
from pydantic import ValidationError

from bots.xau_screenshot.config import FIXTURE_DIR, LEVEL_LOOKBACK_BARS
from bots.xau_screenshot.market_data.diagnostics import build_diagnostics, format_diagnostics
from bots.xau_screenshot.models import LevelStatus, RoomReason, RoomStatus, Signal, VisionFacts
from bots.xau_screenshot.rules import evaluate

from market_helpers import series_with_forming, trend_bars


def facts(name: str, **levels) -> VisionFacts:
    data = json.loads((FIXTURE_DIR / f"{name}.json").read_text(encoding="utf-8"))
    data["levels"].update(levels)
    return VisionFacts.from_json(json.dumps(data))


# bullish_strong: completed close 4130.50 / bearish_strong: completed close 4121.30
# Rule 5 (rulebook v1.0): at least 10.00 actual price points of room — never pips.


def test_buy_resistance_exactly_10_points_is_yes():
    e = evaluate(facts("bullish_strong", nearest_resistance=4140.50))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.YES, Decimal("10.00"), RoomReason.OPPOSING_LEVEL)
    assert e.signal is Signal.BUY


def test_buy_resistance_9_99_points_is_no():
    e = evaluate(facts("bullish_strong", nearest_resistance=4140.49))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.NO, Decimal("9.99"), RoomReason.OPPOSING_LEVEL)
    assert e.signal is Signal.WAIT


def test_buy_resistance_1_52_points_is_no_under_the_rulebook():
    """The old 1 pip = 0.01 setting called 1.52 '152 pips' and allowed it; the canonical 10.00 does not."""
    e = evaluate(facts("bullish_strong", nearest_resistance=4132.02))
    assert (e.room, e.room_points) == (RoomStatus.NO, Decimal("1.52"))
    assert e.signal is Signal.WAIT


def test_room_threshold_comes_from_the_rule_set():
    e = evaluate(facts("bullish_strong", nearest_resistance=4140.50), min_room=Decimal("12.00"))
    assert (e.room, e.room_points) == (RoomStatus.NO, Decimal("10.00"))


def test_buy_no_resistance_in_lookback_is_breakout_yes():
    e = evaluate(facts("bullish_strong", nearest_resistance=None, resistance_status="NONE_IN_LOOKBACK"))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.YES, None, RoomReason.BREAKOUT_NO_RESISTANCE)
    assert e.signal is Signal.BUY


def test_sell_support_exactly_10_points_is_yes():
    e = evaluate(facts("bearish_strong", nearest_support=4111.30))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.YES, Decimal("10.00"), RoomReason.OPPOSING_LEVEL)
    assert e.signal is Signal.SELL


def test_sell_support_9_99_points_is_no():
    e = evaluate(facts("bearish_strong", nearest_support=4111.31))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.NO, Decimal("9.99"), RoomReason.OPPOSING_LEVEL)
    assert e.signal is Signal.WAIT


def test_sell_no_support_in_lookback_is_breakdown_yes():
    e = evaluate(facts("bearish_strong", nearest_support=None, support_status="NONE_IN_LOOKBACK"))
    assert (e.room, e.room_points, e.room_reason) == (RoomStatus.YES, None, RoomReason.BREAKDOWN_NO_SUPPORT)
    assert e.signal is Signal.SELL


# --- An undetermined level is never treated as a breakout -----------------------------


def test_undetermined_resistance_stays_unclear():
    e = evaluate(facts("bullish_strong", nearest_resistance=None, resistance_status="UNCLEAR"))
    assert (e.room, e.room_reason) == (RoomStatus.UNCLEAR, RoomReason.UNCLEAR)
    assert e.signal is Signal.WAIT


def test_breakout_still_needs_every_other_condition():
    data = json.loads((FIXTURE_DIR / "bullish_strong.json").read_text(encoding="utf-8"))
    data["levels"].update(nearest_resistance=None, resistance_status="NONE_IN_LOOKBACK")
    data["ema_5"]["close_vs_ema"] = "BELOW"
    e = evaluate(VisionFacts.from_json(json.dumps(data)))
    assert e.room is RoomStatus.YES
    assert e.signal is Signal.WAIT


def test_only_the_traded_side_level_matters():
    e = evaluate(facts("bullish_strong", nearest_support=None, support_status="NONE_IN_LOOKBACK"))
    assert e.room_reason is RoomReason.OPPOSING_LEVEL
    assert e.signal is Signal.BUY


@pytest.mark.parametrize(
    "levels",
    [
        {"nearest_resistance": None, "resistance_status": "FOUND"},
        {"resistance_status": "NONE_IN_LOOKBACK"},
        {"resistance_status": "UNCLEAR"},
    ],
)
def test_level_status_must_match_value(levels):
    with pytest.raises(ValidationError):
        facts("bullish_strong", **levels)


def test_vision_schema_cannot_claim_none_in_lookback():
    from bots.xau_screenshot.vision.prompt import VISION_SCHEMA

    levels = VISION_SCHEMA["properties"]["levels"]["properties"]
    assert levels["resistance_status"]["enum"] == ["FOUND", "UNCLEAR"]
    assert levels["support_status"]["enum"] == ["FOUND", "UNCLEAR"]


# --- Market-data pipeline -------------------------------------------------------------


def _diagnose(completed, live_offset):
    series, now = series_with_forming(completed, live_offset)
    return build_diagnostics(series, now)


def test_market_new_high_is_breakout_buy():
    d = _diagnose(trend_bars(100), "1")
    assert d.snapshot.facts.levels.resistance_status is LevelStatus.NONE_IN_LOOKBACK
    assert d.evaluation.room_reason is RoomReason.BREAKOUT_NO_RESISTANCE
    assert d.evaluation.signal is Signal.BUY
    text = format_diagnostics(d)
    assert "16. Room:                    YES\n    Room reason:             BREAKOUT_NO_RESISTANCE\n" in text
    assert f"Resistance:              none confirmed above the close within the last {LEVEL_LOOKBACK_BARS} completed bars" in text


def test_market_new_low_is_breakdown_sell():
    d = _diagnose(trend_bars(100, bullish=False), "-1")
    assert d.snapshot.facts.levels.support_status is LevelStatus.NONE_IN_LOOKBACK
    assert d.evaluation.room_reason is RoomReason.BREAKDOWN_NO_SUPPORT
    assert d.evaluation.signal is Signal.SELL
    assert "Support:                 none confirmed below the close" in format_diagnostics(d)


def test_market_without_a_full_lookback_window_is_unclear():
    completed = trend_bars(92)
    assert len(completed) < LEVEL_LOOKBACK_BARS
    d = _diagnose(completed, "1")
    assert d.snapshot.facts.levels.resistance_status is LevelStatus.UNCLEAR
    assert d.evaluation.room is RoomStatus.UNCLEAR
    assert d.evaluation.signal is Signal.WAIT
