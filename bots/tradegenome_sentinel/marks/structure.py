"""Structure marks (Mark Library, SB-4 §7d): lines from price itself. round-1: round numbers."""
from __future__ import annotations

import math


def round_around(step: float, price: float) -> tuple[float, float]:
    """(round number at or above price, round number at or below price) on the grid of `step`. Exact multiples count
    on both sides. Rounded to the step's decimals so 0.1 grids stay clean."""
    dec = max(0, -int(math.floor(math.log10(step)))) + 2 if step < 1 else 2
    hi = round(math.ceil(round(price / step, 9)) * step, dec)
    lo = round(math.floor(round(price / step, 9)) * step, dec)
    return hi, lo


# ---- swings and trend lines (owner 24 Dec 2026: "trend line must be used everywhere in the project") ----------------
# rows = closed candles (t, open, high, low, close), oldest first. Everything is known only from closed candles: a swing
# counts once the n candles after it have closed, a line keeps the two points it was drawn with, and the answers for
# rows[:k] are the first answers for rows (tests/test_sentinel_trend_lines.py).

RESISTANCE, SUPPORT = 1, -1  # a line over swing highs / under swing lows; also the side a break of it trades


def swing_points(highs: list[float], lows: list[float], n: int = 2, equal: bool = False, last: bool = False) -> tuple[list[int], list[int]]:
    """Swing highs and lows: a candle higher (lower) than the n candles on each side; known n candles later. A tie is no
    swing, or with equal=True the first of the equal candles is one (trend lines: a candle opens where the last one
    closed, so two candle bodies often end on the same price), or with last=True the last of them (state/swings.py, the
    swings under the charts' structure labels)."""
    size = len(highs)

    def points(v: list[float], sg: int) -> list[int]:
        return [i for i in range(n, size - n) if all(
            ((v[i] - v[i - k]) * sg > 0 or (last and v[i] == v[i - k])) and ((v[i] - v[i + k]) * sg > 0 or (equal and v[i] == v[i + k]))
            for k in range(1, n + 1))]

    return points(highs, 1), points(lows, -1)


def line_at(line: dict, i: int) -> float:
    """The line's price on candle i (index in the rows it was drawn from; closed hours take no width, as on the chart)."""
    return line["v1"] + line["slope"] * (i - line["p1"])


def _draw(side: int, piv: list[int], v: list[float], closes: list[float], now: int, unit: float, slope: str,
          max_age: int) -> dict | None:
    """The line through the newest swing piv[-1] and the earlier swing that gives the most touches, then the longest
    line; no candle from the first point to `now` closes beyond it."""
    p2, best = piv[-1], None
    for p1 in reversed(piv[:-1]):
        if p2 - p1 > max_age:
            break
        if p2 - p1 < 3:
            continue
        if abs(v[p1] - v[p2]) <= unit:  # flat: the outer of the two prices
            if slope == "sloping":
                continue
            line = {"v1": max(v[p1], v[p2]) if side == RESISTANCE else min(v[p1], v[p2]), "slope": 0.0}
        elif slope != "flat" and (v[p1] - v[p2]) * side > 0:  # falling over highs, rising under lows
            line = {"v1": v[p1], "slope": (v[p2] - v[p1]) / (p2 - p1)}
        else:
            continue
        line |= {"side": side, "p1": p1, "p2": p2}
        if any((closes[x] - line_at(line, x)) * side > 0 for x in range(p1 + 1, now + 1)):
            continue
        on = [p for p in piv if p in (p1, p2) or (p1 < p < p2 and abs(v[p] - line_at(line, p)) <= unit)]
        if best is None or len(on) >= len(best["touches"]):
            best = line | {"touches": on}
    return best


def _held(w: dict, i: int, reach: float, near: float, with_trade: bool) -> bool:
    """Price had left the line or level, touched it on this candle or the one before, and this candle closes the trade's
    way. w = {left, touched}, kept from candle to candle; reach = how far the candle's near end is off it."""
    if w["left"] and reach <= near:
        w["touched"] = i
    if w["touched"] is not None and i - w["touched"] <= 1 and with_trade:
        return True
    w["left"] = w["left"] or reach > near
    return False


