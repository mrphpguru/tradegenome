"""The canonical ladder engine — candle-by-candle trade management under one rulebook version. Pure: no I/O, no UI.

Every distance, quantity, booking share, stop movement and the replay window come from the `RuleSet` passed as
`rules=` (rulebook v1.0 values in brackets). Everything is in actual XAU-USDT PRICE POINTS — never pips.

- Entries: E1 [0.30] at S (the next 15-minute candle open after the signal); E2 [0.30] at S ∓ [3.00], E3 [0.30] at
  S ∓ [6.00] (adverse to the trade, always from S). E2/E3 are limit orders, active once E1 has filled, filled at their
  exact limit price (no price improvement, even when a bar opens beyond them).
- Initial stop: an explicit policy, never silently replaced — fixed S ± [10.00] (the default), the engine's structural
  swing stop, the wider of the two, or a manual price on the protective side of S. A policy that cannot be applied
  (structural missing or on the wrong side, a manual price on the wrong side) raises StopPolicyError: no fallback.
  Ladder entries at or beyond the stop are cancelled. One stop protects the whole position (every filled entry);
  it does not move when E2/E3 fill, only at the milestones.
- Milestones from the weighted-average filled entry, frozen as the reference entry at milestone 1 (with only E1
  filled the reference is E1): milestone 1 [+5.00] books [30%] of the original filled quantity, cancels pending
  entries and proposes the stop at reference [−5.00]; milestone 2 [+10.00] books another [30%] and proposes reference
  [+5.00]; milestone 3 [+15.00] Close All, or Trail: keep the rest and exit when a completed 15-minute candle closes
  across EMA5 against the trade (a close condition, not a stop price), or at the active stop.
- D1 — stops never loosen, for every policy (Fixed, Structural, Wider, Manual): at each stop movement the more
  protective of the proposed level and the active stop is kept; both candidates and the selected level are logged.
- Inside each 1-minute bar the true order is unknown, so: the open first (a stop already passed fills at the open);
  then the adverse leg (limit entries in level order, then the stop); then the favourable leg (milestones in order).
  A bar with events on both legs is recorded as ambiguous. A moved stop takes effect from the next 1-minute bar.
  At a 15-minute close the EMA5 trail is checked only if the position is still open (a stop touched during the
  candle is never overridden by the close).
"""
from __future__ import annotations

from collections.abc import Callable, Mapping, Sequence
from dataclasses import dataclass, field, replace
from datetime import datetime, timedelta
from decimal import Decimal

from bots.xau_screenshot.rulebook.builtin import V1
from bots.xau_screenshot.rulebook.model import RuleSet

CLOSE_ALL, TRAIL = "close_all", "trail"
MINUTE = timedelta(minutes=1)
FIFTEEN = timedelta(minutes=15)
TICK = Decimal("0.01")

OPEN, CLOSED, INCOMPLETE, LIMIT = "open", "closed", "incomplete", "limit"

FIXED, STRUCTURAL, WIDER, MANUAL = "fixed", "structural", "wider", "manual"
STOP_POLICIES = {FIXED: "Fixed", STRUCTURAL: "Structural", WIDER: "Wider of fixed and structural", MANUAL: "Manual"}

STOP_INITIAL, STOP_M1, STOP_M2 = "initial stop", "milestone 1 stop", "milestone 2 stop"
MILESTONES = ("m1", "m2", "m3")


def policy_title(policy: str, rules: RuleSet = V1) -> str:
    """'Fixed 10.00', 'Structural', … — the fixed policy names its rulebook distance."""
    return f"Fixed {rules.initial_stop:.2f}" if policy == FIXED else STOP_POLICIES[policy]


def horizon(rules: RuleSet = V1) -> timedelta:
    return timedelta(days=rules.replay_days)


def milestone_label(key: str, rules: RuleSet = V1) -> str:
    return {"m1": f"+{rules.m1_points:.2f}", "m2": f"TP1 +{rules.m2_points:.2f}",
            "m3": f"TP2 +{rules.m3_points:.2f}"}[key]


def _milestones(rules: RuleSet) -> tuple[tuple[str, Decimal], ...]:
    return (("m1", rules.m1_points), ("m2", rules.m2_points), ("m3", rules.m3_points))


def _signed(v: Decimal) -> str:
    return f"+ {v:.2f}" if v >= 0 else f"− {-v:.2f}"


