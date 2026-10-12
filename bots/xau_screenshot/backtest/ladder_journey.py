"""Trade Journey Analysis — how far each Ladder Backtest trade got, and how it ended, read from its recorded engine
events. Pure: no I/O, no UI; nothing is simulated or recomputed outside the engine.

Every count comes from the engine's own events in each trade's final snapshot (never from exit-reason totals):

- **Booked** (executed) milestone: the engine's `book` event tagged m1 (+5.00) / m2 (TP1 +10.00), and the TP2
  +15.00 execution (`close_all` or `trail_on` tagged m3). Bookings follow the rulebook's intrabar order (adverse leg
  first), the frozen reference entry, next-minute stop activation and gap handling — they are the engine's.
- **Touched** (price) milestone: booked, or reached by price in the 1-minute candle where the engine assumed the stop
  came first (the `ambiguous` event's `touched` milestones — the only way price can reach a milestone level without a
  booking, since every other reachable milestone is booked in that minute). A milestone touched after the exit is not
  counted: the trade was closed.
- **Break-even (BE)**: the weighted-average fill price of all filled entries — the actual average entry (once +5.00 is
  booked it equals the frozen reference: pending entries are cancelled there, so nothing fills later). A stop
  "reaches BE" when a `stop_move` puts the active stop at or beyond BE on the protective side (BUY ≥ BE, SELL ≤ BE).
  A **BE exit** is a closed trade whose total realized P&L is exactly 0.0000 point-lots; separately, a **stop exit at
  BE** is a stop hit whose level equals BE exactly.
- Journeys count **closed** trades. Trades that are not closed (replay-window limit, end of data, data gap) are listed
  separately with their milestones and partial bookings; their marks are never results. Percentages of all trades use
  every simulated trade (closed + not closed) as the denominator; conditional percentages use the preceding stage.
"""
from __future__ import annotations

from collections.abc import Callable, Sequence
from dataclasses import dataclass
from decimal import Decimal

from bots.xau_screenshot.backtest.ladder_backtest import END_CLOSED, ENDS, SIDES, LadderResult, LadderTrade

ALL = "ALL"
MILESTONES = ("m1", "m2", "m3")
ZERO = Decimal(0)


@dataclass(frozen=True)
class TradeJourney:
    trade: LadderTrade
    booked: tuple[str, ...]  # executed milestones, in order
    touched: tuple[str, ...]  # price-touched milestones (booked + touched in the stop-first minute)
    break_even: Decimal | None  # weighted-average fill price of all filled entries
    stop_reached_be: bool
    exit_kind: str  # stop | close_all | ema_exit | "" (not closed)
    exit_stop_level: Decimal | None  # the stop level hit (stop exits)

    @property
    def side(self) -> str:
        return self.trade.side

    @property
    def closed(self) -> bool:
        return self.trade.end == END_CLOSED

    @property
    def realized(self) -> Decimal:
        return self.trade.final.realized

    @property
    def reason(self) -> str:
        return self.trade.exit_reason


def _break_even(trade: LadderTrade) -> Decimal | None:
    filled = [e for e in trade.final.entries if e.status == "filled"]
    qty = sum((e.qty for e in filled), ZERO)
    return sum((e.fill_price * e.qty for e in filled), ZERO) / qty if qty else None


def trade_journey(trade: LadderTrade) -> TradeJourney:
    events = trade.final.events
    booked = tuple(e.milestone for e in events if e.milestone is not None)
    touched_extra = [k for e in events if e.kind == "ambiguous" for k in e.touched]
    touched = tuple(k for k in MILESTONES if k in booked or k in touched_extra)
    be = _break_even(trade)
    sign = 1 if trade.side == "BUY" else -1
    reached = be is not None and any(e.kind == "stop_move" and (e.level - be) * sign >= 0 for e in events)
    exit_event = next((e for e in reversed(events) if e.kind in ("stop", "close_all", "ema_exit")), None)
    closed = trade.end == END_CLOSED
    return TradeJourney(trade, booked, touched, be, reached, exit_event.kind if closed and exit_event else "",
                        exit_event.level if closed and exit_event and exit_event.kind == "stop" else None)