def trend_lines(rows: list[tuple], join: str = "wick", swing: int = 5, touches: int = 2, slope: str = "both",
                confirm: int = 1, near_atr: float = 0.25, max_age: int = 192, retest_bars: int = 48) -> dict:
    """{'lines': [...], 'events': [...], 'direction': [one per candle]}.

    One line a side at a time: the newest swing joins the current line when it touches it, else starts a new line if one
    can be drawn. A line: side, p1, p2 (candles), v1, slope (price a candle), touches (candles), known (the candle whose
    close made it usable; it acts from the next one), end, ended ('broken' | 'replaced' | 'old' | None = still on).
    Events, each at the close of candle i, with the side to trade and the index of its line:
      break   the first (confirm = 1) or second candle in a row (2) to close beyond a line of at least `touches` touches;
      retest  within retest_bars of that break price has left the line, comes back to it, and that candle or the next
              closes the trade's way on the broken side; a close back through the line first ends the wait;
      bounce  the same on a line that still holds: price left it, came back, and closed away from it.
    direction: 1 = above a rising or flat line under the lows, −1 = below a falling or flat line over the highs, 0 = no
    line or both. Each event also has `since` (the candle of the line's last touch, the break, or the touch) and `swing`, the far end of the move for a stop: the lowest low (sell: highest high)
    since the line's last touch (break), since the break (retest), or of the touch (bounce). `near_atr` = how close counts as touching, in ATR(14) when the line was drawn; join = 'wick' | 'body'. Swing size 5 is the owner's pick (24 Dec 2026, sheet B)."""
    from bots.tradegenome_sentinel.marks import indicators
    op, hi, lo, cl = ([float(r[k]) for r in rows] for k in (1, 2, 3, 4))
    if join == "body":
        top, bot = [max(a, b) for a, b in zip(op, cl)], [min(a, b) for a, b in zip(op, cl)]
    else:
        top, bot = hi, lo
    atr = indicators.atr(hi, lo, cl, 14)
    sh, sl = swing_points(top, bot, swing, equal=True)
    found = {RESISTANCE: set(sh), SUPPORT: set(sl)}
    values = {RESISTANCE: top, SUPPORT: bot}
    piv: dict[int, list[int]] = {RESISTANCE: [], SUPPORT: []}
    cur: dict[int, dict | None] = {RESISTANCE: None, SUPPORT: None}
    waits: list[dict] = []
    lines: list[dict] = []
    events: list[dict] = []
    direction: list[int] = []

    def end(ln: dict, i: int, why: str) -> None:
        ln["end"], ln["ended"] = i, why
        cur[ln["side"]] = None

    def event(kind: str, side: int, i: int, ln: dict, since: int) -> None:
        events.append({"kind": kind, "side": side, "i": i, "line": ln["id"], "price": line_at(ln, i),
                       "touches": len(ln["touches"]), "since": since,
                       "swing": min(lo[since:i + 1]) if side == 1 else max(hi[since:i + 1])})

    def held(w: dict, i: int, reach: float, near: float, side: int) -> bool:
        return _held(w, i, reach, near, (cl[i] - op[i]) * side > 0)

    for i in range(len(rows)):
        for w in list(waits):
            ln, side = w["line"], w["line"]["side"]
            y = line_at(ln, i)
            reach = lo[i] - y if side == RESISTANCE else y - hi[i]  # > 0: the candle's near end is off the line
            if (cl[i] - y) * side <= 0 or i - w["i"] > retest_bars:
                waits.remove(w)
            elif held(w, i, reach, ln["near"], side):
                event("retest", side, i, ln, w["i"])
                waits.remove(w)
        for side in (RESISTANCE, SUPPORT):
            ln = cur[side]
            if ln is not None:
                y, enough = line_at(ln, i), len(ln["touches"]) >= touches
                if i - ln["touches"][-1] > max_age:
                    end(ln, i, "old")
                elif (cl[i] - y) * side > 0:
                    ln["beyond"] += 1
                    if ln["beyond"] >= confirm:
                        end(ln, i, "broken")
                        if enough:
                            event("break", side, i, ln, ln["touches"][-1])
                            waits.append({"line": ln, "i": i, "left": False, "touched": None})
                else:
                    ln["beyond"] = 0
                    reach = y - hi[i] if side == RESISTANCE else lo[i] - y
                    if held(ln, i, reach, ln["near"], -side):
                        if enough:
                            event("bounce", -side, i, ln, ln["touched"])
                        ln["left"], ln["touched"] = False, None
            p = i - swing
            if p not in found[side]:
                continue
            piv[side].append(p)
            v, ln = values[side], cur[side]
            if ln is not None and abs(v[p] - line_at(ln, p)) <= ln["near"]:
                ln["touches"].append(p)
            elif atr[i] is not None and (ln is None or ln["beyond"] == 0):
                near = near_atr * atr[i]
                new = _draw(side, piv[side], v, cl, i, near, slope, max_age)
                if new is not None:
                    if ln is not None:
                        end(ln, i, "replaced")
                    y = line_at(new, i)
                    new |= {"id": len(lines), "near": near, "known": i, "end": None, "ended": None, "beyond": 0, "touched": None,
                            "left": (y - hi[i] if side == RESISTANCE else lo[i] - y) > near}
                    lines.append(new)
                    cur[side] = new
        up = cur[SUPPORT] is not None and len(cur[SUPPORT]["touches"]) >= touches
        dn = cur[RESISTANCE] is not None and len(cur[RESISTANCE]["touches"]) >= touches
        direction.append(int(up) - int(dn))
    return {"lines": lines, "events": events, "direction": direction}


