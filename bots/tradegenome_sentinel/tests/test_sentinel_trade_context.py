"""trade-context-1 (phase 2, owner 1 Jan 2027): the market around a trade, from the Mark Library only."""
from __future__ import annotations

import math

from bots.tradegenome_sentinel.strategies import levels, trade_context
from bots.tradegenome_sentinel.tests.test_sentinel_marks import MIN, ms

IR = {"market": "xau", "tz": "Europe/London", "tf": "5m"}


def _minutes(days: int, end_ms: int) -> dict:
    """A wave of 2 points every hour; the last New York session climbs 20 points."""
    f = {}
    start = end_ms - days * 86_400_000
    for t in range(start, end_ms, MIN):
        p = 3000 + 2 * math.sin(t / 3_600_000)
        f[t] = (p, p + 0.5, p - 0.5, p)
    return f


def test_a_long_after_new_york_went_up_is_with_the_move_and_a_short_is_against():
    at = ms(2026, 3, 11, 1)  # 01:00 UTC: Asia, after the New York session of 10 March
    f = _minutes(30, at + 3_600_000)
    ny = levels.move("newyork", f, "Europe/London", at)
    assert ny is not None
    for t in range(ny["from_ms"], ny["to_ms"], MIN):  # New York climbs 20 points
        k = (t - ny["from_ms"]) / (ny["to_ms"] - ny["from_ms"])
        p = 3000 + 20 * k
        f[t] = (p, p + 0.5, p - 0.5, p)
    f[at - 5 * MIN] = (3010.0, 3013.0, 3009.0, 3012.0)  # a big signal candle
    long_ = {"entry_ms": at, "conf_ms": at, "side": "long", "entry": "3012", "r": 1.0}
    out = trade_context.add([long_, {**long_, "side": "short"}], f, "xau", IR)
    assert out[0]["ctx_session"] == "newyork" and out[0]["ctx_session_move"] == "with" and out[1]["ctx_session_move"] == "against"
    assert out[0]["ctx_candle_atr"] > 1.0 and out[0]["ctx_vol"] in ("calm", "normal", "busy")
    assert set(trade_context.KEYS) >= {k for k in out[0] if k.startswith("ctx_")}
