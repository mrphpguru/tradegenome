"""Indicator marks of the Mark Library (THUMB RULE SC-1 R18, config/marks.json family 'indicator'): lines computed from
candle closes. One calculator each, used by every engine, the builder, backtests, paper and the charts; never a copy.
"""
from __future__ import annotations

import math


def rsi(closes: list[float], n: int = 14) -> list[float | None]:
    """Wilder RSI (alpha 1/n, seeded by the first change), as pandas ewm(adjust=False): one value per close, None for
    the first. 100 when there has been no fall."""
    out: list[float | None] = [None]
    up = dn = None
    for i in range(1, len(closes)):
        d = closes[i] - closes[i - 1]
        u, w = max(d, 0.0), max(-d, 0.0)
        up = u if up is None else up + (u - up) / n
        dn = w if dn is None else dn + (w - dn) / n
        out.append(100.0 if dn == 0 else 100 - 100 / (1 + up / dn))
    return out


# ---- the rest of the library indicators (owner 24 Dec 2026: "add most imp indicator to our library to use everywhere") --
# Each gives one value (or tuple) per candle, None until it can be computed; readers apply warm('<mark>', n) on top.
# Laravel App\Domain\StrategyCompiler\Blocks\MarkMath is the same maths (tests/test_sentinel_mark_math.py keeps them equal).


def sma(values: list[float], n: int) -> list[float | None]:
    out: list[float | None] = [None] * len(values)
    run = 0.0
    for i, v in enumerate(values):
        run += v
        if i >= n:
            run -= values[i - n]
        if i >= n - 1:
            out[i] = run / n
    return out


def _rma(values: list[float | None], n: int) -> list[float | None]:
    """Wilder's moving average (alpha 1/n) seeded by the simple mean of the first n values (as every chart's RMA)."""
    out: list[float | None] = [None] * len(values)
    idx = [i for i, v in enumerate(values) if v is not None]
    if len(idx) < n:
        return out
    first = idx[0]
    v = sum(values[first:first + n]) / n  # type: ignore[arg-type]
    out[first + n - 1] = v
    for i in range(first + n, len(values)):
        v = v + (values[i] - v) / n  # type: ignore[operator]
        out[i] = v
    return out


def true_range(highs: list[float], lows: list[float], closes: list[float]) -> list[float]:
    """High − low for the first candle, then the largest of high − low and the gaps to the previous close."""
    return [highs[0] - lows[0]] + [max(highs[i] - lows[i], abs(highs[i] - closes[i - 1]), abs(lows[i] - closes[i - 1]))
                                   for i in range(1, len(closes))] if closes else []


def atr(highs: list[float], lows: list[float], closes: list[float], n: int = 14) -> list[float | None]:
    """Wilder ATR (owner 24 Dec 2026: the one ATR): RMA of the true range."""
    return _rma(true_range(highs, lows, closes), n)


def vwap(highs: list[float], lows: list[float], closes: list[float], volumes: list[float], sessions: list) -> list[float | None]:
    """Session VWAP of the typical price (h + l + c) / 3, restarting when the session key changes (the caller's session
    from config/sessions.json); the typical price itself while the session has no volume yet."""
    out: list[float | None] = []
    pv = vol = 0.0
    cur = object()
    for h, l, c, v, k in zip(highs, lows, closes, volumes, sessions):
        if k != cur:
            pv = vol = 0.0
            cur = k
        tp = (h + l + c) / 3
        pv += tp * v
        vol += v
        out.append(pv / vol if vol > 0 else tp)
    return out


def macd(closes: list[float], fast: int = 12, slow: int = 26, signal: int = 9) -> list[tuple | None]:
    """(MACD line = EMA fast − EMA slow, signal = EMA of the line, histogram = line − signal); the library EMA."""
    f, s_ = ema(closes, fast), ema(closes, slow)
    line = [a - b if a is not None and b is not None else None for a, b in zip(f, s_)]
    start = next((i for i, v in enumerate(line) if v is not None), len(line))
    sig = [None] * start + ema([v for v in line[start:]], signal)  # type: ignore[list-item]
    return [(m, g, m - g) if m is not None and g is not None else None for m, g in zip(line, sig)]