# ---- levels (owner 24 Dec 2026, to-do 11: the next price action piece after the trend line) --------------------------

def level_events(rows: list[tuple], levels: list[dict], confirm: int = 1, near_atr: float = 0.25, retest_bars: int = 48,
                 atr: list | None = None) -> list[dict]:
    """What price does at fixed levels, oldest first. rows = closed candles (t, open, high, low, close); levels =
    [{price, side: RESISTANCE (a high) | SUPPORT (a low), from: the first candle (index) that may use it}]; a single price
    (an open, a round number) is given once for each side. Events, each at the close of candle i, with the side to trade:
      break   price was on the inside of the level and the first (confirm = 1) or second candle in a row (2) closes past it;
      retest  within retest_bars of a break price has left the level, comes back to it, and that candle or the next closes
              the trade's way on the broken side; a close back through the level first ends the wait;
      sweep   a false break: the candle goes past the level and closes back inside (with confirm = 2 also the candle after a
              single close past it);
      bounce  price left the level, came back to it (near_atr × ATR(14), measured once when the level starts), did not go
              past it, and that candle or the next closes away.
    The first candle of a level is on the inside when it opens there, or when the level says so (`inside`: a session's high or low
    as the session ends, which its last price made or stayed within). A level price is already past when it starts gives nothing
    until a candle closes back inside. `since` = the candle of
    the touch or the break, `swing` = the far end of the move since then, for a stop. Known only from closed candles: the
    events of rows[:k] are the first events of rows. atr: the library ATR(14) at each row when rows is only a part of the
    history (a level waits while it is None); worked out from rows when left out."""
    from bots.tradegenome_sentinel.marks import indicators
    op, hi, lo, cl = ([float(r[k]) for r in rows] for k in (1, 2, 3, 4))
    atr = indicators.atr(hi, lo, cl, 14) if atr is None else atr
    events: list[dict] = []
    for n, lv in enumerate(levels):
        side, y, near = lv["side"], float(lv["price"]), None
        inside, beyond, first = False, 0, None  # first = the candle that began the closes past it
        touch: dict = {"left": False, "touched": None}
        wait: dict | None = None

        def event(kind: str, trade: int, i: int, since: int, n=n, y=y) -> None:
            events.append({"kind": kind, "side": trade, "i": i, "level": n, "price": y, "since": since,
                           "swing": min(lo[since:i + 1]) if trade == 1 else max(hi[since:i + 1])})

        for i in range(max(0, int(lv.get("from", 0))), len(rows)):
            if near is None:
                if atr[i] is None:
                    continue
                near = near_atr * atr[i]
                inside = bool(lv.get("inside")) or (op[i] - y) * side < 0
            past = (cl[i] - y) * side
            if wait is not None:
                if past <= 0 or i - wait["i"] > retest_bars:
                    wait = None
                elif _held(wait, i, lo[i] - y if side == RESISTANCE else y - hi[i], near, (cl[i] - op[i]) * side > 0):
                    event("retest", side, i, wait["i"])
                    wait = None
            if past > 0:
                touch = {"left": False, "touched": None}
                if inside:
                    first = i if beyond == 0 else first
                    beyond += 1
                    if beyond >= confirm:
                        event("break", side, i, first)
                        inside, beyond, wait = False, 0, {"i": i, "left": False, "touched": None}
                continue
            reach = y - hi[i] if side == RESISTANCE else lo[i] - y
            if inside and past < 0:
                if reach < 0:
                    event("sweep", -side, i, i)
                    touch = {"left": False, "touched": None}
                elif _held(touch, i, reach, near, (op[i] - cl[i]) * side > 0):
                    event("bounce", -side, i, touch["touched"])
                    touch = {"left": False, "touched": None}
            inside, beyond = inside or past < 0, 0
    events.sort(key=lambda e: (e["i"], e["level"]))
    return events


# ---- market structure (to-do PA, after levels) ------------------------------------------------------------------------

