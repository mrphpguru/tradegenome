"""Indicator marks of the Mark Library (THUMB RULE SC-1 R18, config/marks.json family 'indicator'): lines computed from
candle closes. One calculator each, used by every engine (RSI 52/32 today, the builder's RSI step next); never a copy.
"""
from __future__ import annotations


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
