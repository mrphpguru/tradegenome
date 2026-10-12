"""Ladder Backtest — every historical signal through the canonical ladder engine (`backtest/ladder.py`), the same
engine the Trade Simulator replays, via the same door (`ladder_inputs.run_signal`), under ONE pinned rulebook version
(its rules decide the Rule 5 room of the replayed signals and every trade-management rule). No rule lives here.

Not the LEGACY Phase 1 pip strategy (`backtest/simulate.py`, v0): a different strategy; never equivalent.

- Signals: the six-rule engine replayed (`replay.replay`, 299-candle window, next open as entry) with the pinned
  version's room.
- Data: only 1-minute bars inside fully verified 15-minute candles (the simulator's policy). The Phase 1 Backtest
  uses every clean 1-minute bar, including those of candles that fail the 1m→15m parity check; that is unchanged.
- One position at a time: a signal decided while a ladder trade is still open is counted and skipped. A trade still
  open at its replay-window limit (rulebook: 14 days) blocks signals until that limit; one still open at the end of
  the data blocks the rest; an incomplete replay (a data gap) blocks signals until the gap — after it the true state
  is unknown.
- A stop policy that cannot be applied to a signal (Structural / Wider without a valid structural stop) refuses that
  signal: counted, never replaced by another policy. Manual stops are per signal and exist only in the simulator.
"""
from __future__ import annotations

import bisect
from collections import Counter
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import BACKTEST_DIR, Validation, load_cache, validate, validation_lines
from bots.xau_screenshot.backtest.ladder import (
    CLOSE_ALL,
    CLOSED,
    FIXED,
    INCOMPLETE,
    STOP_INITIAL,
    STOP_M1,
    STOP_M2,
    STRUCTURAL,
    TRAIL,
    WIDER,
    Snapshot,
    StopPolicyError,
    horizon,
    plan_stop,
    policy_title,
)
from bots.xau_screenshot.backtest.ladder_inputs import SignalInput, WindowEma, run_signal, verified_minutes
from bots.xau_screenshot.backtest.replay import Point, replay
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.models import Signal
from bots.xau_screenshot.rulebook.model import RuleSet
from bots.xau_screenshot.rulebook.store import BUILTIN, Version

LADDER_DIR = BACKTEST_DIR / "ladder_reports"
BATCH_POLICIES = (FIXED, STRUCTURAL, WIDER)
TP2_TITLES = {CLOSE_ALL: "Close All", TRAIL: "Trail"}
SIDES = ("BUY", "SELL")
MINUTE = timedelta(minutes=1)

END_CLOSED = "closed"
END_HORIZON = "still open — replay-window limit"
END_DATA = "still open — end of data"
END_INCOMPLETE = "incomplete — data gap"
ENDS = (END_CLOSED, END_HORIZON, END_DATA, END_INCOMPLETE)
EXIT_REASONS = ("Initial stop", "Milestone 1 stop", "Milestone 2 stop", "Milestone 2 stop after TP2 (Trail)",
                "TP2 Close All", "Trail EMA5 exit")
_STOP_NAMES = {STOP_INITIAL: "Initial stop", STOP_M1: "Milestone 1 stop", STOP_M2: "Milestone 2 stop"}
_FOREVER = datetime.max.replace(tzinfo=None)


@dataclass(frozen=True)
class LadderConfig:
    policy: str = FIXED
    tp2: str = CLOSE_ALL

    def __post_init__(self) -> None:
        if self.policy not in BATCH_POLICIES:
            raise ValueError(f"Stop policy {self.policy!r} is not available in the Ladder Backtest "
                             f"(choose {', '.join(BATCH_POLICIES)}; a manual stop is per signal — use the simulator)")
        if self.tp2 not in TP2_TITLES:
            raise ValueError(f"TP2 choice {self.tp2!r} must be {CLOSE_ALL} or {TRAIL}")

    def label_for(self, rules: RuleSet) -> str:
        return f"Stop policy {policy_title(self.policy, rules)} · TP2 {TP2_TITLES[self.tp2]}"

    @property
    def slug(self) -> str:
        return f"{self.policy}_{self.tp2}"


@dataclass(frozen=True)
class LadderTrade:
    input: SignalInput
    config: LadderConfig
    final: Snapshot  # the engine's last snapshot
    steps: int
    entry_at: datetime
    end: str  # one of ENDS
    exit_reason: str  # one of EXIT_REASONS ("" unless closed)
    exit_at: datetime | None
    gap_fill: bool  # the stop was already passed at a 1-minute open and filled at that open
    rules: RuleSet  # the pinned rulebook version's rules this trade ran under

    @property
    def side(self) -> str:
        return self.input.side

    @property
    def signal_open(self) -> datetime:
        return self.input.signal.opened_at

    def snapshots(self) -> list[Snapshot]:
        """The full replay, recomputed by the same engine call (deterministic)."""
        return run_signal(self.input, self.config.tp2, self.config.policy, rules=self.rules)


@dataclass
class LadderData:
    """Validated history and replayed signals — prepared once, reused for every configuration."""

    candles: list[Candle]
    validation: Validation
    minutes: dict  # verified 1-minute bars only
    points: list[Point]
    emas: WindowEma
    source: str
    as_of: datetime | None = None
    version: Version = BUILTIN  # the pinned rulebook version (signals were replayed with its room)
    _opens: list[datetime] = field(default_factory=list)

    def __post_init__(self) -> None:
        self.candles = sorted(self.candles, key=lambda c: c.opened_at)
        self._opens = [c.opened_at for c in self.candles]

    @property
    def rules(self) -> RuleSet:
        return self.version.rules

    def signal_input(self, point: Point) -> SignalInput:
        lo = bisect.bisect_left(self._opens, point.entry_at)
        hi = bisect.bisect_left(self._opens, point.entry_at + horizon(self.rules))
        return SignalInput(point.signal.value, point.candle, point.entry_price, point.structural,
                           tuple(self.candles[lo:hi]), self.minutes, self.emas)

    def context(self, signal_open: datetime, before: int = 30) -> list[Candle]:
        i = bisect.bisect_left(self._opens, signal_open)
        return self.candles[max(0, i - before): i + 1]


