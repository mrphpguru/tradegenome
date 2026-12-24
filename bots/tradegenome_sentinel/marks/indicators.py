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
    if hours == "all":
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
    days = math.ceil(warm(mark, n) / per_day * 7 / 5) + 2  # weekends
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
