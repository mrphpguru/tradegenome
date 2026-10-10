"""Chronological signal replay through the existing six-rule engine (no second implementation of any rule).

Each completed 15m candle is evaluated exactly as the live coach would see it at its close + 20 s: the 299 completed
candles a live 300-bar fetch holds (verified on the recorded live fetches) plus the forming bar. History has no price
from 20 s after the close, so the forming bar is the next candle cut to its open — the documented live-price proxy
for Rule 2, and also the approved entry price.
"""
from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.config import DEFAULT_MIN_ROOM_PIPS, DEFAULT_PIP_SIZE, FETCH_BARS
from bots.xau_screenshot.live_check import DEFAULT_CLOSE_DELAY_SECONDS
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.market_data.facts_builder import MarketSnapshot, build_facts
from bots.xau_screenshot.models import RuleEvaluation, Signal
from bots.xau_screenshot.rules import evaluate

WINDOW = FETCH_BARS - 1  # completed candles in a live fetch made 20 s after a close
DECISION_DELAY = timedelta(seconds=DEFAULT_CLOSE_DELAY_SECONDS)


@dataclass(frozen=True)
class Point:
    candle: Candle  # the completed (signal) candle
    signal: Signal | None  # None: not evaluable (window or next candle missing / invalid)
    entry_price: Decimal | None  # the next 15m candle's open
    completed_ema: Decimal | None

    @property
    def decided_at(self) -> datetime:
        return self.candle.closes_at + DECISION_DELAY

    @property
    def entry_at(self) -> datetime:
        return self.candle.closes_at


def evaluate_window(window: Sequence[Candle], next_open: Decimal) -> tuple[RuleEvaluation, MarketSnapshot]:
    """The engine's evaluation for the last candle of `window`, with the forming bar at `next_open`."""
    last = window[-1]
    forming = Candle(last.closes_at, next_open, next_open, next_open, next_open)
    snapshot = build_facts(CandleSeries(list(window), forming), last.closes_at + DECISION_DELAY)
    evaluation = evaluate(snapshot.facts, pip_size=DEFAULT_PIP_SIZE, min_room_pips=DEFAULT_MIN_ROOM_PIPS,
                          expected_candle=snapshot.expected_candle)
    return evaluation, snapshot


def replay(candles: Sequence[Candle], valid: set[datetime], window: int = WINDOW) -> list[Point]:
    """One point per candle that has a full window behind it and a next candle; invalid data -> signal None."""
    candles = sorted(candles, key=lambda c: c.opened_at)
    bad_before = [0]
    for c in candles:
        bad_before.append(bad_before[-1] + (c.opened_at not in valid))
    points = []
    for i in range(window - 1, len(candles) - 1):
        win, nxt = candles[i - window + 1: i + 1], candles[i + 1]
        contiguous = (win[-1].opened_at - win[0].opened_at == BAR * (window - 1)
                      and nxt.opened_at == win[-1].closes_at)
        clean = bad_before[i + 2] - bad_before[i - window + 1] == 0
        if not (contiguous and clean):
            points.append(Point(win[-1], None, None, None))
            continue
        evaluation, snapshot = evaluate_window(win, nxt.open)
        points.append(Point(win[-1], evaluation.signal, nxt.open, snapshot.completed_ema))
    return points
