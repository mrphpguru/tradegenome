"""Mark Library: candle shapes on closed candles, one calculator for every rule, check and story.

`shape` is the definition the rule engine has used since 16 Dec 2026, moved here unchanged (saved rules read it), so a
change here changes saved rules: raise the engine version and run strategies/engine_diff.py first. `candle_events` finds
the four shapes of the Candle start and the "Last candle" check over a list of candles."""
from __future__ import annotations

SHAPES = ("doji", "hammer", "strong", "close_with_direction", "engulfing", "pin", "inside", "bald")
BALD = 0.05  # a bald candle's wick past its close: at most this part of the candle (a 40-point NIFTY candle: 2 points)
EVENTS = {"engulfing": "engulfing", "rejection": "hammer", "strong": "strong", "bald": "bald"}  # event name -> its shape; plus "inside_break"


def shape(kind: str, c, prev, side: int) -> bool:
    """True when candle c (open, high, low, close) has this shape for a buy (side 1) or a sell (-1); prev = the candle before."""
    o, h, lo, cl = c
    body = abs(cl - o)
    if kind == "doji":  # any colour, a small body that is not zero (16 Dec 2026, TLM video)
        return 0 < body <= 0.3 * (h - lo)
    if kind == "hammer":  # a pin bar of any colour: the long tail points against the trade
        return body > 0 and _tail(c, side) >= 2 * body
    if (cl - o) * side <= 0:
        return False
    if kind == "strong":
        return prev is not None and body >= 0.6 * (h - lo) and body >= 1.5 * abs(prev[3] - prev[0])
    if kind == "close_with_direction":
        return True
    if kind == "bald":  # owner's video 2 (30 Dec 2026): closes at its high for a buy, at its low for a sell, no wick past it
        return h > lo and (h - cl if side == 1 else cl - lo) <= BALD * (h - lo)
    if kind == "engulfing":
        return prev is not None and (prev[3] - prev[0]) * side < 0 and max(o, cl) >= max(prev[0], prev[3]) and \
            min(o, cl) <= min(prev[0], prev[3])
    if kind == "pin":
        return body > 0 and _tail(c, side) >= 2 * body
    if kind == "inside":
        return prev is not None and h <= prev[1] and lo >= prev[2]
    raise ValueError(f"candle shape {kind!r}")


def _tail(c, side: int):
    o, h, lo, cl = c
    return min(o, cl) - lo if side == 1 else h - max(o, cl)


def candle_events(rows: list[tuple], kind: str, min_atr: float = 0, atr: list | None = None) -> list[dict]:
    """[{i, side, first, high, low}] for closed candles (t, open, high, low, close), each known at the close of candle i.
    engulfing, rejection, strong: the shape for that side; first = the candle the shape starts with. inside_break: every candle
    after a big one stays inside its high and low, then one closes past it; a wick out that closes back ends the wait. A
    rejection points one way: its long tail is longer than its other tail. high and low = the shape's ends, for a stop.
    min_atr: only shapes at least this many ATR(14) tall, atr = the library ATR at each row."""
    if kind != "inside_break" and kind not in EVENTS:
        raise ValueError(f"candle event {kind!r}")
    c = [tuple(map(float, r[1:5])) for r in rows]
    out, big = [], 0

    def add(i: int, side: int, first: int) -> None:
        hi, lo = max(x[1] for x in c[first:i + 1]), min(x[2] for x in c[first:i + 1])
        if not min_atr or (atr[i] is not None and hi - lo >= min_atr * atr[i]):
            out.append({"i": i, "side": side, "first": first, "high": hi, "low": lo})

    for i in range(1, len(c)):
        if kind != "inside_break":
            for side in (1, -1):
                if shape(EVENTS[kind], c[i], c[i - 1], side) and (kind != "rejection" or _tail(c[i], side) > _tail(c[i], -side)):
                    add(i, side, i - 1 if kind == "engulfing" else i)
            continue
        if c[i][1] <= c[big][1] and c[i][2] >= c[big][2]:
            continue
        if i - big > 1 and not c[big][2] <= c[i][3] <= c[big][1]:
            add(i, 1 if c[i][3] > c[big][1] else -1, big)
        big = i
    return out


def at_price(event: dict, close: float, prices: list[tuple[int, float]], near: float) -> int | None:
    """Which of prices [(side: 1 a high above the market, -1 a low under it; price)] the shape turned at, or None: a buy's low
    came within `near` of a low or went under it and the candle closed above it; a sell the same at a high. The price nearest
    the shape's end wins."""
    sg = event["side"]
    end = event["low"] if sg == 1 else event["high"]
    fits = [k for k, (side, y) in enumerate(prices) if side == -sg and (end - y) * sg <= near and (close - y) * sg > 0]
    return min(fits, key=lambda k: abs(prices[k][1] - end)) if fits else None


def last_swing(points: list[int], event: dict, n: int) -> int | None:
    """The newest swing (candle numbers from structure.swing_points, n candles a side) known at the shape's close and older
    than the shape itself."""
    import bisect
    k = bisect.bisect_right(points, min(event["i"] - n, event["first"] - 1)) - 1
    return points[k] if k >= 0 else None
