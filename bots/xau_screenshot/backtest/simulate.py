"""LEGACY Phase 1 pip strategy (v0, retired 2026-10-11 — see backtest/legacy.py). Not the current rules.

Trade lifecycle over 1-minute bars — the former Phase 1 rules (approved 2026-10-10).

Per signal: 100% position at the next 15m open; stop -100 pips. At +5: book 30% of the original position, stop -> +5.
At +15: book 20% of the original position, stop -> entry (0). The last 50% exits on the 1-minute-sampled EMA5
adverse-cross proxy or at the active stop. No +10 booking; the EMA5 exit is not active before +15.

Event order inside a 1m bar is unknown, so: adverse first (a stop touched in a bar wins over a target touched in the
same bar, recorded as ambiguous). A moved stop takes effect from the next 1m bar (baseline) or within the booking bar
(pessimistic sensitivity mode). Fills at exact levels, zero slippage — except a stop the price has already passed when
it becomes active, which fills at that bar's open (the first traded price after activation).
"""
from __future__ import annotations

from collections.abc import Callable, Mapping
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal

from bots.xau_screenshot.backtest.history import MINUTE, Bar
from bots.xau_screenshot.backtest.legacy import LEGACY_PIP
from bots.xau_screenshot.market_data.candles import ema_with_live

PIP = LEGACY_PIP
INITIAL_STOP = Decimal(-100)
T1, T2 = Decimal(5), Decimal(15)
T1_SHARE, T2_SHARE, RUNNER_SHARE = Decimal("0.30"), Decimal("0.20"), Decimal("0.50")

BASELINE, PESSIMISTIC = "baseline", "pessimistic"

STOP_BEFORE_T1 = "initial stop before +5"
STOP_AFTER_T1 = "stop at +5 after the +5 booking"
STOP_AFTER_T2 = "stop at entry after the +15 booking"
EMA_EXIT = "EMA5 exit of the remaining 50%"
OPEN_AT_END = "open at end of data"
DATA_GAP = "data gap during the trade"
OUTCOMES = (STOP_BEFORE_T1, STOP_AFTER_T1, STOP_AFTER_T2, EMA_EXIT)
UNRESOLVED = (OPEN_AT_END, DATA_GAP)


@dataclass(frozen=True)
class Fill:
    at: datetime
    kind: str  # entry | t1 | t2 | stop | ema | mark
    pips: Decimal  # signed: + favorable
    price: Decimal
    share: Decimal  # of the original position


@dataclass(frozen=True)
class Trade:
    side: str  # BUY | SELL
    signal_candle: datetime
    entry_at: datetime
    entry: Decimal
    fills: tuple[Fill, ...]
    outcome: str
    exit_at: datetime  # close of the last 1m bar processed
    mfe_pips: Decimal
    mae_pips: Decimal
    ambiguities: tuple[str, ...] = ()
    stop_through_open: bool = False

    @property
    def resolved(self) -> bool:
        return self.outcome in OUTCOMES

    @property
    def reached_t1(self) -> bool:
        return any(f.kind == "t1" for f in self.fills)

    @property
    def reached_t2(self) -> bool:
        return any(f.kind == "t2" for f in self.fills)

    @property
    def gross_pips(self) -> Decimal:
        """Realized pips weighted by share of the original position (unresolved: includes the 'mark' fill)."""
        return sum((f.share * f.pips for f in self.fills if f.kind != "entry"), Decimal(0))

    @property
    def realized_pips(self) -> Decimal:
        return sum((f.share * f.pips for f in self.fills if f.kind not in ("entry", "mark")), Decimal(0))

    def fee_pips(self, fee_pct: Decimal) -> Decimal:
        """Fee on every fill (entry and each exit), as a percentage of that fill's notional, in pips."""
        return sum((fee_pct / 100 * f.price * f.share / PIP for f in self.fills if f.kind != "mark"), Decimal(0))


@dataclass
class _State:
    side: str
    entry: Decimal
    remaining: Decimal = Decimal(1)
    stop: Decimal = INITIAL_STOP
    booked_t1: bool = False
    booked_t2: bool = False
    fills: list[Fill] = field(default_factory=list)
    ambiguities: list[str] = field(default_factory=list)

    def pips(self, price: Decimal) -> Decimal:
        move = price - self.entry if self.side == "BUY" else self.entry - price
        return move / PIP

    def price(self, pips: Decimal) -> Decimal:
        return self.entry + pips * PIP if self.side == "BUY" else self.entry - pips * PIP


