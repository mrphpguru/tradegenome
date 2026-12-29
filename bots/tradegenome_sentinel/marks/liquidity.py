"""Sentinel's liquidity levels as a Mark Library mark (liq-1; owner 29 Dec 2026: "I like the idea of Sentinel's liquidity
levels can be added the same way"). Nothing is computed twice: the levels are Sentinel's own lq facts
(facts/liquidity.py through instrument/pipeline.facts, with the market's tick and pool floor from instrument/profile.py),
built from the minutes a test or paper already read, on the market's session calendar (NSE for NIFTY, as its viewer).

    levels(market, f, at, which) -> [(name, price, side)]   the levels ACTIVE at `at` (confirmed by then, not taken, not
                                                             expired, not pooled), side "buy_side" (above) / "sell_side"
    which: all | 1h | 4h | pools | pd     (1H / 4H swing highs and lows, equal highs / lows, previous day high / low)

The facts are causal (each confirmed and each event stamped when it became knowable), so one build over the loaded
minutes is read at any instant. A market without a Sentinel profile has none (empty list).
"""
from __future__ import annotations

from contextlib import contextmanager
from datetime import UTC, datetime
from decimal import Decimal

WHICH = ("all", "1h", "4h", "pools", "pd")
_CACHE: dict = {}  # (market, id(f), len(f), last minute) -> facts; one entry per market
LOAD = None  # tests: a function (market, f) -> [Fact]


def _pick(fact, which: str) -> bool:
    k, tf = fact.kind, str(fact.tf).lower()
    return {"all": k in ("liq.level", "liq.pool", "liq.pdh", "liq.pdl"), "1h": k == "liq.level" and tf in ("1h", "h1"),
            "4h": k == "liq.level" and tf in ("4h", "h4"), "pools": k == "liq.pool", "pd": k in ("liq.pdh", "liq.pdl")}[which]


def name(fact) -> str:
    from bots.tradegenome_sentinel.context import liquidity_context
    return "Sentinel " + liquidity_context.name({"kind": fact.kind, "tf": str(fact.tf).upper().replace("H1", "1H").replace("H4", "4H"),
                                                 "side": fact.side})


@contextmanager
def _calendar(profile):
    """The market's own session calendar for the build (a viewer sets it once per process; here it is put back)."""
    from bots.tradegenome_sentinel.data import calendars
    if profile.spec.venue != "nse":
        yield
        return
    from bots.tradegenome_sentinel.data import nse_calendar
    from bots.tradegenome_sentinel.store import db
    prev = calendars.current()
    conn = db.connect()
    try:
        cal = nse_calendar.from_db(conn)
    finally:
        conn.close()
    calendars.use(cal)
    try:
        yield
    finally:
        calendars.use(prev)


def _build(market: str, f: dict) -> list:
    from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate
    from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    try:
        prof = profile.get(market)
    except KeyError:
        return []
    m1 = {}
    for t, c in sorted(f.items()):
        at = datetime.fromtimestamp(t / 1000, UTC)
        m1[at] = Bar(Timeframe.M1, at, *(x if isinstance(x, Decimal) else Decimal(str(x)) for x in c[:4]), None)
    if not m1:
        return []
    end = max(m1) + MINUTE
    with _calendar(prof):
        aggs = {tf: aggregate(m1, tf) for tf in AGGREGATED}
        series = {tf: build(tf, m1, aggs, end) for tf in (Timeframe.M1, *AGGREGATED)}
        return pipeline.facts(prof, series, zones=False)


def facts(market: str, f: dict) -> list:
    if LOAD is not None:
        return LOAD(market, f)
    k = (market, id(f), len(f), max(f) if f else 0)
    if k not in _CACHE:
        for old in [x for x in _CACHE if x[0] == market]:
            del _CACHE[old]
        _CACHE[k] = _build(market, f)
    return _CACHE[k]


def levels(market: str, f: dict, at: int, which: str = "all") -> list[tuple[str, float, str]]:
    t = datetime.fromtimestamp(at / 1000, UTC)
    return [(name(x), float(x.price), x.side) for x in facts(market, f) if _pick(x, which) and x.state_at(t) == "active"]
