"""Fixed-timeframe EMA fema-0.1 (chart overlay, display only; owner 11 Nov 2026).

An EMA always computed on the timeframe the trader picks (e.g. 15M, length 200, close), whatever timeframe the chart
shows. Computed here over the viewer's full candle history of that timeframe (the chart itself only holds a short
window per day), from closed candles only: a value exists at each candle's close time and never changes afterwards.
The page draws, at every chart candle, the newest value whose close time is at or before that candle's close (and the
replay time), so a lower-timeframe chart shows a staircase and nothing is ever seen early.

EMA as indicators.js ind-0.1: alpha = 2 / (n + 1), the first value is the mean of the first n sources (at the n-th
candle). A timeframe the server does not build (e.g. 30M, 2H) merges the largest native timeframe that divides it into
epoch-aligned buckets, as the page's own derived timeframes; a bucket counts only once its whole span has closed.
Never a fact, a signal or an input to any Sentinel rule.
"""
from __future__ import annotations

import re

from bots.tradegenome_sentinel.data.bars import Timeframe

VERSION = "fema-0.1"
NATIVE = {60: Timeframe.M1, 180: Timeframe.M3, 300: Timeframe.M5, 900: Timeframe.M15, 3600: Timeframe.H1,
          14400: Timeframe.H4}
SOURCES = {"close": lambda o, h, l, c: c, "open": lambda o, h, l, c: o, "high": lambda o, h, l, c: h,
           "low": lambda o, h, l, c: l, "hl2": lambda o, h, l, c: (h + l) / 2, "hlc3": lambda o, h, l, c: (h + l + c) / 3,
           "ohlc4": lambda o, h, l, c: (o + h + l + c) / 4}
MIN_LEN, MAX_LEN = 2, 1000
MAX_STEP = 86400


def tf_seconds(label: str) -> int:
    m = re.fullmatch(r"(\d+)([MHD])", label or "")
    if not m:
        return 0
    s = int(m.group(1)) * {"M": 60, "H": 3600, "D": 86400}[m.group(2)]
    return s if 60 <= s <= MAX_STEP and s % 60 == 0 else 0


def source_step(step: int) -> int:
    """The largest native timeframe (seconds) that divides `step`."""
    return max(n for n in NATIVE if step % n == 0)


def merge(rows: list[tuple], step: int) -> list[tuple]:
    """Native rows (t, ct, o, h, l, c), oldest first, into epoch-aligned `step` buckets. A bucket is kept only when the
    source has a candle closing at or after its end (the bucket's whole span is over)."""
    if not rows:
        return []
    last_ct = rows[-1][1]
    out, cur = [], None
    for t, _ct, o, h, l, c in rows:
        k = t - t % step
        if cur is None or cur[0] != k:
            if cur is not None:
                out.append(tuple(cur))
            cur = [k, k + step, o, h, l, c]
        else:
            cur[3], cur[4], cur[5] = max(cur[3], h), min(cur[4], l), c
    if cur is not None:
        out.append(tuple(cur))
    return [r for r in out if r[1] <= last_ct]


def ema(rows: list[tuple], n: int, src: str) -> list[tuple[int, float]]:
    """(close time, EMA value) for every candle from the n-th on."""
    f = SOURCES[src]
    vals = [f(o, h, l, c) for _t, _ct, o, h, l, c in rows]
    if len(vals) < n:
        return []
    a, v = 2 / (n + 1), sum(vals[:n]) / n
    out = [(rows[n - 1][1], v)]
    for i in range(n, len(vals)):
        v = a * vals[i] + (1 - a) * v
        out.append((rows[i][1], v))
    return out


def window(points: list[tuple[int, float]], frm: int, to: int) -> list[tuple[int, float]]:
    """Points closing in [frm, to] plus the last one before `frm` (the value the first chart candle carries)."""
    lo = next((i for i, (ct, _) in enumerate(points) if ct >= frm), len(points))
    return points[max(0, lo - 1):next((i for i in range(lo, len(points)) if points[i][0] > to), len(points))]


class FixedEma:
    """Per-viewer cache of full-history EMAs, keyed by (step, n, src) and the data version they were built from."""

    def __init__(self, size: int = 16) -> None:
        self.size, self.cache = size, {}

    def get(self, rows_for, version, step: int, n: int, src: str) -> list[tuple[int, float]]:
        key = (step, n, src)
        hit = self.cache.get(key)
        if hit is not None and hit[0] == version:
            return hit[1]
        native = source_step(step)
        rows = rows_for(NATIVE[native])
        pts = ema(rows if native == step else merge(rows, step), n, src)
        if len(self.cache) >= self.size and key not in self.cache:
            self.cache.pop(next(iter(self.cache)))
        self.cache[key] = (version, pts)
        return pts


def parse(q: dict) -> tuple[int, int, str, int, int] | str:
    """(step, n, src, from, to) from the query, else an error message."""
    g = lambda k, d="": (q.get(k) or [d])[0]  # noqa: E731
    step = tf_seconds(g("tf"))
    if not step:
        return "tf must be like 15M, 1H or 4H (1M to 1D)"
    try:
        n, frm, to = int(g("n")), int(g("from")), int(g("to"))
    except ValueError:
        return "n, from and to must be integers"
    if not MIN_LEN <= n <= MAX_LEN:
        return f"n must be {MIN_LEN} to {MAX_LEN}"
    src = g("src", "close")
    if src not in SOURCES:
        return f"src must be one of {', '.join(SOURCES)}"
    if to < frm or to - frm > 400 * 86400:
        return "from..to must be a span of at most 400 days"
    return step, n, src, frm, to
