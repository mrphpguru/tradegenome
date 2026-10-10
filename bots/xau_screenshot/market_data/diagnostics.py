"""Read-only explanation of a market-data evaluation. Reuses the engine's own functions; decides nothing."""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.config import (
    DEFAULT_MIN_ROOM_PIPS,
    DEFAULT_PIP_SIZE,
    LEVEL_LOOKBACK_BARS,
    SWING_CONFIRM_BARS,
)
from bots.xau_screenshot.market_data.candles import Candle, CandleSeries
from bots.xau_screenshot.market_data.facts_builder import MarketSnapshot, build_facts
from bots.xau_screenshot.market_data.structure import Swing, swing_highs, swing_lows
from bots.xau_screenshot.models import Direction, LevelStatus, MarketControl, RuleEvaluation
from bots.xau_screenshot.rules import (
    bias,
    completed_close,
    evaluate,
    rule_market_control,
    rule_structure,
)


@dataclass(frozen=True)
class SwingDetail:
    kind: str
    candle: Candle
    price: Decimal
    before: tuple[Candle, ...]
    after: tuple[Candle, ...]


@dataclass(frozen=True)
class MarketDiagnostics:
    snapshot: MarketSnapshot
    evaluation: RuleEvaluation
    latest: Candle | None
    previous: Candle | None
    close_position: Decimal | None
    last_highs: tuple[SwingDetail, ...]
    last_lows: tuple[SwingDetail, ...]
    high_comparison: str
    low_comparison: str
    bullish_break_level: Decimal | None
    bearish_break_level: Decimal | None
    broke_above: bool | None
    broke_below: bool | None
    room_direction: Direction | None
    room_direction_source: str
    room_close: Decimal | None
    room_level: Decimal | None
    room_distance: Decimal | None
    sl_candidate: Decimal | None

    @property
    def used_swings(self) -> tuple[SwingDetail, ...]:
        return tuple(sorted(self.last_highs + self.last_lows, key=lambda s: s.candle.opened_at))


def _detail(kind: str, swing: Swing, candles: list[Candle]) -> SwingDetail:
    i = swing.index
    return SwingDetail(
        kind=kind,
        candle=candles[i],
        price=swing.price,
        before=tuple(candles[i - SWING_CONFIRM_BARS : i]),
        after=tuple(candles[i + 1 : i + 1 + SWING_CONFIRM_BARS]),
    )


def _compare(swings: list[Swing], higher: str, lower: str) -> str:
    if len(swings) < 2:
        return "INSUFFICIENT"
    older, newer = swings[-2].price, swings[-1].price
    if newer > older:
        return higher
    if newer < older:
        return lower
    return "EQUAL"


def _dec(value: float | None) -> Decimal | None:
    return None if value is None else Decimal(str(value))


def build_diagnostics(
    series: CandleSeries,
    now: datetime,
    pip_size: Decimal = DEFAULT_PIP_SIZE,
    min_room_pips: Decimal = DEFAULT_MIN_ROOM_PIPS,
) -> MarketDiagnostics:
    snapshot = build_facts(series, now)
    facts = snapshot.facts
    evaluation = evaluate(facts, pip_size=pip_size, min_room_pips=min_room_pips, expected_candle=snapshot.expected_candle)

    completed = series.completed
    latest = completed[-1] if completed else None
    previous = completed[-2] if len(completed) >= 2 else None
    close_position = None
    if latest is not None and latest.high > latest.low:
        close_position = (latest.close - latest.low) / (latest.high - latest.low)

    highs = swing_highs(completed)
    lows = swing_lows(completed)
    bull_level = highs[-1].price if highs else None
    bear_level = lows[-1].price if lows else None

    control = rule_market_control(facts)
    state, transition = rule_structure(facts)
    direction = bias(control, state, transition)
    if direction is None:
        source = "none (market control and structure both give no direction)"
    elif control is not MarketControl.UNCLEAR:
        source = f"market control ({control.value})"
    else:
        source = f"structure ({state.value}{'/' + transition.value if transition.value != 'UNCLEAR' else ''})"

    room_close = completed_close(facts, snapshot.expected_candle)
    if direction is Direction.BULLISH:
        room_level, sl_candidate = _dec(facts.levels.nearest_resistance), _dec(facts.structure.recent_swing_low)
    elif direction is Direction.BEARISH:
        room_level, sl_candidate = _dec(facts.levels.nearest_support), _dec(facts.structure.recent_swing_high)
    else:
        room_level, sl_candidate = None, None
    room_distance = None if evaluation.room_pips is None else evaluation.room_pips * pip_size

    return MarketDiagnostics(
        snapshot=snapshot,
        evaluation=evaluation,
        latest=latest,
        previous=previous,
        close_position=close_position,
        last_highs=tuple(_detail("HIGH", s, completed) for s in highs[-2:]),
        last_lows=tuple(_detail("LOW", s, completed) for s in lows[-2:]),
        high_comparison=_compare(highs, "HIGHER_HIGH", "LOWER_HIGH"),
        low_comparison=_compare(lows, "HIGHER_LOW", "LOWER_LOW"),
        bullish_break_level=bull_level,
        bearish_break_level=bear_level,
        broke_above=None if latest is None or bull_level is None else latest.close > bull_level,
        broke_below=None if latest is None or bear_level is None else latest.close < bear_level,
        room_direction=direction,
        room_direction_source=source,
        room_close=room_close,
        room_level=room_level,
        room_distance=room_distance,
        sl_candidate=sl_candidate,
    )


