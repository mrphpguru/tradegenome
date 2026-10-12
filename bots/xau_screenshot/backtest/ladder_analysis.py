"""Ladder Backtest analysis — the dashboard's numbers, read from an existing `LadderResult`. Pure: no I/O, no UI.

Nothing here simulates a trade or recomputes an outcome: every figure is an aggregate of the engine's final
snapshots (`LadderTrade.final`), and a trade's lifecycle is the engine's own replay of that trade
(`LadderTrade.snapshots()`, the same `run_signal` call, checked to end in the recorded final snapshot).

Incomplete trades (not closed: a replay-window limit, the end of the data, or a data gap) are never counted as
realized results: their partial bookings are reported as "realized before the replay ended" and their open lots as
an unrealized mark, both separately from the closed trades. The cumulative curve uses closed trades only, in the
order their exits happened.
"""
from __future__ import annotations

import bisect
from collections import Counter
from collections.abc import Iterable, Sequence
from dataclasses import dataclass, field
from datetime import date, datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.backtest.history import validation_lines
from bots.xau_screenshot.backtest.ladder import Event, Snapshot
from bots.xau_screenshot.backtest.ladder_backtest import (
    END_CLOSED,
    ENDS,
    EXIT_REASONS,
    SIDES,
    LadderData,
    LadderResult,
    LadderTrade,
)
from bots.xau_screenshot.market_data.candles import BAR, Candle

ALL = "ALL"
MINUTE = timedelta(minutes=1)
ZERO = Decimal(0)


def pl(value: Decimal) -> str:
    """Point-lots exactly as the text report writes them."""
    return f"{value:+.4f}"


def pct(k: int, n: int) -> str:
    return f"{k * 100 / n:.1f}%" if n else "n/a"


# --- summary ------------------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Group:
    """One set of trades (ALL / BUY / SELL / a filled quantity)."""

    name: str
    trades: int
    closed: int
    wins: int
    losses: int
    realized_closed: Decimal  # closed trades only
    realized_open: Decimal  # bookings of trades that are not closed (realized before their replay ended)
    unrealized_open: Decimal  # the open lots of trades that are not closed, marked at their last verified close

    @property
    def not_closed(self) -> int:
        return self.trades - self.closed

    @property
    def win_rate(self) -> str:
        return pct(self.wins, self.closed)

    @property
    def mean_closed(self) -> Decimal | None:
        return self.realized_closed / self.closed if self.closed else None

    @property
    def realized_total(self) -> Decimal:
        return self.realized_closed + self.realized_open


def group(name: str, trades: Iterable[LadderTrade]) -> Group:
    trades = list(trades)
    closed = [t for t in trades if t.end == END_CLOSED]
    other = [t for t in trades if t.end != END_CLOSED]
    return Group(name, len(trades), len(closed), sum(t.final.realized > 0 for t in closed),
                 sum(t.final.realized < 0 for t in closed), sum((t.final.realized for t in closed), ZERO),
                 sum((t.final.realized for t in other), ZERO), sum((t.final.unrealized for t in other), ZERO))


@dataclass(frozen=True)
class ExitRow:
    label: str
    closed: bool  # False: an incomplete-trade end type (never mixed with the closed exit reasons)
    count: int
    share: str  # of closed trades (closed rows) or of all trades (incomplete rows)
    realized: Decimal
    unrealized: Decimal = ZERO


def exit_rows(trades: Sequence[LadderTrade]) -> list[ExitRow]:
    closed = [t for t in trades if t.end == END_CLOSED]
    reasons = Counter(t.exit_reason for t in closed)
    rows = [ExitRow(r, True, reasons.get(r, 0), pct(reasons.get(r, 0), len(closed)),
                    sum((t.final.realized for t in closed if t.exit_reason == r), ZERO))
            for r in [*EXIT_REASONS, *sorted(set(reasons) - set(EXIT_REASONS))]]
    for end in ENDS[1:]:
        these = [t for t in trades if t.end == end]
        rows.append(ExitRow(end, False, len(these), pct(len(these), len(trades)),
                            sum((t.final.realized for t in these), ZERO), sum((t.final.unrealized for t in these), ZERO)))
    return rows


@dataclass(frozen=True)
class Summary:
    rule_set: str  # "v1.0 · 4f12017437a9"
    label: str  # stop policy · TP2
    all: Group
    sides: tuple[Group, ...]
    fills: tuple[Group, ...]
    exits: tuple[ExitRow, ...]
    ends: dict
    gap_fills: int
    ambiguous_minutes: int
    ambiguous_trades: int


