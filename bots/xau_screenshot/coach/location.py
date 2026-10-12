"""Phase 6A — Entry Location (approved 2026-10-10). Where price is now relative to the engine's valid setup.

Shown only for BUY/SELL. Descriptive and educational: it reads existing facts (EMA journey, Battle Map, snapshot,
evaluation) and turns none of its numbers into a judgment. No threshold, no score, no indicator, no rule.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.xau_screenshot.coach.battle import (
    CLOSED_ABOVE,
    CLOSED_BELOW,
    INSIDE,
    RETURNED_INSIDE,
    TRADED_ABOVE,
    TRADED_BELOW,
    Battle,
    _returned,
    build_battle,
    points,
)
from bots.xau_screenshot.coach.context import CoachContext, rule_failures
from bots.xau_screenshot.coach.journey import OBSERVED, Journey, build_journey
from bots.xau_screenshot.coach.psychology import candle_psychology
from bots.xau_screenshot.config import LEVEL_LOOKBACK_BARS
from bots.xau_screenshot.models import RoomReason, Signal

NOT_APPLICABLE = "No valid engine setup: entry location does not apply."
DECISIONS = {"enter": "Enter", "skip_location": "Skip — location", "skip_other": "Skip — other"}


def live_closer_to_ema(completed_close: Decimal | None, completed_ema5: Decimal | None,
                       live_price: Decimal | None) -> bool | None:
    """Is the live price strictly closer to the completed candle's EMA5 than the completed close was?

    Exact absolute distances against one common reference (the completed EMA5 — never the live EMA5, which always
    moves toward live price). Equal distances are False. Any missing input -> None (unavailable).
    """
    if completed_close is None or completed_ema5 is None or live_price is None:
        return None
    return abs(live_price - completed_ema5) < abs(completed_close - completed_ema5)


def teaching_line(signal: Signal) -> str:
    side = "bullish" if signal is Signal.BUY else "bearish"
    return (f"System conditions are {side}. That does not mean you must enter here. Choosing not to chase is an "
            "entry-location decision, not a failure of the six-rule system.")


@dataclass(frozen=True)
class EntryLocation:
    signal: Signal
    path: str
    moved: str
    structure: str
    distances: str
    closer: str | None
    # raw facts (also logged for the future learning profile)
    close_ema_points: Decimal | None
    live_ema_points: Decimal | None
    live_sl_points: Decimal | None
    room_points: Decimal | None
    room_reason: str
    opposing_level: Decimal | None
    e1_close: Decimal | None
    moved_since_e1_points: Decimal | None
    live_closer_to_ema: bool | None

    @property
    def teaching(self) -> str:
        return teaching_line(self.signal)

    @property
    def lines(self) -> tuple[str, ...]:
        rows = [self.path, self.moved, self.structure, self.distances]
        if self.closer:
            rows.append(self.closer)
        return tuple(rows)

    def desktop_lines(self) -> tuple[str, ...]:
        """Three compact lines for the desktop card (same facts as `lines`, fewer words; each fits the row)."""
        path = (self.path.replace("EMA path: ", "").replace(" (EMA acceptance)", "")
                .replace(" observed at ", " at ").replace("; EMA continuation not observed", "")
                .replace("EMA continuation", "continuation").replace("EMA retest", "retest")
                .replace("EMA cross", "cross"))
        moved = (f"moved {self.moved_since_e1_points} pts since the cross close {self.e1_close}"
                 if self.moved_since_e1_points is not None else self.moved)
        structure = (self.structure.replace("(engine-counted break)", "(engine break)")
                     .replace(" points beyond the swing ", " pts beyond swing ").replace(" points ", " pts "))
        if self.live_closer_to_ema:
            structure += " · live closer to completed EMA5 than the close"
        distances = (self.distances.replace(" is ", " (").replace(" points away", " pts)")
                     .replace(" points", " pts"))
        return f"{path} · {moved}", structure, distances

    def one_line(self) -> str:
        parts = [self.path.replace("EMA path: ", ""), self.structure.replace("Structure: ", ""), self.distances]
        return "Location: " + " · ".join(parts)


def _path(j: Journey | None, ctx: CoachContext) -> str:
    if j is None:
        return "EMA path: no EMA cross in the available candles"
    e1, e2, e3 = j.steps
    note = "" if (j.direction.value == "BULLISH") == (ctx.evaluation.signal is Signal.BUY) else \
        f" ({j.direction.value.lower()} journey)"
    if j.this_candle.value == "E1":
        return f"EMA path: EMA cross this candle (EMA acceptance){note}"
    if e3.status == OBSERVED:
        return (f"EMA path: EMA continuation observed at {e3.opened_at:%H:%M} (EMA cross {e1.opened_at:%H:%M}, "
                f"EMA retest {e2.opened_at:%H:%M}){note}")
    if e2.status == OBSERVED:
        return (f"EMA path: EMA retest observed at {e2.opened_at:%H:%M} (EMA cross {e1.opened_at:%H:%M}); EMA "
                f"continuation not observed{note}")
    candles = "candle" if j.since_e1 == 1 else "candles"
    return f"EMA path: no new phase; {j.since_e1} {candles} since the EMA cross at {e1.opened_at:%H:%M}{note}"


def _structure(b: Battle | None, bullish: bool, returned: str | None) -> str:
    if b is None or b.swing_high is None or b.swing_low is None:
        return "Structure: range unavailable (no confirmed swing high/low)"
    hi, lo, close = b.swing_high, b.swing_low, b.close
    if b.state == CLOSED_ABOVE:
        return f"Structure: close {points(close, hi)} points beyond the swing high {hi} (engine-counted break)"
    if b.state == CLOSED_BELOW:
        return f"Structure: close {points(close, lo)} points beyond the swing low {lo} (engine-counted break)"
    if b.state == RETURNED_INSIDE:
        level = hi if returned == "above" else lo
        return f"Structure: returned inside after the previous candle's break of {level}"
    if b.state == TRADED_ABOVE:
        return f"Structure: traded above the swing high {hi}, close back inside {points(close, hi)} points below it"
    if b.state == TRADED_BELOW:
        return f"Structure: traded below the swing low {lo}, close back inside {points(close, lo)} points above it"
    if b.state == INSIDE:
        if bullish:
            return f"Structure: inside the range, {points(close, hi)} points below the swing high {hi}"
        return f"Structure: inside the range, {points(close, lo)} points above the swing low {lo}"
    return f"Structure: {b.state.lower()}"


def build_location(ctx: CoachContext) -> EntryLocation | None:
    e = ctx.evaluation
    if e.signal is Signal.WAIT:
        return None
    d = ctx.diagnostics
    snap = d.snapshot
    live, close = snap.live_price, d.latest.close
    j = build_journey(ctx)
    b = build_battle(ctx)

    e1_close = ctx.series.completed[ctx.sequence.e1].close if ctx.sequence is not None and ctx.series else None
    moved_points = points(live, e1_close) if live is not None and e1_close is not None else None
    if moved_points is None:
        moved = ("movement since the EMA cross: live price unavailable" if e1_close is not None
                 else "movement since the EMA cross: no EMA cross")
    else:
        moved = f"Price has moved {moved_points} points since the EMA cross close {e1_close}."

    close_ema = points(close, snap.completed_ema) if snap.completed_ema is not None else None
    live_ema = points(live, snap.live_ema) if live is not None and snap.live_ema is not None else None
    live_sl = points(live, e.structural_sl) if live is not None and e.structural_sl is not None else None
    room = points(e.room_points, Decimal(0)) if e.room_points is not None else None

    live_part = f"Live {live_ema} points from EMA5" if live_ema is not None else "Live price unavailable"
    sl_part = (f"SL {e.structural_sl} is {live_sl} points away" if live_sl is not None
               else f"SL {e.structural_sl}" if e.structural_sl is not None else "no structural SL")
    if e.room_reason is RoomReason.OPPOSING_LEVEL and room is not None:
        room_part = f"room {room} points to {d.room_level}"
    elif e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        room_part = f"no opposing level in {LEVEL_LOOKBACK_BARS} bars"
    else:
        room_part = f"room {e.room.value}"

    closer_flag = live_closer_to_ema(close, snap.completed_ema, live)
    closer = "Live is closer to the completed-candle EMA5 than the close was." if closer_flag else None

    return EntryLocation(
        signal=e.signal,
        path=_path(j, ctx),
        moved=moved,
        structure=_structure(b, e.signal is Signal.BUY, _returned(ctx)),
        distances=f"{live_part} · {sl_part} · {room_part}",
        closer=closer,
        close_ema_points=close_ema,
        live_ema_points=live_ema,
        live_sl_points=live_sl,
        room_points=room,
        room_reason=e.room_reason.value,
        opposing_level=d.room_level,
        e1_close=e1_close,
        moved_since_e1_points=moved_points,
        live_closer_to_ema=closer_flag,
    )


def location_lines(ctx: CoachContext) -> tuple[str, ...]:
    loc = build_location(ctx)
    return (NOT_APPLICABLE,) if loc is None else (*loc.lines, loc.teaching)


def location_one_line(ctx: CoachContext) -> str:
    loc = build_location(ctx)
    return "Location: no valid engine setup (does not apply)" if loc is None else loc.one_line()


def learning_context(ctx: CoachContext, accepted: frozenset[int] | None) -> dict:
    """Existing facts captured with each new attempt, for the future (Phase 7) learning profile. Values only."""
    e = ctx.evaluation
    j = build_journey(ctx)
    b = build_battle(ctx)
    p = candle_psychology(ctx)
    loc = build_location(ctx)
    t = lambda x: None if x is None else x.isoformat()  # noqa: E731
    return {
        "accepted_rules": sorted(accepted) if accepted is not None else None,
        "failing_rules": [n for n, _ in rule_failures(e)],
        "engine_decision": e.signal.value,
        "market_state": ctx.market_state.value,
        "journey": None if j is None else {
            "direction": j.direction.value,
            "this_candle": j.this_candle.value,
            "since_e1": j.since_e1,
            "e1": t(j.steps[0].opened_at),
            "e2": t(j.steps[1].opened_at),
            "e3": t(j.steps[2].opened_at),
        },
        "battle_state": None if b is None else b.state,
        "psychology": None if p is None else {
            "control": p.control.value,
            "previous_control": None if p.previous_control is None else p.previous_control.value,
            "relation": p.relation,
        },
        "location": _location_facts(loc),
    }


def _hundredths(value: Decimal | None) -> int | None:
    """attempts.jsonl keeps its frozen format: distances as whole hundredths of a price point (its *_pips fields)."""
    return None if value is None else int(value * 100)


def _location_facts(loc: EntryLocation | None) -> dict | None:
    return None if loc is None else {
        "close_ema_pips": _hundredths(loc.close_ema_points),
        "live_ema_pips": _hundredths(loc.live_ema_points),
        "live_sl_pips": _hundredths(loc.live_sl_points),
        "room_pips": _hundredths(loc.room_points),
        "room_reason": loc.room_reason,
        "opposing_level": None if loc.opposing_level is None else str(loc.opposing_level),
        "e1_close": None if loc.e1_close is None else str(loc.e1_close),
        "moved_since_e1_pips": _hundredths(loc.moved_since_e1_points),
        "live_closer_to_ema": loc.live_closer_to_ema,
    }


def decision_time_facts(ctx: CoachContext, decided_at: datetime, source: str) -> dict:
    """The facts on screen when the ungraded decision was made: the newest fetch at or before it. Values only.

    `ctx` is that fetch's context (`source` = "analysis" or "live_check"). Its location is None when that fetch's
    engine decision is WAIT (e.g. a live check where Rule 2 failed); nothing is filled in from another fetch.
    """
    snap, e = ctx.diagnostics.snapshot, ctx.evaluation
    s = lambda x: None if x is None else str(x)  # noqa: E731
    return {
        "decided_at": decided_at.isoformat(),
        "facts_source": source,
        "facts_at": None if ctx.as_of is None else ctx.as_of.isoformat(),
        "live_price": s(snap.live_price),
        "live_ema5": s(snap.live_ema),
        "price_vs_ema": e.price_vs_ema.value,
        "engine_decision": e.signal.value,
        "location": _location_facts(build_location(ctx)),
    }