class StopPolicyError(ValueError):
    """The chosen stop policy cannot be applied to this signal (no other policy is substituted)."""


@dataclass(frozen=True)
class Bar:
    opened_at: datetime
    open: Decimal
    high: Decimal
    low: Decimal
    close: Decimal


@dataclass(frozen=True)
class Entry:
    number: int
    price: Decimal
    qty: Decimal
    status: str  # pending | filled | cancelled
    filled_at: datetime | None = None
    fill_price: Decimal | None = None
    reason: str = ""
    open_qty: Decimal = Decimal(0)  # still open (FIFO) after bookings
    realized: Decimal = Decimal(0)  # price points x lots


@dataclass(frozen=True)
class Event:
    at: datetime
    kind: str  # fill | cancel | book | stop_move | stop_keep | stop | ema_exit | close_all | trail_on | ambiguous | data | info
    text: str
    ambiguous: bool = False
    # the values the text describes, structured (None when the kind has none):
    price: Decimal | None = None  # fill / booking / exit price; a cancelled entry's limit price; the trail-on price
    qty: Decimal | None = None  # lots filled, booked, closed or cancelled
    level: Decimal | None = None  # the stop level: after a stop move / keep, or the stop that was hit (≠ price on a gap)
    proposed: Decimal | None = None  # D1: the milestone's proposed stop
    active: Decimal | None = None  # D1: the active stop it was compared with
    entry: int | None = None  # the entry number of a fill or cancel
    touched: tuple[str, ...] = ()  # stop-first ambiguity: the milestones ("m1", "m2", "m3") price reached, unbooked
    milestone: str | None = None  # the milestone a booking / TP2 Close All / Trail activation executed


@dataclass(frozen=True)
class StopPlan:
    fixed: Decimal
    structural: Decimal | None
    structural_note: str  # "valid" or why it is not used
    selected: Decimal
    selected_kind: str  # "fixed" | "structural" | "manual": where the selected price comes from
    policy: str = FIXED
    distance: Decimal = Decimal(0)  # price points from Entry 1 to the stop
    risk_e1: Decimal = Decimal(0)  # point-lots lost at the stop with only Entry 1 filled
    risk_max: Decimal = Decimal(0)  # point-lots lost at the stop with every entry not cancelled by it filled
    note: str = ""
    title: str = ""  # the policy as shown ("Fixed 10.00", "Structural", …)


@dataclass(frozen=True)
class Milestone:
    label: str
    points: Decimal
    level: Decimal | None  # None until an entry has filled
    done: bool


@dataclass(frozen=True)
class Snapshot:
    index: int  # 0 = the signal candle (nothing filled yet)
    candle_open: datetime  # the 15-minute candle this state is "after"
    candle_close_price: Decimal
    side: str
    entries: tuple[Entry, ...]
    stop_plan: StopPlan
    active_stop: Decimal
    stop_label: str
    reference: Decimal | None  # frozen at milestone 1 (the weighted-average filled entry then)
    average: Decimal | None  # weighted average of the open lots
    filled_qty: Decimal
    open_qty: Decimal
    pending_qty: Decimal
    milestones: tuple[Milestone, ...]
    realized: Decimal  # price points x lots
    unrealized: Decimal  # marked at this candle's close
    stop_result_filled: Decimal  # P&L of the open lots if the active stop were hit now
    stop_result_pending: Decimal  # extra P&L at the stop if every still-pending entry filled first
    trailing: bool
    ema5: Decimal | None  # completed EMA5 of this candle (shown while trailing)
    status: str  # open | closed | incomplete | limit
    closed_by: str
    events: tuple[Event, ...]
    ambiguous: int

    @property
    def combined(self) -> Decimal:
        return self.realized + self.unrealized


def _protective(side: str, stop: Decimal, entry: Decimal) -> bool:
    return stop > entry if side == "SELL" else stop < entry


def ladder_prices(side: str, entry: Decimal, rules: RuleSet = V1) -> list[Decimal]:
    sign = 1 if side == "SELL" else -1
    return [entry, entry + sign * rules.e2_offset, entry + sign * rules.e3_offset]


def ladder_qtys(rules: RuleSet = V1) -> list[Decimal]:
    return [rules.e1_qty, rules.e2_qty, rules.e3_qty]


