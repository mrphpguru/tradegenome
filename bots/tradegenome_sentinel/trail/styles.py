"""Trailing stop styles (64_TRAILING_SL.md). The ONE place the trail rules live: the replay and the live trail job both
call next_stop(), so what was tested is what runs.

Every style only ever tightens, and only on a CLOSED candle (1M for the best price, 15M for the candle trail), so one
spike wick inside a candle never drags the stop. R = the distance from the entry to the first SL.

    rsteps    at +1R the SL goes to entry, at +2R it locks +1R, at +3R +2R ...
    candle    from +1R: the SL sits just beyond each closed 15M candle (below its low for a long), never below entry
    distance  the SL stays 1R behind the best price reached (best high for a long, best low for a short)
    rule      the strategy's own trail (EMA buy: its trail_stop); live only, its replay is the rule's own record
"""
from __future__ import annotations

STYLES = ("rule", "rsteps", "candle", "distance")
NAMES = {"rule": "A · Rule trail", "rsteps": "B · R-steps", "candle": "C · 15M candle trail", "distance": "D · 1R behind best"}
BUFFER = {"xau": 1.0, "xag": 0.05, "natgas": 0.005, "cl": 0.05, "btc": 28.0, "eth": 1.1}  # beyond the candle's low/high for style C
DISTANCE_R = 1.0


def _sign(side: str) -> int:
    return 1 if side == "long" else -1


def candidate(style: str, market: str, side: str, entry: float, risk: float, best: float,
              bar15: tuple | None = None, rule_stop: float | None = None, start_r: float = 1.0) -> float | None:
    """The SL this style wants after a closed candle, before the tighten-only clamp. None = no opinion now.
    start_r: where the candle trail starts (1R, or the old target's R for "At target, trail instead")."""
    s = _sign(side)
    gained = s * (best - entry) / risk if risk > 0 else 0.0
    if style == "rsteps":
        k = int(gained + 1e-9)
        return entry + s * (k - 1) * risk if k >= 1 else None
    if style == "candle":
        if gained < start_r - 1e-9 or bar15 is None:
            return None
        _, high, low, _ = bar15[:4]
        edge = low - BUFFER[market] if s == 1 else high + BUFFER[market]
        return max(edge, entry) if s == 1 else min(edge, entry)
    if style == "distance":
        return best - s * DISTANCE_R * risk
    if style == "rule":
        return rule_stop
    return None


def next_stop(style: str, market: str, side: str, entry: float, risk: float, sl: float, best: float, close: float,
              bar15: tuple | None = None, rule_stop: float | None = None, start_r: float = 1.0) -> float | None:
    """The new SL, or None when it should stay: tighten only, and never at or past the last close."""
    c = candidate(style, market, side, entry, risk, best, bar15, rule_stop, start_r)
    if c is None:
        return None
    s = _sign(side)
    if s * (c - sl) <= 0:  # not tighter
        return None
    if s * (close - c) <= 0:  # at or past the price: it would close at once
        return None
    return c