def _p(value: Decimal | None, places: str = "0.01") -> str:
    return "n/a" if value is None else str(value.quantize(Decimal(places), rounding=ROUND_DOWN))


def _candle(c: Candle | None) -> str:
    if c is None:
        return "n/a"
    return f"{c.opened_at:%Y-%m-%d %H:%M}  O {c.open}  H {c.high}  L {c.low}  C {c.close}"


def _swing_line(s: SwingDetail) -> list[str]:
    attr = "high" if s.kind == "HIGH" else "low"
    word = "greater" if s.kind == "HIGH" else "lower"
    neighbours = lambda bars: ", ".join(f"{b.opened_at:%H:%M} {getattr(b, attr)}" for b in bars)
    return [
        f"  {s.candle.opened_at:%Y-%m-%d %H:%M}  swing {s.kind:<4} {s.price}",
        f"      before: {neighbours(s.before)}",
        f"      after:  {neighbours(s.after)}",
        f"      confirmed: {attr} {s.price} is strictly {word} than all {2 * SWING_CONFIRM_BARS} neighbours",
    ]


def _pair(swings: tuple[SwingDetail, ...]) -> str:
    return "  ->  ".join(f"{s.candle.opened_at:%m-%d %H:%M} {s.price}" for s in swings) or "none"


def format_diagnostics(d: MarketDiagnostics) -> str:
    f = d.snapshot.facts
    e = d.evaluation
    if d.room_direction is Direction.BEARISH:
        level_name, status, level = "Support", f.levels.support_status, f.levels.nearest_support
    else:
        level_name, status, level = "Resistance", f.levels.resistance_status, f.levels.nearest_resistance
    if d.room_direction is None:
        level_line = "n/a (no room direction)"
    elif status is LevelStatus.FOUND:
        level_line = str(level)
    elif status is LevelStatus.NONE_IN_LOOKBACK:
        side = "above" if d.room_direction is Direction.BULLISH else "below"
        level_line = f"none confirmed {side} the close within the last {LEVEL_LOOKBACK_BARS} completed bars"
    else:
        level_line = "undetermined"
    pips_line = "n/a"
    if d.room_distance is not None:
        if d.room_direction is Direction.BULLISH:
            calc = f"resistance {d.room_level} - close {d.room_close}"
        else:
            calc = f"close {d.room_close} - support {d.room_level}"
        pips_line = f"{_p(e.room_pips, '0.1')}  ({calc} = {d.room_distance})"
    sl_note = ""
    if d.sl_candidate is not None and e.structural_sl is None:
        sl_note = "  (rejected: not on the protective side of the close, or data not readable)"

    lines = [
        "--- diagnostics ---",
        f"1. Latest completed candle:  {_candle(d.latest)}",
        f"   close position in range:  {_p(d.close_position, '0.001')}  -> market control {f.market_control.value}",
        f"2. Previous candle:          {_candle(d.previous)}",
        f"3. Live price:               {d.snapshot.live_price if d.snapshot.live_price is not None else 'n/a'}",
        f"4. Live EMA5:                {_p(d.snapshot.live_ema, '0.0001')}",
        f"5. Completed EMA5:           {_p(d.snapshot.completed_ema, '0.0001')}",
        "6. Confirmed swings used for structure (chronological):",
        *[line for s in d.used_swings for line in _swing_line(s)],
        f"7. Last two swing highs:     {_pair(d.last_highs)}",
        f"8. Last two swing lows:      {_pair(d.last_lows)}",
        f"9. High comparison:          {d.high_comparison}",
        f"10. Low comparison:          {d.low_comparison}",
        f"11. Structure:               {e.structure.value}"
        + (f" / {e.transition_direction.value}" if e.structure.value == "TRANSITION" else ""),
        f"12. Transition break levels: above {_p(d.bullish_break_level)} broken={d.broke_above}  |  "
        f"below {_p(d.bearish_break_level)} broken={d.broke_below}  (completed close {d.latest.close if d.latest else 'n/a'})",
        f"13. Nearest support:         {f.levels.nearest_support if f.levels.nearest_support is not None else 'n/a'}",
        f"14. Nearest resistance:      {f.levels.nearest_resistance if f.levels.nearest_resistance is not None else 'n/a'}",
        f"15. Room direction:          {d.room_direction.value if d.room_direction else 'NONE'}  via {d.room_direction_source}",
        f"16. Room:                    {e.room.value}",
        f"    Room reason:             {e.room_reason.value}",
        f"    Room pips:               {pips_line}",
        f"    {level_name + ':':<25}{level_line}",
        f"17. Structural SL candidate: {_p(d.sl_candidate)}  -> reported {_p(e.structural_sl)}{sl_note}",
        "-------------------",
    ]
    return "\n".join(lines)