def plan_stop(side: str, entry: Decimal, structural: Decimal | None, policy: str = FIXED,
              manual: Decimal | None = None, *, rules: RuleSet = V1) -> StopPlan:
    """The initial stop under one explicit policy. Raises StopPolicyError when that policy cannot be applied."""
    fixed = entry + rules.initial_stop if side == "SELL" else entry - rules.initial_stop
    if structural is None:
        note = "missing — the engine has no structural swing stop for this signal"
    elif not _protective(side, structural, entry):
        note = f"on the wrong side of Entry 1 ({structural} vs {entry}) — not protective"
    else:
        note = "valid"
    explain = ""
    if policy == FIXED:
        selected, kind = fixed, "fixed"
    elif policy in (STRUCTURAL, WIDER):
        if note != "valid":
            raise StopPolicyError(f"{STOP_POLICIES[policy]} stop unavailable: the structural stop is {note}. This "
                                  "policy does not fall back to the fixed stop — choose another policy.")
        if policy == STRUCTURAL:
            selected, kind = structural, "structural"
        else:
            selected = max(fixed, structural) if side == "SELL" else min(fixed, structural)
            kind = "structural" if selected == structural and selected != fixed else "fixed"
            explain = ("The wider stop can increase the stop distance and the loss at the stop beyond the fixed "
                       f"{rules.initial_stop}.")
    elif policy == MANUAL:
        if manual is None:
            raise StopPolicyError("Manual stop: enter a stop price.")
        manual = Decimal(manual)
        if not _protective(side, manual, entry):
            where = "above" if side == "SELL" else "below"
            raise StopPolicyError(f"Manual stop {manual} is not protective: for a {side} it must be {where} Entry 1 "
                                  f"{entry}.")
        selected, kind = manual, "manual"
    else:
        raise StopPolicyError(f"Unknown stop policy {policy!r}.")
    distance = abs(entry - selected)
    active = [(p, q) for n, (p, q) in enumerate(zip(ladder_prices(side, entry, rules), ladder_qtys(rules)))
              if n == 0 or _protective(side, selected, p)]
    risk_max = sum((abs(p - selected) * q for p, q in active), Decimal(0))
    return StopPlan(fixed, structural, note, selected, kind, policy, distance, distance * rules.e1_qty, risk_max,
                    explain, policy_title(policy, rules))


