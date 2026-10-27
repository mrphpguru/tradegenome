"""Resumable scanners for the MTF display layer (24_EXECUTION_REFINEMENT_DESIGN.md §L follow-up; owner Gate-5 approval B).

A step-by-step mirror of the batch functions, for one timeframe:
    state/swings.py::swings  →  state/structure.py::structure  →  state/structure_events.py::classify
                                                               →  facts/regime.py::regime (regime-0.2 rules)
Each `push(entry)` consumes one completed session entry (valid or INVALID) and emits exactly what the batch functions
emit for that entry, in the same order; the batch modules are NOT changed and stay the reference: they are what the
equivalence tests compare against, and what the live source falls back to. Every constant and table is imported from
the production modules, never restated.

Why resuming is exact: each batch function is a left-to-right scan whose output for entries <= t depends only on
entries <= t (swing confirmation looks k = 2 entries ahead and is stamped at the confirming close). An INVALID entry
resets structure state and starts a new regime run, so the scan state after entry i is a complete summary of the past.

ResumableTf drives one scanner over successive series of the same timeframe: it appends new entries, and when an
entry it already processed changed (a late minute filling a gap, a revised bar, a shorter series) it restores the
latest checkpoint at or before the change and re-scans from there. Display layer only: the engine and every evidence
path keep the batch functions.
"""
from __future__ import annotations

import bisect
from collections import deque
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts.regime import (HIGH_PCT, LABEL, LOW_PCT, RANGE_BARS, REGIME_02, TWO_WAY_ATR,
                                                    VOL_LOOKBACK, RegimeRow)
from bots.tradegenome_sentinel.state.indicators import ATR_LENGTH
from bots.tradegenome_sentinel.state.structure import ALL, AMBIGUOUS, DOWN, DOWN_BREAK, RESET, UP, UP_BREAK
from bots.tradegenome_sentinel.state.structure import BEARISH, BULLISH, TRANSITION_DOWN, TRANSITION_UP
from bots.tradegenome_sentinel.state.structure_events import (ATTEMPT, BOS, BREAK_FAILED, CHOCH, CLOSE_AT_LEVEL,
                                                              CONFIRMED_TRANSITION, FAIL_WINDOW, FAILED_CHOCH, MSS,
                                                              StructureEvent, StructureEventError, label_break)
from bots.tradegenome_sentinel.state.structure_events_v2 import (INTERNAL, INTERNAL_ATR_M, UNEVALUABLE,
                                                                 StructureEventV2, boundaries, significance)
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, SWING_K, Swing


def fingerprint(e: Entry) -> int:
    return hash((e.opened_at, e.bar.ohlc if e.bar is not None else None, e.bar.volume if e.bar is not None else None))


@dataclass
class _V2:
    """State of the struct-0.2 walk (state/structure_events_v2.py::classify_v2), kept as running values: the origin
    candidate is the extreme since the last break on that side, an internal reference's leg extreme runs from its pivot."""
    states: frozenset
    ref: dict
    watches: list
    tb: dict | None
    run_start: datetime | None
    hi_since_up: tuple | None  # (high, opened_at) since the last up break of the run (ties: the later bar)
    lo_since_dn: tuple | None
    leg_lo: Decimal | None  # lowest low from ref[HIGH]'s pivot through the current bar
    leg_hi: Decimal | None
    atr: Decimal | None
    trs: list
    prev_bar: object

    def copy(self) -> _V2:
        return _V2(self.states, dict(self.ref), [list(w) for w in self.watches],
                   None if self.tb is None else dict(self.tb), self.run_start, self.hi_since_up, self.lo_since_dn,
                   self.leg_lo, self.leg_hi, self.atr, list(self.trs), self.prev_bar)


def _fresh_v2() -> _V2:
    return _V2(ALL, {HIGH: None, LOW: None}, [], None, None, None, None, None, None, None, [], None)


