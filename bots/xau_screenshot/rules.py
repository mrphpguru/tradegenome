"""Deterministic six-rule engine: vision facts in, BUY / SELL / WAIT out.

Any reading the vision layer could not make reliably (per data_quality, or
internally inconsistent numbers) is downgraded to UNCLEAR before evaluation,
and UNCLEAR never produces a directional signal. A pullback/retest (E2) is not
required: a valid E1 close is enough.
"""
from __future__ import annotations

from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.config import (
    DEFAULT_MIN_ROOM_PIPS,
    DEFAULT_PIP_SIZE,
    TIMEFRAME_MINUTES,
)
from bots.xau_screenshot.models import (
    Direction,
    EmaPosition,
    LevelStatus,
    MarketControl,
    RoomReason,
    RoomStatus,
    RuleEvaluation,
    Signal,
    StructureState,
    TransitionDirection,
    VisionFacts,
)


def _dec(value: float | None) -> Decimal | None:
    return None if value is None else Decimal(str(value))


def expected_completed_candle_open(captured_at: datetime) -> datetime:
    """Open time of the last fully closed candle at capture time (chart-local time)."""
    floored = captured_at.replace(
        minute=captured_at.minute - captured_at.minute % TIMEFRAME_MINUTES,
        second=0,
        microsecond=0,
    )
    return floored - timedelta(minutes=TIMEFRAME_MINUTES)


def candle_timestamp_matches(reported: str | None, expected: datetime | None) -> bool:
    """A reported timestamp that contradicts the expected completed candle is a mismatch.

    Accepts "HH:MM" or "YYYY-MM-DD HH:MM". Absent values are not treated as a mismatch.
    """
    if reported is None or expected is None:
        return True
    text = reported.strip()
    for fmt in ("%Y-%m-%d %H:%M", "%H:%M"):
        try:
            parsed = datetime.strptime(text, fmt)
        except ValueError:
            continue
        if fmt == "%H:%M":
            return (parsed.hour, parsed.minute) == (expected.hour, expected.minute)
        return parsed == expected.replace(second=0, microsecond=0, tzinfo=None)
    return False


def completed_close(facts: VisionFacts, expected_candle: datetime | None = None) -> Decimal | None:
    dq = facts.data_quality
    if not (dq.chart_readable and dq.candle_readable and dq.price_scale_readable):
        return None
    if not candle_timestamp_matches(facts.completed_candle.timestamp, expected_candle):
        return None
    return _dec(facts.completed_candle.close)


def rule_market_control(facts: VisionFacts) -> MarketControl:
    dq = facts.data_quality
    if not (dq.chart_readable and dq.candle_readable):
        return MarketControl.UNCLEAR
    return facts.market_control


def _ema_readable(facts: VisionFacts) -> bool:
    dq = facts.data_quality
    return dq.chart_readable and dq.ema_readable and facts.ema_5.visible


def rule_price_vs_ema(facts: VisionFacts) -> EmaPosition:
    if not _ema_readable(facts):
        return EmaPosition.UNCLEAR
    return facts.ema_5.price_vs_ema


def rule_close_vs_ema(facts: VisionFacts, expected_candle: datetime | None = None) -> EmaPosition:
    """Completed candle CLOSE vs 5 EMA. If both numbers were read they must agree with the label."""
    dq = facts.data_quality
    if not (_ema_readable(facts) and dq.candle_readable):
        return EmaPosition.UNCLEAR
    if not candle_timestamp_matches(facts.completed_candle.timestamp, expected_candle):
        return EmaPosition.UNCLEAR
    reported = facts.ema_5.close_vs_ema
    close = _dec(facts.completed_candle.close) if dq.price_scale_readable else None
    ema = _dec(facts.ema_5.value) if dq.price_scale_readable else None
    if close is not None and ema is not None and reported is not EmaPosition.UNCLEAR:
        if close == ema:
            return EmaPosition.UNCLEAR
        numeric = EmaPosition.ABOVE if close > ema else EmaPosition.BELOW
        if numeric is not reported:
            return EmaPosition.UNCLEAR
    return reported


def rule_structure(facts: VisionFacts) -> tuple[StructureState, TransitionDirection]:
    dq = facts.data_quality
    if not (dq.chart_readable and dq.structure_readable):
        return StructureState.UNCLEAR, TransitionDirection.UNCLEAR
    state = facts.structure.state
    if state is StructureState.TRANSITION:
        return state, facts.structure.transition_direction
    return state, TransitionDirection.UNCLEAR


