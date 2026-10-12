"""The Ladder Backtest in plain trading language — the Summary's headline, BUY vs SELL, trade-journey funnel and
entry-ladder tables, and a few descriptive sentences. Pure: no I/O, no UI.

Everything is read from the existing outputs — `ladder_analysis` (the run's trades and their final snapshots) and
`ladder_journey` (the trades' recorded engine events). Nothing is simulated or recomputed here. The sentences describe
what happened (counts, shares, point-lots); they never say why a trade won or lost.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal

from bots.xau_screenshot.backtest import ladder_analysis as A
from bots.xau_screenshot.backtest import ladder_journey as J
from bots.xau_screenshot.backtest.ladder_backtest import TP2_TITLES, LadderResult

ZERO = Decimal(0)


def pl(value: Decimal) -> str:
    return f"{value:+,.2f}"


def share(k: int, n: int) -> str:
    return f"{k * 100 / n:.1f}%" if n else "n/a"


@dataclass(frozen=True)
class Headline:
    rule_set: str
    configuration: str
    period: str
    source: str
    trades: int
    closed: int
    incomplete: int
    realized: Decimal  # closed trades
    wins: int
    win_rate: str
    average: Decimal | None
    max_drawdown: Decimal  # closed trades in exit order, from the running peak
    incomplete_realized: Decimal
    incomplete_mark: Decimal


@dataclass(frozen=True)
class SideRow:
    side: str
    closed: int
    wins: int
    win_rate: str
    average: Decimal | None
    realized: Decimal
    max_drawdown: Decimal
    incomplete: int


@dataclass(frozen=True)
class Step:
    """One line of the journey funnel (closed trades)."""

    label: str
    count: int
    of_base: str  # "k of n (p%)"
    realized: Decimal
    level: int  # indentation: 0 = a milestone reached, 1 = what happened next


@dataclass(frozen=True)
class LadderRow:
    lots: str  # "0.30" …
    entries: str  # "E1 only" …
    closed: int
    wins: int
    win_rate: str
    average: Decimal | None
    realized: Decimal


@dataclass(frozen=True)
class Story:
    headline: Headline
    sides: tuple[SideRow, ...]
    funnel: tuple[Step, ...]
    touches: tuple[tuple[str, int, int, int], ...]  # milestone, touched, booked, touched only
    ladder: tuple[LadderRow, ...]
    sentences: tuple[str, ...]
    definitions: tuple[str, ...]


def _rows(result: LadderResult, side: str = J.ALL) -> dict[str, J.Row]:
    report = J.journey_report(result)
    sr = next(s for s in report.sides if s.side == side)
    return {r.key: r for r in sr.rows}


def _of(k: int, n: int) -> str:
    return f"{k:,} of {n:,} ({share(k, n)})"


def story(result: LadderResult) -> Story:
    s = A.summarize(result)
    a = s.all
    eq = A.equity(result.trades)
    rules = result.data.rules
    period = (f"{result.first_candle:%Y-%m-%d %H:%M} → {result.last_candle:%Y-%m-%d %H:%M}" if result.first_candle
              else "none")
    d = result.data
    headline = Headline(
        s.rule_set, f"{s.label} (Fixed = {rules.initial_stop:.2f} from E1)" if result.config.policy == "fixed"
        else s.label, period, d.source + (f", as of {d.as_of:%Y-%m-%d %H:%M}" if d.as_of else ""),
        a.trades, a.closed, a.not_closed, a.realized_closed, a.wins, a.win_rate, a.mean_closed, eq.max_drawdown,
        a.realized_open, a.unrealized_open)
    sides = tuple(SideRow(g.name, g.closed, g.wins, g.win_rate, g.mean_closed, g.realized_closed,
                          A.equity(result.trades, g.name).max_drawdown, g.not_closed) for g in s.sides)

    r = _rows(result)
    closed = a.closed
    m1, m2, m3 = r["m1"].count, r["m2"].count, r["m3"].count
    funnel = [
        Step(f"Never reached +{rules.m1_points:.2f} → initial stop", r["never"].count, _of(r["never"].count, closed),
             r["never"].realized, 0),
        Step(f"Reached +{rules.m1_points:.2f} ({rules.m1_book_pct}% booked)", m1, _of(m1, closed), r["m1"].realized, 0),
        Step(f"then came back to the milestone 1 stop (reference {rules.m1_stop:+.2f})", r["m1_stop1"].count,
             _of(r["m1_stop1"].count, m1), r["m1_stop1"].realized, 1),
        Step("then closed at the initial stop (a tighter initial stop was kept)", r["m1_init"].count,
             _of(r["m1_init"].count, m1), r["m1_init"].realized, 1),
        Step(f"Reached TP1 +{rules.m2_points:.2f} (another {rules.m2_book_pct}% booked)", m2, _of(m2, m1), r["m2"].realized, 0),
        Step(f"then came back to the milestone 2 stop (reference {rules.m2_stop:+.2f})", r["m2_stop2"].count,
             _of(r["m2_stop2"].count, m2), r["m2_stop2"].realized, 1),
        Step(f"Reached TP2 +{rules.m3_points:.2f} ({TP2_TITLES[result.config.tp2]})", m3, _of(m3, m2),
             r["m3"].realized, 0),
        Step("then closed all at TP2", r["m3_close"].count, _of(r["m3_close"].count, m3), r["m3_close"].realized, 1),
        Step("then the trail exited on a 15-minute close across EMA5", r["m3_trail"].count,
             _of(r["m3_trail"].count, m3), r["m3_trail"].realized, 1),
        Step("then the trail was stopped out", r["m3_stop"].count, _of(r["m3_stop"].count, m3), r["m3_stop"].realized,
             1),
    ]
    trail = result.config.tp2 == "trail"
    impossible = {"then closed all at TP2"} if trail else {"then the trail exited on a 15-minute close across EMA5",
                                                            "then the trail was stopped out"}
    kept = "then closed at the initial stop (a tighter initial stop was kept)"  # D1: only shown when it happened
    funnel = [step for step in funnel if step.label not in impossible and not (step.label == kept and not step.count)]
    touches = tuple((f"+{pts:.2f}", r[t].count, r[m].count, r[x].count) for pts, t, m, x in (
        (rules.m1_points, "t1", "m1", "t1x"), (rules.m2_points, "t2", "m2", "t2x"),
        (rules.m3_points, "t3", "m3", "t3x")))
    names = ("E1 only", "E1 + E2", "E1 + E2 + E3")
    ladder = tuple(LadderRow(str(q), n, g.closed, g.wins, g.win_rate, g.mean_closed, g.realized_closed)
                   for q, n, g in zip(A.fill_levels(rules), names, s.fills))

    sentences = [
        f"{closed:,} trades closed" + (f"; {a.not_closed} did not close (the replay ended early) and are not counted "
                                       "as results" if a.not_closed else "") + ".",
        f"Together the closed trades realized {pl(a.realized_closed)} point-lots: {a.wins:,} of {closed:,} "
        f"({a.win_rate}) ended with a profit, and the average closed trade was "
        f"{pl(a.mean_closed) if a.mean_closed is not None else 'n/a'} point-lots.",
        f"The largest fall from a previous high of the running total was {pl(eq.max_drawdown)} point-lots.",
        f"{r['never'].count:,} trades ({share(r['never'].count, closed)}) never reached +{rules.m1_points:.2f} and "
        f"closed at the initial stop, together {pl(r['never'].realized)} point-lots.",
        f"{m1:,} trades ({share(m1, closed)}) reached +{rules.m1_points:.2f}; {r['m1_stop1'].count:,} of them "
        f"({share(r['m1_stop1'].count, m1)}) then came back to the milestone 1 stop, and {m2:,} "
        f"({share(m2, m1)}) went on to TP1 +{rules.m2_points:.2f}.",
        f"Of the {m2:,} that reached TP1, {r['m2_stop2'].count:,} ({share(r['m2_stop2'].count, m2)}) then closed at "
        f"the milestone 2 stop and {m3:,} ({share(m3, m2)}) reached TP2 +{rules.m3_points:.2f}.",
    ]
    for row in sides:
        sentences.append(f"{row.side}: {row.closed:,} closed trades, {row.win_rate} profitable, {pl(row.realized)} "
                         "point-lots in total.")
    worst = min(ladder, key=lambda lr: lr.realized)
    best = max(ladder, key=lambda lr: lr.realized)
    sentences.append(f"By entries filled: {worst.entries} ({worst.lots} lots) totals {pl(worst.realized)} point-lots "
                     f"over {worst.closed:,} trades; {best.entries} ({best.lots} lots) totals {pl(best.realized)} over "
                     f"{best.closed:,}.")
    touched_only = r["t1x"].count
    if touched_only:
        sentences.append(f"{touched_only} trades touched +{rules.m1_points:.2f} by price in the same minute that the "
                         "initial stop was hit; the simulation counts the stop first in such a minute, so they are "
                         "initial-stop results, not bookings.")
    definitions = (
        "Reached = the simulation actually booked the milestone (an executed partial booking or the TP2 exit).",
        "Touched by price = booked, or price reached the level inside the 1-minute candle in which the stop was hit "
        "(the simulation assumes the stop came first there, so nothing was booked).",
        f"Break-even = the average entry price of the filled lots. It is not the +{rules.m1_points:.2f} milestone: "
        f"after +{rules.m1_points:.2f} the stop moves to {rules.m1_stop:+.2f} from the average entry (on the losing "
        f"side of break-even); only after TP1 does it move to {rules.m2_stop:+.2f}, on the winning side.",
        "Point-lots = price points × lots (gross: no fees, spread or funding). Historical simulation, not live trading.",
        "Maximum drawdown = the largest fall of the running total of closed trades (in exit order) from its previous "
        "high; trades that did not close are not included.",
    )
    return Story(headline, sides, tuple(funnel), touches, ladder, tuple(sentences), definitions)
