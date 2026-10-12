"""The one door into the canonical ladder engine (`backtest/ladder.py`), shared by the Trade Simulator and the Ladder
Backtest. Both build a `SignalInput` and call `run_signal`; neither path contains a ladder rule of its own.

Also shared: EMA5 per candle (the engine's `ema()` over that candle's own 299-candle window — no later close) and
the verified-minute filter (only 1-minute bars inside 15-minute candles that passed every check, incl. 1m→15m parity).
"""
from __future__ import annotations

from collections.abc import Iterable, Mapping, Sequence
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, FIXED, Snapshot, simulate
from bots.xau_screenshot.backtest.replay import WINDOW
from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.model import RuleSet
from bots.xau_screenshot.market_data.candles import BAR, Candle, ema


def bar_open(t: datetime) -> datetime:
    """The 15-minute candle a minute belongs to."""
    return t.replace(minute=t.minute - t.minute % 15, second=0, microsecond=0)


def verified_minutes(minutes: Mapping[datetime, object], valid: set[datetime]) -> dict[datetime, object]:
    """Only the minutes inside fully verified 15-minute candles."""
    return {t: b for t, b in minutes.items() if bar_open(t) in valid}


class WindowEma:
    """Completed EMA5 per candle, each from its own WINDOW-candle history (computed on first use, then kept)."""

    def __init__(self, completed: Sequence[Candle], window: int = WINDOW) -> None:
        self.completed = list(completed)
        self.window = window
        self.index = {c.opened_at: i for i, c in enumerate(self.completed)}
        self._values: dict[datetime, Decimal | None] = {}

    def get(self, opened_at: datetime, default=None):
        if opened_at not in self._values:
            i = self.index.get(opened_at)
            value = None
            if i is not None and i >= self.window - 1:
                win = self.completed[i - self.window + 1: i + 1]
                if win[-1].opened_at - win[0].opened_at == BAR * (self.window - 1):
                    values = ema([k.close for k in win])
                    value = values[-1] if values else None
            self._values[opened_at] = value
        value = self._values[opened_at]
        return default if value is None else value


def window_emas(completed: Sequence[Candle], opens: Iterable[datetime]) -> dict[datetime, Decimal]:
    table = WindowEma(completed)
    return {t: v for t in opens if (v := table.get(t)) is not None}


@dataclass(frozen=True)
class SignalInput:
    """Everything the engine needs for one historical signal."""

    side: str  # BUY | SELL
    signal: Candle  # the completed signal candle
    entry_price: Decimal  # the next 15-minute candle's open
    structural: Decimal | None  # the six-rule engine's structural swing stop for this signal
    candles: tuple[Candle, ...]  # 15-minute candles after the signal (chronological)
    minutes: Mapping[datetime, object]  # verified 1-minute bars only
    emas: object  # anything with .get(candle open) -> completed EMA5

    def ema_at(self, opened_at: datetime) -> Decimal | None:
        return self.emas.get(opened_at)


def run_signal(inp: SignalInput, mode: str = CLOSE_ALL, policy: str = FIXED,
               manual: Decimal | None = None, *, rules: RuleSet = V1) -> list[Snapshot]:
    """The canonical engine for one signal under `rules` (production callers pass the active or a pinned rulebook
    version's rules). StopPolicyError when the stop policy cannot be applied."""
    return simulate(inp.side, inp.signal.opened_at, inp.signal.close, inp.entry_price, inp.structural,
                    list(inp.candles), inp.minutes, inp.ema_at, mode, policy=policy, manual=manual, rules=rules)
