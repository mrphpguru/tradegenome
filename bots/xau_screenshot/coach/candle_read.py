"""Candle Read: Rule 1 and the next structure change explained with the candle's own numbers. Display only.

Who won the candle uses `market_control`'s exact boundaries (close in the upper / lower third, candle colour, close vs
the previous close), with the prices that would have flipped it. What to watch next names the swing that confirms at
the next close(s) if price holds (the engine's own 2-candle rule) and what Rule 4 would read then. Only the completed
candles passed in are read, so studying history candle by candle never sees a later candle.
"""
from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass
from decimal import ROUND_CEILING, ROUND_FLOOR, Decimal

from bots.xau_screenshot.config import SWING_CONFIRM_BARS
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.market_data.structure import market_control, swing_highs, swing_lows
from bots.xau_screenshot.models import MarketControl
from bots.xau_screenshot.sessions import describe

CENT = Decimal("0.01")
RECENT = 4


def _p(v: Decimal) -> str:
    return str(v.quantize(CENT))


def _mark(ok: bool) -> str:
    return "✓" if ok else "✗"


@dataclass(frozen=True)
class Zones:
    top: Decimal  # BUYERS needs the close at or above this
    bottom: Decimal  # SELLERS needs the close at or below this
    percent: int  # where the close sits in the range, 0-100


def zones(c: Candle) -> Zones | None:
    span = c.high - c.low
    if span <= 0:
        return None
    top = (c.low + span * 2 / 3).quantize(CENT, ROUND_CEILING)
    bottom = (c.low + span / 3).quantize(CENT, ROUND_FLOOR)
    return Zones(top, bottom, int((c.close - c.low) / span * 100))


def _zone_word(z: Zones | None, c: Candle) -> str:
    if z is None:
        return "no range"
    return "top" if c.close >= z.top else "bottom" if c.close <= z.bottom else "middle"


def plain(c: Candle, previous: Candle, control: MarketControl) -> str:
    """Plain words, lower case: who pushed, who held the close."""
    if control is MarketControl.BUYERS:
        return "buyers won, closed near the high"
    if control is MarketControl.SELLERS:
        return "sellers won, closed near the low"
    if c.high == c.low:
        return "no range: neither side moved it"
    if c.close == c.open:
        return "open = close: neither side won the body"
    z = zones(c)
    if c.close < c.open:
        if c.close > z.bottom:
            return f"sellers pushed to {_p(c.low)}, buyers took {_p(c.close - c.low)} back"
        return f"sellers held the low, but not below the previous close {_p(previous.close)}"
    if c.close < z.top:
        return f"buyers pushed to {_p(c.high)}, sellers took {_p(c.high - c.close)} back"
    return f"buyers held the high, but not above the previous close {_p(previous.close)}"


def control_lines(c: Candle, previous: Candle) -> tuple[str, ...]:
    control = market_control([previous, c])
    z = zones(c)
    head = f"Who won {c.opened_at:%H:%M}? {control.value}"
    if z is None:
        return (head + " — the candle had no range.",)
    head += f" — closed {_p(c.close)} at {z.percent}% of its range {_p(c.low)}–{_p(c.high)} ({_zone_word(z, c)} third)"
    sides = []
    lean_buy = control is MarketControl.BUYERS or (control is MarketControl.UNCLEAR and c.close >= c.open)
    lean_sell = control is MarketControl.SELLERS or (control is MarketControl.UNCLEAR and c.close <= c.open)
    if lean_buy:
        ok = c.close >= z.top
        miss = "" if ok else f" (missed by {_p(z.top - c.close)})"
        sides.append(f"BUYERS needs: green {_mark(c.close > c.open)} · close ≥ {_p(z.top)} {_mark(ok)}{miss} · "
                     f"above previous close {_p(previous.close)} {_mark(c.close > previous.close)}")
    if lean_sell:
        ok = c.close <= z.bottom
        miss = "" if ok else f" (missed by {_p(c.close - z.bottom)})"
        sides.append(f"SELLERS needs: red {_mark(c.close < c.open)} · close ≤ {_p(z.bottom)} {_mark(ok)}{miss} · "
                     f"below previous close {_p(previous.close)} {_mark(c.close < previous.close)}")
    words = plain(c, previous, control)
    return (head, *sides, words[0].upper() + words[1:] + ".")