@dataclass
class _State:
    # swings
    window: list
    # structure (state/structure.py)
    states: frozenset
    high: Decimal | None
    low: Decimal | None
    high_at: datetime | None
    low_at: datetime | None
    run_start: datetime | None
    # classify (state/structure_events.py)
    ref: dict
    watches: list
    # regime (facts/regime.py)
    run_id: int
    in_run: bool
    last_high: Decimal | None
    last_low: Decimal | None
    atr: Decimal | None
    trs: list
    prev_bar: object
    prior: deque
    prior_n: int
    recent: deque  # the last RANGE_BARS entries (any validity) as (entry, run id or None)
    breaks: deque  # close times of non-reset structure events, pruned at the regime look-back start
    ups: deque
    downs: deque
    v2: _V2  # struct-0.2 (structure_events_v2.py)

    def copy(self) -> _State:
        return _State(list(self.window), self.states, self.high, self.low, self.high_at, self.low_at, self.run_start,
                      dict(self.ref), [list(w) for w in self.watches], self.run_id, self.in_run, self.last_high,
                      self.last_low, self.atr, list(self.trs), self.prev_bar, deque(self.prior, VOL_LOOKBACK),
                      self.prior_n, deque(self.recent, RANGE_BARS), deque(self.breaks), deque(self.ups),
                      deque(self.downs), self.v2.copy())


def _fresh() -> _State:
    return _State([], ALL, None, None, None, None, None, {HIGH: None, LOW: None}, [], -1, False, None, None, None, [],
                  None, deque(maxlen=VOL_LOOKBACK), 0, deque(maxlen=RANGE_BARS), deque(), deque(), deque(), _fresh_v2())