def _stop_outcome(s: _State) -> str:
    return STOP_AFTER_T2 if s.booked_t2 else STOP_AFTER_T1 if s.booked_t1 else STOP_BEFORE_T1


def simulate_trade(side: str, entry_at: datetime, entry: Decimal, minutes: Mapping[datetime, Bar],
                   ema_before: Callable[[datetime], Decimal | None], last_minute: datetime,
                   mode: str = BASELINE, signal_candle: datetime | None = None) -> Trade:
    """`ema_before(t)` = EMA5 of the last completed 15m candle at minute t (None if unknown)."""
    s = _State(side, entry)
    s.fills.append(Fill(entry_at, "entry", Decimal(0), entry, Decimal(1)))
    mfe = mae = Decimal(0)
    through_open = False
    t = entry_at
    prev_close: Decimal | None = None

    def finish(outcome: str, at: datetime) -> Trade:
        return Trade(side, signal_candle or entry_at, entry_at, entry, tuple(s.fills), outcome, at, mfe, mae,
                     tuple(s.ambiguities), through_open)

    def close_all(at: datetime, kind: str, pips: Decimal) -> None:
        s.fills.append(Fill(at, kind, pips, s.price(pips), s.remaining))
        s.remaining = Decimal(0)

    while True:
        bar = minutes.get(t)
        if bar is None:
            outcome = OPEN_AT_END if t > last_minute else DATA_GAP
            if prev_close is not None:
                s.fills.append(Fill(t, "mark", s.pips(prev_close), prev_close, s.remaining))
            return finish(outcome, t)
        o = s.pips(bar.open)
        fav = s.pips(bar.high if side == "BUY" else bar.low)
        adv = s.pips(bar.low if side == "BUY" else bar.high)
        c = s.pips(bar.close)
        mfe, mae = max(mfe, fav), min(mae, adv)

        if o <= s.stop:  # the active stop is already passed when this bar opens: first traded price is the open
            through_open = True
            close_all(bar.closes_at, "stop", o)
            return finish(_stop_outcome(s), bar.closes_at)

        target = T1 if not s.booked_t1 else T2 if not s.booked_t2 else None
        if adv <= s.stop:
            if target is not None and fav >= target:
                s.ambiguities.append(f"{bar.opened_at:%Y-%m-%d %H:%M} stop {s.stop} and +{target} in one 1m bar: "
                                     "stop assumed first")
            close_all(bar.closes_at, "stop", s.stop)
            return finish(_stop_outcome(s), bar.closes_at)

        new_stop = None
        if not s.booked_t1 and fav >= T1:
            s.fills.append(Fill(bar.closes_at, "t1", T1, s.price(T1), T1_SHARE))
            s.remaining -= T1_SHARE
            s.booked_t1, new_stop = True, T1
        if s.booked_t1 and not s.booked_t2 and fav >= T2:
            s.fills.append(Fill(bar.closes_at, "t2", T2, s.price(T2), T2_SHARE))
            s.remaining -= T2_SHARE
            s.booked_t2, new_stop = True, Decimal(0)
        if new_stop is not None:
            if adv <= new_stop:
                s.ambiguities.append(f"{bar.opened_at:%Y-%m-%d %H:%M} moved stop {new_stop} also traded in the "
                                     f"booking 1m bar ({mode}: " + ("applied in this bar)" if mode == PESSIMISTIC
                                                                    else "applied from the next bar)"))
                if mode == PESSIMISTIC:
                    s.stop = new_stop
                    close_all(bar.closes_at, "stop", new_stop)
                    return finish(_stop_outcome(s), bar.closes_at)
            s.stop = new_stop  # effective from the next bar

        if s.booked_t2:  # the EMA5 exit is active only for the remaining 50%, after +15
            completed_ema = ema_before(t)
            if completed_ema is None:
                s.fills.append(Fill(bar.closes_at, "mark", c, bar.close, s.remaining))
                return finish(DATA_GAP, bar.closes_at)
            live_ema = ema_with_live(completed_ema, bar.close)
            against = bar.close < live_ema if side == "BUY" else bar.close > live_ema
            if against:
                close_all(bar.closes_at, "ema", c)
                return finish(EMA_EXIT, bar.closes_at)
        prev_close = bar.close
        t += MINUTE
