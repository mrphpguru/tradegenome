"""Desktop coach window (tkinter, stdlib) around the V2 auto loop. Read-only: shows and grades; never trades.

The V2 loop runs unchanged on a worker thread; this module only presents what it produces.
Every sentence here is built from the engine's evaluation; nothing in this module can change BUY/SELL/WAIT.
"""
from __future__ import annotations

import queue
import threading
from collections.abc import Callable
from dataclasses import dataclass, field, replace
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.coach.auto import AutoOptions, run_auto
from bots.xau_screenshot.coach.coach import _STRUCTURE, _p, coach_summary
from bots.xau_screenshot.coach.candle_read import candle_read
from bots.xau_screenshot.coach.early_watch import early_watch
from bots.xau_screenshot.coach.early_watch import DEFINITION as EARLY_DEFINITION
from bots.xau_screenshot.coach.early_watch import lines as early_lines
from bots.xau_screenshot.coach.early_watch import tag as early_tag
from bots.xau_screenshot.coach.context import (
    EMA_LABEL,
    RULE_NAMES,
    CoachContext,
    MarketState,
    completed_label,
    next_close,
    rule_failures,
)
from bots.xau_screenshot.coach.battle import Battle, build_battle, draw_battle
from bots.xau_screenshot.coach.battle import with_live as battle_with_live
from bots.xau_screenshot.coach.grading import Grade
from bots.xau_screenshot.coach.htf_context import ROLE, TimeframeContext, bucket_open, build_htf_context
from bots.xau_screenshot.coach.journey import JOURNEY_NOTE, OBSERVED, build_journey, journey_lines
from bots.xau_screenshot.coach.location import DECISIONS, NOT_APPLICABLE, build_location, teaching_line
from bots.xau_screenshot.coach.psychology import candle_psychology
from bots.xau_screenshot.coach.market_map import (
    VISIBLE_CANDLES,
    MarketMap,
    build_market_map,
    candle_anchor,
    candle_box,
    candle_index_at,
    draw_market_map,
    with_live,
)
from bots.xau_screenshot.coach.questions import RuleQuestion
from bots.xau_screenshot.config import CHART_TZ, TIMEFRAME_MINUTES
from bots.xau_screenshot.models import EmaPosition, MarketControl, RoomReason, RoomStatus, Signal, StructureState

DECISION_COLOURS = {"BUY": "#1b8a3a", "SELL": "#c0392b", "WAIT": "#5d6d7e"}
HEADLINE_COLOURS = {"BUY": "#1b8a3a", "SELL": "#c0392b", "WAIT": "#b9770e"}  # tab headlines: WAIT reads as amber
JOURNEY_COLOURS = {"bullish": "#1b8a3a", "bearish": "#c0392b"}
PILL = {True: ("PASS", "#1b8a3a", "#e3f4e8"), False: ("FAIL", "#c0392b", "#fde7e7"), None: ("—", "#8a949c", "white")}
TOAST_SECONDS = 10

TITLE = "🧠 SENIOR EMA COACH"
INSTRUMENT = "XAU-USDT | 15M"
WAITING_HEADLINE = "WAITING FOR NEXT CANDLE"
WATCHING = ("Market control", "5 EMA", "Structure", "Room")
WAITING_LINE = "No decision yet. Let the candle close."
# Completed-candle rules first (fixed until the next close), the live rule last.
WATCH_PRIORITY = (1, 4, 3, 5, 6, 2)
LIVE_ROW = 2  # index of the live Price vs EMA row in the seeing panel
MAP_WIDTH, MAP_HEIGHT = 440, 440
ZOOM_STEPS = (15, 20, 30, 40, 60, 90, 120)  # Market Map zoom: completed candles shown (40 = the default)
BATTLE_HEIGHT = 200
CONTEXT_HEIGHT = 114  # the MARKET CONTEXT cards (fixed: the window stays within 900 px)
PANEL_BG, PANEL_MUTED, BORDER = "#1f2a36", "#c9d4df", "#dde3ea"
RELATION_WIDTH = 330
CARD_VALUE_WRAP = 190  # one context card value: a third of the band, minus its key column
CARD_ROWS = ("Structure", "Now", "EMA5", "Last close")
CARD_TEXT = 600
CANDLE_FONT = ("Segoe UI", 8)
REASON_HINT = "Optional: why? (observable evidence)"
CANDLE_WIDTH = 616  # usable width of the CANDLE row (pixels); each line must fit without wrapping
# Phase 8 B1 cockpit
LIVE_BG, LIVE_CHANGED_BG, ACTION_BG = "#eaf2f8", "#fdebd0", "#eef2f6"
GRID = {0: (0, 0), 2: (0, 1), 3: (0, 2), 1: (1, 0), 4: (1, 1), 5: (1, 2)}  # seeing row -> (row, col), rules 1-6
RULE_OF_ROW = {0: 1, 2: 2, 3: 3, 1: 4, 4: 5, 5: 6}
RULE_ORDER = (0, 2, 3, 1, 4, 5, 6)  # seeing rows in rule order 1-6, then Phase / Context
TABS = ("Why · Senior", "Candle Read", "EMA Journey", "What changed", "Notes", "Structure details", "Early Watch")
DEFAULT_TAB = TABS[0]
NO_QUESTION = "The question appears when the next candle closes."
NO_NOTES = "No live check for this candle yet."
INK_HIST = "#7a4a00"
BAR = timedelta(minutes=TIMEFRAME_MINUTES)  # one candle step in history mode
INK = "#1f2a36"
INLINE_WRAP = 520  # text width beside an inline section heading
HIST_BG = "#fdf2e0"  # history mode: the cockpit shows a past candle (amber), never confused with LIVE
GOTO_HINT = "YYYY-MM-DD HH:MM"
PLAY_SPEEDS = {"1 s": 1000, "2 s": 2000, "5 s": 5000}  # auto-play: time each candle stays on screen
RULES_POLL_MS = 3000  # how often the header badge checks the rulebook files for an outside change
TAB_HEIGHT = 150  # detail tabs: the tallest Why · Senior (BUY/SELL with the entry card) is 147 px, EMA Journey 107
COUNTDOWN_BG, COUNTDOWN_FINAL_BG = "#b9770e", "#c0392b"  # the 15M countdown pill; red in its last minute
COUNTDOWN_MINUTES = {"4H": 240, "1H": 60, "15M": 15}


def candle_countdown(now: datetime, minutes: int) -> str:
    """Wall-clock time left until the forming candle of `minutes` closes (UTC-aligned, as the context cards)."""
    left = int((bucket_open(now, minutes) + timedelta(minutes=minutes) - now).total_seconds())
    h, rest = divmod(left, 3600)
    m, sec = divmod(rest, 60)
    return f"closes in {h}:{m:02d}:{sec:02d}" if h else f"closes in {m:02d}:{sec:02d}"


CONTEXT_HEADING = "structure first, EMA5 supporting · completed candles · context only, never changes BUY/SELL/WAIT"


def journey_strip(ctx: CoachContext) -> str:
    j = build_journey(ctx)
    if j is None:
        return "No EMA cross yet in the available candles"
    return "   →   ".join(f"{s.symbol} {s.label}" + (f" {s.opened_at:%H:%M}" if s.status == OBSERVED else "")
                           for s in j.steps)


def change_lines(changes) -> str:
    """What changed, one fact per line (control lives in the CANDLE row)."""
    rows = [c.replace(" -> ", " → ").replace("HH_HL", "HH/HL").replace("LH_LL", "LH/LL")
            for c in changes if not c.startswith("Control: ")]
    return "\n".join(f"•  {r}" for r in rows) if rows else "No other change since the previous candle."


def htf_compact(c) -> list[tuple[str, str]]:
    """(text, style) rows for one timeframe in Structure details: the facts, without the 'not available' noise."""
    rows = [(f"{c.label} · {c.direction} — {c.tag}", f"head:{c.direction}"), (c.explanation, "muted")]
    for key, value in (("Structure", c.short or c.structure), ("Now", c.now), ("Levels", c.levels),
                       ("EMA5", c.ema_short or c.ema)):
        if value and "not available" not in value:
            rows.append((f"{key}: {value}", ""))
    rows.append((f"Last close: {c.last_closed} · {c.freshness}", ""))
    rows.append((f"History: {c.history}", "small"))
    return rows


def _structure_line(structure: str) -> str:
    """The 15M card's Structure row: the engine's structure value in plain words."""
    if structure.startswith("TRANSITION"):
        inner = structure[structure.find("(") + 1:-1].lower() if "(" in structure else ""
        return "Transition, no direction" if inner in ("", "unclear") else f"Transition ({inner})"
    return {"HH/HL": "HH/HL · bullish", "LH/LL": "LH/LL · bearish"}.get(structure, structure.capitalize())


def build_id() -> str:
    """Newest change time of the coach's source files, to tell a stale running window from the code on disk."""
    package = Path(__file__).resolve().parents[1]
    newest = max((f.stat().st_mtime for f in package.rglob("*.py") if "tests" not in f.parts), default=0.0)
    return f"{datetime.fromtimestamp(newest, CHART_TZ):%m-%d %H:%M}"


# --- View model (pure, testable without a display) -----------------------------------------------


@dataclass(frozen=True)
class RuleRow:
    number: int
    name: str
    value: str
    ok: bool | None  # None = cannot be judged (no side while market control is UNCLEAR)


@dataclass(frozen=True)
class SeeingRow:
    label: str
    value: str
    ok: bool | None
    live: bool = False


@dataclass(frozen=True)
class CoachView:
    candle: str
    live: str
    decision: str
    colour: str
    rules: tuple[RuleRow, ...]
    room: str
    sl: str
    phase: str
    context: str
    changes: tuple[str, ...]
    coach: str
    question: str | None
    seeing: tuple[SeeingRow, ...] = ()
    senior: tuple[str, ...] = ()
    watch: str = ""
    early_watch: tuple[str, ...] = ()  # display only: possible turns the six rules cannot see yet (never a signal)
    early_tag: str = ""  # the same alerts, one short line for the decision band
    candle_read: tuple[str, ...] = ()  # display only: Rule 1 with the candle's own numbers + what confirms next
    next_close: str = ""
    market_state: str = ""
    journey: tuple[str, ...] = ()
    journey_strip: str = ""  # the three EMA steps in one line (EMA Journey tab headline)
    psychology: tuple[str, ...] = ()
    chart: MarketMap | None = None
    battle: Battle | None = None
    entry: tuple[str, ...] = ()  # Phase 6A: 3 card lines for BUY/SELL, or the single "does not apply" line
    signal: bool = False
    as_of: str = ""  # analysis fetch time (HH:MM:SS): when this view's live values were taken
    htf: tuple[TimeframeContext, ...] = ()  # read-only 4H / 1H context (never an input to BUY/SELL/WAIT)
    htf_cut: datetime | None = None  # the shown candle's close: no higher-timeframe reading may use a later candle
    htf_as_of: datetime | None = None
    m15_direction: str = ""  # BULLISH / BEARISH from the 15M Market State (descriptive; for the relationship only)
    map_zoom: Callable[[int], MarketMap | None] | None = field(default=None, compare=False, repr=False)


def _room_text(ctx: CoachContext) -> str:
    e = ctx.evaluation
    if e.room_reason is RoomReason.OPPOSING_LEVEL and e.room_points is not None:
        return f"{e.room.value} ({_p(e.room_points, '0.01')} points, needs {_p(ctx.rules.rules.min_room)})"
    if e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        return f"{e.room.value} ({e.room_reason.value})"
    return e.room.value


def _side(ctx: CoachContext) -> str | None:
    control = ctx.evaluation.control
    if control is MarketControl.BUYERS:
        return "bullish"
    if control is MarketControl.SELLERS:
        return "bearish"
    return None


def _structure_side(ctx: CoachContext) -> str | None:
    e = ctx.evaluation
    if e.structure is StructureState.HH_HL:
        return "bullish"
    if e.structure is StructureState.LH_LL:
        return "bearish"
    if e.structure is StructureState.TRANSITION and e.transition_direction.value != "UNCLEAR":
        return e.transition_direction.value.lower()
    return None


def _live_gap_points(ctx: CoachContext) -> Decimal | None:
    snap = ctx.diagnostics.snapshot
    if snap.live_price is None or snap.live_ema is None:
        return None
    return abs(snap.live_price - snap.live_ema)


def _live_value(ctx: CoachContext) -> str:
    snap = ctx.diagnostics.snapshot
    return f"{ctx.evaluation.price_vs_ema.value}  ({snap.live_price} vs {_p(snap.live_ema)})"


def senior_lines(ctx: CoachContext) -> tuple[str, ...]:
    """One or two calm, evidence-based sentences. Descriptive only; the decision is the engine's."""
    e, d = ctx.evaluation, ctx.diagnostics
    side = _side(ctx)
    failing = [n for n, _ in rule_failures(e)]

    if e.signal in (Signal.BUY, Signal.SELL):
        return (f"All six rules currently support the {side} side.", teaching_line(e.signal))  # Phase 6A

    if failing == [2]:
        where = e.price_vs_ema.value.lower()
        return (f"The completed candle supports the {side} side, but live price is {where} EMA5 right now.",
                "Rule 2 is the only rule failing, and it is a live condition: let price show acceptance first.")

    if ctx.market_state is MarketState.SIDEWAYS:
        return ("Swing highs and lows disagree and the close is inside both; neither side has structural commitment.",
                "This is observation time, not decision time.")

    if side is None:
        pos = "n/a" if d.close_position is None else f"{int(d.close_position * 100)}%"
        return f"Neither side controlled the completed candle; it closed at {pos} of its range.", "No control, no decision."

    sellers_or_buyers = "Sellers" if side == "bearish" else "Buyers"
    candle_word = "bearish" if side == "bearish" else "bullish"
    if 4 in failing:
        return (f"{sellers_or_buyers} are appearing, but structure has not turned {side}.",
                f"One {candle_word} candle is not enough to change the structural side.")
    if 3 in failing:
        other = "above" if side == "bearish" else "below"
        return (f"{sellers_or_buyers} controlled the candle, but it still closed {other} EMA5.",
                f"The close has not accepted the {side} side of the 5 EMA yet.")
    if 5 in failing:
        if e.room is RoomStatus.NO and d.room_level is not None:
            return (f"The {side} rules line up, but the opposing level at {d.room_level} is only "
                    f"{_p(e.room_points, '0.01')} points from the close (the rulebook needs "
                    f"{_p(ctx.rules.rules.min_room)}).", "Room comes before entry.")
        return (f"The {side} rules line up, but room to the opposing level cannot be measured.",
                "Without measured room there is no setup.")
    if 6 in failing:
        swing = "swing low" if side == "bullish" else "swing high"
        return (f"The {side} rules line up, but there is no valid structural {swing} for the stop.",
                "No structural stop, no setup.")
    return (" ".join(coach_summary(ctx)),)