@dataclass
class LadderResult:
    config: LadderConfig
    data: LadderData
    trades: list[LadderTrade] = field(default_factory=list)
    signals: dict[str, int] = field(default_factory=lambda: dict.fromkeys(SIDES, 0))
    skipped_open: dict[str, int] = field(default_factory=lambda: dict.fromkeys(SIDES, 0))
    refused: dict[str, int] = field(default_factory=lambda: dict.fromkeys(SIDES, 0))
    refused_reasons: Counter = field(default_factory=Counter)
    evaluated: int = 0
    not_evaluable: int = 0
    waits: int = 0
    first_candle: datetime | None = None
    last_candle: datetime | None = None

    @property
    def version(self) -> Version:
        return self.data.version

    @property
    def label(self) -> str:
        return self.config.label_for(self.data.rules)


def prepare(rows15: list[dict], rows1: list[dict], as_of: datetime | None = None, source: str = "rows",
            progress: Callable[[str, int, int], None] | None = None, *, version: Version = BUILTIN) -> LadderData:
    """Validate the history and replay the signals under `version` (pinned for every run on this data)."""
    if progress:
        progress("Validating the history", 0, 1)
    v, candles, minutes = validate(rows15, rows1, as_of)
    step = (lambda done, total: progress("Replaying the six-rule engine", done, total)) if progress else None
    points = replay(candles, v.valid, progress=step, min_room=version.rules.min_room)
    return LadderData(candles, v, verified_minutes(minutes, v.valid), points, WindowEma(candles), source, as_of,
                      version)


def prepare_cache(cache_dir: Path = BACKTEST_DIR, progress: Callable[[str, int, int], None] | None = None, *,
                  version: Version = BUILTIN) -> LadderData:
    if progress:
        progress("Reading the backtest cache", 0, 1)
    rows15, rows1, meta = load_cache(cache_dir)
    as_of = min(datetime.fromisoformat(meta[r]["to"]) for r in ("15", "1"))
    return prepare(rows15, rows1, as_of, f"backtest cache (downloaded {meta['15']['downloaded_at'][:16]})", progress,
                   version=version)


def classify(final: Snapshot) -> tuple[str, str, datetime | None, bool]:
    """(end, exit reason, exit time, gap fill) from the engine's final snapshot."""
    gap = any(e.kind == "stop" and "(gap)" in e.text for e in final.events)
    if final.status == CLOSED:
        ev = next(e for e in reversed(final.events) if e.kind in ("stop", "close_all", "ema_exit"))
        if ev.kind == "close_all":
            return END_CLOSED, "TP2 Close All", ev.at + MINUTE, gap
        if ev.kind == "ema_exit":
            return END_CLOSED, "Trail EMA5 exit", ev.at, gap
        name = _STOP_NAMES[final.stop_label]
        return END_CLOSED, name + (" after TP2 (Trail)" if final.trailing else ""), ev.at + MINUTE, gap
    if final.status == INCOMPLETE:
        return END_INCOMPLETE, "", None, gap
    return (END_HORIZON if "-day replay limit" in final.events[-1].text else END_DATA), "", None, gap


def _busy_until(trade: LadderTrade) -> datetime:
    if trade.end == END_CLOSED:
        return trade.exit_at
    if trade.end == END_HORIZON:
        return trade.entry_at + horizon(trade.rules)
    if trade.end == END_INCOMPLETE:
        return trade.final.events[-1].at
    return _FOREVER.replace(tzinfo=trade.entry_at.tzinfo)


def run_points(data: LadderData, config: LadderConfig,
               progress: Callable[[str, int, int], None] | None = None) -> LadderResult:
    result = LadderResult(config, data)
    points = sorted(data.points, key=lambda p: p.candle.opened_at)
    busy_until: datetime | None = None
    for n, p in enumerate(points):
        if progress and n % 500 == 0:
            progress("Running the ladder engine", n, len(points))
        if p.signal is None:
            result.not_evaluable += 1
            continue
        result.evaluated += 1
        result.first_candle = result.first_candle or p.candle.opened_at
        result.last_candle = p.candle.opened_at
        if p.signal is Signal.WAIT:
            result.waits += 1
            continue
        side = p.signal.value
        result.signals[side] += 1
        if busy_until is not None and p.decided_at < busy_until:
            result.skipped_open[side] += 1
            continue
        inp = data.signal_input(p)
        try:
            snaps = run_signal(inp, config.tp2, config.policy, rules=data.rules)
        except StopPolicyError:
            result.refused[side] += 1
            note = plan_stop(side, inp.entry_price, inp.structural, rules=data.rules).structural_note
            result.refused_reasons[f"structural stop {note.split(' —')[0].split(' (')[0]}"] += 1
            continue
        final = snaps[-1]
        end, reason, exit_at, gap = classify(final)
        trade = LadderTrade(inp, config, final, final.index, p.entry_at, end, reason, exit_at, gap, data.rules)
        result.trades.append(trade)
        busy_until = _busy_until(trade)
    return result


def realized(trades: list[LadderTrade]) -> Decimal:
    return sum((t.final.realized for t in trades), Decimal(0))


def unrealized(trades: list[LadderTrade]) -> Decimal:
    return sum((t.final.unrealized for t in trades), Decimal(0))