def structure_events(rows: list[tuple], swing: int = 5, near_atr: float = 0.25, retest_bars: int = 48,
                     atr: list | None = None) -> dict:
    """{'events': [...], 'direction': [one per candle], 'swings': {1: highs, -1: lows}}: market structure on closed candles (t, open, high, low, close).
    The rules are the ones behind the charts' BOS / CHoCH / MSS labels (state/structure.py and label_break, read, not
    copied); with swing = 2 the breaks are the same candles. A break = a close past the newest confirmed swing high or low,
    which is then used up. Events, each at the close of candle i, with the side to trade:
      turn       the first close against the trend (CHoCH): below the last swing low of an up trend, to sell;
      continue   a close with the trend (BOS), the second break after a turn (MSS), or a turn that failed;
      ..._back   within retest_bars of one of those price has left the broken swing, comes back to it (near_atr x ATR(14)), and
                 that candle or the next closes the trade's way; a close back through it first ends the wait.
    direction: 1 = up trend, -1 = down trend, 0 = not known yet, or a turn that no second break has confirmed.
    `ref` = the candle of the broken swing, `price` its price, `swing` = the far end of the move since then, for a stop.
    `after` = what came before it: 'trend', 'turn' (the second break that confirms one) or 'failed_turn';
    `prev` = the break before this one {i, side, price, prev}, or None. One break against a trend is only a turn; a second one the
    same way confirms the new trend. A break back the old way first = 'failed_turn': the old trend goes on, last set by prev.prev."""
    from bots.tradegenome_sentinel.marks import indicators
    from bots.tradegenome_sentinel.state import structure as st
    from bots.tradegenome_sentinel.state.structure_events import BOS, CHOCH, CONFIRMED_TRANSITION, FAILED_CHOCH, INITIAL, label_break
    op, hi, lo, cl = ([float(r[k]) for r in rows] for k in (1, 2, 3, 4))
    atr = indicators.atr(hi, lo, cl, 14) if atr is None else atr
    sh, sl = swing_points(hi, lo, swing, last=True)
    found = {1: set(sh), -1: set(sl)}
    values, ref = {1: hi, -1: lo}, {1: None, -1: None}
    states, events, direction, waits, prev = st.ALL, [], [], [], None

    def event(kind: str, side: int, i: int, p: int, since: int, after: str, prev: dict | None) -> None:
        events.append({"kind": kind, "after": after, "side": side, "i": i, "ref": p, "price": values[side][p], "since": since, "prev": prev,
                       "swing": min(lo[since:i + 1]) if side == 1 else max(hi[since:i + 1])})

    for i in range(len(rows)):
        for w in list(waits):
            side, y = w["side"], values[w["side"]][w["ref"]]
            if (cl[i] - y) * side <= 0 or i - w["i"] > retest_bars:
                waits.remove(w)
            elif _held(w, i, lo[i] - y if side == 1 else y - hi[i], w["near"], (cl[i] - op[i]) * side > 0):
                event(w["kind"] + "_back", side, i, w["ref"], w["i"], w["after"], w["prev"])
                waits.remove(w)
        broken = [side for side in (1, -1) if ref[side] is not None and (cl[i] - values[side][ref[side]]) * side > 0]
        if len(broken) == 2:  # past both: the trend is not known any more
            states, ref, prev = st.ALL, {1: None, -1: None}, None
        elif broken:
            side, p = broken[0], ref[broken[0]]
            label, qualifier = label_break(states, st.UP if side == 1 else st.DOWN)
            states, ref[side] = frozenset((st.UP_BREAK if side == 1 else st.DOWN_BREAK)[x] for x in states), None
            if not (label == BOS and qualifier == INITIAL):
                kind = "turn" if label == CHOCH else "continue"
                after = {CONFIRMED_TRANSITION: "turn", FAILED_CHOCH: "failed_turn"}.get(qualifier, "trend")
                event(kind, side, i, p, p, after, prev)
                waits = [w for w in waits if w["side"] == side]
                if atr[i] is not None:
                    waits.append({"kind": kind, "after": after, "prev": prev, "side": side, "i": i, "ref": p, "near": near_atr * atr[i], "left": False, "touched": None})
            prev = {"i": i, "side": side, "price": values[side][p], "prev": prev and {**prev, "prev": None}}
        for side in (1, -1):
            if i - swing in found[side]:
                ref[side] = i - swing
        direction.append(1 if states == {st.BULLISH} else -1 if states == {st.BEARISH} else 0)
    return {"events": events, "direction": direction, "swings": {1: sh, -1: sl}}


def range_size(high: float, low: float, atr: float | None) -> float | None:
    """range-size-1 (owner 28 Dec 2026): a range's height in ATRs (high - low) / ATR; None without an ATR."""
    return None if not atr else (float(high) - float(low)) / float(atr)