def bollinger(closes: list[float], n: int = 20, k: float = 2.0) -> list[tuple | None]:
    """(lower, middle = SMA n, upper) with k population standard deviations, as every chart."""
    mid = sma(closes, n)
    out: list[tuple | None] = []
    for i, m in enumerate(mid):
        if m is None:
            out.append(None)
            continue
        w = closes[i - n + 1:i + 1]
        sd = math.sqrt(sum((x - m) ** 2 for x in w) / n)
        out.append((m - k * sd, m, m + k * sd))
    return out


def supertrend(highs: list[float], lows: list[float], closes: list[float], n: int = 10, mult: float = 3.0) -> list[tuple | None]:
    """(line, direction +1 up / −1 down) on the Wilder ATR around (h + l) / 2, the common chart definition: each band
    only tightens while the previous close stays on its side; the trend flips when a close crosses the previous band."""
    a = atr(highs, lows, closes, n)
    out: list[tuple | None] = []
    up1 = dn1 = None
    d = 1
    for i in range(len(closes)):
        if a[i] is None:
            out.append(None)
            continue
        mid = (highs[i] + lows[i]) / 2
        up, dn = mid - mult * a[i], mid + mult * a[i]  # type: ignore[operator]
        if up1 is not None:
            up = max(up, up1) if closes[i - 1] > up1 else up
            dn = min(dn, dn1) if closes[i - 1] < dn1 else dn
            d = 1 if d == -1 and closes[i] > dn1 else (-1 if d == 1 and closes[i] < up1 else d)
        out.append((up if d == 1 else dn, d))
        up1, dn1 = up, dn
    return out


def adx(highs: list[float], lows: list[float], closes: list[float], n: int = 14) -> list[tuple | None]:
    """(+DI, −DI, ADX), Wilder: directional moves and true range smoothed by RMA, ADX = RMA of DX."""
    m = len(closes)
    if m < 2:
        return [None] * m
    pdm = [None] + [max(highs[i] - highs[i - 1], 0.0) if highs[i] - highs[i - 1] > lows[i - 1] - lows[i] else 0.0 for i in range(1, m)]
    ndm = [None] + [max(lows[i - 1] - lows[i], 0.0) if lows[i - 1] - lows[i] > highs[i] - highs[i - 1] else 0.0 for i in range(1, m)]
    tr = [None] + true_range(highs, lows, closes)[1:]
    sp, sn, st = _rma(pdm, n), _rma(ndm, n), _rma(tr, n)
    pdi = [100 * p / t if p is not None and t else None for p, t in zip(sp, st)]
    ndi = [100 * q / t if q is not None and t else None for q, t in zip(sn, st)]
    dx = [100 * abs(p - q) / (p + q) if p is not None and q is not None and (p + q) else (0.0 if p is not None and q is not None else None)
          for p, q in zip(pdi, ndi)]
    ax = _rma(dx, n)
    return [(p, q, x) if x is not None else None for p, q, x in zip(pdi, ndi, ax)]


def warmed(values: list, mark: str, n: int) -> list:
    """Any library series with None until warm(mark, n) candles have been seen."""
    w = warm(mark, n)
    return [None if i < w - 1 else v for i, v in enumerate(values)]


# ---- EMA (config/marks.json › ema, owner 23 Dec 2026: one EMA for all and everywhere) ---------------------------------

SOURCES = {"close": lambda o, h, l, c: c, "open": lambda o, h, l, c: o, "high": lambda o, h, l, c: h,
           "low": lambda o, h, l, c: l, "hl2": lambda o, h, l, c: (h + l) / 2, "hlc3": lambda o, h, l, c: (h + l + c) / 3,
           "ohlc4": lambda o, h, l, c: (o + h + l + c) / 4}


def ema_settings() -> dict:
    from bots.tradegenome_sentinel import marks
    return marks.entry("ema")["settings"]


def settings(mark: str) -> dict:
    """A library indicator's settings (config/marks.json); a mark with feed 'ema' reads the EMA's candle settings (hours,
    trading minutes, lookback limits) for anything it does not set itself."""
    from bots.tradegenome_sentinel import marks
    own = marks.entry(mark)["settings"]
    return {**ema_settings(), **own} if own.get("feed") == "ema" else own