def structure_direction(state: StructureState, transition: TransitionDirection) -> Direction | None:
    if state is StructureState.HH_HL:
        return Direction.BULLISH
    if state is StructureState.LH_LL:
        return Direction.BEARISH
    if state is StructureState.TRANSITION and transition is TransitionDirection.BULLISH:
        return Direction.BULLISH
    if state is StructureState.TRANSITION and transition is TransitionDirection.BEARISH:
        return Direction.BEARISH
    return None


def bias(control: MarketControl, state: StructureState, transition: TransitionDirection) -> Direction | None:
    """Which side the room and SL lines describe. Control first, then structure. Display only."""
    if control is MarketControl.BUYERS:
        return Direction.BULLISH
    if control is MarketControl.SELLERS:
        return Direction.BEARISH
    return structure_direction(state, transition)


def rule_room(
    facts: VisionFacts,
    direction: Direction | None,
    close: Decimal | None,
    pip_size: Decimal = DEFAULT_PIP_SIZE,
    min_room_pips: Decimal = DEFAULT_MIN_ROOM_PIPS,
) -> tuple[RoomStatus, Decimal | None, RoomReason]:
    """Room from the completed close to the opposing confirmed level, in pips. Never uses the live price.

    When the whole lookback window was checked and holds no confirmed opposing level, room is YES
    (breakout / breakdown). An undetermined level stays UNCLEAR.
    """
    if direction is None or close is None or not facts.data_quality.price_scale_readable:
        return RoomStatus.UNCLEAR, None, RoomReason.UNCLEAR
    levels = facts.levels
    if direction is Direction.BULLISH:
        status, level = levels.resistance_status, _dec(levels.nearest_resistance)
        distance = None if level is None else level - close
        breakout = RoomReason.BREAKOUT_NO_RESISTANCE
    else:
        status, level = levels.support_status, _dec(levels.nearest_support)
        distance = None if level is None else close - level
        breakout = RoomReason.BREAKDOWN_NO_SUPPORT
    if status is LevelStatus.NONE_IN_LOOKBACK:
        return RoomStatus.YES, None, breakout
    if status is not LevelStatus.FOUND or distance is None or distance <= 0:
        return RoomStatus.UNCLEAR, None, RoomReason.UNCLEAR
    pips = distance / pip_size
    return (RoomStatus.YES if pips >= min_room_pips else RoomStatus.NO), pips, RoomReason.OPPOSING_LEVEL


def rule_structural_sl(facts: VisionFacts, direction: Direction | None, close: Decimal | None) -> Decimal | None:
    dq = facts.data_quality
    if direction is None or not (dq.chart_readable and dq.structure_readable and dq.price_scale_readable):
        return None
    if direction is Direction.BULLISH:
        level = _dec(facts.structure.recent_swing_low)
        valid = level is not None and (close is None or level < close)
    else:
        level = _dec(facts.structure.recent_swing_high)
        valid = level is not None and (close is None or level > close)
    return level if valid else None


def evaluate(
    facts: VisionFacts,
    pip_size: Decimal = DEFAULT_PIP_SIZE,
    min_room_pips: Decimal = DEFAULT_MIN_ROOM_PIPS,
    expected_candle: datetime | None = None,
) -> RuleEvaluation:
    control = rule_market_control(facts)
    price_vs_ema = rule_price_vs_ema(facts)
    close_vs_ema = rule_close_vs_ema(facts, expected_candle)
    state, transition = rule_structure(facts)
    close = completed_close(facts, expected_candle)
    side = bias(control, state, transition)
    room, room_pips, room_reason = rule_room(facts, side, close, pip_size, min_room_pips)
    sl = rule_structural_sl(facts, side, close)

    signal = Signal.WAIT
    common = room is RoomStatus.YES and sl is not None and close is not None
    if (
        common
        and control is MarketControl.BUYERS
        and price_vs_ema is EmaPosition.ABOVE
        and close_vs_ema is EmaPosition.ABOVE
        and structure_direction(state, transition) is Direction.BULLISH
    ):
        signal = Signal.BUY
    elif (
        common
        and control is MarketControl.SELLERS
        and price_vs_ema is EmaPosition.BELOW
        and close_vs_ema is EmaPosition.BELOW
        and structure_direction(state, transition) is Direction.BEARISH
    ):
        signal = Signal.SELL

    return RuleEvaluation(
        control=control,
        price_vs_ema=price_vs_ema,
        close_vs_ema=close_vs_ema,
        structure=state,
        transition_direction=transition,
        room=room,
        room_pips=room_pips,
        room_reason=room_reason,
        structural_sl=sl,
        signal=signal,
    )
