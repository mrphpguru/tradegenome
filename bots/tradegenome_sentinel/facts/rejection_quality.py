"""ez-0.2 — the valid rejection candle (32_TRADER_DECISION_VIEW.md §4, owner delegation 2026-10-21). Read-only.

ez-0.1 (facts/entry_zones.py) states every closed candle that trades into a zone and closes outside it on the trade
side. ez-0.2 grades each of those ez-0.1 rejections with what a trader checks before calling it a rejection candle; it
never adds a rejection and never changes ez-0.1. Per zone, walking its own timeframe's closed candles from its
confirmation, all evaluated on closed candles at or before the candle's close:

  R3  left and came back (DEPARTURE): before this return, price stayed fully outside the zone on the trade side for at
      least DEPART_BARS consecutive closed candles and moved at least max(zone height, DEPART_ATR x ATR) away from its
      near edge. Every candle touching the zone before that departure is NO_DEPARTURE (the move that created the zone,
      or chop that never left it).
  R8  first return only (RETURNS = 1): the touch that follows a departure opens a return; a later return is
      LATER_RETURN. Within one return only its first ez-0.1 rejection is graded; any later one is REPEAT.
  R4  depth: the wick reaches at least MIN_DEPTH of the zone's height inside it (and strictly inside) — SHALLOW.
  R6  shape, one of — else SHAPE:
        rejection wick: close in the trade direction (bull close > open), zone-side wick >= body and >= WICK_RANGE of
          the range, close in the trade-side CLOSE_ZONE of the range (bull: close >= low + (1 - CLOSE_ZONE) x range);
        reclaim (engulfing-type): close in the trade direction, opens inside or beyond the zone (bull: open <= top),
          body >= BODY_RANGE of the range, close in the trade-side RECLAIM_CLOSE of the range.
      A doji or balanced candle passes neither.

R1 (the zone is the Stage A entry zone), R2 (after confirmation), R5 (closes outside on the trade side) and R7 (zone
still valid) come from ez-0.1 and the Stage A chain (setups/stage_a_chain.py). ATR = Wilder ATR_N of the zone's own
timeframe on the candles closed by the return candle's close (no ATR yet: height only). Verdict codes: VALID,
NO_DEPARTURE, LATER_RETURN, REPEAT, SHALLOW, SHAPE.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal

VERSION = "ez-0.2"
DEPART_BARS = 2
DEPART_ATR = Decimal("0.5")
RETURNS = 1
MIN_DEPTH = Decimal("0.25")
WICK_RANGE = Decimal("0.4")
CLOSE_ZONE = Decimal("0.4")
BODY_RANGE = Decimal("0.6")
RECLAIM_CLOSE = Decimal("0.25")
ATR_N = 14
VALID = "VALID"
CODES = (VALID, "NO_DEPARTURE", "LATER_RETURN", "REPEAT", "SHALLOW", "SHAPE")
RULE = ("valid rejection (ez-0.2): price left the zone (>= 2 closed candles fully outside, >= max(zone height, "
        "0.5 ATR) away) and came back for the first time; the candle's wick reaches >= 25% into the zone; it closes "
        "outside on the trade side in the trade direction with a rejection wick (wick >= body, >= 40% of range, close "
        "in the trade-side 40%) or a reclaim body (>= 60% of range, close in the trade-side 25%); only the first such "
        "candle of the return")


@dataclass(frozen=True)
class Verdict:
    code: str
    ret: int  # the return number (0 = before any departure)
    depth: Decimal | None  # share of the zone's height the wick reached (None when not graded)
    shape: str | None  # wick | reclaim | None


def atr_series(series) -> list[Decimal | None]:
    """Wilder ATR_N per entry index (None until ATR_N valid candles; an invalid entry restarts it)."""
    out: list[Decimal | None] = []
    atr, n, prev_close, trs = None, 0, None, []
    for e in series.entries:
        if not e.valid:
            atr, n, prev_close, trs = None, 0, None, []
            out.append(None)
            continue
        b = e.bar
        tr = b.high - b.low if prev_close is None else max(b.high - b.low, abs(b.high - prev_close), abs(b.low - prev_close))
        prev_close = b.close
        n += 1
        if atr is None:
            trs.append(tr)
            if n == ATR_N:
                atr = sum(trs) / ATR_N
        else:
            atr = (atr * (ATR_N - 1) + tr) / ATR_N
        out.append(atr)
    return out


def shape(side: str, bar) -> str | None:
    rng = bar.high - bar.low
    if rng <= 0:
        return None
    body = abs(bar.close - bar.open)
    if side == "bull":
        if bar.close <= bar.open:
            return None
        wick = min(bar.open, bar.close) - bar.low
        if wick >= body and wick >= WICK_RANGE * rng and bar.close >= bar.low + (1 - CLOSE_ZONE) * rng:
            return "wick"
        if body >= BODY_RANGE * rng and bar.close >= bar.low + (1 - RECLAIM_CLOSE) * rng:
            return "reclaim"
        return None
    if bar.close >= bar.open:
        return None
    wick = bar.high - max(bar.open, bar.close)
    if wick >= body and wick >= WICK_RANGE * rng and bar.close <= bar.high - (1 - CLOSE_ZONE) * rng:
        return "wick"
    if body >= BODY_RANGE * rng and bar.close <= bar.high - (1 - RECLAIM_CLOSE) * rng:
        return "reclaim"
    return None


def grade(q, series, atrs: list, rejections) -> tuple[Verdict, ...]:
    """Verdicts for zone `q`'s ez-0.1 rejections (oldest first), in the same order. `series`: q's own-timeframe
    session series (the one ez-0.1 walked); `atrs`: atr_series(series)."""
    if not rejections:
        return ()
    want = {x.opened_at for x in rejections}
    last = max(want)
    bull = q.side == "bull"
    height = q.top - q.bottom
    out: dict = {}
    away, outside, excursion, ret, graded = False, 0, Decimal(0), 0, False
    for j in range(series.first_index_from(q.confirmed_at), len(series.entries)):
        e = series.entries[j]
        if e.opened_at > last:
            break
        if not e.valid:
            outside, excursion = 0, Decimal(0)
            continue
        b = e.bar
        touch = b.low <= q.top and b.high >= q.bottom
        if touch:
            if away:
                ret, graded, away = ret + 1, False, False
            outside, excursion = 0, Decimal(0)
            if e.opened_at in want:
                out[e.opened_at] = _verdict(q, b, ret, graded, bull, height)
                if ret >= 1:
                    graded = True
            continue
        beyond = b.low > q.top if bull else b.high < q.bottom
        if not beyond:  # on the far side without touching: the zone was crossed; no departure counts
            outside, excursion = 0, Decimal(0)
            continue
        outside += 1
        excursion = max(excursion, (b.high - q.top) if bull else (q.bottom - b.low))
        atr = atrs[j]
        need = max(height, DEPART_ATR * atr) if atr is not None else height
        if outside >= DEPART_BARS and excursion >= need:
            away = True
    return tuple(out.get(x.opened_at, Verdict("NO_DEPARTURE", 0, None, None)) for x in rejections)


def _verdict(q, b, ret: int, graded: bool, bull: bool, height: Decimal) -> Verdict:
    if ret == 0:
        return Verdict("NO_DEPARTURE", 0, None, None)
    if ret > RETURNS:
        return Verdict("LATER_RETURN", ret, None, None)
    if graded:
        return Verdict("REPEAT", ret, None, None)
    pen = (q.top - b.low) if bull else (b.high - q.bottom)
    depth = min(pen, height) / height if height > 0 else Decimal(0)
    if pen <= 0 or depth < MIN_DEPTH:
        return Verdict("SHALLOW", ret, depth, None)
    s = shape(q.side, b)
    if s is None:
        return Verdict("SHAPE", ret, depth, None)
    return Verdict(VALID, ret, depth, s)