def fill_levels(rules) -> tuple[Decimal, ...]:
    """The position sizes a trade can end with: E1, E1 + E2, E1 + E2 + E3 (from the rule set)."""
    return rules.e1_qty, rules.e1_qty + rules.e2_qty, rules.max_qty


def summarize(result: LadderResult) -> Summary:
    trades = result.trades
    v = result.version
    return Summary(f"{v.id} · {v.hash}", result.label, group(ALL, trades),
                   tuple(group(s, (t for t in trades if t.side == s)) for s in SIDES),
                   tuple(group(f"{q} lots", (t for t in trades if t.final.filled_qty == q))
                         for q in fill_levels(result.data.rules)),
                   tuple(exit_rows(trades)), {e: sum(t.end == e for t in trades) for e in ENDS},
                   sum(t.gap_fill for t in trades if t.end == END_CLOSED), sum(t.final.ambiguous for t in trades),
                   sum(t.final.ambiguous > 0 for t in trades))


def data_quality(result: LadderResult) -> list[str]:
    d = result.data
    period = (f"{result.first_candle:%Y-%m-%d %H:%M} → {result.last_candle:%Y-%m-%d %H:%M}"
              if result.first_candle else "none")
    s = summarize(result)
    lines = [f"Data: {d.source}" + (f"; as of {d.as_of:%Y-%m-%d %H:%M}" if d.as_of else ""),
             f"Signal period: {period} · candles evaluated {result.evaluated}, not evaluable (data) "
             f"{result.not_evaluable}, WAIT {result.waits}",
             *validation_lines(d.validation),
             f"Verified 1-minute bars used: {len(d.minutes)} (only minutes inside 15-minute candles that passed every "
             "check, including 1m→15m parity)",
             f"Ambiguous 1-minute candles: {s.ambiguous_minutes} in {s.ambiguous_trades} trades (order inside the "
             "minute unknown: adverse first)",
             f"Stops filled at a gapped 1-minute open: {s.gap_fills}",
             "Incomplete replays: " + ", ".join(f"{e} {n}" for e, n in s.ends.items() if e != END_CLOSED),
             "Signals skipped while a trade was open: " + ", ".join(f"{k} {n}" for k, n in result.skipped_open.items()),
             "Refused by the stop policy: " + ", ".join(f"{k} {n}" for k, n in result.refused.items())]
    return lines


# --- cumulative realized P&L and drawdown ----------------------------------------------------------------------------------


@dataclass(frozen=True)
class EquityPoint:
    at: datetime  # the exit time (realization)
    trade: LadderTrade
    realized: Decimal
    cumulative: Decimal
    drawdown: Decimal  # cumulative − the running peak (≤ 0); the peak starts at 0


@dataclass(frozen=True)
class Equity:
    side: str
    points: tuple[EquityPoint, ...]
    excluded: tuple[LadderTrade, ...]  # not closed: never part of the realized curve

    @property
    def total(self) -> Decimal:
        return self.points[-1].cumulative if self.points else ZERO

    @property
    def max_drawdown(self) -> Decimal:
        return min((p.drawdown for p in self.points), default=ZERO)


def equity(trades: Sequence[LadderTrade], side: str = ALL) -> Equity:
    chosen = [t for t in trades if side == ALL or t.side == side]
    closed = sorted((t for t in chosen if t.end == END_CLOSED), key=lambda t: (t.exit_at, t.signal_open))
    points, cum, peak = [], ZERO, ZERO
    for t in closed:
        cum += t.final.realized
        peak = max(peak, cum)
        points.append(EquityPoint(t.exit_at, t, t.final.realized, cum, cum - peak))
    return Equity(side, tuple(points), tuple(t for t in chosen if t.end != END_CLOSED))


# --- trade explorer -----------------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class TradeFilter:
    side: str = ALL  # ALL | BUY | SELL
    reason: str = ALL  # ALL | an exit reason | an incomplete end type
    filled: str = ALL  # ALL | a filled quantity, e.g. "0.30" (see fill_levels)
    start: date | None = None  # signal candle close date, inclusive
    end: date | None = None
    pnl: str = ALL  # ALL | "winners" | "losers" (closed trades) | "not closed"


def outcome_label(t: LadderTrade) -> str:
    return t.exit_reason if t.end == END_CLOSED else t.end