class TfScanner:
    """One timeframe. `events` → struct-0.1 events (StructureEvent), `regime` → regime-0.2-rule rows (RegimeRow),
    `events_v2` → proposed struct-0.2 events (StructureEventV2). Outputs are passed to `on_event` / `on_regime` /
    `on_event_v2` as they are produced."""

    def __init__(self, tf: str, events: bool, regime: bool, k: int = SWING_K, fail_window: int = FAIL_WINDOW,
                 rules: str = REGIME_02, events_v2: bool = False, atr_m: Decimal = INTERNAL_ATR_M) -> None:
        self.tf, self.do_events, self.do_regime, self.k, self.fail_window, self.rules = tf, events, regime, k, fail_window, rules
        self.do_events_v2, self.atr_m = events_v2, atr_m
        self.s = _fresh()
        self.on_event = self.on_regime = self.on_event_v2 = None

    # --- swings.py ---------------------------------------------------------------------------------------------
    def _swings(self, e: Entry) -> list[Swing]:
        s, k = self.s, self.k
        if not e.valid:
            s.window = []
            return []
        s.window.append(e)
        if len(s.window) > 2 * k + 1:
            del s.window[0]
        if len(s.window) < 2 * k + 1:
            return []
        p, left, right = s.window[k], s.window[:k], s.window[k + 1:]
        b, out = p.bar, []
        if all(b.high >= x.bar.high for x in left) and all(b.high > x.bar.high for x in right):
            out.append(Swing(HIGH, p.opened_at, b.high, e.closes_at))
        if all(b.low <= x.bar.low for x in left) and all(b.low < x.bar.low for x in right):
            out.append(Swing(LOW, p.opened_at, b.low, e.closes_at))
        return out

    def push(self, e: Entry) -> None:
        s = self.s
        new_swings = self._swings(e)
        before = s.states
        t = e.closes_at
        # --- structure.py: the event of this entry, then this close's swings become references -------------------
        if not e.valid:
            s.states, s.high, s.low, s.run_start = ALL, None, None, None
            ev_kind, ev_ref = RESET, None
        else:
            if s.run_start is None:
                s.run_start = e.opened_at
            close = e.bar.close
            up = s.high is not None and close > s.high
            down = s.low is not None and close < s.low
            ev_kind, ev_ref = None, None
            if up and down:
                s.states, s.high, s.low = ALL, None, None
                ev_kind = AMBIGUOUS
            elif up:
                s.states, ev_ref, s.high = frozenset(UP_BREAK[x] for x in s.states), s.high_at, None
                ev_kind = UP
            elif down:
                s.states, ev_ref, s.low = frozenset(DOWN_BREAK[x] for x in s.states), s.low_at, None
                ev_kind = DOWN
            for w in new_swings:
                if w.opened_at >= s.run_start:
                    if w.kind == HIGH:
                        s.high, s.high_at = w.price, w.opened_at
                    else:
                        s.low, s.low_at = w.price, w.opened_at
        if self.do_events:
            self._classify(e, before, ev_kind, ev_ref, new_swings)
        if self.do_events_v2:
            self._classify_v2(e, new_swings)
        if self.do_regime:
            self._regime(e, ev_kind, new_swings)

    # --- structure_events.py ---------------------------------------------------------------------------------------
    def _emit(self, label, direction, qualifier, sw, e, before, after) -> None:
        self.on_event(StructureEvent(self.tf, label, direction, qualifier, sw.opened_at if sw else None,
                                     sw.price if sw else None, e.opened_at, e.closes_at, before, after))

    def _classify(self, e: Entry, before: frozenset, ev_kind, ev_ref, new_swings: list[Swing]) -> None:
        s = self.s
        after = s.states
        if not e.valid:
            self._emit(RESET, None, None, None, e, before, after)
            s.ref, s.watches = {HIGH: None, LOW: None}, []
            return
        bar = e.bar
        for w in list(s.watches):
            direction, sw, _ = w
            if (direction == UP and bar.close < sw.price) or (direction == DOWN and bar.close > sw.price):
                self._emit(BREAK_FAILED, direction, None, sw, e, before, before)
                s.watches.remove(w)
            else:
                w[2] -= 1
                if w[2] == 0:
                    s.watches.remove(w)
        broken = set()
        if ev_kind in (UP, DOWN, AMBIGUOUS):
            sides = [HIGH, LOW] if ev_kind == AMBIGUOUS else [HIGH if ev_kind == UP else LOW]
            if ev_kind == AMBIGUOUS:
                self._emit(AMBIGUOUS, None, None, None, e, before, after)
            else:
                sw = s.ref[sides[0]]
                if sw is None or sw.opened_at != ev_ref:
                    raise RuntimeError(f"{self.tf} {e.closes_at}: classifier / structure reference mismatch")
                label, qualifier = label_break(before, ev_kind)
                self._emit(label, ev_kind, qualifier, sw, e, before, after)
                if self.fail_window > 0:
                    s.watches.append([ev_kind, sw, self.fail_window])
            for side in sides:
                broken.add(side)
                s.ref[side] = None
        for side, direction in ((HIGH, UP), (LOW, DOWN)):
            sw = s.ref[side]
            if side in broken or sw is None:
                continue
            beyond = bar.high > sw.price if side == HIGH else bar.low < sw.price
            inside = bar.close < sw.price if side == HIGH else bar.close > sw.price
            if bar.close == sw.price:
                self._emit(CLOSE_AT_LEVEL, direction, None, sw, e, after, after)
            elif beyond and inside:
                self._emit(ATTEMPT, direction, None, sw, e, after, after)
        for w in new_swings:
            if w.opened_at >= s.run_start:
                s.ref[w.kind] = w

    # --- structure_events_v2.py (struct-0.2, proposed) -------------------------------------------------------------
    def _emit_v2(self, label, direction, qualifier, sw, e, before, after, **extra) -> None:
        self.on_event_v2(StructureEventV2(self.tf, label, direction, qualifier, sw.opened_at if sw else None,
                                          sw.price if sw else None, e.opened_at, e.closes_at, before, after, **extra,
                                          transition=boundaries(self.s.v2.tb)))

    def _classify_v2(self, e: Entry, new_swings: list[Swing]) -> None:
        v, m = self.s.v2, self.atr_m
        if not e.valid:
            v.tb = None
            self._emit_v2(RESET, None, None, None, e, v.states, ALL)
            self.s.v2 = _fresh_v2()
            return
        bar, close = e.bar, e.bar.close
        if v.run_start is None:
            v.run_start = e.opened_at
        a = v.atr  # as of this bar's open: through the previous entry only (indicators.atr_as_of)
        if v.prev_bar is not None:
            prev = v.prev_bar
            tr = max(bar.high - bar.low, abs(bar.high - prev.close), abs(bar.low - prev.close))
            if v.atr is None:
                v.trs.append(tr)
                if len(v.trs) == ATR_LENGTH:
                    v.atr = sum(v.trs, Decimal(0)) / ATR_LENGTH
            else:
                v.atr = (v.atr * (ATR_LENGTH - 1) + tr) / ATR_LENGTH
        v.prev_bar = bar
        if v.hi_since_up is None or bar.high >= v.hi_since_up[0]:
            v.hi_since_up = (bar.high, e.opened_at)
        if v.lo_since_dn is None or bar.low <= v.lo_since_dn[0]:
            v.lo_since_dn = (bar.low, e.opened_at)
        if v.ref[HIGH] is not None:
            v.leg_lo = min(v.leg_lo, bar.low)
        if v.ref[LOW] is not None:
            v.leg_hi = max(v.leg_hi, bar.high)
        for w in list(v.watches):
            direction, sw, _ = w
            if (direction == UP and close < sw.price) or (direction == DOWN and close > sw.price):
                self._emit_v2(BREAK_FAILED, direction, None, sw, e, v.states, v.states)
                v.watches.remove(w)
            else:
                w[2] -= 1
                if w[2] == 0:
                    v.watches.remove(w)
        before = v.states
        if len(before) == 1 and next(iter(before)) in (TRANSITION_UP, TRANSITION_DOWN) and v.tb is None:
            raise StructureEventError(f"{self.tf} {e.closes_at}: transition without boundaries")
        up_break = down_break = False
        if v.tb is not None:
            st = next(iter(before))
            up_b, dn_b = v.tb[UP], v.tb[DOWN]
            if up_b is not None and close > up_b.price:
                label, qualifier = (BOS, FAILED_CHOCH) if st == TRANSITION_DOWN else (MSS, CONFIRMED_TRANSITION)
                v.states, v.tb, up_break = frozenset({BULLISH}), None, True
                self._emit_v2(label, UP, qualifier, up_b, e, before, v.states)
                if self.fail_window > 0:
                    v.watches.append([UP, up_b, self.fail_window])
                if v.ref[HIGH] is not None and close > v.ref[HIGH].price:
                    v.ref[HIGH] = None
            elif dn_b is not None and close < dn_b.price:
                label, qualifier = (BOS, FAILED_CHOCH) if st == TRANSITION_UP else (MSS, CONFIRMED_TRANSITION)
                v.states, v.tb, down_break = frozenset({BEARISH}), None, True
                self._emit_v2(label, DOWN, qualifier, dn_b, e, before, v.states)
                if self.fail_window > 0:
                    v.watches.append([DOWN, dn_b, self.fail_window])
                if v.ref[LOW] is not None and close < v.ref[LOW].price:
                    v.ref[LOW] = None
            else:
                hi = v.ref[HIGH] is not None and close > v.ref[HIGH].price
                lo = v.ref[LOW] is not None and close < v.ref[LOW].price
                if hi and lo:
                    self._emit_v2(INTERNAL, None, None, None, e, before, before, atr_m=m, significance=UNEVALUABLE)
                elif hi:
                    leg = close - v.leg_lo
                    self._emit_v2(INTERNAL, UP, None, v.ref[HIGH], e, before, before, leg=leg, atr=a, atr_m=m,
                                  significance=significance(leg, a, m))
                elif lo:
                    leg = v.leg_hi - close
                    self._emit_v2(INTERNAL, DOWN, None, v.ref[LOW], e, before, before, leg=leg, atr=a, atr_m=m,
                                  significance=significance(leg, a, m))
                if hi:
                    v.ref[HIGH] = None
                if lo:
                    v.ref[LOW] = None
        else:
            up = v.ref[HIGH] is not None and close > v.ref[HIGH].price
            down = v.ref[LOW] is not None and close < v.ref[LOW].price
            if up and down:
                v.states = ALL
                self._emit_v2(AMBIGUOUS, None, None, None, e, before, v.states)
                v.ref = {HIGH: None, LOW: None}
            elif up or down:
                direction, side = (UP, HIGH) if up else (DOWN, LOW)
                sw = v.ref[side]
                label, qualifier = label_break(before, direction)
                v.states = frozenset((UP_BREAK if up else DOWN_BREAK)[x] for x in before)
                if label == CHOCH and len(v.states) == 1:
                    if direction == DOWN:
                        h, at = v.hi_since_up
                        v.tb = {UP: Swing(HIGH, at, h, e.closes_at), DOWN: None, "at": e.closes_at, "confirm": LOW}
                    else:
                        lo_price, at = v.lo_since_dn
                        v.tb = {DOWN: Swing(LOW, at, lo_price, e.closes_at), UP: None, "at": e.closes_at,
                                "confirm": HIGH}
                self._emit_v2(label, direction, qualifier, sw, e, before, v.states)
                if self.fail_window > 0:
                    v.watches.append([direction, sw, self.fail_window])
                v.ref[side] = None
                up_break, down_break = up, down
        if up_break:  # the origin candidate restarts at the bar of this break
            v.hi_since_up = (bar.high, e.opened_at)
        if down_break:
            v.lo_since_dn = (bar.low, e.opened_at)
        for side, direction in ((HIGH, UP), (LOW, DOWN)):
            seen = set()
            for sw in ((v.tb[direction] if v.tb else None), v.ref[side]):
                if sw is None or (sw.opened_at, sw.price) in seen:
                    continue
                seen.add((sw.opened_at, sw.price))
                beyond = bar.high > sw.price if side == HIGH else bar.low < sw.price
                inside = close < sw.price if side == HIGH else close > sw.price
                if close == sw.price:
                    self._emit_v2(CLOSE_AT_LEVEL, direction, None, sw, e, v.states, v.states)
                elif beyond and inside:
                    self._emit_v2(ATTEMPT, direction, None, sw, e, v.states, v.states)
                elif not inside:
                    raise StructureEventError(f"{self.tf} {e.closes_at}: close beyond {side} {sw.price} without a break")
        for w in new_swings:  # confirmed at this close; the swing window holds pivot .. this bar
            if w.opened_at >= v.run_start:
                v.ref[w.kind] = w
                tail = self.s.window[self.k:]
                if w.kind == HIGH:
                    v.leg_lo = min(x.bar.low for x in tail)
                else:
                    v.leg_hi = max(x.bar.high for x in tail)
                if v.tb is not None and w.kind == v.tb["confirm"] and w.confirmed_at >= v.tb["at"]:
                    side = UP if w.kind == HIGH else DOWN
                    if v.tb[side] is None:
                        v.tb[side] = w

    # --- regime.py -------------------------------------------------------------------------------------------------
    def _regime(self, e: Entry, ev_kind, new_swings: list[Swing]) -> None:
        s, t = self.s, e.closes_at
        if ev_kind is not None and ev_kind != RESET:
            s.breaks.append(t)
            if ev_kind == UP:
                s.ups.append(t)
            elif ev_kind == DOWN:
                s.downs.append(t)
        if not e.valid:
            s.in_run, s.prev_bar = False, None
            s.recent.append((e, None))
            return
        if not s.in_run:  # a new run (segments): ATR, volatility history and swing levels start over
            s.in_run, s.run_id = True, s.run_id + 1
            s.atr, s.trs, s.prev_bar, s.prior, s.prior_n = None, [], None, deque(maxlen=VOL_LOOKBACK), 0
            s.last_high = s.last_low = None
        for w in new_swings:  # swings confirmed at this close count for this entry (regime: confirmed_at <= t)
            if w.kind == HIGH:
                s.last_high = w.price
            else:
                s.last_low = w.price
        b = e.bar
        if s.prev_bar is not None:  # atr_through: Wilder ATR including this entry
            prev = s.prev_bar
            tr = max(b.high - b.low, abs(b.high - prev.close), abs(b.low - prev.close))
            if s.atr is None:
                s.trs.append(tr)
                if len(s.trs) == ATR_LENGTH:
                    s.atr = sum(s.trs, Decimal(0)) / ATR_LENGTH
            else:
                s.atr = (s.atr * (ATR_LENGTH - 1) + tr) / ATR_LENGTH
        s.prev_bar = b
        a = s.atr
        if a is None or s.prior_n < VOL_LOOKBACK:
            vol = "unknown"
        else:
            window = sorted(s.prior)
            rank = Decimal(bisect.bisect_left(window, a)) / VOL_LOOKBACK
            vol = "compression" if rank < LOW_PCT else "expansion" if rank > HIGH_PCT else "normal"
        if a is not None:
            s.prior.append(a)
            s.prior_n += 1
        s.recent.append((e, s.run_id))
        known = next(iter(s.states)) if len(s.states) == 1 else None
        if known is None:
            label = "unknown"
        else:
            first, first_run = s.recent[0]
            lookback_start = first.opened_at
            for q in (s.breaks, s.ups, s.downs):
                while q and q[0] <= lookback_start:
                    q.popleft()
            recent_break = bool(s.breaks)
            hi, lo = s.last_high, s.last_low
            inside = hi is not None and lo is not None and lo <= b.close <= hi
            ranging = not recent_break and inside
            if not ranging and self.rules == REGIME_02 and a is not None and len(s.recent) == RANGE_BARS:
                if first.valid and first_run == s.run_id:
                    ranging = bool(s.ups) and bool(s.downs) and abs(b.close - first.bar.open) <= TWO_WAY_ATR * a
            label = "ranging" if ranging else LABEL.get(known, "unknown")
        self.on_regime(RegimeRow(self.tf, e.opened_at, t, label, known or "unknown", vol, a))