def watch_this(ctx: CoachContext) -> str:
    """The single most important thing to watch: the first failing rule, or the live rule when all pass."""
    e = ctx.evaluation
    snap = ctx.diagnostics.snapshot
    if e.signal in (Signal.BUY, Signal.SELL):
        gap = _live_gap_points(ctx)
        gap_text = "" if gap is None else f", {_p(gap, '0.01')} points from it"
        return (f"Rule 2 — live price {snap.live_price} vs EMA5 {_p(snap.live_ema)}{gap_text}. "
                "It is the only rule that can change before the next close.")
    failures = dict(rule_failures(e))
    for n in WATCH_PRIORITY:
        if n in failures:
            return f"Rule {n} — {RULE_NAMES[n]}: {failures[n]}."
    return ctx.changes[0] if ctx.changes else ""


def build_view(ctx: CoachContext, question: RuleQuestion | None, context: bool = True) -> CoachView:
    """`context`: build the 4H / 1H context (False when only the rule rows are needed, e.g. the inspector)."""
    d, e = ctx.diagnostics, ctx.evaluation
    snap = d.snapshot
    failing = {n for n, _ in rule_failures(e)}
    side_known = e.control is not MarketControl.UNCLEAR
    structure = _STRUCTURE[e.structure] + (f" ({e.transition_direction.value})" if e.structure is StructureState.TRANSITION else "")
    values = {
        1: e.control.value,
        2: f"live {e.price_vs_ema.value}",
        3: f"close {e.close_vs_ema.value}",
        4: structure,
        5: _room_text(ctx),
        6: _p(e.structural_sl) if e.structural_sl is not None else "UNCLEAR",
    }
    rows = tuple(RuleRow(n, RULE_NAMES[n], values[n], False if n in failing else (True if side_known else None))
                 for n in range(1, 7))
    ok = {r.number: r.ok for r in rows}
    seeing = (
        SeeingRow("Control", e.control.value, ok[1]),
        SeeingRow("Structure", structure, ok[4]),
        SeeingRow("Price vs EMA", _live_value(ctx), ok[2], live=True),
        SeeingRow("Close vs EMA", f"{e.close_vs_ema.value}  ({d.latest.close if d.latest else 'n/a'} vs {_p(snap.completed_ema)})", ok[3]),
        SeeingRow("Room", _room_text(ctx), ok[5]),
        SeeingRow("SL", values[6], ok[6]),
        SeeingRow("EMA phase / Context", f"{EMA_LABEL[ctx.phase.value]} / {ctx.structure_context.value}", None),
    )
    following = f"{next_close(d.latest):%H:%M}" if d.latest else ""
    return CoachView(
        candle=completed_label(d.latest, with_date=True) if d.latest else "n/a",
        live=f"{snap.live_price if snap.live_price is not None else 'n/a'}  |  EMA5 {_p(snap.live_ema)}",
        decision=e.signal.value,
        colour=DECISION_COLOURS[e.signal.value],
        rules=rows,
        room=_room_text(ctx),
        sl=values[6],
        phase=ctx.phase.value,
        context=ctx.structure_context.value,
        changes=tuple(ctx.changes),
        coach=" ".join(coach_summary(ctx)),
        question=question.prompt if question else None,
        seeing=seeing,
        senior=senior_lines(ctx),
        watch=watch_this(ctx),
        early_watch=early_lines(alerts := early_watch(ctx.series.completed) if ctx.series else ()),
        early_tag=early_tag(alerts),
        candle_read=candle_read(ctx.series.completed) if ctx.series else (),
        next_close=following,
        market_state=ctx.market_state_line,
        journey=journey_lines(ctx),
        journey_strip=journey_strip(ctx),
        psychology=(psych.desktop_lines() if (psych := candle_psychology(ctx)) else ()),
        chart=build_market_map(ctx),
        battle=build_battle(ctx),
        entry=(("ENTRY LOCATION · " + (loc := build_location(ctx)).desktop_lines()[0], *loc.desktop_lines()[1:])
               if ctx.evaluation.signal is not Signal.WAIT else (f"ENTRY LOCATION · {NOT_APPLICABLE}",)),
        signal=ctx.evaluation.signal is not Signal.WAIT,
        as_of=f"{ctx.as_of:%H:%M:%S}" if ctx.as_of else "n/a",
        htf=build_htf_context(ctx.series, ctx.as_of) if context else (),
        htf_cut=d.latest.closes_at if d.latest else None,
        htf_as_of=ctx.as_of,
        m15_direction={"TRENDING BULLISH": "BULLISH", "TRENDING BEARISH": "BEARISH"}.get(ctx.market_state.value, ""),
        map_zoom=lambda n: build_market_map(ctx, n),
    )


@dataclass(frozen=True)
class LiveNote:
    title: str
    body: str
    changed: bool
    senior: str = ""
    decision: str = ""
    previous_decision: str = ""
    live_value: str = ""
    live_ok: bool | None = None
    senior_now: tuple[str, ...] = ()
    watch_now: str = ""
    live_price: Decimal | None = None
    live_ema: Decimal | None = None
    checked_at: datetime | None = None


def live_note(before: CoachContext, after: CoachContext, at: datetime) -> LiveNote:
    a, b = after.evaluation, before.evaluation
    snap = after.diagnostics.snapshot
    crossed = a.price_vs_ema is not b.price_vs_ema
    decided = a.signal is not b.signal
    changed = crossed or decided
    body = f"Live {snap.live_price} vs EMA5 {_p(snap.live_ema)}: {a.price_vs_ema.value}"
    if decided:
        title = f"Live {at:%H:%M:%S}: decision now {a.signal.value} (was {b.signal.value})"
        if a.signal is Signal.WAIT and a.price_vs_ema in (EmaPosition.ABOVE, EmaPosition.BELOW):
            body += f"\nRule 2 currently fails — live price is {a.price_vs_ema.value.lower()} EMA5."
    elif crossed:
        title = f"Live {at:%H:%M:%S}: EMA side changed, decision {a.signal.value}"
    else:
        title = f"Live {at:%H:%M:%S}: {a.signal.value} unchanged"

    if changed:
        lines = ["⚠ Senior:", "The completed candle hasn't changed."]
        if crossed:
            if a.signal is not Signal.WAIT:
                rule2 = ", so Rule 2 is now satisfied"
            elif 2 in {n for n, _ in rule_failures(a)}:
                rule2 = ", so Rule 2 is now failing"
            else:
                rule2 = ""
            lines.append(f"Live price crossed EMA5 (now {a.price_vs_ema.value.lower()}){rule2}.")
        lines.append(f"Decision changed: {b.signal.value} → {a.signal.value}." if decided
                     else f"Decision unchanged: {a.signal.value}.")
    else:
        lines = ["Senior:", f"Live check {at:%H:%M:%S}: nothing changed. Decision {a.signal.value}."]
    if a.signal is not Signal.WAIT:
        live_ok = True
    elif 2 in {n for n, _ in rule_failures(a)}:
        live_ok = False
    else:
        live_ok = None
    return LiveNote(title, body, changed, "\n".join(lines), a.signal.value, b.signal.value, _live_value(after), live_ok,
                    senior_lines(after), watch_this(after), snap.live_price, snap.live_ema, at)


# --- History mode text (from the Stage 1 inspection; descriptive only) ------------------------------------------


def history_outcome_line(ins) -> str:
    out = ins.outcome
    if out is None:
        blocking = ", ".join(f"Rule {r.number}" for r in ins.rules if r.reason)
        return f"WHAT HAPPENED NEXT · WAIT — no trade to simulate ({blocking or 'no signal'})"
    rules = f"rules {out.version.id}" if out.version is not None else "rules n/a"
    head = f"WHAT HAPPENED NEXT (ladder simulation, {rules}, gross point-lots, no fees) · "
    if out.status == "completed":
        return head + f"{out.exit_reason} · {out.final.realized:+.2f} point-lots · exit {out.exit_at:%m-%d %H:%M}"
    if out.status == "open":
        return head + f"still open — verified history ends {out.verified_until:%m-%d %H:%M}"
    return head + f"unavailable — {out.note}"


def history_answer_line(ins) -> str:
    if not ins.records:
        return "Your answer then: no recorded answer for this candle."
    r = ins.records[-1]
    rule = (r.get("answers") or {}).get("rule")
    parts = [f"Your answer then: Rule {rule} {'✓' if r.get('score') == 100 else '✗'}" if rule is not None and
             r.get("score") is not None else "Your answer then: not graded"]
    if r.get("user_decision") not in (None, "none"):
        parts.append(f"decision {r['user_decision'].replace('_', ' — ')}")
    live = r.get("decision")
    replay = ins.decision.signal.value if ins.decision.signal is not None else None
    if live and replay:
        parts.append(f"live coach logged {live}" + (" — matches the replay" if live == replay else
                                                     f" — the replay says {replay} (discrepancy)"))
    return " · ".join(parts)


def history_notes(ins) -> list[str]:
    """Compact (the Notes tab must not grow the cockpit past 900 px): source, fills, exit, checks."""
    lines = [ins.decision.reason]
    out = ins.outcome
    if out is not None and out.final is not None:
        f = out.final
        kinds = ("fill", "book", "stop_move", "stop_keep", "stop", "close_all", "ema_exit", "trail_on")
        lines.append("Simulation (ladder, not an executed trade): " + " · ".join(
            f"{e.at:%m-%d %H:%M} {e.kind.replace('_', ' ')}" for e in f.events if e.kind in kinds))
        tail = [out.summary]
        if f.ambiguous:
            tail.append(f"{f.ambiguous} ambiguous 1-minute candle(s), stop assumed first")
        lines.append(" · ".join(tail))
    if out is not None:
        rules = f"Rule set {out.version.id} · {out.version.hash}" if out.version is not None else ""
        lines.append(" · ".join(x for x in (out.note, rules, *out.checks) if x))
    lines.append(ins.history_note)
    return [x for x in lines if x]


# --- Bridge between the worker thread (V2 loop) and the Tk thread ---------------------------------


class Stopped(Exception):
    pass


class DesktopBridge:
    """Implements the auto Presenter. Worker-side calls enqueue UI events; answers come back from the window."""

    def __init__(self, clock: Callable[[], datetime] | None = None, close_delay: int = 20) -> None:
        self.events: queue.Queue = queue.Queue()
        self._answers: queue.Queue = queue.Queue()
        self._decisions: queue.Queue = queue.Queue()
        self._stop = threading.Event()
        self._clock = clock
        self._close_delay = close_delay
        self._decided_at: datetime | None = None

    def _deadline(self, ctx: CoachContext) -> datetime | None:
        """An unanswered question must not block the next candle: give up when the next candle is due."""
        if self._clock is None or ctx.diagnostics.latest is None:
            return None
        return ctx.diagnostics.latest.opened_at + timedelta(minutes=30, seconds=self._close_delay)

    def _wait(self, q: queue.Queue, ctx: CoachContext):
        deadline = self._deadline(ctx)
        while True:
            if self._stop.is_set():
                raise Stopped
            if deadline is not None and self._clock() >= deadline:
                self.events.put(("message", "No answer before the next candle closed; skipped."))
                return "skip"
            try:
                return q.get(timeout=0.2)
            except queue.Empty:
                continue

    # worker side
    def message(self, text: str) -> None:
        self.events.put(("message", text))

    def show_candle(self, ctx: CoachContext, question: RuleQuestion | None) -> None:
        self.events.put(("candle", build_view(ctx, question)))

    def get_answer(self, ctx: CoachContext, question: RuleQuestion) -> tuple[int | None, str] | None:
        self.events.put(("await_answer", None))
        answer = self._wait(self._answers, ctx)
        return None if answer == "skip" else answer

    def get_decision(self, ctx: CoachContext) -> tuple[str, str, datetime] | None:
        """Phase 6A ungraded decision (BUY/SELL candles). May already have been clicked while the question was open;
        the third item is the click time, so the log can tell which facts were on screen at that moment."""
        self.events.put(("await_decision", None))
        decision = self._wait(self._decisions, ctx)
        self.events.put(("decision_done", None if decision == "skip" else decision))
        return None if decision == "skip" else (*decision, self._decided_at)

    def show_grade(self, grade: Grade) -> None:
        self.events.put(("grade", grade))

    def show_live(self, before: CoachContext, after: CoachContext, at: datetime) -> None:
        self.events.put(("live", live_note(before, after, at)))

    def sleep(self, seconds: float) -> None:
        if self._stop.wait(max(0.0, seconds)):
            raise Stopped

    # window side
    def submit(self, rule: int, text: str = "") -> None:
        self._answers.put((rule, text.strip()))

    def skip(self) -> None:
        self._answers.put("skip")

    def submit_decision(self, choice: str, text: str = "") -> None:
        self._decided_at = self._clock() if self._clock is not None else datetime.now(CHART_TZ)
        self._decisions.put((choice, text.strip()))

    def stop(self) -> None:
        self._stop.set()

    @property
    def stopped(self) -> bool:
        return self._stop.is_set()


