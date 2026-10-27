"""Structure events `struct-0.2` (39_STRUCT_0_2_CHOCH_SPEC.md; owner decisions O-1, O-2, O-3, O-5 of 2026-10-26).

PROPOSED, served beside struct-0.1 and never its replacement until a separate owner acceptance. state/swings.py,
state/structure.py and state/structure_events.py (struct-0.1) are read, never changed. struct-0.1 keeps driving
regime, modules, zones and Stage A; nothing outside the display layer reads this module.

Same as struct-0.1 (§1.3 / 24_… §C) everywhere except while the state is a single TRANSITION_*:

  CHoCH         unchanged. On CHoCH↓ (singleton BULLISH → TRANSITION_DOWN) two fixed boundaries are set (§2.2):
                origin C = highest high of the completed bars from the bar of the last up break in the run through the
                CHoCH bar (ties: the later bar); confirming F = the first swing low confirmed at or after the CHoCH close.
                Mirror for CHoCH↑. Neither moves afterwards, also not after a wick-only sweep (O-2).
  failed CHoCH  a close strictly beyond the origin → BOS `failed_choch` (§2.3).
  MSS           a close strictly beyond the confirming level → MSS `transition_confirmed` (§2.4).
  internal      any other close strictly beyond the latest confirmed swing (§2.5): no state change, the reference is
                consumed, no failed-break watch. A close beyond both internal references at once is `internal` with no
                direction and no reset.
  significance  internal breaks only (§2.9): leg = close − lowest low from the broken reference's pivot bar through the
                break bar (mirror for down), ATR = Wilder ATR(14) of the same timeframe as of the break bar's open
                (indicators.atr_as_of), significant iff leg >= m × ATR, m = 2.75. ATR unknown → `unevaluable`. Display
                metadata only: no state, boundary, reference or other event reads it.
  transition    every event emitted while a transition is active carries its boundaries as in force after that event
                (origin, confirming level or None), so a reader can see the range an internal break happened in.

Pure and point-in-time like struct-0.1: an event is stamped with its bar's open (`formed_at`) and close
(`confirmed_at`); nothing reads a later bar.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.state.indicators import atr_as_of
from bots.tradegenome_sentinel.state.structure import (ALL, AMBIGUOUS, BEARISH, BULLISH, DOWN, DOWN_BREAK, RESET,
                                                       TRANSITION_DOWN, TRANSITION_UP, UP, UP_BREAK)
from bots.tradegenome_sentinel.state.structure_events import (ATTEMPT, BOS, BREAK_FAILED, CHOCH, CLOSE_AT_LEVEL,
                                                              CONFIRMED_TRANSITION, FAIL_WINDOW, FAILED_CHOCH, MSS,
                                                              StructureEventError, label_break)
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, Swing, swings

VERSION = "struct-0.2"
INTERNAL = "internal"
INTERNAL_ATR_M = Decimal("2.75")  # O-5, provisional; compared with 2.5 and 3.0 in replay (39_… §4b)
SIGNIFICANT, MINOR, UNEVALUABLE = "significant", "minor", "unevaluable"


@dataclass(frozen=True)
class StructureEventV2:
    tf: str
    label: str
    direction: str | None
    qualifier: str | None
    ref_opened_at: datetime | None
    ref_price: Decimal | None
    formed_at: datetime
    confirmed_at: datetime
    state_before: frozenset
    state_after: frozenset
    status: str = "confirmed"
    leg: Decimal | None = None
    atr: Decimal | None = None
    atr_m: Decimal | None = None
    significance: str | None = None
    transition: tuple | None = None  # (origin, confirming level or None): the boundaries in force after this event

    def to_json(self) -> dict:
        ms = lambda t: int(t.timestamp() * 1000)
        row = {"tf": self.tf, "label": self.label, "direction": self.direction, "qualifier": self.qualifier,
               "ref_opened_at": None if self.ref_opened_at is None else self.ref_opened_at.isoformat(),
               "ref_opened_at_ms": None if self.ref_opened_at is None else ms(self.ref_opened_at),
               "ref_price": None if self.ref_price is None else str(self.ref_price),
               "formed_at": self.formed_at.isoformat(), "confirmed_at": self.confirmed_at.isoformat(),
               "at_ms": ms(self.confirmed_at), "state_before": sorted(self.state_before),
               "state_after": sorted(self.state_after), "status": self.status, "version": VERSION}
        if self.significance is not None:
            row.update({"leg": None if self.leg is None else str(self.leg),
                        "atr": None if self.atr is None else str(self.atr),
                        "atr_m": str(self.atr_m), "significance": self.significance})
        if self.transition is not None:
            origin, confirm = self.transition
            row["transition"] = {"origin": str(origin.price), "origin_opened_at": origin.opened_at.isoformat(),
                                 "confirm": None if confirm is None else str(confirm.price),
                                 "confirm_opened_at": None if confirm is None else confirm.opened_at.isoformat()}
        return row


def significance(leg: Decimal, atr: Decimal | None, m: Decimal) -> str:
    if atr is None:
        return UNEVALUABLE
    return SIGNIFICANT if leg >= m * atr else MINOR


def boundaries(tb: dict | None) -> tuple | None:
    """(origin, confirming level or None) of the active transition, or None outside one."""
    if tb is None:
        return None
    return (tb["up"], tb["down"]) if tb["confirm"] == LOW else (tb["down"], tb["up"])


def classify_v2(series: SessionSeries, swing_list: list[Swing] | None = None, fail_window: int = FAIL_WINDOW,
                m: Decimal = INTERNAL_ATR_M) -> list[StructureEventV2]:
    sw = sorted(swings(series) if swing_list is None else swing_list, key=lambda s: (s.confirmed_at, s.opened_at, s.kind))
    atr = atr_as_of(series)
    tf = series.tf.label
    out: list[StructureEventV2] = []
    states = ALL
    ref: dict[str, Swing | None] = {HIGH: None, LOW: None}
    watches: list[list] = []  # [direction, broken reference, bars left]
    run: list = []
    pos: dict[datetime, int] = {}
    run_start, last_up, last_dn, tb, j = None, None, None, None, 0
    # tb (transition boundaries): {"up": Swing | None, "down": Swing | None, "at": CHoCH close, "confirm": side}

    def emit(label, direction, qualifier, s, e, before, after, **extra):
        out.append(StructureEventV2(tf, label, direction, qualifier, s.opened_at if s else None, s.price if s else None,
                                    e.opened_at, e.closes_at, before, after, **extra, transition=boundaries(tb)))

    def internal(direction, s, e, i):
        seg = run[pos[s.opened_at]:i + 1]
        close = e.bar.close
        leg = close - min(x.bar.low for x in seg) if direction == UP else max(x.bar.high for x in seg) - close
        a = atr.get(e.opened_at)
        emit(INTERNAL, direction, None, s, e, states, states, leg=leg, atr=a, atr_m=m, significance=significance(leg, a, m))

    for e in series.entries:
        if not e.valid:
            tb = None
            emit(RESET, None, None, None, e, states, ALL)
            states, ref, watches, run, pos, run_start, last_up, last_dn, tb = (ALL, {HIGH: None, LOW: None}, [], [], {},
                                                                               None, None, None, None)
            while j < len(sw) and sw[j].confirmed_at <= e.closes_at:
                j += 1
            continue
        run_start = run_start or e.opened_at
        pos[e.opened_at] = i = len(run)
        run.append(e)
        bar, close = e.bar, e.bar.close
        for w in list(watches):  # failed breaks of earlier bars, before this bar's own break (struct-0.1)
            direction, s, _ = w
            if (direction == UP and close < s.price) or (direction == DOWN and close > s.price):
                emit(BREAK_FAILED, direction, None, s, e, states, states)
                watches.remove(w)
            else:
                w[2] -= 1
                if w[2] == 0:
                    watches.remove(w)
        before = states
        if len(states) == 1 and next(iter(states)) in (TRANSITION_UP, TRANSITION_DOWN) and tb is None:
            raise StructureEventError(f"{tf} {e.closes_at}: transition without boundaries")
        if tb is not None:
            st = next(iter(states))
            up_b, dn_b = tb["up"], tb["down"]
            if up_b is not None and close > up_b.price:
                label, qualifier = (BOS, FAILED_CHOCH) if st == TRANSITION_DOWN else (MSS, CONFIRMED_TRANSITION)
                states, tb, last_up = frozenset({BULLISH}), None, i
                emit(label, UP, qualifier, up_b, e, before, states)
                if fail_window > 0:
                    watches.append([UP, up_b, fail_window])
                if ref[HIGH] is not None and close > ref[HIGH].price:
                    ref[HIGH] = None
            elif dn_b is not None and close < dn_b.price:
                label, qualifier = (BOS, FAILED_CHOCH) if st == TRANSITION_UP else (MSS, CONFIRMED_TRANSITION)
                states, tb, last_dn = frozenset({BEARISH}), None, i
                emit(label, DOWN, qualifier, dn_b, e, before, states)
                if fail_window > 0:
                    watches.append([DOWN, dn_b, fail_window])
                if ref[LOW] is not None and close < ref[LOW].price:
                    ref[LOW] = None
            else:
                hi = ref[HIGH] is not None and close > ref[HIGH].price
                lo = ref[LOW] is not None and close < ref[LOW].price
                if hi and lo:
                    emit(INTERNAL, None, None, None, e, states, states, atr_m=m, significance=UNEVALUABLE)
                elif hi:
                    internal(UP, ref[HIGH], e, i)
                elif lo:
                    internal(DOWN, ref[LOW], e, i)
                for side, crossed in ((HIGH, hi), (LOW, lo)):
                    if crossed:
                        ref[side] = None
        else:
            up = ref[HIGH] is not None and close > ref[HIGH].price
            down = ref[LOW] is not None and close < ref[LOW].price
            if up and down:
                states = ALL
                emit(AMBIGUOUS, None, None, None, e, before, states)
                ref = {HIGH: None, LOW: None}
            elif up or down:
                direction, side = (UP, HIGH) if up else (DOWN, LOW)
                s = ref[side]
                label, qualifier = label_break(states, direction)
                states = frozenset((UP_BREAK if up else DOWN_BREAK)[x] for x in states)
                if label == CHOCH and len(states) == 1:  # set before the CHoCH row, which carries its boundaries
                    if direction == DOWN:
                        o = max(run[(last_up or 0):i + 1], key=lambda x: (x.bar.high, x.opened_at))
                        tb = {"up": Swing(HIGH, o.opened_at, o.bar.high, e.closes_at), "down": None,
                              "at": e.closes_at, "confirm": LOW}
                    else:
                        o = min(run[(last_dn or 0):i + 1], key=lambda x: (x.bar.low, -x.opened_at.timestamp()))
                        tb = {"down": Swing(LOW, o.opened_at, o.bar.low, e.closes_at), "up": None,
                              "at": e.closes_at, "confirm": HIGH}
                emit(label, direction, qualifier, s, e, before, states)
                if fail_window > 0:
                    watches.append([direction, s, fail_window])
                ref[side] = None
                if up:
                    last_up = i
                else:
                    last_dn = i
        # wick attempts / exact-level closes on every reference still active after this bar's break (boundary first);
        # a reference that is both the confirming boundary and the internal swing is checked once
        for side, direction in ((HIGH, UP), (LOW, DOWN)):
            seen = set()
            for s in ((tb[direction] if tb else None), ref[side]):
                if s is None or (s.opened_at, s.price) in seen:
                    continue
                seen.add((s.opened_at, s.price))
                beyond = bar.high > s.price if side == HIGH else bar.low < s.price
                inside = close < s.price if side == HIGH else close > s.price
                if close == s.price:
                    emit(CLOSE_AT_LEVEL, direction, None, s, e, states, states)
                elif beyond and inside:
                    emit(ATTEMPT, direction, None, s, e, states, states)
                elif not inside:
                    raise StructureEventError(f"{tf} {e.closes_at}: close beyond {side} {s.price} without a break")
        while j < len(sw) and sw[j].confirmed_at <= e.closes_at:  # confirmed at this close: references from next bar
            s = sw[j]
            if s.opened_at >= run_start:
                ref[s.kind] = s
                if tb is not None and s.kind == tb["confirm"] and s.confirmed_at >= tb["at"]:
                    side = UP if s.kind == HIGH else DOWN
                    if tb[side] is None:
                        tb[side] = s
            j += 1
    return out
