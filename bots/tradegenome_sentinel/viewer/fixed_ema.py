"""Fixed-timeframe EMA fema-0.1 (chart overlay, display only; owner 11 Nov 2026).

An EMA always computed on the timeframe the trader picks (e.g. 15M, length 200, close), whatever timeframe the chart
shows. Computed here over the viewer's full candle history of that timeframe (the chart itself only holds a short
window per day), from closed candles only: a value exists at each candle's close time and never changes afterwards.
The page draws, at every chart candle, the newest value whose close time is at or before that candle's close (and the
replay time), so a lower-timeframe chart shows a staircase and nothing is ever seen early.

EMA as indicators.js ind-0.1: alpha = 2 / (n + 1), the first value is the mean of the first n sources (at the n-th
candle). A timeframe the server does not build (e.g. 30M, 2H) merges the largest native timeframe that divides it into
epoch-aligned buckets, as the page's own derived timeframes; a bucket counts only once its whole span has closed.
The maths is the Mark Library EMA (config/marks.json › ema, marks/indicators.py), the same line the builder, backtests
and paper use (owner 23 Dec 2026). This overlay itself is never a fact, a signal or an input to any Sentinel rule.
"""
from __future__ import annotations

import re
import time

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.marks import indicators

VERSION = "fema-0.1"  # same line; the maths now comes from the Mark Library EMA
NATIVE = {60: Timeframe.M1, 180: Timeframe.M3, 300: Timeframe.M5, 900: Timeframe.M15, 3600: Timeframe.H1,
          14400: Timeframe.H4}
SOURCES = indicators.SOURCES
MIN_LEN, MAX_LEN = indicators.ema_settings()["period_min"], indicators.ema_settings()["period_max"]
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
    return indicators.buckets(rows, step)


def ema(rows: list[tuple], n: int, src: str) -> list[tuple[int, float]]:
    """(close time, EMA value) for every candle from the n-th on: the Mark Library EMA (marks/indicators)."""
    return indicators.ema_points(rows, n, src)


def window(points: list[tuple[int, float]], frm: int, to: int) -> list[tuple[int, float]]:
    """Points closing in [frm, to] plus the last one before `frm` (the value the first chart candle carries)."""
    lo = next((i for i, (ct, _) in enumerate(points) if ct >= frm), len(points))
    return points[max(0, lo - 1):next((i for i in range(lo, len(points)) if points[i][0] > to), len(points))]


class FixedEma:
    """Per-viewer cache of full-history EMAs, keyed by (step, n, src) and the data version they were built from."""

    def __init__(self, size: int = 16) -> None:
        self.size, self.cache = size, {}
        self.used: dict[tuple, float] = {}  # key -> when last asked for (time.monotonic)

    def get(self, rows_for, version, step: int, n: int, src: str) -> list[tuple[int, float]]:
        key = (step, n, src)
        self.used[key] = time.monotonic()
        hit = self.cache.get(key)
        if hit is not None and hit[0] == version:
            return hit[1]
        native = source_step(step)
        rows = rows_for(NATIVE[native])
        pts = ema(rows if native == step else merge(rows, step), n, src)
        if len(self.cache) >= self.size and key not in self.cache:
            self.drop(next(iter(self.cache)))
        self.cache[key] = (version, pts)
        return pts

    def drop(self, key: tuple) -> None:
        self.cache.pop(key, None)
        self.used.pop(key, None)

    def drop_idle(self, before: float) -> None:
        """Forget the lines no page asked for since `before` (time.monotonic): computed again when asked."""
        for key in [k for k in list(self.cache) if self.used.get(k, 0.0) < before]:
            self.drop(key)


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