def check(journeys: Sequence[TradeJourney]) -> list[str]:
    """Reconciliation of the event-derived journeys with the engine's own state; empty = consistent."""
    problems = []
    for j in journeys:
        f = j.trade.final
        done = tuple(k for k, m in zip(MILESTONES, f.milestones) if m.done)
        if j.booked != done:
            problems.append(f"{j.trade.signal_open}: booked {j.booked} but the snapshot marks {done}")
        if list(j.booked) != list(MILESTONES[:len(j.booked)]):
            problems.append(f"{j.trade.signal_open}: milestones out of order {j.booked}")
        if not set(j.booked) <= set(j.touched):
            problems.append(f"{j.trade.signal_open}: booked but not touched")
        if j.booked and f.reference is not None and j.break_even != f.reference:
            problems.append(f"{j.trade.signal_open}: break-even {j.break_even} ≠ frozen reference {f.reference}")
        if (f.reference is None) == bool(j.booked):
            problems.append(f"{j.trade.signal_open}: reference frozen = {f.reference is not None} but booked {j.booked}")
    return problems


# --- journeys ----------------------------------------------------------------------------------------------------------


@dataclass(frozen=True)
class Stage:
    key: str
    label: str
    test: Callable[[TradeJourney], bool]
    base: str | None  # the preceding stage (its key) for the conditional percentage; None = all closed trades


def _stop(j: TradeJourney, reason: str) -> bool:
    return j.exit_kind == "stop" and j.reason == reason


STAGES = (
    Stage("t1", "+5.00 touched by price", lambda j: "m1" in j.touched, None),
    Stage("m1", "+5.00 reached (booked)", lambda j: "m1" in j.booked, None),
    Stage("t1x", "+5.00 touched, not booked (stop assumed first in that minute)",
          lambda j: "m1" in j.touched and "m1" not in j.booked, "t1"),
    Stage("t2", "+10.00 touched by price", lambda j: "m2" in j.touched, "t1"),
    Stage("m2", "+10.00 reached (TP1 booked)", lambda j: "m2" in j.booked, "m1"),
    Stage("t2x", "+10.00 touched, not booked (stop assumed first)", lambda j: "m2" in j.touched and "m2" not in j.booked,
          "t2"),
    Stage("t3", "+15.00 touched by price", lambda j: "m3" in j.touched, "t2"),
    Stage("m3", "+15.00 reached (TP2 executed)", lambda j: "m3" in j.booked, "m2"),
    Stage("t3x", "+15.00 touched, not executed (stop assumed first)", lambda j: "m3" in j.touched and "m3" not in j.booked,
          "t3"),
    Stage("never", "never reached +5.00 → initial stop", lambda j: not j.booked and _stop(j, "Initial stop"), None),
    Stage("m1_stop1", "+5.00 → milestone 1 stop", lambda j: j.booked == ("m1",) and _stop(j, "Milestone 1 stop"), "m1"),
    Stage("m1_init", "+5.00 → initial stop (D1 kept it)", lambda j: j.booked == ("m1",) and _stop(j, "Initial stop"),
          "m1"),
    Stage("m2_stop2", "+10.00 → milestone 2 stop (before TP2)",
          lambda j: j.booked == ("m1", "m2") and _stop(j, "Milestone 2 stop"), "m2"),
    Stage("m2_stop", "+10.00 → any stop exit before TP2", lambda j: j.booked == ("m1", "m2") and j.exit_kind == "stop",
          "m2"),
    Stage("m2_init", "+10.00 → initial stop (D1 kept it)",
          lambda j: j.booked == ("m1", "m2") and _stop(j, "Initial stop"), "m2"),
    Stage("m2_m3", "TP1 → TP2", lambda j: "m2" in j.booked and "m3" in j.booked, "m2"),
    Stage("m3_close", "TP2 → Close All", lambda j: "m3" in j.booked and j.exit_kind == "close_all", "m3"),
    Stage("m3_trail", "TP2 → Trail EMA5 exit", lambda j: "m3" in j.booked and j.exit_kind == "ema_exit", "m3"),
    Stage("m3_stop", "TP2 (Trail) → stop exit", lambda j: "m3" in j.booked and j.exit_kind == "stop", "m3"),
    Stage("m3_init", "+15.00 → initial stop (D1 kept it)", lambda j: "m3" in j.booked and _stop(j, "Initial stop"),
          "m3"),
    Stage("be_stop", "protective stop moved to ≥ break-even (average entry)", lambda j: j.stop_reached_be, "m1"),
    Stage("be_exit", "exit at break-even: realized exactly 0.0000", lambda j: j.realized == 0, None),
    Stage("be_stop_exit", "stop exit exactly at break-even",
          lambda j: j.exit_stop_level is not None and j.exit_stop_level == j.break_even, None),
)


@dataclass(frozen=True)
class Row:
    key: str
    label: str
    count: int
    of_all: str
    conditional: str  # "k/n (p%)" of the preceding stage
    realized: Decimal


@dataclass(frozen=True)
class SideReport:
    side: str
    trades: int  # every simulated trade (closed + not closed): the "% of all trades" denominator
    closed: int
    rows: tuple[Row, ...]
    open_rows: tuple[tuple[str, int, tuple[str, ...], Decimal, Decimal], ...]  # end, n, booked milestones, real., mark