def warm(mark: str, n: int) -> int:
    """Candles of history before a value of this mark (period n) is used: warmup_periods × n."""
    return int(settings(mark)["warmup_periods"]) * int(n)


def rsi_warmed(closes: list[float], n: int) -> list[float | None]:
    """rsi() with None until warm('rsi', n) candles have been seen: the value every rule uses."""
    w = warm("rsi", n)
    return [None if i < w - 1 else v for i, v in enumerate(rsi(closes, n))]


def ema(values: list[float], n: int) -> list[float | None]:
    """One value per input: None before the n-th, then the EMA (alpha 2 / (n + 1)) seeded by the mean of the first n."""
    if len(values) < n:
        return [None] * len(values)
    a, v = 2 / (n + 1), sum(values[:n]) / n
    out: list[float | None] = [None] * (n - 1) + [v]
    for x in values[n:]:
        v = a * x + (1 - a) * v
        out.append(v)
    return out


def ema_warm(n: int) -> int:
    """Candles of history before an EMA(n) value is used (warmup_periods × n), so every reader draws the same line."""
    return int(ema_settings()["warmup_periods"]) * int(n)


def ema_warmed(values: list[float], n: int) -> list[float | None]:
    """ema() with None until ema_warm(n) candles have been seen: the value every rule and chart uses."""
    w = ema_warm(n)
    return [None if i < w - 1 else v for i, v in enumerate(ema(values, n))]


def ema_hours(days: list[str] | None) -> str:
    """The candle mode an EMA reads for a rule (settings hours): market hours, or market + weekend when the rule trades
    Sat / Sun (the chart's "Include Sat & Sun")."""
    h = ema_settings()["hours"]
    return h["with_weekend_days"] if {"sat", "sun"} & set(days or []) else h["default"]


def candle_kept(open_ms: int, tf_min: int, hours: str) -> bool:
    """Whether a tf-minute candle opening at open_ms is one the chart draws in that candle mode (CME session clock of
    data/sessions.py, as the CoinDCX viewers): 'market' = not wholly in a closed window, 'weekend' = also weekend ones."""
    if hours in ("all", "nse", "mcx"):  # India's minutes are session minutes already
        return True
    from datetime import UTC, datetime, timedelta

    from bots.tradegenome_sentinel.data import sessions
    t = datetime.fromtimestamp(open_ms / 1000, UTC)
    first, last = sessions._closed(t), sessions._closed(t + timedelta(minutes=tf_min - 1))
    shut = first if first is not None and last is not None else None
    return shut is None or (hours == "weekend" and shut == sessions.WEEKEND)


def ema_lookback_days(tf_min: int, n: int, kind: str = "india", mark: str = "ema") -> int:
    """Calendar days of 1M history to read back for a warm EMA(n) (or another mark's, e.g. 'rsi') on tf-minute candles,
    for the shortest trading day of that kind of market (config trading_minutes_per_day: india / crypto)."""
    st = settings(mark)
    per_day = max(1, int(st["trading_minutes_per_day"][kind]) // max(1, tf_min))
    days = math.ceil(warm(mark, n) / per_day * 7 / 5) + 2 + (3 if kind == "india" else 0)  # weekends; India's closed days
    return max(int(st["min_lookback_days"]), min(int(st["max_lookback_days"]), days))


def buckets(rows: list[tuple], step: int) -> list[tuple]:
    """Fixed timeframe: native rows (t, ct, o, h, l, c) in seconds, oldest first, into epoch-aligned `step` buckets. A
    bucket is kept only when the source has a candle closing at or after its end (its whole span is over)."""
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


def ema_points(rows: list[tuple], n: int, src: str = "close") -> list[tuple[int, float]]:
    """(close time, EMA value) of candles (t, ct, o, h, l, c), from the n-th on: the fixed-timeframe chart line."""
    f = SOURCES[src]
    vals = [f(o, h, l, c) for _t, _ct, o, h, l, c in rows]
    return [(rows[i][1], v) for i, v in enumerate(ema(vals, n)) if v is not None]
