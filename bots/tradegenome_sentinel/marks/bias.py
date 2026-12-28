"""The bias as a Mark Library mark (bias-0.1; owner 28 Dec 2026: "we have bias engine and we use in sentinel, we will use that
here to decide"). ONE reader for the builder, the factory, paper and backtests: the labels the bias engine already stores
(market_bias_runs, context/bias_record.py; written by each market's chart from its regime rows), read at an instant from the
rows KNOWN by then, and decided by the bias engine itself (setups/stage_a_bias.py DEFAULT: 4H + 1H + 30M + 15M, strict
majority). Nothing is computed twice: no regime, no vote here.

    bias_at(market, t_ms) -> "long" | "short" | "WAIT" | None (None: no stored labels for that market)
"""
from __future__ import annotations

import time

_CACHE: dict = {}  # market -> (loaded at, runs); live callers see new labels within a minute
LOAD = None  # tests: a function market -> runs {tf: [(known_ms, label, volatility, opened_ms)]}


def _runs(market: str) -> dict | None:
    hit = _CACHE.get(market)
    if hit and time.time() - hit[0] < 60:
        return hit[1]
    if LOAD is not None:
        runs = LOAD(market)
    else:
        from bots.tradegenome_sentinel import markets
        from bots.tradegenome_sentinel.context import bias_record
        from bots.tradegenome_sentinel.store import instrument_bars
        from bots.tradegenome_sentinel.store.db import connect
        try:
            pair = markets.get(market).pair
        except (KeyError, ValueError, TypeError):
            return None
        conn = connect()
        try:
            runs = bias_record.load(conn, instrument_bars.instrument_id(conn, pair))
        finally:
            conn.close()
    _CACHE[market] = (time.time(), runs)
    return runs


def bias_at(market: str, t_ms: int) -> str | None:
    from bots.tradegenome_sentinel.context import bias_record
    runs = _runs(market)
    if not runs or not any(runs.values()):
        return None
    return bias_record.snapshot(bias_record.rows_at(runs, int(t_ms)))["bias"]