class ResumableTf:
    """Drives one TfScanner over successive series of one timeframe (see module doc). Outputs are JSON rows (the
    shapes observer_mtf.compute serves). `keep_from_ms`: rows confirmed before it are counted but not kept (live keeps
    only what it can serve); `trusted_until`: entries whose bucket CLOSES at or before it are built only from minutes that
    cannot change in this process (the gated 1M history, held read-only by the live source), so they are fingerprinted
    once; every entry closing after it — including a bucket that opened before it and holds later minutes — is
    re-fingerprinted on every update, so a change is detected at the update that brings it, before any output of that
    update exists."""

    def __init__(self, tf: str, events: bool, regime: bool, checkpoint_every: int = 1000,
                 keep_from_ms: int | None = None, trusted_until: datetime | None = None, to_event=None,
                 to_regime=None, events_v2: bool = False, atr_m: Decimal = INTERNAL_ATR_M) -> None:
        self.tf, self.events, self.regime, self.events_v2, self.atr_m = tf, events, regime, events_v2, atr_m
        self.every, self.keep_from_ms, self.trusted_until = checkpoint_every, keep_from_ms, trusted_until
        self.to_event = to_event or (lambda ev: ev.to_json())
        self.to_regime = to_regime
        self.stats = {"appended": 0, "rescanned": 0, "rollbacks": 0, "full_rebuilds": 0}
        self._reset()

    def _reset(self) -> None:
        self.scanner = TfScanner(self.tf, self.events, self.regime, events_v2=self.events_v2, atr_m=self.atr_m)
        self.scanner.on_event, self.scanner.on_regime = self._keep_event, self._keep_regime
        self.scanner.on_event_v2 = self._keep_event_v2
        self.event_rows: list[dict] = []
        self.regime_rows: list[dict] = []
        self.event_rows_v2: list[dict] = []
        self.fps: list[int] = []
        self.first_open: datetime | None = None
        self.checkpoints: list[tuple] = [(0, self.scanner.s.copy(), 0, 0, 0)]

    def _keep_event(self, ev: StructureEvent) -> None:
        row = self.to_event(ev)
        if self.keep_from_ms is None or row["at_ms"] >= self.keep_from_ms:
            self.event_rows.append(row)

    def _keep_event_v2(self, ev: StructureEventV2) -> None:
        row = ev.to_json()
        if self.keep_from_ms is None or row["at_ms"] >= self.keep_from_ms:
            self.event_rows_v2.append(row)

    def _keep_regime(self, r: RegimeRow) -> None:
        row = self.to_regime(r)
        if self.keep_from_ms is None or row["at_ms"] >= self.keep_from_ms:
            self.regime_rows.append(row)

    def _rollback(self, index: int) -> None:
        cp = max((c for c in self.checkpoints if c[0] <= index), key=lambda c: c[0])
        i, state, n_ev, n_rg, n_ev2 = cp
        self.scanner.s = state.copy()
        del self.event_rows[n_ev:], self.regime_rows[n_rg:], self.event_rows_v2[n_ev2:], self.fps[i:]
        self.checkpoints = [c for c in self.checkpoints if c[0] <= i]
        self.stats["rollbacks"] += 1

    def update(self, series: SessionSeries) -> dict:
        entries = series.entries
        first = entries[0].opened_at if entries else None
        if self.first_open is not None and first != self.first_open:
            self._reset()
            self.stats["full_rebuilds"] += 1
        self.first_open = first
        n_done = len(self.fps)
        lo = 0 if self.trusted_until is None else min(n_done, bisect.bisect_right(series._closes, self.trusted_until))
        change = None
        for i in range(lo, min(n_done, len(entries))):
            if fingerprint(entries[i]) != self.fps[i]:
                change = i
                break
        if change is None and len(entries) < n_done:
            change = len(entries)
        if change is not None:
            self._rollback(change)
        start = len(self.fps)
        for i in range(start, len(entries)):
            e = entries[i]
            self.scanner.push(e)
            self.fps.append(fingerprint(e))
            if len(self.fps) % self.every == 0:
                self.checkpoints.append((len(self.fps), self.scanner.s.copy(), len(self.event_rows), len(self.regime_rows),
                                         len(self.event_rows_v2)))
        self.stats["appended" if change is None else "rescanned"] += len(entries) - start
        return {"from_index": start, "fed": len(entries) - start, "rolled_back_to": None if change is None else start}
