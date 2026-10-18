"""Structure events `struct-0.1` (24_EXECUTION_REFINEMENT_DESIGN.md §C; owner decisions D-2, D-4, D-5).

Names the breaks that state/structure.py already produces (01_DEFINITIONS.md §1.3) and adds wick attempts,
exact-level closes and failed breaks. Pure and point-in-time: every event carries the open of the completed bar that
produced it (`formed_at`) and that bar's close (`confirmed_at`, when it became knowable); nothing reads a later bar.
state/swings.py and state/structure.py are read, never changed; the structure state machine is not altered.

  BOS / CHoCH     §1.3 table, from the state set before the break. With one known prior state the table gives label
                  and qualifier (transition_confirmed / failed_choch). With several possible states (after the history
                  start or a reset) the label is kept only if every possible state gives the same one, without a
                  qualifier; otherwise BOS `initial`.
  MSS (D-2)       the second qualifying break in the same direction after a CHoCH: the break whose single known prior
                  state is the TRANSITION_* that the CHoCH produced (§1.3 "transition confirmed"). Labelled MSS, not BOS.
  attempt (D-4)   a completed bar trades strictly beyond an active reference and closes strictly back inside it.
  close_at_level  a completed bar closes exactly at an active reference. Neither consumes the reference or is a break.
  break_failed    the first close strictly back across a broken level within the next FAIL_WINDOW completed bars of
                  the same run (once per break). The structure state is unchanged.
  reset / ambiguous  passed through from structure().
Provisional swings (D-5) are pivots whose right-hand bars are not all complete at the end of the series: shown, never a
reference, never an event.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.state.structure import (ALL, AMBIGUOUS, BEARISH, BULLISH, DOWN, RESET,
                                                       TRANSITION_DOWN, TRANSITION_UP, UNKNOWN, UP, Timeline, structure)
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, SWING_K, Swing, swings

VERSION = "struct-0.1"
TFS = (Timeframe.M1, Timeframe.M3, Timeframe.M5, Timeframe.M15)
FAIL_WINDOW = 3  # D-4: completed bars of the same timeframe

BOS, CHOCH, MSS = "BOS", "CHoCH", "MSS"
ATTEMPT, CLOSE_AT_LEVEL, BREAK_FAILED = "attempt", "close_at_level", "break_failed"
INITIAL, CONFIRMED_TRANSITION, FAILED_CHOCH = "initial", "transition_confirmed", "failed_choch"
BASE = {
    (UNKNOWN, UP): (BOS, INITIAL), (UNKNOWN, DOWN): (BOS, INITIAL),
    (BULLISH, UP): (BOS, None), (BULLISH, DOWN): (CHOCH, None),
    (BEARISH, UP): (CHOCH, None), (BEARISH, DOWN): (BOS, None),
    (TRANSITION_UP, UP): (BOS, CONFIRMED_TRANSITION), (TRANSITION_UP, DOWN): (BOS, FAILED_CHOCH),
    (TRANSITION_DOWN, UP): (BOS, FAILED_CHOCH), (TRANSITION_DOWN, DOWN): (BOS, CONFIRMED_TRANSITION),
}


class StructureEventError(RuntimeError):
    """The reconstructed references disagree with state/structure.py — never papered over."""


@dataclass(frozen=True)
class StructureEvent:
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

    def to_json(self) -> dict:
        ms = lambda t: int(t.timestamp() * 1000)
        return {"tf": self.tf, "label": self.label, "direction": self.direction, "qualifier": self.qualifier,
                "ref_opened_at": None if self.ref_opened_at is None else self.ref_opened_at.isoformat(),
                "ref_opened_at_ms": None if self.ref_opened_at is None else ms(self.ref_opened_at),
                "ref_price": None if self.ref_price is None else str(self.ref_price),
                "formed_at": self.formed_at.isoformat(), "confirmed_at": self.confirmed_at.isoformat(),
                "at_ms": ms(self.confirmed_at), "state_before": sorted(self.state_before),
                "state_after": sorted(self.state_after), "status": self.status}


@dataclass(frozen=True)
class ProvisionalSwing:
    kind: str
    opened_at: datetime
    price: Decimal
    bars_after: int
    status: str = "provisional"


def label_break(before: frozenset, direction: str) -> tuple[str, str | None]:
    if len(before) == 1:
        label, qualifier = BASE[(next(iter(before)), direction)]
        return (MSS if qualifier == CONFIRMED_TRANSITION else label), qualifier
    labels = {BASE[(s, direction)][0] for s in before}
    return (labels.pop(), None) if len(labels) == 1 else (BOS, INITIAL)


def classify(series: SessionSeries, swing_list: list[Swing] | None = None, timeline: Timeline | None = None,
             fail_window: int = FAIL_WINDOW) -> list[StructureEvent]:
    sw = sorted(swings(series) if swing_list is None else swing_list, key=lambda s: (s.confirmed_at, s.opened_at, s.kind))
    tl = structure(series, sw) if timeline is None else timeline
    by_close = {e.at: e for e in tl.events}
    tf = series.tf.label
    out: list[StructureEvent] = []
    states = ALL
    ref: dict[str, Swing | None] = {HIGH: None, LOW: None}
    watches: list[list] = []  # [direction, broken swing, bars left]
    run_start, j = None, 0

    def emit(label, direction, qualifier, s, e, before, after):
        out.append(StructureEvent(tf, label, direction, qualifier, s.opened_at if s else None, s.price if s else None,
                                  e.opened_at, e.closes_at, before, after))

    for e in series.entries:
        ev = by_close.get(e.closes_at)
        if not e.valid:
            if ev is None or ev.kind != RESET:
                raise StructureEventError(f"{tf} {e.opened_at}: invalid entry without a structure reset")
            emit(RESET, None, None, None, e, states, ev.states)
            states, ref, watches, run_start = ev.states, {HIGH: None, LOW: None}, [], None
            while j < len(sw) and sw[j].confirmed_at <= e.closes_at:
                j += 1
            continue
        run_start = run_start or e.opened_at
        bar = e.bar
        for w in list(watches):  # failed breaks of earlier bars, before this bar's own break
            direction, s, _ = w
            if (direction == UP and bar.close < s.price) or (direction == DOWN and bar.close > s.price):
                emit(BREAK_FAILED, direction, None, s, e, states, states)
                watches.remove(w)
            else:
                w[2] -= 1
                if w[2] == 0:
                    watches.remove(w)
        broken = set()
        if ev is not None and ev.kind in (UP, DOWN, AMBIGUOUS):
            sides = [HIGH, LOW] if ev.kind == AMBIGUOUS else [HIGH if ev.kind == UP else LOW]
            for side in sides:
                if ref[side] is None or (ev.kind != AMBIGUOUS and ref[side].opened_at != ev.ref):
                    raise StructureEventError(f"{tf} {e.closes_at}: reference mismatch with state/structure.py")
            if ev.kind == AMBIGUOUS:
                emit(AMBIGUOUS, None, None, None, e, states, ev.states)
            else:
                s = ref[sides[0]]
                label, qualifier = label_break(states, ev.kind)
                emit(label, ev.kind, qualifier, s, e, states, ev.states)
                if fail_window > 0:
                    watches.append([ev.kind, s, fail_window])
            for side in sides:
                broken.add(side)
                ref[side] = None
            states = ev.states
        elif ev is not None:
            raise StructureEventError(f"{tf} {e.closes_at}: unexpected structure event {ev.kind}")
        for side, direction in ((HIGH, UP), (LOW, DOWN)):
            s = ref[side]
            if side in broken or s is None:
                continue
            beyond = bar.high > s.price if side == HIGH else bar.low < s.price
            inside = bar.close < s.price if side == HIGH else bar.close > s.price
            if bar.close == s.price:
                emit(CLOSE_AT_LEVEL, direction, None, s, e, states, states)
            elif beyond and inside:
                emit(ATTEMPT, direction, None, s, e, states, states)
            elif not inside:  # a close strictly beyond an active reference must have been a break
                raise StructureEventError(f"{tf} {e.closes_at}: close beyond {side} {s.price} without a break")
        while j < len(sw) and sw[j].confirmed_at <= e.closes_at:  # confirmed at this close: references from next bar
            s = sw[j]
            if s.opened_at >= run_start:
                ref[s.kind] = s
            j += 1
    return out


def provisional_swings(series: SessionSeries, k: int = SWING_K) -> list[ProvisionalSwing]:
    """Pivots of the last run whose k right-hand bars are not all complete yet (left side and the right bars so far
    satisfy the swing rule). Never confirmed, never a reference."""
    runs, run = [], []
    for e in series.entries:
        if e.valid:
            run.append(e)
        elif run:
            runs.append(run)
            run = []
    if run:
        runs.append(run)
    if not runs:
        return []
    run, out = runs[-1], []
    for i in range(max(k, len(run) - k), len(run)):
        b, left, right = run[i].bar, run[i - k:i], run[i + 1:]
        if all(b.high >= x.bar.high for x in left) and all(b.high > x.bar.high for x in right):
            out.append(ProvisionalSwing(HIGH, run[i].opened_at, b.high, len(right)))
        if all(b.low <= x.bar.low for x in left) and all(b.low < x.bar.low for x in right):
            out.append(ProvisionalSwing(LOW, run[i].opened_at, b.low, len(right)))
    return out