@dataclass(frozen=True)
class JourneyReport:
    rule_set: str
    policy: str
    tp2: str
    sides: tuple[SideReport, ...]
    problems: tuple[str, ...]  # reconciliation with the engine's own state (empty = consistent)


def _pct(k: int, n: int) -> str:
    return f"{k * 100 / n:.1f}%" if n else "n/a"


def side_report(side: str, journeys: Sequence[TradeJourney]) -> SideReport:
    closed = [j for j in journeys if j.closed]
    members = {s.key: [j for j in closed if s.test(j)] for s in STAGES}
    rows = []
    for s in STAGES:
        these = members[s.key]
        base = len(closed) if s.base is None else len(members[s.base])
        rows.append(Row(s.key, s.label, len(these), _pct(len(these), len(journeys)),
                        f"{len(these)}/{base} ({_pct(len(these), base)})", sum((j.realized for j in these), ZERO)))
    open_rows = []
    for end in ENDS[1:]:
        these = [j for j in journeys if j.trade.end == end]
        booked = tuple(f"{k} {sum(k in j.booked for j in these)}" for k in MILESTONES)
        open_rows.append((end, len(these), booked, sum((j.realized for j in these), ZERO),
                          sum((j.trade.final.unrealized for j in these), ZERO)))
    return SideReport(side, len(journeys), len(closed), tuple(rows), tuple(open_rows))


def journey_report(result: LadderResult) -> JourneyReport:
    journeys = [trade_journey(t) for t in result.trades]
    sides = tuple(side_report(s, [j for j in journeys if s == ALL or j.side == s]) for s in (ALL, *SIDES))
    v = result.version
    return JourneyReport(f"{v.id} · {v.hash}", result.config.policy, result.config.tp2, sides, tuple(check(journeys)))


DEFINITIONS = (
    "Counts come from each trade's recorded engine events, never from exit-reason totals.",
    "Booked = the engine executed the milestone (book event m1 / m2; TP2 Close All or Trail activation m3), following "
    "the rulebook's intrabar order (adverse first), frozen reference, next-minute stop activation and gap handling.",
    "Touched = booked, or reached by price in the 1-minute candle where the engine assumed the stop came first (the "
    "only unbooked touch possible: every other reachable milestone is booked in its minute). Touches after the exit "
    "are not counted.",
    "Break-even = the weighted-average fill price of all filled entries (= the frozen reference once +5.00 is booked). "
    "A stop reaches it when a stop move puts the active stop at or beyond it (BUY ≥, SELL ≤). BE exit = a closed trade "
    "with realized exactly 0.0000; stop exit at BE = a stop hit whose level equals it exactly.",
    "Journeys use closed trades; trades not closed are listed separately (their bookings and marks are not results). "
    "'% of all' = of every simulated trade; 'of the preceding stage' = conditional on the stage named in brackets.",
)


def report_text(report: JourneyReport) -> str:
    from bots.xau_screenshot.backtest.ladder_backtest import TP2_TITLES

    lines = ["TRADE JOURNEY ANALYSIS — Ladder Backtest (historical simulation, gross point-lots, no orders)",
             f"Rule set: {report.rule_set} · stop policy {report.policy} · TP2 {TP2_TITLES[report.tp2]}", "",
             "Definitions:", *(f"  - {d}" for d in DEFINITIONS), ""]
    base_label = {s.key: s.label for s in STAGES}
    for sr in report.sides:
        lines.append(f"{sr.side}: {sr.trades} trades ({sr.closed} closed)")
        lines.append(f"  {'Journey':<62}{'Count':>7}{'% of all':>10}  {'of the preceding stage':<30}{'Realized':>14}")
        for row, stage in zip(sr.rows, STAGES):
            base = "all closed" if stage.base is None else base_label[stage.base]
            lines.append(f"  {row.label:<62}{row.count:>7}{row.of_all:>10}  {row.conditional + ' [' + base[:14] + ']':<30}"
                         f"{row.realized:>+14.4f}")
        lines.append("  Not closed (not results):")
        for end, n, booked, realized, mark in sr.open_rows:
            lines.append(f"    {end}: {n} · booked {', '.join(booked)} · realized before the end {realized:+.4f} · "
                         f"unrealized mark {mark:+.4f}")
        lines.append("")
    lines.append("Reconciliation with the engine's state: " + ("consistent (every trade)" if not report.problems else
                                                             f"{len(report.problems)} problem(s)"))
    lines += [f"  ! {p}" for p in report.problems]
    return "\n".join(lines) + "\n"