@dataclass
class _Sim:
    side: str
    entry_price: Decimal
    mode: str
    plan: StopPlan
    rules: RuleSet
    entries: list[Entry]
    stop: Decimal
    stop_label: str = STOP_INITIAL
    pending_stop: tuple[Decimal, str] | None = None
    reference: Decimal | None = None
    original: Decimal | None = None
    done: set = field(default_factory=set)
    trailing: bool = False
    status: str = OPEN
    closed_by: str = ""
    events: list[Event] = field(default_factory=list)
    ambiguous: int = 0
    last: Decimal | None = None
    ema: Decimal | None = None

    # --- helpers -----------------------------------------------------------------------------------------------
    def fav(self, price: Decimal, base: Decimal) -> Decimal:
        """Favourable distance in price points from `base` (positive = in the trade's favour)."""
        return base - price if self.side == "SELL" else price - base

    def level(self, base: Decimal, points: Decimal) -> Decimal:
        return base - points if self.side == "SELL" else base + points

    def pnl(self, fill: Decimal, exit_: Decimal, qty: Decimal) -> Decimal:
        return self.fav(exit_, fill) * qty

    def more_protective(self, a: Decimal, b: Decimal) -> bool:
        """`a` is strictly more protective than `b` (higher for a BUY, lower for a SELL)."""
        return a < b if self.side == "SELL" else a > b

    @property
    def open_qty(self) -> Decimal:
        return sum((e.open_qty for e in self.entries), Decimal(0))

    @property
    def filled_qty(self) -> Decimal:
        return sum((e.qty for e in self.entries if e.status == "filled"), Decimal(0))

    @property
    def average(self) -> Decimal | None:
        q = self.open_qty
        if not q:
            return None
        return sum((e.fill_price * e.open_qty for e in self.entries if e.open_qty), Decimal(0)) / q

    def base(self) -> Decimal | None:
        return self.reference if self.reference is not None else self.average

    def log(self, at: datetime, kind: str, text: str, ambiguous: bool = False, **values) -> None:
        self.events.append(Event(at, kind, text, ambiguous, **values))

    # --- actions -----------------------------------------------------------------------------------------------
    def fill(self, i: int, at: datetime, price: Decimal) -> None:
        e = self.entries[i]
        self.entries[i] = replace(e, status="filled", filled_at=at, fill_price=price, open_qty=e.qty)
        self.log(at, "fill", f"Entry {e.number} filled: {self.side} {e.qty} at {price} · open {self.open_qty} · "
                             f"average {self.average.quantize(TICK)}", price=price, qty=e.qty, entry=e.number)

    def cancel_pending(self, at: datetime, why: str) -> None:
        for i, e in enumerate(self.entries):
            if e.status == "pending":
                self.entries[i] = replace(e, status="cancelled", reason=why)
                self.log(at, "cancel", f"Entry {e.number} at {e.price} cancelled — {why}", price=e.price, qty=e.qty,
                         entry=e.number)

    def close(self, at: datetime, price: Decimal, qty: Decimal, label: str) -> Decimal:
        """Close `qty` at `price`, earliest entries first (FIFO); returns the P&L in price points x lots."""
        left, total = qty, Decimal(0)
        for i, e in enumerate(self.entries):
            if left <= 0:
                break
            if e.open_qty <= 0:
                continue
            take = min(left, e.open_qty)
            gain = self.pnl(e.fill_price, price, take)
            self.entries[i] = replace(e, open_qty=e.open_qty - take, realized=e.realized + gain)
            total += gain
            left -= take
        return total

    def close_all(self, at: datetime, price: Decimal, kind: str, text: str, milestone: str | None = None) -> None:
        qty = self.open_qty
        gain = self.close(at, price, qty, kind)
        self.log(at, kind, f"{text}: {qty} closed at {price} ({gain:+.2f} point-lots)", price=price, qty=qty,
                 level=self.stop if kind == "stop" else None, milestone=milestone)
        self.cancel_pending(at, "the position is closed")
        self.status, self.closed_by = CLOSED, text

    def propose_stop(self, at: datetime, name: str, label: str, base: Decimal, offset: Decimal) -> None:
        """D1: the stop moves to the proposed level only when it is more protective than the active stop."""
        proposed = self.level(base, offset)
        current = self.pending_stop[0] if self.pending_stop else self.stop
        rel = f"reference {base.quantize(TICK)} {_signed(offset if self.side == 'BUY' else -offset)}"
        if self.more_protective(proposed, current):
            self.pending_stop = (proposed, label)
            self.log(at, "stop_move", f"{name} stop: proposed {proposed} ({rel}), active {current} — the proposed "
                                      f"level is more protective, so the stop moves {current} → {proposed} from the "
                                      "next minute (D1: stops never loosen)", level=proposed, proposed=proposed,
                     active=current)
        else:
            self.log(at, "stop_keep", f"{name} stop: proposed {proposed} ({rel}), active {current} — the active stop "
                                      f"is as or more protective, so it stays at {current} (D1: stops never loosen)",
                     level=current, proposed=proposed, active=current)

    # --- one 1-minute bar --------------------------------------------------------------------------------------
    def minute(self, bar: Bar) -> None:
        at = bar.opened_at
        r = self.rules
        if self.pending_stop is not None:  # a stop moved in the previous bar takes effect now
            self.stop, self.stop_label = self.pending_stop
            self.pending_stop = None
        adverse_high = bar.high if self.side == "SELL" else bar.low  # adverse extreme
        favour_low = bar.low if self.side == "SELL" else bar.high  # favourable extreme
        passed = (lambda p, x: x >= p) if self.side == "SELL" else (lambda p, x: x <= p)  # price x reached adverse p

        # 1. the open
        for i, e in sorted(enumerate(self.entries), key=lambda t: t[1].number):
            if e.status == "pending" and passed(e.price, bar.open):
                self.fill(i, at, e.price)  # exact limit price, no improvement
        if passed(self.stop, bar.open):
            self.close_all(at, bar.open, "stop", f"{self.stop_label.capitalize()} {self.stop} already passed at the "
                                                  "1-minute open (gap) — filled at the open")
            return
        # 2. the adverse leg
        adverse_events = 0
        for i, e in sorted(enumerate(self.entries), key=lambda t: t[1].number):
            if e.status == "pending" and passed(e.price, adverse_high) and not passed(self.stop, e.price):
                self.fill(i, at, e.price)
                adverse_events += 1
        if passed(self.stop, adverse_high):
            base = self.base()
            touched = () if base is None else tuple(
                key for key, pts in _milestones(r) if key not in self.done and self.fav(favour_low, base) >= pts)
            if touched:
                self.ambiguous += 1
                self.log(at, "ambiguous", "Stop and a profit milestone in the same 1-minute candle — order unknown, "
                                          "stop assumed first", True, touched=touched)
            self.close_all(at, self.stop, "stop", f"{self.stop_label.capitalize()} {self.stop} hit")
            return
        # 3. the favourable leg
        favourable_events = 0
        for key, points in _milestones(r):
            if self.status != OPEN or key in self.done:
                continue
            base = self.base()
            if base is None or self.fav(favour_low, base) < points:
                break
            favourable_events += 1
            label = milestone_label(key, r)
            price = self.level(base, points)
            self.done.add(key)
            if key == "m1":
                self.reference, self.original = base, self.filled_qty
                qty = r.book_qty(self.original, r.m1_book_pct)
                gain = self.close(at, price, qty, label)
                self.log(at, "book", f"{label} reached: booked {qty} ({r.m1_book_pct}% of {self.original}) at {price} "
                                     f"({gain:+.2f} point-lots) · reference entry frozen at {base.quantize(TICK)}",
                         price=price, qty=qty, milestone="m1")
                self.cancel_pending(at, "the first profit was booked")
                self.propose_stop(at, "Milestone 1", STOP_M1, base, r.m1_stop)
            elif key == "m2":
                qty = r.book_qty(self.original, r.m2_book_pct)
                gain = self.close(at, price, qty, label)
                self.log(at, "book", f"{label} reached: booked {qty} ({r.m2_book_pct}% of {self.original}) at {price} "
                                     f"({gain:+.2f} point-lots)", price=price, qty=qty, milestone="m2")
                self.propose_stop(at, "Milestone 2", STOP_M2, base, r.m2_stop)
            elif self.mode == CLOSE_ALL:
                self.close_all(at, price, "close_all", f"{label} reached — Close All", milestone="m3")
            else:
                self.trailing = True
                self.log(at, "trail_on", f"{label} reached at {price} — Trail: the remaining {self.open_qty} stays "
                                         "open; it exits when a completed 15-minute candle closes across EMA5 against "
                                         "the trade, or at the active stop (unchanged)", price=price, qty=self.open_qty,
                         milestone="m3")
        if adverse_events and favourable_events:
            self.ambiguous += 1
            self.log(at, "ambiguous", "Limit entries and a profit milestone in the same 1-minute candle — order "
                                      "unknown, entries assumed first", True)
        self.last = bar.close

    # --- 15-minute close -----------------------------------------------------------------------------------------
    def candle_close(self, at: datetime, close: Decimal, ema5: Decimal | None) -> None:
        self.ema = ema5
        if self.status != OPEN or not self.trailing or ema5 is None:
            return
        against = close > ema5 if self.side == "SELL" else close < ema5
        if against:
            self.close_all(at, close, "ema_exit", f"Trail exit: completed 15-minute candle closed at {close}, "
                                                  f"{'above' if self.side == 'SELL' else 'below'} EMA5 "
                                                  f"{ema5.quantize(TICK)} (a close condition, not a stop price)")

    def snapshot(self, index: int, candle_open: datetime, close: Decimal) -> Snapshot:
        mark = close
        unrealized = sum((self.pnl(e.fill_price, mark, e.open_qty) for e in self.entries if e.open_qty), Decimal(0))
        stop = self.pending_stop[0] if self.pending_stop else self.stop
        label = self.pending_stop[1] if self.pending_stop else self.stop_label
        at_stop = sum((self.pnl(e.fill_price, stop, e.open_qty) for e in self.entries if e.open_qty), Decimal(0))
        pending = sum((self.pnl(e.price, stop, e.qty) for e in self.entries if e.status == "pending"), Decimal(0))
        base = self.base()
        milestones = tuple(Milestone(milestone_label(key, self.rules), pts,
                                     None if base is None else self.level(base, pts), key in self.done)
                           for key, pts in _milestones(self.rules))
        return Snapshot(index, candle_open, close, self.side, tuple(self.entries), self.plan, stop, label,
                        self.reference, self.average, self.filled_qty, self.open_qty,
                        sum((e.qty for e in self.entries if e.status == "pending"), Decimal(0)), milestones,
                        sum((e.realized for e in self.entries), Decimal(0)), unrealized, at_stop, pending,
                        self.trailing, self.ema, self.status, self.closed_by, tuple(self.events), self.ambiguous)


