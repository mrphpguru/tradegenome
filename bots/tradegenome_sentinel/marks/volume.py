"""Traded volume as a Mark Library mark (volume-1; owner 29 Dec 2026: "but we have volume so why not"). ONE reader for the
builder, the factory, paper and backtests: the 1-minute volume the market's feed stored with each minute (instrument_bars
m1: CoinDCX perpetuals since their first minute, MCX futures since 31 Jul 2026; an NSE index, which trades no volume itself,
reads its front-month future's, stored since 31 Jul 2026: bench._volumes), the same numbers
the Sentinel chart's volume strip sums (viewer app.js).

The minutes a test or paper reads stay (open, high, low, close) tuples, so no rule's trades move: bench.load_minutes
hands the same rows' volume to `remember`, and a check asks this module for a candle's volume.

    remember(market, {open_ms: volume or None})   the loader's side of it (merges)
    candle(market, lo, minutes)  -> float | None   the volume of the candle [lo, lo + minutes): the sum of its minutes;
                                                    None when any of them has no known volume or none is stored
    ratio(market, starts, j, minutes, period) -> float | None   candle j's volume / the average of the `period` before it
"""
from __future__ import annotations

_VOL: dict[str, dict[int, float | None]] = {}
MIN = 60_000


def remember(market: str, vols: dict) -> None:
    """Keep the volume of the minutes just loaded (None = the feed gave no volume for that minute)."""
    _VOL.setdefault(market, {}).update({int(t): (None if v is None else float(v)) for t, v in vols.items()})


def forget(market: str | None = None) -> None:
    """Tests: start empty."""
    if market is None:
        _VOL.clear()
    else:
        _VOL.pop(market, None)


def has(market: str) -> bool:
    return any(v is not None for v in _VOL.get(market, {}).values())


def candle(market: str, lo: int, minutes: int) -> float | None:
    """The sum of the candle's stored minute volumes, as the chart sums them; None when a minute's volume is unknown."""
    vols = _VOL.get(market)
    if not vols:
        return None
    got = [vols[t] for t in range(lo, lo + minutes * MIN, MIN) if t in vols]
    if not got or any(v is None for v in got):
        return None
    return float(sum(got))


def ratio(market: str, starts: list[int], j: int, minutes: int, period: int) -> float | None:
    """Candle j's volume over the average volume of the `period` candles before it (starts = the candle starts, oldest
    first); None when any of them has no volume or the average is 0."""
    if j < period:
        return None
    now = candle(market, starts[j], minutes)
    before = [candle(market, t, minutes) for t in starts[j - period:j]]
    if now is None or any(v is None for v in before):
        return None
    avg = sum(before) / period
    return None if avg <= 0 else now / avg