# --- Window ----------------------------------------------------------------------------------------


class CoachWindow:
    """Phase 8 B1 cockpit. Left column, top to bottom: the completed-candle decision band (decision, Market State,
    WATCH THIS), LIVE NOW, the completed-candle analysis (2x3 rules grid, CANDLE, SENIOR, ENTRY LOCATION), the detail
    tabs (EMA Journey | What changed | Notes) and the docked action bar (question, rule buttons, decision, reason,
    grade). Right column: Market Map + CURRENT BATTLE.

    A live check never rewrites what the completed candle showed: it updates LIVE NOW, the live markers on the map
    and battle strip, the Notes tab and the toast. Nothing here computes market facts; it only places the view.
    """

    BG = "#f7f9fb"
    MUTED = "#5f6b76"
    MARK = {True: ("✓", "#1b8a3a"), False: ("✗", "#c0392b"), None: ("–", "#8a949c")}

    def __init__(self, root, bridge: DesktopBridge) -> None:
        import tkinter as tk
        from tkinter import ttk

        self.tk = tk
        self.root = root
        self.bridge = bridge
        root.title("Senior EMA Coach · XAU-USDT 15M · read-only, no orders")
        root.geometry("1110x900")
        root.configure(bg=self.BG)

        top = tk.Frame(root, bg="#1f2a36")
        top.pack(fill="x")
        tk.Label(top, text=TITLE, font=("Segoe UI Emoji", 13, "bold"), fg="white", bg="#1f2a36").pack(side="left", padx=12, pady=8)
        tk.Label(top, text=INSTRUMENT, font=("Segoe UI", 11), fg="#cfd8e3", bg="#1f2a36").pack(side="right", padx=12)
        self.copy_button = tk.Button(top, text="Copy", command=self.copy_to_clipboard, relief="flat", bg="#33475b",
                                     fg="white", activebackground="#4a6380", activeforeground="white", padx=8)
        self.copy_button.pack(side="right", padx=4)
        self.backtest_button = tk.Button(top, text="Legacy Backtest", command=self.open_backtest, relief="flat",
                                         bg="#33475b",
                                         fg="white", activebackground="#4a6380", activeforeground="white", padx=8)
        self.backtest_button.pack(side="right", padx=4)
        self.backtest_window = None
        self.ladder_button = tk.Button(top, text="Ladder Backtest", command=self.open_ladder_backtest, relief="flat",
                                       bg="#33475b", fg="white", activebackground="#4a6380", activeforeground="white",
                                       padx=8)
        self.ladder_button.pack(side="right", padx=4)
        self.ladder_window = None
        self.rules_store = None  # tests inject a store; default is storage/bot-rules (the active rule set)
        self.rules_button = tk.Button(top, text="Trading Rules", command=self.open_rules, relief="flat",
                                      bg="#33475b", fg="#ffe08a", activebackground="#4a6380",
                                      activeforeground="white", padx=8)
        self.rules_button.pack(side="right", padx=4)
        self.rules_window = None
        self.rules_poll_ms = RULES_POLL_MS
        self._rules_seen = None  # the store signature last shown on the badge
        self._rules_job = None
        root.after_idle(self._poll_rules)
        self._pending_sim = None  # (signal open, prepared run, policy, TP2) to open once history mode shows it
        self.today_button = tk.Button(top, text="Today", command=self.open_timeline, relief="flat", bg="#33475b",
                                      fg="white", activebackground="#4a6380", activeforeground="white", padx=8)
        self.today_button.pack(side="right", padx=4)
        self.timeline_window = None
        self.profile_button = tk.Button(top, text="Profile", command=self.open_profile, relief="flat", bg="#33475b",
                                        fg="white", activebackground="#4a6380", activeforeground="white", padx=8)
        self.profile_button.pack(side="right", padx=4)
        self.profile_window = None
        self.profile_log_path = None  # tests point this at a temporary log; default is the learning log
        self.timeline_builder = None  # tests inject a builder; default replays today's candles (read-only)
        self.started = datetime.now(CHART_TZ)
        self.build = build_id()
        self.identity = tk.Label(top, text=self._identity_text(), font=("Segoe UI", 8), fg="#9fb0c2", bg="#1f2a36")
        self.identity.pack(side="right", padx=8)
        root.bind_all("<Control-c>", self._ctrl_c)
        self.menu = tk.Menu(root, tearoff=0)
        self.menu.add_command(label="Copy all text", command=self.copy_to_clipboard)
        root.bind_all("<Button-3>", self._context_menu)
        root.bind_all("<Left>", lambda e: self._arrow(e, -1))
        root.bind_all("<Right>", lambda e: self._arrow(e, 1))
        self.mode = "live"  # "history" while a past candle is shown
        self.playing = False  # auto-play: step forward one candle at a time until Stop
        self._play_job = None
        self.play_interval_ms = None  # tests set a short interval; otherwise the chosen speed
        self._live_view = None
        self._live_notes: list = []
        self._hist = None
        self._hist_token = 0
        self._hist_results: queue.Queue = queue.Queue()
        self.context_source = None  # the live app injects an HtfSource (deeper 4H / 1H history); None = offline
        self._ctx_token = 0
        self._ctx_results: queue.Queue = queue.Queue()
        from bots.xau_screenshot.coach.history_mode import HistorySession

        self.session = HistorySession()

        self.status = tk.Label(root, anchor="w", fg=self.MUTED, bg=self.BG, font=("Segoe UI", 8), wraplength=1000)
        self.status.pack(side="bottom", fill="x", padx=12, pady=(0, 2))

        # docked at the bottom, outside the scroll area, always on screen: the question bar and CURRENT BATTLE
        self.dock = tk.Frame(root, bg=self.BG)
        self.dock.pack(side="bottom", fill="x")
        self.dock.grid_columnconfigure(0, weight=1)
        # everything else under the title bar scrolls when the screen is shorter than the cockpit (mouse wheel or bar)
        self.scroll_bar = tk.Scrollbar(root, orient="vertical")
        self.scroll_bar.pack(side="right", fill="y")
        self.body_canvas = tk.Canvas(root, bg=self.BG, highlightthickness=0, bd=0,
                                     yscrollcommand=self.scroll_bar.set)
        self.body_canvas.pack(side="top", fill="both", expand=True)
        self.scroll_bar.configure(command=self.body_canvas.yview)
        self.body = tk.Frame(self.body_canvas, bg=self.BG)
        self._body_item = self.body_canvas.create_window((0, 0), window=self.body, anchor="nw")
        self.body.bind("<Configure>", lambda _e: self._fit_body())
        self.body_canvas.bind("<Configure>", lambda e: self.body_canvas.itemconfigure(self._body_item, width=e.width))
        root.bind_all("<MouseWheel>", self._on_wheel)

        self._build_context_band(self.body)  # 0. MARKET CONTEXT band: packed from the first completed candle

        self.active_row = tk.Frame(self.body, bg=self.BG)
        self.active_row.pack(fill="both", expand=True)
        self.left = tk.Frame(self.active_row, bg=self.BG, width=640)
        self.left.pack(side="left", fill="both", expand=True)
        self.map_box = tk.Frame(self.active_row, bg=self.BG)  # shown from the first completed candle
        map_head = tk.Frame(self.map_box, bg=self.BG)
        map_head.pack(fill="x")
        tk.Label(map_head, text="MARKET MAP · XAU-USDT 15M", anchor="w", font=("Segoe UI", 9, "bold"), fg=INK,
                 bg=self.BG, pady=0).pack(side="left")
        zoom = {"font": ("Segoe UI", 8, "bold"), "padx": 4, "pady": 0, "width": 2}
        self.zoom_out_button = tk.Button(map_head, text="−", command=lambda: self.zoom_map(1), **zoom)
        self.zoom_out_button.pack(side="left", padx=(8, 0))
        self.zoom_label = tk.Label(map_head, text=f"{VISIBLE_CANDLES} candles", font=("Segoe UI", 7), fg=self.MUTED,
                                   bg=self.BG, width=10)
        self.zoom_label.pack(side="left")
        self.zoom_in_button = tk.Button(map_head, text="+", command=lambda: self.zoom_map(-1), **zoom)
        self.zoom_in_button.pack(side="left")
        self.map_visible = VISIBLE_CANDLES  # mouse wheel over the map, or − / +: how many completed candles it shows
        self._map_view = None
        self._live_marker = None
        # Stage 2: historical BUY/SELL markers, off by default (not persisted)
        self.show_signals = tk.BooleanVar(value=False)
        self.signals_toggle = tk.Checkbutton(map_head, text="Show past signals", variable=self.show_signals,
                                             command=self._toggle_signals, font=("Segoe UI", 8), fg=self.MUTED,
                                             bg=self.BG, activebackground=self.BG, bd=0, pady=0,
                                             highlightthickness=0)
        self.signals_toggle.pack(side="right")
        self.signals_status = tk.Label(map_head, anchor="e", font=("Segoe UI", 7), fg=self.MUTED, bg=self.BG, pady=0)
        self.signals_status.pack(side="right", padx=(0, 4))
        self.map_canvas = tk.Canvas(self.map_box, width=MAP_WIDTH, height=MAP_HEIGHT, bg="white", highlightthickness=1,
                                    highlightbackground=BORDER)
        self.map_canvas.pack()
        self.battle_canvas = tk.Canvas(self.dock, width=MAP_WIDTH, height=BATTLE_HEIGHT, bg="white",
                                       highlightthickness=1, highlightbackground=BORDER)
        self.battle_canvas.grid(row=0, column=1, sticky="ne", padx=(0, 10), pady=(2, 2))  # docked: always on screen
        self._chart: MarketMap | None = None
        self._battle: Battle | None = None
        # Historical Candle Inspector (Stage 1): click a completed candle on the map -> separate read-only window
        self.inspector = None
        self.inspector_factory = None  # tests inject a factory; default opens the real (read-only) inspector
        self._inspect_open = None
        from bots.xau_screenshot.coach.inspector import LIVE_LOG, HistoryCache

        self.history_cache = HistoryCache()  # one read-only 340-candle history shared by markers and the inspector
        self.signals_log_path = LIVE_LOG  # read only
        self._signals = None
        self._signals_pending = None  # the chart candle a running reconstruction is for
        self._signals_results = queue.Queue()
        self.map_canvas.configure(cursor="hand2")
        self.map_canvas.bind("<Button-1>", self._on_map_click)
        self.map_canvas.bind("<Motion>", self._on_map_hover)
        self.map_canvas.bind("<Leave>", lambda _e: self.map_canvas.delete("hover"))

        self._build_action_bar()  # docked first, so it keeps its space in every state

        self.waiting = tk.Frame(self.left, bg=self.BG)
        tk.Label(self.waiting, text=WAITING_HEADLINE, font=("Segoe UI", 20, "bold"), bg=self.BG).pack(pady=(40, 16))
        tk.Label(self.waiting, text="What I'm watching:", font=("Segoe UI", 11, "bold"), bg=self.BG).pack()
        for item in WATCHING:
            tk.Label(self.waiting, text=f"•  {item}", font=("Segoe UI", 11), bg=self.BG).pack()
        tk.Label(self.waiting, text=WAITING_LINE, font=("Segoe UI", 11, "italic"), fg=self.MUTED, bg=self.BG).pack(pady=20)
        self.waiting.pack(fill="both", expand=True)

        self.active = tk.Frame(self.left, bg=self.BG)
        # history navigation: show any past candle in the cockpit itself (read-only replay)
        nav = tk.Frame(self._band_head, bg=self.BG)  # in the MARKET CONTEXT header row (saves a row)
        nav.pack(side="right")
        small = {"font": ("Segoe UI", 8), "padx": 6, "pady": 0}
        self.prev_button = tk.Button(nav, text="◀ Previous", command=lambda: self.manual_step(-1), state="disabled",
                                     **small)
        self.prev_button.pack(side="left")
        self.next_button = tk.Button(nav, text="Next ▶", command=lambda: self.manual_step(1), state="disabled",
                                     **small)
        self.next_button.pack(side="left", padx=(3, 0))
        self.live_button = tk.Button(nav, text="● Live", command=self.go_live, state="disabled", **small)
        self.live_button.pack(side="left", padx=(3, 0))
        self.play_button = tk.Button(nav, text="▶ Play", command=self.toggle_play, state="disabled", **small)
        self.play_button.pack(side="left", padx=(8, 0))
        from tkinter import ttk

        self.play_speed = ttk.Combobox(nav, state="readonly", width=4, values=list(PLAY_SPEEDS), font=("Segoe UI", 8))
        self.play_speed.set("2 s")
        self.play_speed.pack(side="left", padx=(2, 0))
        tk.Label(nav, text="Go to:", font=("Segoe UI", 8), fg=self.MUTED, bg=self.BG).pack(side="left", padx=(8, 2))
        self.goto_entry = tk.Entry(nav, width=16, font=("Segoe UI", 8), fg=self.MUTED)
        self.goto_entry.insert(0, GOTO_HINT)
        self.goto_entry.bind("<FocusIn>", self._clear_goto_hint)
        self.goto_entry.bind("<Return>", self._go_to_entry)
        self.goto_entry.pack(side="left")
        tk.Button(nav, text="Go", command=self._go_to_entry, **small).pack(side="left", padx=(3, 0))
        self.nav_status = tk.Label(nav, anchor="e", font=("Segoe UI", 8, "bold"), fg="#0b5394", bg=self.BG, text="LIVE")
        self.nav_status.pack(side="right")

        # 1. CURRENT DECISION (15M, completed candle)
        panel = tk.Frame(self.active, bg=PANEL_BG)
        panel.pack(fill="x", padx=12, pady=(2, 0))
        top = tk.Frame(panel, bg=PANEL_BG)
        top.pack(fill="x", padx=8, pady=(2, 0))
        tk.Label(top, text="CURRENT DECISION (15M)", font=("Segoe UI", 8, "bold"), fg=PANEL_MUTED,
                 bg=PANEL_BG).pack(side="left")
        self.header = tk.Label(top, anchor="e", font=("Segoe UI", 8), fg=PANEL_MUTED, bg=PANEL_BG)
        self.header.pack(side="right")
        self.decision = tk.Label(panel, font=("Segoe UI", 16, "bold"), fg="white", bg=DECISION_COLOURS["WAIT"],
                                 anchor="w", padx=10, pady=0)
        self.decision.pack(fill="x", padx=8, pady=0)
        self.state = tk.Label(panel, anchor="w", font=("Segoe UI", 10, "bold"), fg="#ffcc5c", bg=PANEL_BG,
                              wraplength=600, justify="left")
        self.state.pack(fill="x", padx=8)
        watch_row = tk.Frame(panel, bg=PANEL_BG)
        watch_row.pack(fill="x", padx=8, pady=(0, 1))
        tk.Label(watch_row, text="WATCH THIS", anchor="nw", font=("Segoe UI", 8, "bold"), fg=PANEL_MUTED,
                 bg=PANEL_BG).pack(side="left", anchor="n", pady=(2, 0))
        self.watch = tk.Label(watch_row, anchor="w", justify="left", font=("Segoe UI", 10), fg="white", bg=PANEL_BG,
                              wraplength=INLINE_WRAP)
        self.watch.pack(side="left", fill="x", padx=(6, 0))
        self.early_tag = tk.Label(self.decision, font=("Segoe UI", 9, "bold"), fg="#ffcc5c", anchor="e")

        # 2. LIVE NOW (the only place live facts change)
        self.live_frame = tk.Frame(self.active, bg=LIVE_BG)
        self.live_frame.pack(fill="x", padx=12, pady=(2, 0))
        self.live_line = tk.Label(self.live_frame, anchor="w", justify="left", font=("Segoe UI", 9, "bold"),
                                  fg="#0b5394", bg=LIVE_BG, wraplength=600)
        self.live_line.pack(fill="x", padx=6, pady=1)
        self.live_now = tk.Label(self.live_frame, anchor="w", justify="left", font=("Segoe UI", 9, "bold"),
                                 bg=LIVE_BG, wraplength=600)  # packed only when the live decision differs
        self.sim_button = tk.Button(self.live_frame, text="Simulate trade ▸", command=self.enter_simulator,
                                    font=("Segoe UI", 8, "bold"), padx=6, pady=0)  # history mode, BUY/SELL only
        self.sim_panel = None
        self.simulator_runner = None  # tests inject a runner; default = the read-only simulator loader

        # 3. SIX RULE CHECKLIST (completed candle; the LIVE row is marked)
        heading = tk.Frame(self.active, bg=self.BG)
        heading.pack(fill="x", padx=12, pady=(1, 0))
        tk.Label(heading, text="SIX RULE CHECKLIST (v1.0 — unchanged)", font=("Segoe UI", 9, "bold"), fg=INK,
                 bg=self.BG).pack(side="left")
        self.seeing_note = tk.Label(heading, anchor="w", font=("Segoe UI", 7), fg=self.MUTED, bg=self.BG)
        self.seeing_note.pack(side="left", padx=(6, 0))
        self.seeing = tk.Frame(self.active, bg="white", highlightthickness=1, highlightbackground=BORDER)
        self.seeing.pack(fill="x", padx=12)
        self.seeing.grid_columnconfigure(0, weight=1)
        self.seeing_rows = []
        self.rule_pills = []
        for i in range(7):  # same order as CoachView.seeing; placed in rule order 1-6, Phase / Context last
            cell = tk.Frame(self.seeing, bg="white")
            cell.grid(row=RULE_OF_ROW.get(i, 7) - 1, column=0, sticky="ew")
            cell.grid_columnconfigure(3, weight=1)
            tk.Label(cell, text=str(RULE_OF_ROW[i]) if i in RULE_OF_ROW else "", width=2, font=("Segoe UI", 8),
                     fg=self.MUTED, bg="white", bd=0, pady=0).grid(row=0, column=0, sticky="w")
            mark = tk.Label(cell, width=2, font=("Segoe UI", 9, "bold"), bg="white", pady=0, bd=0)
            label = tk.Label(cell, anchor="w", width=17, font=("Segoe UI", 9), bg="white", pady=0, bd=0)
            value = tk.Label(cell, anchor="w", font=("Consolas", 8), bg="white", pady=0, bd=0)
            mark.grid(row=0, column=1, sticky="w")
            label.grid(row=0, column=2, sticky="w")
            value.grid(row=0, column=3, sticky="w", padx=(4, 0))
            pill = tk.Label(cell, width=5, font=("Segoe UI", 7, "bold"), bg="white", bd=0, pady=0)
            if i in RULE_OF_ROW:
                pill.grid(row=0, column=4, sticky="e", padx=(4, 4), pady=0)
            self.seeing_rows.append((mark, label, value))
            self.rule_pills.append(pill)

        # 4. detail tabs (Why · Senior is the default)
        style = ttk.Style(root)
        style.configure("Coach.TNotebook", background=self.BG, borderwidth=0)
        style.configure("Coach.TNotebook.Tab", padding=(8, 1), font=("Segoe UI", 8))
        self.tabs = ttk.Notebook(self.active, style="Coach.TNotebook")
        self.tabs.pack(fill="both", expand=True, padx=12, pady=(2, 0))
        self.tab_frames = {}
        for name in TABS:
            frame = tk.Frame(self.tabs, bg="white", height=TAB_HEIGHT, width=590)
            frame.pack_propagate(False)  # fixed height: a long tab can never grow the cockpit past 900 px
            self.tabs.add(frame, text=name)
            self.tab_frames[name] = frame
        why = self.tab_frames["Why · Senior"]  # completed candle: senior, candle psychology, entry location
        self.senior_head = tk.Label(why, anchor="w", justify="left", font=("Segoe UI", 11, "bold"), fg=INK, bg="white",
                                    wraplength=CARD_TEXT, pady=0)
        self.senior_head.pack(fill="x", padx=4, pady=(3, 1))
        self.senior = tk.Label(why, anchor="w", justify="left", font=("Segoe UI", 9), bg="white", wraplength=CARD_TEXT,
                               pady=0)
        self.senior.pack(fill="x", padx=4, pady=(0, 3))
        self.candle = tk.Label(why, anchor="w", justify="left", font=CANDLE_FONT, fg=self.MUTED, bg="white")
        self.candle.pack(fill="x", padx=4)
        self.entry = tk.Label(why, anchor="w", justify="left", font=CANDLE_FONT, fg=INK, bg="white")
        self.entry.pack(fill="x", padx=4)
        self.entry_note = tk.Label(why, anchor="w", font=CANDLE_FONT, fg=self.MUTED, bg="white")  # signals only
        journey_tab = self.tab_frames["EMA Journey"]
        self.journey_title = tk.Label(journey_tab, anchor="w", font=("Segoe UI", 9, "bold"), fg=self.MUTED, bg="white")
        self.journey_title.pack(fill="x", padx=4, pady=(2, 0))
        self.journey_strip = tk.Label(journey_tab, anchor="w", font=("Segoe UI", 10, "bold"), fg="#0b5394", bg="white")
        self.journey_strip.pack(fill="x", padx=4, pady=(1, 3))
        self.journey = tk.Label(journey_tab, anchor="w", justify="left", font=("Segoe UI", 8), bg="white",
                                wraplength=590)
        self.journey.pack(fill="x", padx=4)
        self.journey_note = tk.Label(journey_tab, anchor="w", font=("Segoe UI", 7), fg=self.MUTED, bg="white")
        self.journey_note.pack(fill="x", padx=4, pady=(2, 0))
        tk.Label(self.tab_frames["What changed"], text="Since the previous candle", anchor="w",
                 font=("Segoe UI", 9, "bold"), fg=self.MUTED, bg="white").pack(fill="x", padx=4, pady=(2, 0))
        self.changes = tk.Label(self.tab_frames["What changed"], anchor="w", justify="left", font=("Segoe UI", 10),
                                fg=INK, bg="white", wraplength=590)
        self.changes.pack(fill="x", padx=4, pady=2)
        read_tab = self.tab_frames["Candle Read"]
        read_bar = ttk.Scrollbar(read_tab, orient="vertical")
        read_bar.pack(side="right", fill="y")
        self.candle_read = tk.Text(read_tab, font=("Consolas", 8), fg=INK, bg="white", wrap="word", relief="flat",
                                   borderwidth=0, padx=4, pady=2, yscrollcommand=read_bar.set, cursor="arrow")
        self.candle_read.pack(side="left", fill="both", expand=True)
        read_bar.configure(command=self.candle_read.yview)
        self.candle_read.tag_configure("head", font=("Segoe UI", 9, "bold"))
        self.candle_read.tag_configure("pass", foreground="#1e7e34")
        self.candle_read.tag_configure("fail", foreground="#c0392b")
        self.candle_read.configure(state="disabled")
        early_tab = self.tab_frames["Early Watch"]
        tk.Label(early_tab, text=f"Possible turns the six rules cannot see yet — display only, never a signal "
                 f"({EARLY_DEFINITION})", anchor="w", font=("Segoe UI", 9, "bold"), fg=self.MUTED,
                 bg="white").pack(fill="x", padx=4, pady=(2, 0))
        self.early = tk.Label(early_tab, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg="white",
                              wraplength=590)
        self.early.pack(fill="x", padx=4, pady=2)
        notes_tab = self.tab_frames["Notes"]
        self.live_banner = tk.Label(notes_tab, anchor="w", justify="left", font=("Segoe UI", 8, "bold"), bg="white",
                                    wraplength=590)  # the live check's senior note (also in the toast)
        self.live_banner.pack(fill="x", padx=4, pady=(2, 0))
        self.notes = tk.Label(notes_tab, anchor="w", justify="left", font=("Segoe UI", 8), bg="white",
                              wraplength=590, text=NO_NOTES)
        self.notes.pack(fill="x", padx=4, pady=(0, 2))
        details = self.tab_frames["Structure details"]
        bar = tk.Scrollbar(details)
        bar.pack(side="right", fill="y")
        self.details = tk.Text(details, font=("Segoe UI", 8), bg="white", bd=0, wrap="word", yscrollcommand=bar.set,
                               state="disabled", padx=4)
        self.details.pack(fill="both", expand=True)
        from bots.xau_screenshot.coach.htf_context import COLOUR as HTF_COLOUR

        for direction, colour in HTF_COLOUR.items():
            self.details.tag_configure(f"head:{direction}", font=("Segoe UI", 10, "bold"), foreground=colour)
        self.details.tag_configure("muted", foreground=self.MUTED)
        self.details.tag_configure("small", font=("Segoe UI", 7), foreground=self.MUTED)
        bar.configure(command=self.details.yview)
        self.body.update_idletasks()
        self._fit_body()

    def _build_context_band(self, root) -> None:
        """MARKET CONTEXT: 4H · 1H · 15M cards and how they relate. Context only — never changes BUY/SELL/WAIT."""
        tk = self.tk
        band = tk.Frame(root, bg=self.BG)
        self.context_band = band
        head = tk.Frame(band, bg=self.BG)
        head.pack(fill="x")
        self._band_head = head
        tk.Label(head, text="MARKET CONTEXT", font=("Segoe UI", 9, "bold"), fg=INK, bg=self.BG, pady=0).pack(side="left")
        tk.Label(head, text=CONTEXT_HEADING, font=("Segoe UI", 7), fg=self.MUTED, bg=self.BG, pady=0).pack(side="left",
                                                                                                  padx=(6, 0))
        self.context_note = tk.Label(band, anchor="w", font=("Segoe UI", 7), fg="#c0392b", bg=self.BG, pady=0)
        row = tk.Frame(band, bg=self.BG, height=CONTEXT_HEIGHT)
        row.pack(fill="x", pady=(1, 0))
        row.pack_propagate(False)
        row.grid_propagate(False)
        for column in range(3):
            row.grid_columnconfigure(column, weight=1, uniform="tf")
        row.grid_columnconfigure(3, minsize=RELATION_WIDTH)
        row.grid_rowconfigure(0, weight=1)
        self.context_cards = {}
        for column, tf in enumerate(("4H", "1H", "15M")):
            card = tk.Frame(row, bg="white", highlightthickness=1, highlightbackground=BORDER)
            card.grid(row=0, column=column, sticky="nsew", padx=(0, 6))
            title = tk.Frame(card, bg="white")
            title.pack(fill="x", padx=6, pady=(1, 0))
            name = tk.Label(title, text=tf, font=("Segoe UI", 11, "bold"), fg=INK, bg="white", pady=0)
            name.pack(side="left")
            role = tk.Label(title, text=ROLE[tf], font=("Segoe UI", 8), fg=self.MUTED, bg="white")
            role.pack(side="left", padx=(6, 0))
            if tf == "15M":  # the decision candle: its close is what the trader waits for
                countdown = tk.Label(title, font=("Consolas", 12, "bold"), fg="white", bg=COUNTDOWN_BG, padx=6, pady=0)
            else:
                countdown = tk.Label(title, font=("Consolas", 8, "bold"), fg="#0b5394", bg="white", pady=0)
            countdown.pack(side="right")
            badges = tk.Frame(card, bg="white")
            badges.pack(fill="x", padx=6, pady=(0, 1))
            badge = tk.Label(badges, font=("Segoe UI", 9, "bold"), fg="white", bg=self.MUTED, padx=6, pady=0)
            badge.pack(side="left")
            tag = tk.Label(badges, font=("Segoe UI", 7), fg=INK, bg="white", padx=4, highlightthickness=1,
                           highlightbackground=BORDER)
            tag.pack(side="left", padx=(5, 0))
            rows = tk.Frame(card, bg="white")
            rows.pack(fill="x", padx=6)
            rows.grid_columnconfigure(1, weight=1)
            values = {}
            for r, key in enumerate(CARD_ROWS):
                tk.Label(rows, text=key, anchor="nw", font=("Segoe UI", 7, "bold"), fg=self.MUTED, bg="white",
                         width=8, pady=0, bd=0).grid(row=r, column=0, sticky="nw")
                v = tk.Label(rows, anchor="w", justify="left", font=("Segoe UI", 8), fg=INK, bg="white",
                             wraplength=CARD_VALUE_WRAP, pady=0, bd=0)
                v.grid(row=r, column=1, sticky="w")
                values[key] = v
            self.context_cards[tf] = {"frame": card, "parts": (card, title, name, role, badges, tag) + ((countdown,) if tf != "15M" else ()) + (rows,),
                                      "countdown": countdown,
                                      "badge": badge, "tag": tag, **values}
        rel = tk.Frame(row, bg="white", highlightthickness=1, highlightbackground=BORDER)
        rel.grid(row=0, column=3, sticky="nsew")
        tk.Label(rel, text="TIMEFRAME RELATIONSHIP", anchor="w", font=("Segoe UI", 8, "bold"), fg=INK,
                 bg="white", pady=0).pack(fill="x", padx=6, pady=(2, 0))
        grid = tk.Frame(rel, bg="white")
        grid.pack(fill="x", padx=6)
        self.relation_rows = []
        for r in range(3):
            tf = tk.Label(grid, font=("Segoe UI", 8, "bold"), fg=INK, bg="white", width=4, anchor="w")
            badge = tk.Label(grid, font=("Segoe UI", 8, "bold"), fg="white", bg="white", width=10, pady=0)
            note = tk.Label(grid, anchor="w", font=("Segoe UI", 8), fg=INK, bg="white")
            tf.grid(row=r, column=0, sticky="w", pady=0)
            badge.grid(row=r, column=1, sticky="w", padx=(0, 6))
            note.grid(row=r, column=2, sticky="w")
            self.relation_rows.append((tf, badge, note))
        self.relation_summary = tk.Label(rel, anchor="w", justify="left", font=("Segoe UI", 8), fg=INK, bg="#f4f7fa",
                                         wraplength=RELATION_WIDTH - 20)
        self.relation_summary.pack(fill="x", padx=6, pady=(1, 2))
        self._htf_shown: tuple = ()
        self._m15 = None
        self._tick_countdowns()

    def _tick_countdowns(self) -> None:
        """Live time left on each forming candle (wall clock, display only; blank while a past candle is shown)."""
        now = datetime.now(CHART_TZ)
        for tf, minutes in COUNTDOWN_MINUTES.items():
            text = candle_countdown(now, minutes) if self.mode == "live" else ""
            label = self.context_cards[tf]["countdown"]
            if tf == "15M":
                text = text.removeprefix("closes in ")  # the pill has room for the time only
                last_minute = text and (bucket_open(now, 15) + timedelta(minutes=15) - now).total_seconds() <= 60
                label.configure(text=text, bg=COUNTDOWN_FINAL_BG if last_minute else COUNTDOWN_BG if text else "white")
            else:
                label.configure(text=text)
        self.root.after(1000 - now.microsecond // 1000, self._tick_countdowns)

    def _render_card(self, tf: str, badge: str, colour: str, tint: str, tag: str, *rows: str) -> None:
        card = self.context_cards[tf]
        for part in card["parts"]:
            part.configure(bg=tint)
        for child in card["parts"][-1].grid_slaves():
            child.configure(bg=tint)
        card["badge"].configure(text=badge, bg=colour)
        card["tag"].configure(text=tag, bg=tint)
        for key, text in zip(CARD_ROWS, rows + ("",) * len(CARD_ROWS)):
            card[key].configure(text=text)

    def _render_m15(self, view: CoachView) -> None:
        """The 15M card: the engine's own completed-candle facts (nothing recomputed)."""
        failing = [r.number for r in view.rules if r.ok is False]
        tag = ("All six rules pass" if not failing else
               f"Rule {failing[0]} blocks" if len(failing) == 1 else f"Rules {', '.join(map(str, failing))} fail")
        structure = next((r.value for r in view.seeing if r.label == "Structure"), "")
        close_ema = next((r.value for r in view.seeing if r.label == "Close vs EMA"), "")
        self._m15 = (view.decision, view.m15_direction)
        first = next((r for r in view.rules if r.ok is False), None)
        side = close_ema.split()[0].lower() if close_ema else ""
        self._render_card("15M", view.decision, view.colour, "#eef4fb", tag, _structure_line(structure),
                          f"{first.name}: {first.value}" if first else "Every rule holds",
                          f"Close {side} EMA5" if side in ("above", "below") else "n/a",
                          view.candle.split("(")[0].replace("closed", "").strip())

    def _render_context(self, htf) -> None:
        from bots.xau_screenshot.coach.htf_context import COLOUR, TINT, relate

        self._htf_shown = tuple(htf)
        by_tf = {c.label: c for c in htf}
        for tf in ("4H", "1H"):
            c = by_tf.get(tf)
            if c is None:
                self._render_card(tf, "—", self.MUTED, "white", "")
                continue
            age = c.freshness.replace("closed ", "").replace(" before this analysis", " ago")
            last = "none" if c.last_close is None else f"{c.last_close:%m-%d %H:%M} · {age}"
            self._render_card(tf, c.direction, COLOUR[c.direction], TINT[c.direction], c.tag, c.short, c.now,
                              c.ema_short, last)
        decision, m15 = self._m15 or ("", "")
        rel = relate(by_tf.get("4H"), by_tf.get("1H"), decision, m15)
        for i, (tf, badge, note) in enumerate(self.relation_rows):
            if i < len(rel.rows):
                name, text, words = rel.rows[i]
                colour = DECISION_COLOURS.get(text.upper()) or COLOUR.get(text.upper(), self.MUTED)
                tf.configure(text=name)
                badge.configure(text=text, bg=colour)
                note.configure(text=words)
            else:
                tf.configure(text="")
                badge.configure(text="", bg="white")
                note.configure(text="")
        self.relation_summary.configure(text=rel.summary if htf else "")
        self.details.configure(state="normal")
        self.details.delete("1.0", "end")
        if not htf:
            self.details.insert("end", "Higher-timeframe context not available for this candle.")
        for i, c in enumerate(htf):
            for text, style in ([("", "")] if i else []) + htf_compact(c):
                self.details.insert("end", text + "\n", style or ())
        self.details.configure(state="disabled")

    def _refit(self) -> None:
        self.body.update_idletasks()
        self._fit_body()

    def _fit_body(self) -> None:
        """The scroll area is exactly as tall as its content; a shorter window scrolls instead of cutting it."""
        w, h = self.body.winfo_reqwidth(), self.body.winfo_reqheight()
        self.body_canvas.configure(scrollregion=(0, 0, w, h), height=h)

    def _on_wheel(self, event) -> None:
        widget = event.widget
        if not hasattr(widget, "winfo_toplevel") or widget.winfo_toplevel() is not self.root:
            return  # another window (inspector, backtests …) or a combobox list: not ours
        step = -1 if event.delta > 0 else 1
        if widget is self.map_canvas:
            self.zoom_map(step)
        elif widget is not self.details and self.body.winfo_height() > self.body_canvas.winfo_height():
            self.body_canvas.yview_scroll(step, "units")

    def zoom_map(self, step: int) -> None:
        """Fewer (step -1) or more (step +1) completed candles on the Market Map. Display only: the same candles,
        levels and marks the engine evaluated; nothing about the decision changes."""
        if self.mode == "simulator":
            return
        i = min(range(len(ZOOM_STEPS)), key=lambda k: abs(ZOOM_STEPS[k] - self.map_visible))
        n = ZOOM_STEPS[max(0, min(len(ZOOM_STEPS) - 1, i + step))]
        if n == self.map_visible:
            return
        self.map_visible = n
        self.zoom_label.configure(text=f"{n} candles")
        view = self._map_view
        if view is None or view.map_zoom is None:
            return
        chart = view.map_zoom(n)
        if chart is not None and self._live_marker is not None:
            chart = with_live(chart, *self._live_marker)
        self._chart = chart
        draw_market_map(self.map_canvas, self._chart, MAP_WIDTH, MAP_HEIGHT)
        self._draw_inspect_highlight()
        self._signals, self._signals_pending = None, None  # markers belong to a candle set: recompute for this one
        self._refresh_signals()

    def _request_context(self, view: CoachView) -> None:
        """Replace the engine-window context with the deeper history's, computed off the Tk thread."""
        self._ctx_token += 1
        self.context_note.configure(text="")
        self.context_note.pack_forget()
        if self.context_source is None or view.htf_cut is None:
            return
        token, source, cut, as_of = self._ctx_token, self.context_source, view.htf_cut, view.htf_as_of
        results = self._ctx_results

        def work() -> None:
            try:
                results.put((token, source.context(cut, as_of)))
            except Exception as e:  # noqa: BLE001 - shown in the strip, never raised into the cockpit
                results.put((token, e))

        threading.Thread(target=work, name="xau-coach-htf", daemon=True).start()
        self.root.after(100, self._poll_context)

    def _poll_context(self) -> None:
        while True:
            try:
                token, result = self._ctx_results.get_nowait()
            except queue.Empty:
                self.root.after(100, self._poll_context)
                return
            if token == self._ctx_token:
                break
        if isinstance(result, Exception) or not result:
            self.context_note.configure(text=f"deeper 4H / 1H history unavailable ({result or 'no candles'}); "
                                             "showing the engine's 3-day window")
            self.context_note.pack(fill="x", after=self._band_head)
            return
        self._render_context(result)

    def _context_texts(self) -> list[str]:
        shown = getattr(self, "_htf_shown", ())
        if not shown:
            return []
        rows = [" · ".join(x.cget("text") for x in row if x.cget("text")) for row in self.relation_rows]
        return ["MARKET CONTEXT · " + CONTEXT_HEADING, *self._shown(self.context_note),
                *(line for c in shown for line in c.lines() if line), "TIMEFRAME RELATIONSHIP",
                *(r for r in rows if r), *self._shown(self.relation_summary)]

    def _build_action_bar(self) -> None:
        tk = self.tk
        bar = tk.Frame(self.dock, bg=ACTION_BG, highlightthickness=1, highlightbackground="#d5dbe1")
        bar.grid(row=0, column=0, sticky="new", padx=12, pady=(2, 2))
        self.action = bar
        tk.Label(bar, text="QUESTION", anchor="w", font=("Segoe UI", 9, "bold"), fg=self.MUTED,
                 bg=ACTION_BG).pack(fill="x", padx=8, pady=(3, 0))
        self.question = tk.Label(bar, anchor="w", justify="left", font=("Segoe UI", 10, "bold"), bg=ACTION_BG,
                                 wraplength=590, text=NO_QUESTION)
        self.question.pack(fill="x", padx=8)
        self.rule_row = tk.Frame(bar, bg=ACTION_BG)
        self.rule_row.pack(fill="x", padx=8, pady=2)
        self.rule_buttons = []
        for n in range(1, 7):
            b = tk.Button(self.rule_row, text=f"Rule {n}", width=7, state="disabled",
                          command=lambda n=n: self._answer(n))
            b.grid(row=0, column=n - 1, padx=2)
            self.rule_buttons.append(b)
        self.skip_button = tk.Button(self.rule_row, text="Skip", width=6, state="disabled", command=self._skip)
        self.skip_button.grid(row=0, column=6, padx=8)
        # Phase 6A: ungraded "Your decision" row, shown on BUY/SELL candles only
        self.decision_row = tk.Frame(bar, bg=ACTION_BG)
        tk.Label(self.decision_row, text="Your decision (ungraded):", fg=self.MUTED, bg=ACTION_BG,
                 font=("Segoe UI", 9)).grid(row=0, column=0, padx=(0, 6))
        self.decision_buttons = {}
        for col, (key, text) in enumerate(DECISIONS.items(), start=1):
            b = tk.Button(self.decision_row, text=text, state="disabled", command=lambda k=key: self._decide(k))
            b.grid(row=0, column=col, padx=2)
            self.decision_buttons[key] = b
        self.reason = tk.Entry(bar, fg=self.MUTED)
        self.reason.insert(0, REASON_HINT)
        self.reason.bind("<FocusIn>", self._clear_hint)
        self.reason.pack(fill="x", padx=8, pady=2)
        self._signal_candle = False
        self.result = tk.Label(bar, anchor="w", justify="left", font=("Segoe UI", 9), bg=ACTION_BG, wraplength=590)
        self.result.pack(fill="x", padx=8, pady=(0, 3))

    # --- identity (which code this window runs) -------------------------------------------------------------

    def _identity_text(self, on_disk: str | None = None) -> str:
        text = f"started {self.started:%H:%M:%S} · build {self.build}"
        return text if on_disk in (None, self.build) else f"{text} · newer code on disk ({on_disk}): restart"

    def _check_build(self) -> None:
        on_disk = build_id()
        self.identity.configure(text=self._identity_text(on_disk), fg="#9fb0c2" if on_disk == self.build else "#f5b041")

    # --- copy (read-only: the window's current text, nothing recomputed) -------------------------------------

    @staticmethod
    def _texts(widget) -> list[str]:
        return [c.cget("text") for c in widget.pack_slaves() if c.winfo_class() == "Label" and c.cget("text")]

    @staticmethod
    def _shown(*labels) -> list[str]:
        return [w.cget("text") for w in labels if w.winfo_manager() and w.cget("text")]

    @staticmethod
    def _canvas_texts(canvas, tags: tuple[str, ...]) -> list[str]:
        out = []
        for tag in tags:
            for item in canvas.find_withtag(tag):
                text = canvas.itemcget(item, "text")
                if text:
                    out.append(text)
        return out

    def _action_texts(self) -> list[str]:
        return ["QUESTION", *self._shown(self.question, self.result)]

    def copy_text(self) -> str:
        if self.is_waiting:
            lines = [TITLE, INSTRUMENT, *self._texts(self.waiting), "", *self._action_texts()]
        else:
            rules = [f"{m.cget('text')} {l.cget('text')}: {v.cget('text')}"
                     for m, l, v in (self.seeing_rows[i] for i in RULE_ORDER) if l.cget("text")]
            lines = [f"{TITLE} · {INSTRUMENT}", *self._shown(self.header, self.decision, self.state),
                     "WATCH THIS", *self._shown(self.watch),
                     *(["EARLY WATCH (display only)", *self._shown(self.early)] if self.early_tag.cget("text") else []),
                     *(["CANDLE READ", *text.splitlines()] if (text := self.candle_read.get("1.0", "end").strip()) else []),
                     "", *self._shown(self.live_line, self.live_now),
                     "", "WHAT I'M SEEING", *self._shown(self.seeing_note), *rules, *self._shown(self.candle),
                     "SENIOR", *self._shown(self.senior_head, self.senior, self.entry, self.entry_note),
                     "", *self._shown(self.journey_title, self.journey_strip, self.journey, self.journey_note,
                                      self.changes),
                     "Notes:", *self._shown(self.live_banner, self.notes),
                     "", *self._context_texts(),
                     "", *self._action_texts(),
                     "", "MARKET MAP", *self._canvas_texts(self.map_canvas, ("structure", "room")),
                     "", *self._canvas_texts(self.battle_canvas, ("title", "state", "headline", "watch",
                                                                   "live_line"))]
        status = self.status.cget("text")
        return "\n".join([*lines, *([f"Status: {status}"] if status else [])])

    def _own(self, event) -> bool:
        """Events from the coach window itself (not the Backtest Report window or a toast)."""
        try:
            return event.widget.winfo_toplevel() is self.root
        except (AttributeError, KeyError):
            return False

    def _ctrl_c(self, event) -> None:
        if event.widget is self.reason or not self._own(event):  # normal copy in the reason box / report window
            return
        self.copy_to_clipboard()

    def _context_menu(self, event) -> None:
        if self._own(event):
            self.menu.tk_popup(event.x_root, event.y_root)

    # --- Historical Candle Inspector (read-only; never touches the live decision, question or log) ------------------

    def _on_map_hover(self, event) -> None:
        """Crosshair: the price under the cursor and that candle's time and O/H/L/C. Display only."""
        from bots.xau_screenshot.coach.market_map import Frame, hover_text, price_at_y

        c = self.map_canvas
        c.delete("hover")
        if self.mode == "simulator" or self._chart is None:
            return
        price = price_at_y(self._chart, MAP_WIDTH, MAP_HEIGHT, event.y)
        frame = Frame(MAP_WIDTH, MAP_HEIGHT)
        if price is None or not frame.left <= event.x <= frame.plot_right:
            return
        dash, ink = (3, 3), "#7f8c8d"
        c.create_line(frame.left, event.y, frame.plot_right, event.y, fill=ink, dash=dash, tags=("hover",))
        c.create_line(event.x, frame.top, event.x, frame.plot_bottom, fill=ink, dash=dash, tags=("hover",))
        tag = c.create_text(frame.plot_right - 2, event.y - 1, anchor="se", text=f"{price}", fill="white",
                            font=("Segoe UI", 8, "bold"), tags=("hover", "hover_price"))
        c.create_rectangle(*c.bbox(tag), fill="#34495e", outline="#34495e", tags=("hover",))
        c.tag_raise(tag)
        i = candle_index_at(self._chart, MAP_WIDTH, event.x)
        if i is not None:
            info = c.create_text(frame.left + 2, frame.top + 2, anchor="nw", text=hover_text(self._chart, i),
                                 fill="white", font=("Segoe UI", 8), tags=("hover", "hover_candle"))
            c.create_rectangle(*c.bbox(info), fill="#34495e", outline="#34495e", tags=("hover",))
            c.tag_raise(info)

    def _on_map_click(self, event) -> None:
        if self.mode == "simulator":  # the map shows the simulated trade
            return
        i = candle_index_at(self._chart, MAP_WIDTH, event.x)
        if i is not None:
            self.go_to(self._chart.candles[i].opened_at)

    def open_profile(self):
        """Phase 7: the learning profile from the learning log (read-only), in a separate window."""
        from bots.xau_screenshot.coach.profile import LOG
        from bots.xau_screenshot.coach.profile_view import ProfileWindow

        if self.profile_window is not None and self.profile_window.top.winfo_exists():
            self.profile_window.load()
            self.profile_window.top.deiconify()
            self.profile_window.top.lift()
            return self.profile_window
        self.profile_window = ProfileWindow(self.root, self.profile_log_path or LOG)
        return self.profile_window

    def open_timeline(self):
        """Stage 3: today's candles in a separate read-only window; a row opens the Candle Inspector."""
        from bots.xau_screenshot.coach.timeline_view import TimelineWindow

        if self.timeline_window is not None and self.timeline_window.top.winfo_exists():
            self.timeline_window.top.deiconify()
            self.timeline_window.top.lift()
            return self.timeline_window

        def inspect(candle) -> None:
            tl = self.timeline_window.timeline if self.timeline_window else None
            self.go_to(candle.opened_at, history=tl.history if tl else None)
            self.root.deiconify()
            self.root.lift()

        builder = self.timeline_builder
        if builder is None:
            from bots.xau_screenshot.coach.timeline import build_timeline

            store = self._rules()  # captured instead of the window: the builder runs on a worker thread

            def builder():
                return build_timeline(version=store.active().version)
        self.timeline_window = TimelineWindow(self.root, on_inspect=inspect, builder=builder)
        return self.timeline_window

    def inspect_candle(self, candle, wait: bool = False, history=None):
        self._inspect_open = candle.opened_at
        self._draw_inspect_highlight()
        if self.inspector is None or not self.inspector.top.winfo_exists():
            if self.inspector_factory is not None:
                self.inspector = self.inspector_factory(self.root)
            else:
                from bots.xau_screenshot.coach.inspector_view import CandleInspector

                self.inspector = CandleInspector(self.root, history_source=self.history_cache.get,
                                                 rules_source=self.active_rules)
        self.inspector.show_candle(candle, wait=wait, history=history)
        return self.inspector

    # --- Stage 2: past-signal markers (replayed history; never the live decision) ----------------------------------

    def _toggle_signals(self) -> None:
        if self.show_signals.get():
            self._refresh_signals()
        else:
            self.map_canvas.delete("past_signal")
            self.signals_status.configure(text="")

    def _current_last(self):
        return self._chart.candles[-1].opened_at if self._chart is not None and self._chart.candles else None

    def _refresh_signals(self) -> None:
        """Markers belong to one chart (its newest candle). A new candle makes them stale: hide and recompute."""
        if not self.show_signals.get() or self.mode == "simulator":
            return
        last = self._current_last()
        if last is None:
            return
        if self._signals is not None and self._signals.for_last == last:
            self._draw_signal_markers()
            return
        self.map_canvas.delete("past_signal")
        if self._signals_pending == last:
            return
        self._signals_pending = last
        self.signals_status.configure(text="loading past signals…")
        candles = list(self._chart.candles)
        # everything the worker needs is taken here, on the Tk thread: the worker never touches the window
        source = self.session.history if self.mode == "history" and self.session.history is not None else None
        fetch, log_path, results = self.history_cache.get, self.signals_log_path, self._signals_results
        version = self.active_rules().version

        def work() -> None:
            from bots.xau_screenshot.coach.inspector import past_signals

            try:
                result = past_signals(source if source is not None else fetch(), candles, log_path, version)
            except Exception as e:  # noqa: BLE001 — shown beside the toggle, never raised into the coach
                result = e
            results.put((last, result))

        threading.Thread(target=work, name="xau-past-signals", daemon=True).start()
        self.root.after(100, self._poll_signals)

    def _poll_signals(self) -> None:
        try:
            last, result = self._signals_results.get_nowait()
        except queue.Empty:
            self.root.after(100, self._poll_signals)
            return
        self._signals_pending = None
        if last != self._current_last():  # computed for an older chart: never shown
            self._refresh_signals()
            return
        if isinstance(result, Exception):
            self._signals = None
            self.signals_status.configure(text=f"past signals unavailable: {result}")
            return
        self._signals = result
        self._draw_signal_markers()

    def _draw_signal_markers(self) -> None:
        if self.mode == "simulator":
            return
        self.map_canvas.delete("past_signal")
        sig = self._signals
        if not self.show_signals.get() or sig is None or sig.for_last != self._current_last():
            return
        index = {c.opened_at: i for i, c in enumerate(self._chart.candles)}
        for opened_at, m in sig.markers.items():
            i = index.get(opened_at)
            if i is None:
                continue
            cx, y_high, y_low, top, bottom = candle_anchor(self._chart, MAP_WIDTH, MAP_HEIGHT, i)
            x0, _, x1, _ = candle_box(self._chart, MAP_WIDTH, MAP_HEIGHT, i)
            half = min(5.0, (x1 - x0) * 0.45)  # stays inside its own candle slot, so a click selects this candle
            tags = ("past_signal", f"past_signal:{i}", f"past_{(m.replay or 'none').lower()}")
            if m.replay == "BUY":
                my = min(y_low + 22, bottom - 2)
                self.map_canvas.create_polygon(cx - half, my, cx + half, my, cx, my - 8, fill="#1b8a3a", outline="white",
                                               tags=tags)
            elif m.replay == "SELL":
                my = max(y_high - 22, top + 2)
                self.map_canvas.create_polygon(cx - half, my, cx + half, my, cx, my + 8, fill="#c0392b", outline="white",
                                               tags=tags)
            if m.differs:  # the live coach logged something else for this candle
                ty = max(y_high - 34, top + 6)
                self.map_canvas.create_text(cx, ty, text="!", fill="#e67e22", font=("Segoe UI", 9, "bold"),
                                            tags=("past_signal", f"past_signal:{i}", "past_differs"))
        parts = [f"{sig.count('BUY')} ▲ BUY · {sig.count('SELL')} ▼ SELL replayed in {sig.replayed} candles"]
        if sig.unavailable:
            parts.append(f"{len(sig.unavailable)} not reconstructable")
        if sig.discrepancies:
            parts.append(f"{sig.discrepancies} ! differ from live log")
        self.signals_status.configure(text=" · ".join(parts))

    # --- history mode: a past candle shown in the cockpit itself (read-only replay) ----------------------------

    def _live_latest(self):
        chart = self._live_view.chart if self._live_view is not None else None
        return chart.candles[-1].opened_at if chart is not None and chart.candles else None

    def _update_nav(self) -> None:
        hist = self.mode == "history"
        self.live_button.configure(state="normal" if hist else "disabled")
        self.next_button.configure(state="normal" if hist else "disabled")
        self.prev_button.configure(state="normal" if (hist or self._live_latest() is not None) else "disabled")
        self.play_button.configure(state="normal" if hist else "disabled",
                                   text="■ Stop" if self.playing else "▶ Play")
        label = "PLAYING — not live" if self.playing else "HISTORY — not live" if hist else "LIVE"
        self.nav_status.configure(text=label, fg=INK_HIST if hist else "#0b5394")

    def _arrow(self, event, delta: int) -> None:
        if not self._own(event) or event.widget.winfo_class() in ("Entry", "Text", "TCombobox"):
            return
        if self.mode == "history" or delta < 0:
            self.manual_step(delta)

    # --- auto-play -------------------------------------------------------------------------------------------

    def _play_ms(self) -> int:
        return self.play_interval_ms or PLAY_SPEEDS.get(self.play_speed.get(), 2000)

    def toggle_play(self) -> None:
        if self.playing:
            self.stop_play()
        else:
            self.start_play()

    def start_play(self) -> None:
        if self.mode != "history" or self._hist is None:
            self.nav_status.configure(text="go to a candle first (◀ Previous or Go to), then Play", fg=INK_HIST)
            return
        self.playing = True
        self._update_nav()
        self._schedule_play()

    def stop_play(self) -> None:
        self.playing = False
        if self._play_job is not None:
            self.root.after_cancel(self._play_job)
            self._play_job = None
        if hasattr(self, "play_button"):
            self._update_nav()

    def _schedule_play(self) -> None:
        """The next candle comes one interval after this one is on screen (its layout finished), never sooner."""
        if self.playing and self._play_job is None:
            self._play_job = self.root.after_idle(self._start_play_timer)

    def _start_play_timer(self) -> None:
        self._play_job = self.root.after(self._play_ms(), self._play_tick) if self.playing else None

    def _play_tick(self) -> None:
        self._play_job = None
        if self.playing:
            self.step(1, from_play=True)  # the next tick is scheduled once this candle has been shown

    def manual_step(self, delta: int) -> None:
        self.stop_play()
        self.step(delta)

    def step(self, delta: int, from_play: bool = False) -> None:
        if self.mode == "history" and self._hist is not None:
            base = self._hist.candle.opened_at
        else:
            base = self._live_latest()
        if base is None:
            return
        target = base + BAR * delta
        latest = self._live_latest()
        if latest is not None and target > latest:
            self.go_live()  # auto-play reaches the newest candle: back to live, play stops
            return
        self.go_to(target, from_play=from_play)

    def _clear_goto_hint(self, _event=None) -> None:
        if self.goto_entry.get() == GOTO_HINT:
            self.goto_entry.delete(0, "end")
            self.goto_entry.configure(fg="black")

    def _go_to_entry(self, _event=None) -> None:
        from bots.xau_screenshot.coach.history_mode import parse_close

        try:
            close = parse_close(self.goto_entry.get(), datetime.now(CHART_TZ))
        except ValueError as e:
            self.nav_status.configure(text=str(e), fg="#c0392b")
            return
        self.go_to(close - BAR)

    def go_to(self, opened_at, history=None, wait: bool = False, from_play: bool = False) -> None:
        """Show the candle that opened at `opened_at` in the cockpit, as the coach would have seen it at its close."""
        if not from_play:
            self.stop_play()  # a manual jump (map, Go to, timeline, trades) takes over from auto-play
        if self.mode == "simulator":
            self._leave_simulator()
            self.mode = "history"
        latest = self._live_latest()
        if latest is not None and opened_at > latest:
            self.nav_status.configure(text="that candle has not closed yet", fg="#c0392b")
            return
        self._hist_token += 1
        token = self._hist_token
        self.nav_status.configure(text="loading history…", fg=INK_HIST)

        session, results = self.session, self._hist_results
        version = self.active_rules().version  # resolved on the Tk thread; the worker never touches the window

        def work() -> None:
            try:
                if history is not None:
                    session.use(history)
                result = session.inspect_at(opened_at, version)
            except Exception as e:  # noqa: BLE001 — shown in the cockpit, never raised into the live loop
                result = e
            results.put((token, result))

        if wait:
            work()
            self._deliver_history()
            return
        threading.Thread(target=work, name="xau-history-mode", daemon=True).start()
        self.root.after(100, self._poll_history)

    def _poll_history(self) -> None:
        if not self._deliver_history():
            self.root.after(100, self._poll_history)

    def _deliver_history(self) -> bool:
        while True:  # results of an older request (replaced by a newer one, or by a live candle) are dropped
            try:
                token, result = self._hist_results.get_nowait()
            except queue.Empty:
                return False
            if token == self._hist_token:
                break
        if isinstance(result, Exception):
            self.stop_play()
            self._pending_sim = None
            self.nav_status.configure(text=f"history unavailable: {result}", fg="#c0392b")
            return True
        self._render_history(result)
        self._open_pending_simulation()
        self._schedule_play()
        return True

    def go_live(self) -> None:
        self.stop_play()
        if self.mode == "simulator":
            self._leave_simulator()
            self.mode = "history"
        if self.mode != "history":
            return
        self.mode, self._hist, self._inspect_open = "live", None, None
        self._hist_token += 1
        if self._live_view is not None:
            view = self._live_view
            self._render_analysis(view, f"Completed candle {view.candle}   ·   next close {view.next_close}")
            for note in self._live_notes:  # live checks that arrived while history was shown
                self._apply_live_note(note)
        self._update_nav()

    def _render_history(self, ins) -> None:
        from bots.xau_screenshot.coach.context import completed_label

        self.mode, self._hist = "history", ins
        c = ins.candle
        header = f"HISTORICAL · Candle {completed_label(c, with_date=True)} · replayed, not live"
        if ins.decision.ctx is None:
            self._render_unavailable(ins, header)
            self._update_nav()
            return
        view = build_view(ins.decision.ctx, None)
        if view.chart is not None:  # the replay's "live" price is the next candle's open: say so on the map
            levels = tuple(replace(lv, label=lv.label.replace("LIVE ", "NEXT OPEN ")) if lv.kind == "live" else lv
                           for lv in view.chart.levels)
            view = replace(view, chart=replace(view.chart, levels=levels))
        self._inspect_open = c.opened_at
        self._render_analysis(view, header, historical=True)
        for item in self.battle_canvas.find_withtag("live_line"):  # same relabel on the CURRENT BATTLE strip
            text = self.battle_canvas.itemcget(item, "text")
            if text.startswith("LIVE "):
                self.battle_canvas.itemconfigure(item, text="NEXT OPEN " + text[len("LIVE "):])
        self.live_frame.configure(bg=HIST_BG)
        self.live_line.configure(bg=HIST_BG, fg=INK_HIST, text=history_outcome_line(ins))
        self.live_now.configure(text=history_answer_line(ins), fg=INK, bg=HIST_BG)
        if not self.live_now.winfo_manager():
            self.live_now.pack(fill="x", padx=6, pady=0)
        if view.signal:
            self.sim_button.pack(side="right", padx=6, pady=2, before=self.live_line)
        self.seeing_note.configure(text="historical candle · the LIVE row uses the next candle's open (replay)")
        if view.signal:
            self.entry_note.configure(text="Live values in this card come from the replay (the next candle's open).")
        self.live_banner.configure(text="")
        self.notes.configure(text="\n".join(history_notes(ins)))
        self.tabs.tab(self.tab_frames["Notes"], text="Notes •")
        self._update_nav()
        self._refit()

    # --- Simulator mode (historical trade simulator; read-only) --------------------------------------------------

    def enter_simulator(self, wait: bool = False, run=None, policy: str | None = None, tp2: str | None = None):
        """Simulate the historical BUY/SELL candle shown in history mode, inside the cockpit. `run`: a prepared
        replay (a Ladder Backtest trade, with its policy and TP2 choice) instead of loading one."""
        ins = self._hist
        if self.mode != "history" or ins is None:
            return None
        if run is None and (ins.decision.signal is None or ins.decision.signal.value not in ("BUY", "SELL")):
            return None
        from bots.xau_screenshot.coach.simulator_view import SimulatorPanel

        self.stop_play()
        if self.sim_panel is None:
            self.sim_panel = SimulatorPanel(self.left, self.map_canvas, self.battle_canvas, self.exit_simulator,
                                            runner=self.simulator_runner, rules_source=self.active_rules)
        self.mode = "simulator"
        self.active.pack_forget()
        self.sim_panel.frame.pack(fill="both", expand=True)
        if run is not None:
            self.sim_panel.start(ins.candle.opened_at, run=run, policy=policy, tp2=tp2)
        else:
            self.sim_panel.start(ins.decision.candle.opened_at, wait=wait)
        return self.sim_panel

    def _open_pending_simulation(self) -> None:
        pending, self._pending_sim = self._pending_sim, None
        if pending is None or self._hist is None or self._hist.candle.opened_at != pending[0]:
            return
        _, run, policy, tp2 = pending
        self.enter_simulator(run=run, policy=policy, tp2=tp2)

    def open_ladder_trade(self, trade, data, wait: bool = False):
        """A Ladder Backtest trade, replayed in the Trade Simulator with the backtest's own inputs and configuration
        (the same engine call), on top of the cockpit's history view of its signal candle."""
        from bots.xau_screenshot.coach.simulator import from_backtest_trade

        self._pending_sim = (trade.signal_open, from_backtest_trade(trade, data), trade.config.policy,
                             trade.config.tp2)
        self.go_to(trade.signal_open, wait=wait)
        self.root.deiconify()
        self.root.lift()
        return self.sim_panel if self.mode == "simulator" else None

    def _leave_simulator(self) -> None:
        if self.sim_panel is not None and self.sim_panel.frame.winfo_manager():
            self.sim_panel.stop_play()
            self.sim_panel._token += 1  # a load still running is no longer shown
            self.sim_panel.frame.pack_forget()
            self.active.pack(fill="both", expand=True)

    def exit_simulator(self) -> None:
        """Back to the historical candle the simulation started from."""
        self._leave_simulator()
        if self._hist is not None:
            self._render_history(self._hist)
        else:
            self.mode = "history"
            self.go_live()

    def _show_candle_read(self, lines: tuple[str, ...]) -> None:
        t = self.candle_read
        t.configure(state="normal")
        t.delete("1.0", "end")
        for i, line in enumerate(lines):
            style = "head" if i == 0 or line == "WHAT TO WATCH NEXT" else ""
            if "✓" in line or "✗" in line:
                for k, part in enumerate(line.split(" · ")):
                    t.insert("end", " · " if k else "")
                    t.insert("end", part, "fail" if "✗" in part else "pass")
                t.insert("end", "\n")
            else:
                t.insert("end", line + "\n", style)
        t.configure(state="disabled")
        t.yview_moveto(0)

    def _show_early(self, lines: tuple[str, ...], tag: str) -> None:
        self.early.configure(text="\n".join(lines) if lines else "Nothing forming on the completed candle.")
        if tag:
            self.early_tag.configure(text=f"EARLY WATCH · {tag}", bg=self.decision.cget("bg"))
            self.early_tag.place(relx=1.0, rely=0.5, x=-8, anchor="e")
        else:
            self.early_tag.configure(text="")
            self.early_tag.place_forget()

    def _render_unavailable(self, ins, header: str) -> None:
        self._chart, self._battle = None, None
        draw_market_map(self.map_canvas, None, MAP_WIDTH, MAP_HEIGHT)
        draw_battle(self.battle_canvas, None, MAP_WIDTH, BATTLE_HEIGHT)
        self.header.configure(text=header, bg=HIST_BG, fg=INK_HIST)
        self.decision.configure(text="UNAVAILABLE", bg=DECISION_COLOURS["WAIT"])
        self.state.configure(text=f"Not reconstructed: {ins.decision.reason}.")
        self.watch.configure(text="No approximation is shown.")
        self._show_early((), "")
        self._show_candle_read(())
        self.live_frame.configure(bg=HIST_BG)
        self.live_line.configure(bg=HIST_BG, fg=INK_HIST, text="WHAT HAPPENED NEXT · unavailable for this candle")
        self.live_now.configure(text=history_answer_line(ins), fg=INK, bg=HIST_BG)
        if not self.live_now.winfo_manager():
            self.live_now.pack(fill="x", padx=6, pady=0)
        self.seeing_note.configure(text="")
        for mark, label, value in self.seeing_rows:
            mark.configure(text="")
            label.configure(text="")
            value.configure(text="")
        for pill in self.rule_pills:
            pill.configure(text="", bg="white")
        self._m15 = None
        self._render_card("15M", "—", self.MUTED, "white", "")
        for widget in (self.candle, self.senior_head, self.senior, self.entry, self.entry_note, self.journey_title,
                       self.journey_strip, self.journey, self.journey_note, self.changes):
            widget.configure(text="")
        self.live_banner.configure(text="")
        self._ctx_token += 1  # a context load still running is no longer shown
        self._render_context(())
        self.notes.configure(text=ins.history_note)
        self._refit()

    def _draw_inspect_highlight(self) -> None:
        self.map_canvas.delete("inspect_highlight")
        if self._chart is None or self._inspect_open is None:
            return
        index = {c.opened_at: i for i, c in enumerate(self._chart.candles)}.get(self._inspect_open)
        if index is None:  # the inspected candle has scrolled off the map
            return
        self.map_canvas.create_rectangle(*candle_box(self._chart, MAP_WIDTH, MAP_HEIGHT, index), outline="#f39c12", dash=(4, 2),
                                         width=2, tags=("inspect_highlight",))

    def open_backtest(self):
        """The LEGACY Phase 1 pip-strategy report viewer (separate window; reads stored report files only)."""
        from bots.xau_screenshot.coach.backtest_view import BacktestReportWindow

        if self.backtest_window is not None and self.backtest_window.top.winfo_exists():
            self.backtest_window.top.deiconify()
            self.backtest_window.top.lift()
            return self.backtest_window
        def jump(opened_at) -> None:
            self.go_to(opened_at)
            self.root.deiconify()
            self.root.lift()

        self.backtest_window = BacktestReportWindow(self.root, on_inspect=jump)
        return self.backtest_window

    def open_ladder_backtest(self):
        """The Ladder Backtest (separate window; the Trade Simulator's engine over every historical signal)."""
        from bots.xau_screenshot.coach.ladder_backtest_view import LadderBacktestWindow

        if self.ladder_window is not None and self.ladder_window.top.winfo_exists():
            self.ladder_window.top.deiconify()
            self.ladder_window.top.lift()
            return self.ladder_window
        self.ladder_window = LadderBacktestWindow(self.root, on_inspect=self.open_ladder_trade,
                                                  rules_source=self.active_rules)
        return self.ladder_window

    def _rules(self):
        from bots.xau_screenshot.rulebook.store import RulebookStore

        if self.rules_store is None:
            self.rules_store = RulebookStore()
        return self.rules_store

    def active_rules(self):
        """The active rulebook version (`Active`: version + any warning) — read fresh, so an activation applies to
        everything opened or coached afterwards; runs already shown keep their pinned version."""
        return self._rules().active()

    def _poll_rules(self) -> None:
        """On the Tk thread, every few seconds: re-read the badge only when the rulebook files changed (an activation
        from the Trading Rules window, another coach window or the CLI). No thread, no restart."""
        self._rules_job = None
        try:
            if not self.root.winfo_exists():
                return
            signature = self._rules().signature()
        except (self.tk.TclError, OSError):
            return
        if signature != self._rules_seen:
            self._rules_seen = signature
            self.refresh_rules_badge()
        try:
            self._rules_job = self.root.after(self.rules_poll_ms, self._poll_rules)
        except self.tk.TclError:  # the window is being destroyed
            pass

    def redraw_map(self) -> None:
        """Chart display settings changed (sessions / Kill Zones): same candles, drawn again."""
        if self.mode == "simulator":
            return
        draw_market_map(self.map_canvas, self._chart, MAP_WIDTH, MAP_HEIGHT)
        self._draw_inspect_highlight()
        self._signals, self._signals_pending = None, None
        self._refresh_signals()

    def refresh_rules_badge(self) -> str:
        """The header button names the active rulebook version (⚠ when the saved pointer is unusable)."""
        try:
            active = self._rules().active()
            text = f"Rules {active.version.id}" + (" ⚠" if active.warning else "")
        except Exception:  # noqa: BLE001 — the badge must never break the coach
            text = "Rules ⚠"
        self.rules_button.configure(text=text)
        return text

    def open_rules(self):
        """The Trading Rules window: view, edit, save and activate rulebook versions."""
        from bots.xau_screenshot.coach.rules_view import TradingRulesWindow

        if self.rules_window is not None and self.rules_window.top.winfo_exists():
            self.rules_window.top.deiconify()
            self.rules_window.top.lift()
            return self.rules_window
        self.rules_window = TradingRulesWindow(self.root, self._rules(), on_change=self.refresh_rules_badge,
                                               on_display=self.redraw_map)
        return self.rules_window

    def copy_to_clipboard(self) -> str:
        text = self.copy_text()
        self.root.clipboard_clear()
        self.root.clipboard_append(text)
        self.status.configure(text="Copied the coach text to the clipboard.")
        return text

    @property
    def is_waiting(self) -> bool:
        return bool(self.waiting.winfo_manager())

    def _set_buttons(self, enabled: bool) -> None:
        state = "normal" if enabled else "disabled"
        for b in self.rule_buttons + [self.skip_button]:
            b.configure(state=state)

    def _clear_hint(self, _event=None) -> None:
        if self.reason.get() == REASON_HINT:
            self.reason.delete(0, "end")
            self.reason.configure(fg="black")

    def _reason_text(self) -> str:
        text = self.reason.get()
        return "" if text == REASON_HINT else text

    def _reset_reason(self) -> None:
        self.reason.delete(0, "end")
        self.reason.insert(0, REASON_HINT)
        self.reason.configure(fg=self.MUTED)

    def _set_decisions(self, enabled: bool) -> None:
        for b in self.decision_buttons.values():
            b.configure(state="normal" if enabled else "disabled")

    def _decide(self, key: str) -> None:
        self._set_decisions(False)
        self.bridge.submit_decision(key, self._reason_text())
        self._reset_reason()

    def _answer(self, rule: int) -> None:
        self._set_buttons(False)
        self.bridge.submit(rule, self._reason_text())
        self._reset_reason()

    def _skip(self) -> None:
        self._set_buttons(False)
        self.bridge.skip()
        self.result.configure(text="Skipped (not logged).")

    def _pop(self) -> None:
        self.root.deiconify()
        self.root.lift()
        self.root.attributes("-topmost", True)
        self.root.after(1500, lambda: self.root.attributes("-topmost", False))
        self.root.bell()

    def show(self, view: CoachView) -> None:
        """A new completed live candle: always shown LIVE (it ends history mode), with the popup and beep."""
        if self.is_waiting:
            self.waiting.pack_forget()
            self.active.pack(fill="both", expand=True)
            self.context_band.pack(fill="x", padx=12, pady=(4, 0), before=self.active_row)
            self.map_box.pack(side="right", fill="y", padx=(0, 10), pady=(2, 4))
        self._live_view, self._live_notes = view, []
        self._leave_simulator()
        self.stop_play()
        self.mode, self._hist, self._inspect_open = "live", None, None
        self._hist_token += 1  # a history load still running is no longer shown
        self._render_analysis(view, f"Completed candle {view.candle}   ·   next close {view.next_close}")
        self._update_nav()

        if not self.reason.winfo_manager():  # the reason box returns for the new candle's question
            self.reason.pack(fill="x", padx=8, pady=2, before=self.result)
        self._reset_reason()
        self._signal_candle = view.signal
        if view.signal:
            self.decision_row.pack(fill="x", padx=8, pady=(2, 0), before=self.reason)
            self._set_decisions(True)
        else:
            self.decision_row.pack_forget()
            self._set_decisions(False)
        self.question.configure(text=view.question or "")
        self.result.configure(text="")
        self._check_build()
        self._pop()

    def _render_analysis(self, view: CoachView, header: str, historical: bool = False) -> None:
        """The analysis part of the cockpit (everything except the live question bar)."""
        self._map_view, self._live_marker = view, None
        self._chart = view.chart if self.map_visible == VISIBLE_CANDLES or view.map_zoom is None else \
            view.map_zoom(self.map_visible)
        draw_market_map(self.map_canvas, self._chart, MAP_WIDTH, MAP_HEIGHT)
        self._draw_inspect_highlight()
        self._refresh_signals()
        self._battle = view.battle
        draw_battle(self.battle_canvas, self._battle, MAP_WIDTH, BATTLE_HEIGHT)
        self.header.configure(text=header, bg=HIST_BG if historical else PANEL_BG,
                              fg=INK_HIST if historical else PANEL_MUTED)
        self.decision.configure(text=view.decision, bg=view.colour)
        self.state.configure(text=view.market_state)
        self.watch.configure(text=view.watch)
        self._show_early(view.early_watch, view.early_tag)
        self._show_candle_read(view.candle_read)

        live = view.seeing[LIVE_ROW] if len(view.seeing) > LIVE_ROW else None
        self.live_frame.configure(bg=LIVE_BG)
        self.live_line.configure(bg=LIVE_BG, text="" if live is None else (
            f"LIVE NOW · at analysis {view.as_of} · Price vs EMA {live.value} · Rule 2 {self.MARK[live.ok][0]}"))
        self.live_now.configure(text="", bg=LIVE_BG)
        self.live_now.pack_forget()
        self.sim_button.pack_forget()
        self.live_banner.configure(text="")

        self.seeing_note.configure(text=f"completed candle, fixed until the next close · LIVE row from the "
                                        f"analysis at {view.as_of}")
        for (mark, label, value), row in zip(self.seeing_rows, view.seeing):
            symbol, colour = self.MARK[row.ok]
            mark.configure(text=symbol, fg=colour)
            label.configure(text=("LIVE  " if row.live else "") + row.label, fg="#0b5394" if row.live else "black")
            value.configure(text=row.value)
        for i, row in enumerate(view.seeing):
            text, fg, bg = PILL[row.ok]
            self.rule_pills[i].configure(text=text, fg=fg, bg=bg)
        self.candle.configure(text="\n".join(view.psychology))
        self.senior_head.configure(text=view.senior[-1] if len(view.senior) > 1 else "",
                                   fg=HEADLINE_COLOURS.get(view.decision, INK))
        self.senior.configure(text="\n".join(view.senior[:-1] if len(view.senior) > 1 else view.senior))
        self.entry.configure(text="\n".join(view.entry))
        if view.signal or not view.entry or not view.entry[-1].endswith(NOT_APPLICABLE):
            self.entry.pack(fill="x", padx=4, after=self.candle)
        else:
            self.entry.pack_forget()  # no setup: "entry location does not apply" is noise while trading
        if view.signal:
            self.entry_note.configure(text=f"Live values in this card are from the analysis at {view.as_of}; "
                                           "live checks update LIVE NOW.")
            self.entry_note.pack(fill="x", padx=12, after=self.entry)
        else:
            self.entry_note.configure(text="")
            self.entry_note.pack_forget()

        self.journey_title.configure(text=view.journey[0] if view.journey else "")
        side = next((k for k in JOURNEY_COLOURS if view.journey and f"— {k}," in view.journey[0]), None)
        self.journey_strip.configure(text=view.journey_strip, fg=JOURNEY_COLOURS.get(side, self.MUTED))
        self.journey.configure(text="\n".join(x for x in view.journey[1:] if x != JOURNEY_NOTE))
        self.journey_note.configure(text=JOURNEY_NOTE if view.journey else "")
        self.changes.configure(text=change_lines(view.changes))
        self.notes.configure(text=NO_NOTES)
        self.tabs.tab(self.tab_frames["Notes"], text="Notes")
        self.tabs.select(self.tab_frames[DEFAULT_TAB])
        self._render_m15(view)
        self._render_context(view.htf)
        self._request_context(view)

    def show_grade(self, grade: Grade) -> None:
        if not self._signal_candle:  # answered: the grade takes the reason box's place (kept for the decision)
            self.reason.pack_forget()
        lines = [f"Score: {grade.score}/100", *grade.reasons, *grade.evidence_feedback]
        self.result.configure(text="\n".join(lines))

    def toast(self, note: LiveNote) -> None:
        tk = self.tk
        top = tk.Toplevel(self.root)
        top.overrideredirect(True)
        top.attributes("-topmost", True)
        bg = LIVE_CHANGED_BG if note.changed else LIVE_BG
        top.configure(bg=bg)
        tk.Label(top, text=note.senior, font=("Segoe UI", 10, "bold" if note.changed else "normal"), bg=bg,
                 anchor="w", justify="left").pack(fill="x", padx=10, pady=(8, 2))
        tk.Label(top, text=note.body, font=("Segoe UI", 9), bg=bg, anchor="w", justify="left").pack(fill="x", padx=10, pady=(0, 8))
        top.update_idletasks()
        x = top.winfo_screenwidth() - top.winfo_reqwidth() - 20
        y = top.winfo_screenheight() - top.winfo_reqheight() - 60
        top.geometry(f"+{x}+{y}")
        if note.changed:
            self.root.bell()
        top.after(TOAST_SECONDS * 1000, top.destroy)
        self._live_notes.append(note)
        if self.mode == "live":
            self._apply_live_note(note)
        self.status.configure(text=f"{note.title} — {note.body.splitlines()[0]}")

    def _apply_live_note(self, note: LiveNote) -> None:
        bg = LIVE_CHANGED_BG if note.changed else LIVE_BG
        self.live_frame.configure(bg=bg)
        self.live_line.configure(bg=bg)
        self.live_banner.configure(text=note.senior.replace("\n", "  "))
        notes = [note.body]  # the title is in the status line
        if note.changed and note.senior_now:  # the live evaluation's view, kept beside (not over) the completed one
            notes += ["Senior (live evaluation): " + " ".join(note.senior_now),
                      f"Watch (live evaluation): {note.watch_now}"]
        self.notes.configure(text="\n".join(notes))
        self.tabs.tab(self.tab_frames["Notes"], text="Notes •")
        if note.decision:
            self._show_live(note, bg)

    def _show_live(self, note: LiveNote, bg: str = LIVE_BG) -> None:
        """LIVE NOW and the live markers move; the completed decision, rules, SENIOR and WATCH THIS stay."""
        at = f"{note.checked_at:%H:%M:%S}" if note.checked_at else "n/a"
        self.live_line.configure(text=f"LIVE NOW · live check {at} · Price vs EMA {note.live_value} · "
                                      f"Rule 2 {self.MARK[note.live_ok][0]}")
        if self._chart is not None:
            self._live_marker = (note.live_price, note.live_ema)
            self._chart = with_live(self._chart, note.live_price, note.live_ema)
            draw_market_map(self.map_canvas, self._chart, MAP_WIDTH, MAP_HEIGHT)
            self._draw_inspect_highlight()
            self._draw_signal_markers()
        if self._battle is not None:
            self._battle = battle_with_live(self._battle, note.live_price, note.live_ema)
            draw_battle(self.battle_canvas, self._battle, MAP_WIDTH, BATTLE_HEIGHT)
        if note.decision != note.previous_decision:
            why = " — Rule 2 failing (live)" if note.live_ok is False else ""
            self.live_now.configure(text=f"Now: {note.decision}{why}. Completed-candle decision above: "
                                         f"{note.previous_decision} (unchanged).",
                                    fg=DECISION_COLOURS[note.decision], bg=bg)
            if not self.live_now.winfo_manager():
                self.live_now.pack(fill="x", padx=6, pady=0)
        else:
            self.live_now.configure(text="")
            self.live_now.pack_forget()
        self._refit()

    def handle(self, kind: str, payload) -> None:
        try:
            self._handle(kind, payload)
        finally:
            self._refit()

    def _handle(self, kind: str, payload) -> None:
        if kind == "candle":
            self.show(payload)
        elif kind == "await_answer":
            self._set_buttons(True)
        elif kind == "await_decision":
            pass  # decision buttons are already enabled from the candle display
        elif kind == "decision_done":
            self._set_decisions(False)
            self.reason.pack_forget()
            if payload is not None:
                self.result.configure(text=(self.result.cget("text") + "\n" if self.result.cget("text") else "")
                                      + f"Your decision (ungraded): {DECISIONS[payload[0]]}")
        elif kind == "grade":
            self.show_grade(payload)
        elif kind == "live":
            self.toast(payload)
        elif kind in ("message", "done"):
            self.status.configure(text=str(payload))


def destroy_root(root) -> None:
    """Process pending Tk events, then destroy. Destroying a root while a just-created borderless, topmost toast window
    is still unprocessed crashes Tk on Windows (an access violation inside destroy); letting Tk process it first does
    not (reproduced and verified over hundreds of create/destroy cycles)."""
    import tkinter as tk

    try:
        root.update()
    except tk.TclError:
        pass
    root.destroy()


def run_desktop(
    opts: AutoOptions,
    fetch: Callable,
    clock: Callable[[], datetime],
    root=None,
    exit_when_done: bool = False,
    on_ready: Callable[[CoachWindow], None] | None = None,
    context_source=None,
) -> int:
    import tkinter as tk

    root = root or tk.Tk()
    bridge = DesktopBridge(clock=clock, close_delay=opts.close_delay)
    window = CoachWindow(root, bridge)
    window.context_source = context_source  # the CLI passes an HtfSource; tests stay offline
    result = {"code": 0}

    def worker() -> None:
        try:
            result["code"] = run_auto(opts, fetch, bridge.sleep, clock, lambda _: "", bridge.message, presenter=bridge)
            bridge.events.put(("done", "Finished." if opts.once else "Stopped."))
        except Stopped:
            pass
        except Exception as e:  # keep the window alive and say what happened
            bridge.events.put(("message", f"Coach stopped: {e!r}"))
        finally:
            bridge.events.put(("finished", None))

    def poll() -> None:
        try:
            while True:
                kind, payload = bridge.events.get_nowait()
                if kind == "finished":
                    if exit_when_done:
                        close()
                        return
                    continue
                try:
                    window.handle(kind, payload)
                except Exception as e:  # keep polling: one bad draw must not freeze every later candle
                    window.status.configure(text=f"Display error ({kind}): {e!r}")
        except queue.Empty:
            pass
        if not bridge.stopped:
            root.after(100, poll)

    def close() -> None:
        bridge.stop()
        destroy_root(root)

    root.protocol("WM_DELETE_WINDOW", close)
    thread = threading.Thread(target=worker, name="xau-coach-auto", daemon=True)
    thread.start()
    if on_ready:
        on_ready(window)
    root.after(100, poll)
    root.mainloop()
    bridge.stop()
    thread.join(timeout=2)
    return result["code"]