def simulate(side: str, signal_open: datetime, signal_close_price: Decimal, entry_price: Decimal,
             structural: Decimal | None, candles: Sequence, minutes: Mapping[datetime, Bar],
             ema_at: Callable[[datetime], Decimal | None], mode: str = CLOSE_ALL, *, policy: str = FIXED,
             manual: Decimal | None = None, rules: RuleSet = V1) -> list[Snapshot]:
    """`candles`: the 15-minute candles after the signal candle (chronological); `minutes`: verified 1-minute bars
    (only those); `ema_at(candle_open)`: the completed EMA5 of that candle. One snapshot per candle, index 0 = the
    signal candle; the list ends at the exit, a data gap, or the rulebook's replay window. `policy`/`manual`: the
    initial stop (see plan_stop; StopPolicyError when it cannot be applied). `rules`: the rulebook version's rules."""
    plan = plan_stop(side, entry_price, structural, policy, manual, rules=rules)
    sim = _Sim(side, entry_price, mode, plan, rules, [], plan.selected)
    for n, (price, qty) in enumerate(zip(ladder_prices(side, entry_price, rules), ladder_qtys(rules))):
        sim.entries.append(Entry(n + 1, price, qty, "pending"))
    for i, e in enumerate(sim.entries[1:], start=1):
        if not _protective(side, plan.selected, e.price):
            sim.entries[i] = replace(e, status="cancelled", reason="at or beyond the initial stop")
    signal_close = signal_open + FIFTEEN
    sim.log(signal_close, "info", f"{side} signal on the candle that closed {signal_close:%Y-%m-%d %H:%M}. Entry 1 "
                                  f"fills at the next candle's open {entry_price}. Initial stop {plan.selected} "
                                  f"({plan.title} policy; {plan.distance} from Entry 1; at the stop "
                                  f"{-plan.risk_e1} point-lots with Entry 1 only, {-plan.risk_max} with every active "
                                  f"entry filled); fixed {plan.fixed}; structural "
                                  f"{plan.structural if plan.structural is not None else 'n/a'} ({plan.structural_note})")
    for e in sim.entries:
        if e.status == "cancelled":
            sim.log(signal_close, "cancel", f"Entry {e.number} at {e.price} cancelled — {e.reason}", price=e.price,
                    qty=e.qty, entry=e.number)
    snaps = [sim.snapshot(0, signal_open, signal_close_price)]
    entry_at = signal_close
    end = entry_at + horizon(rules)
    limit_text = f"{rules.replay_days}-day replay limit reached — the position is still open"
    expected = entry_at
    for k, candle in enumerate(candles, start=1):
        if candle.opened_at != expected:
            sim.log(expected, "data", f"Data gap: the 15-minute candle at {expected:%Y-%m-%d %H:%M} is missing — "
                                      "replay stops; no result beyond this point")
            sim.status = INCOMPLETE
            break
        if candle.opened_at >= end:
            sim.log(candle.opened_at, "info", limit_text)
            sim.status = LIMIT
            break
        bars = [minutes.get(candle.opened_at + MINUTE * m) for m in range(15)]
        if any(b is None for b in bars):
            when = f"{candle.opened_at:%Y-%m-%d %H:%M}"
            sim.log(candle.opened_at, "data", f"Unverified one-minute data in the candle at {when} — replay stops; "
                                              "no result beyond this point")
            sim.status = INCOMPLETE
            break
        for b in bars:
            if not any(e.status == "filled" for e in sim.entries):  # Entry 1: the first price after the signal
                sim.fill(0, b.opened_at, entry_price)
            sim.minute(b)
            if sim.status != OPEN:
                break
        sim.candle_close(candle.opened_at + FIFTEEN, candle.close, ema_at(candle.opened_at))
        snaps.append(sim.snapshot(k, candle.opened_at, candle.close))
        expected = candle.opened_at + FIFTEEN
        if sim.status != OPEN:
            return snaps
    else:
        if expected >= end:
            sim.log(expected, "info", limit_text)
        else:
            sim.log(expected, "info", "End of the verified history — the position is still open; no result yet")
        sim.status = LIMIT
    last = snaps[-1]  # the state is unchanged; the last snapshot now carries the reason the replay ends
    snaps[-1] = sim.snapshot(last.index, last.candle_open, last.candle_close_price)
    return snaps