def recent_rows(completed: Sequence[Candle], n: int = RECENT) -> tuple[str, ...]:
    rows = ["Candle Close      Range Zone    Control  In plain words"]
    start = max(1, len(completed) - n)
    for i in range(start, len(completed)):
        c, prev = completed[i], completed[i - 1]
        control = market_control([prev, c])
        z = zones(c)
        pct = "  –" if z is None else f"{z.percent:3d}%"
        rows.append(f"{c.opened_at:%H:%M}  {_p(c.close):<9}  {pct}  {_zone_word(z, c):<7} {control.value:<8} "
                    f"{plain(c, prev, control)}")
    return tuple(rows)


def _pending(completed: Sequence[Candle], low: bool, confirm: int = SWING_CONFIRM_BARS) -> tuple[int, int] | None:
    """(index, candles still needed) of the latest candle that is a swing on the `confirm` candles before it and on
    every candle after it so far, but does not yet have `confirm` candles after it."""
    n = len(completed)
    for j in range(n - 1, max(confirm, n - confirm) - 1, -1):
        c = completed[j]
        around = completed[j - confirm: j] + list(completed[j + 1:])
        if all((c.low < o.low) if low else (c.high > o.high) for o in around):
            return j, confirm - (n - 1 - j)
    return None


def _relation(new: Decimal, old: Decimal, low: bool) -> str:
    word = "low" if low else "high"
    return f"higher {word}" if new > old else f"lower {word}" if new < old else f"equal {word}"


def watch_next(completed: Sequence[Candle]) -> tuple[str, ...]:
    """What confirms next if price holds, and what Rule 4 would read then (never a signal). A swing on the other side
    that confirms at the same close or earlier is counted as confirmed."""
    if len(completed) < 2 * SWING_CONFIRM_BARS + 1:
        return ()
    confirmed = {True: [s.price for s in swing_lows(list(completed))],
                 False: [s.price for s in swing_highs(list(completed))]}
    pending = {}
    for low in (True, False):
        found = _pending(completed, low)
        if found is not None:
            j, need = found
            pending[low] = (completed[j], need)
    out = []
    for low, (c, need) in pending.items():
        price = c.low if low else c.high
        word, side, verb = ("low", "lows", "above") if low else ("high", "highs", "below")
        when = completed[-1].closes_at + BAR * need
        nxt = f"the next candle's {word} stays" if need == 1 else f"the next {need} candles' {side} stay"
        line = f"{c.opened_at:%H:%M} {word} {_p(price)} → swing {word} at {when:%H:%M} if {nxt} {verb} it."
        same = confirmed[low]
        other = list(confirmed[not low])
        if (not low) in pending and pending[not low][1] <= need:
            oc = pending[not low][0]
            other.append(oc.high if low else oc.low)
        if same and len(other) >= 2:
            new_rel = _relation(price, same[-1], low)
            other_rel = _relation(other[-1], other[-2], not low)
            rels = {new_rel, other_rel}
            state = ("HH/HL (bullish)" if rels == {"higher low", "higher high"} else
                     "LH/LL (bearish)" if rels == {"lower low", "lower high"} else "mixed (no direction)")
            other_side = "highs" if low else "lows"
            line += (f" Then {side} {_p(same[-1])} → {_p(price)} {new_rel}, {other_side} {_p(other[-2])} → "
                     f"{_p(other[-1])} {other_rel}: Rule 4 = {state}.")
        out.append(line)
    return tuple(out) or ("No swing is waiting to confirm on the next closes.",)


def candle_read(completed: Sequence[Candle]) -> tuple[str, ...]:
    """Every line of the Candle Read tab for the last completed candle."""
    if len(completed) < 2:
        return ()
    return (*control_lines(completed[-1], completed[-2]), describe(completed[-1].opened_at), "",
            *recent_rows(completed), "", "WHAT TO WATCH NEXT", *watch_next(completed))