def filter_trades(trades: Iterable[LadderTrade], f: TradeFilter) -> list[LadderTrade]:
    out = []
    for t in trades:
        day = t.input.signal.closes_at.date()
        if f.side != ALL and t.side != f.side:
            continue
        if f.reason != ALL and outcome_label(t) != f.reason:
            continue
        if f.filled != ALL and t.final.filled_qty != Decimal(f.filled):
            continue
        if (f.start and day < f.start) or (f.end and day > f.end):
            continue
        closed = t.end == END_CLOSED
        if f.pnl == "winners" and not (closed and t.final.realized > 0):
            continue
        if f.pnl == "losers" and not (closed and t.final.realized < 0):
            continue
        if f.pnl == "not closed" and closed:
            continue
        out.append(t)
    return out


SORT_KEYS = {
    "date": lambda t: t.signal_open,
    "side": lambda t: (t.side, t.signal_open),
    "reason": lambda t: (outcome_label(t), t.signal_open),
    "filled": lambda t: (t.final.filled_qty, t.signal_open),
    "realized": lambda t: (t.final.realized, t.signal_open),
}


def sort_trades(trades: Iterable[LadderTrade], key: str = "date", descending: bool = False) -> list[LadderTrade]:
    return sorted(trades, key=SORT_KEYS[key], reverse=descending)


# --- one trade's lifecycle (the engine's own replay) -----------------------------------------------------------------------


class LifecycleError(RuntimeError):
    """The replay did not end in the trade's recorded final snapshot (never shown as if it did)."""


@dataclass(frozen=True)
class Level:
    """A horizontal price level. `actual` False = a level calculated by the rules (a plan or reference line), not an
    executed event."""

    name: str
    price: Decimal
    kind: str  # entry | stop | reference | milestone
    start: datetime
    end: datetime
    actual: bool = False


@dataclass(frozen=True)
class Marker:
    """An executed engine event at its time and price (actual)."""

    at: datetime
    price: Decimal
    kind: str  # fill | book | cancel | stop_move | stop_keep | proposed | stop | gap | close_all | ema_exit | trail_on
    label: str
    qty: Decimal | None = None


@dataclass(frozen=True)
class StopStep:
    """The active protective stop over [start, end) — engine state (a move applies from the next minute)."""

    start: datetime
    end: datetime
    level: Decimal
    label: str


@dataclass
class Lifecycle:
    trade: LadderTrade
    snapshots: list[Snapshot]
    candles: list[Candle]  # context before the signal, the trade's candles, and a few after its end
    ema: dict  # candle open -> completed EMA5 (its own 299-candle window)
    signal_open: datetime
    entry_at: datetime
    end_at: datetime
    levels: list[Level] = field(default_factory=list)
    markers: list[Marker] = field(default_factory=list)
    stops: list[StopStep] = field(default_factory=list)
    events: tuple[Event, ...] = ()
    minutes: list = field(default_factory=list)  # the verified 1-minute bars the engine replayed (entry → end, + after)

    @property
    def final(self) -> Snapshot:
        return self.snapshots[-1]


def _end_time(trade: LadderTrade, final: Snapshot) -> datetime:
    if trade.exit_at is not None:
        return trade.exit_at
    return final.candle_open + BAR if final.index else trade.entry_at


