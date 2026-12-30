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


def frames(which: str = "usual", chart_tf: str | None = None) -> tuple[str, ...]:
    """The timeframes that vote (bias-tfs-1, owner 29 Dec 2026), from config/marks.json › bias.settings: usual = Sentinel's
    4H + 1H + 30M + 15M; above = the stored ones above the rule's chart (above_chart); a named set (a video's "Daily bias"
    = 1d, "4H and Daily" = 4h_1d)."""
    from bots.tradegenome_sentinel import marks
    st = marks.entry("bias")["settings"]
    if which == "above":
        return tuple(st["above_chart"].get(str(chart_tf or "").lower(), []))
    if which in st["named"]:
        return tuple(st["named"][which])
    return tuple(st["usual"])


def decide_at(market: str, t_ms: int, tfs: tuple[str, ...], agree: str = "MAJORITY") -> dict | None:
    """{bias: long | short | WAIT, labels: {tf: label}} from the stored labels known at t_ms, decided by the bias engine
    (setups/stage_a_bias.decide) over the chosen timeframes; one timeframe = its own label (trending up = long). None
    when the market has no stored labels or no timeframe is chosen."""
    from bots.tradegenome_sentinel.context import bias_record
    from bots.tradegenome_sentinel.setups import stage_a_bias as B
    runs = _runs(market)
    if not runs or not any(runs.values()) or not tfs:
        return None
    rows = {r["tf"]: r for r in bias_record.rows_at(runs, int(t_ms))}
    states = {tf: {"status": rows[tf]["status"] if tf in rows else "unavailable", "label": (rows.get(tf) or {}).get("label")} for tf in tfs}
    if len(tfs) == 1:
        v = B.vote(states[tfs[0]])
        out = {"bull": "long", "bear": "short"}.get(v, "WAIT")
    else:
        out = B.decide(B.Config(tuple(tfs), "ALL" if agree.upper() == "ALL" else "MAJORITY"), states)["direction"]
    return {"bias": out, "labels": {tf: states[tf]["label"] for tf in tfs}}


# ---- for the tracker and the public lab: the whole snapshot at many instants of one market ---------------------------------

_LOADED: dict = {}  # (instrument_id, minute) → loaded runs, so a page build reads the store once a minute


def snaps_at(pair: str, ms_list: list[int], conn=None) -> dict[int, dict]:
    """Instant → bias_record.snapshot. Here and not in context/bias_record.py (30 Dec 2026): context/ opens no database."""
    from bots.tradegenome_sentinel.context import bias_record
    from bots.tradegenome_sentinel.store import instrument_bars
    from bots.tradegenome_sentinel.store.db import connect
    if not ms_list:
        return {}
    own = conn is None
    conn = conn or connect()
    try:
        iid = instrument_bars.instrument_id(conn, pair)
        k = (iid, int(time.time() // 60))
        if k not in _LOADED:
            _LOADED.clear()
            _LOADED[k] = bias_record.load(conn, iid)
        loaded = _LOADED[k]
    finally:
        if own:
            conn.close()
    return {ms: bias_record.snapshot(bias_record.rows_at(loaded, ms)) for ms in ms_list}