def lifecycle(trade: LadderTrade, data: LadderData, before: int = 12, after: int = 4,
              minutes_after: int = 10, max_minutes: int = 360) -> Lifecycle:
    snaps = trade.snapshots()
    if snaps[-1] != trade.final:
        raise LifecycleError("The replay of this trade did not reproduce its recorded result — not shown.")
    final = snaps[-1]
    inp = trade.input
    context = data.context(inp.signal.opened_at, before)
    later = list(inp.candles)
    shown = final.index + after  # the trade's candles plus a few after its end (marked on the chart)
    candles = context + later[:shown]
    end_at = _end_time(trade, final)
    bars, t = [], trade.entry_at
    stop_at = min(end_at + MINUTE * minutes_after, trade.entry_at + MINUTE * max_minutes)
    while t < stop_at:
        bar = inp.minutes.get(t)
        if bar is None and t >= end_at:
            break
        if bar is not None:
            bars.append(bar)
        t += MINUTE
    lc = Lifecycle(trade, snaps, candles, {c.opened_at: data.emas.get(c.opened_at) for c in candles},
                   inp.signal.opened_at, trade.entry_at, end_at, minutes=bars, events=final.events)
    plan = final.stop_plan
    for e in final.entries:
        lc.levels.append(Level(f"E{e.number} {e.price} (plan)", e.price, "entry", trade.entry_at, end_at))
    lc.levels.append(Level(f"initial stop {plan.selected} ({plan.title})", plan.selected, "stop", trade.entry_at,
                           end_at))
    if final.reference is not None:
        frozen_at = next(ev.at for ev in final.events if ev.kind == "book")
        lc.levels.append(Level(f"reference {final.reference.quantize(Decimal('0.01'))} (frozen)", final.reference,
                               "reference", frozen_at, end_at))
    for m in final.milestones:
        if m.level is not None:
            basis = "from the frozen reference" if final.reference is not None else "from the average entry"
            lc.levels.append(Level(f"{m.label} {m.level.quantize(Decimal('0.01'))} ({basis})", m.level, "milestone",
                                   trade.entry_at, end_at))
    # the active stop over time, from the engine's own stop events (a move applies from the next minute)
    current, label, since = plan.selected, "initial stop", trade.entry_at
    for ev in final.events:
        if ev.kind == "stop_move":
            effective = ev.at + MINUTE
            lc.stops.append(StopStep(since, effective, current, label))
            current, since = ev.level, effective
            label = ev.text.split(" stop:")[0].lower() + " stop"
    lc.stops.append(StopStep(since, end_at, current, label))
    for ev in final.events:
        if ev.kind == "fill":
            lc.markers.append(Marker(ev.at, ev.price, "fill", f"E{ev.entry} filled {ev.qty} @ {ev.price}", ev.qty))
        elif ev.kind == "cancel":
            lc.markers.append(Marker(ev.at, ev.price, "cancel", f"E{ev.entry} cancelled", ev.qty))
        elif ev.kind == "book":
            lc.markers.append(Marker(ev.at, ev.price, "book", f"booked {ev.qty} @ {ev.price}", ev.qty))
        elif ev.kind in ("stop_move", "stop_keep"):
            lc.markers.append(Marker(ev.at, ev.proposed, "proposed", f"proposed stop {ev.proposed}"))
            lc.markers.append(Marker(ev.at, ev.active, ev.kind,
                                     f"active {ev.active} → {'moves' if ev.kind == 'stop_move' else 'kept (D1)'}"))
        elif ev.kind == "stop":
            gap = ev.level is not None and ev.price != ev.level
            lc.markers.append(Marker(ev.at, ev.price, "gap" if gap else "stop",
                                     f"stop {ev.level} {'gapped, filled at the open ' if gap else 'hit '}{ev.price} · "
                                     f"{ev.qty} closed", ev.qty))
        elif ev.kind in ("close_all", "ema_exit", "trail_on"):
            lc.markers.append(Marker(ev.at, ev.price, ev.kind, f"{ev.kind.replace('_', ' ')} {ev.qty} @ {ev.price}",
                                     ev.qty))
    return lc


def event_lines(lc: Lifecycle) -> list[str]:
    """Every recorded engine event, in order: time · kind · price · quantity · text."""
    out = []
    for ev in lc.events:
        price = "" if ev.price is None else f" {ev.price}"
        qty = "" if ev.qty is None else f" · {ev.qty} lots"
        out.append(f"{ev.at:%m-%d %H:%M}  {ev.kind}{price}{qty} — {ev.text}")
    return out


def time_index(candles: Sequence, at: datetime, step: timedelta = BAR) -> float:
    """Horizontal position of a time on a chart of `candles` (bar i spans [i, i + 1); `step` = the bar length)."""
    opens = [c.opened_at for c in candles]
    i = bisect.bisect_right(opens, at) - 1
    if i < 0:
        return 0.0
    return i + min(1.0, (at - opens[i]) / step)


def spread_labels(ys: Sequence[float], gap: float, top: float, bottom: float) -> list[float]:
    """Label positions near `ys` (same order) that are at least `gap` apart and inside [top, bottom]."""
    order = sorted(range(len(ys)), key=lambda i: ys[i])
    placed = [0.0] * len(ys)
    last = top - gap
    for i in order:
        placed[i] = max(ys[i], last + gap)
        last = placed[i]
    overflow = last - bottom
    if overflow > 0:  # shift the whole stack up, keeping the gaps
        for i in order:
            placed[i] = max(top, placed[i] - overflow)
    return placed
