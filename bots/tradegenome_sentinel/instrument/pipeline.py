"""Profile-driven entry points (31_MULTI_INSTRUMENT_ARCHITECTURE.md §4): the existing engine functions, called with a
market's price-unit values from its profile (instrument/profile.py). The engine functions take these values as
parameters whose defaults are gold's, so gold callers that do not come through here are unchanged, and gold through
here gives exactly the same result (tests/test_sentinel_instrument_profile.py).

facts/zones.py is frozen code (ZT-22 and the zone-0.1 measurement hash it), so it keeps reading `state/lifecycle.TICK`
for the FVG fill test: `_market_tick` sets that module value to the market's tick for the duration of the zone-facts call
only, and always restores it. One market per process (31_... principle 4), so no other computation sees it.
"""
from __future__ import annotations

from collections.abc import Iterator, Mapping
from contextlib import contextmanager
from datetime import datetime

from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe, bucket_open
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.facts import entry_zones as ez
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts
from bots.tradegenome_sentinel.facts.model import Fact
from bots.tradegenome_sentinel.facts.zones import zone_facts
from bots.tradegenome_sentinel.instrument.coindcx_xau import CoinDcxFees
from bots.tradegenome_sentinel.instrument.profile import Profile
from bots.tradegenome_sentinel.state import lifecycle as lc
from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed
from datetime import timedelta
from decimal import Decimal

MINUTE = timedelta(minutes=1)


@contextmanager
def _market_tick(tick) -> Iterator[None]:
    prev = lc.TICK
    lc.TICK = tick
    try:
        yield
    finally:
        lc.TICK = prev


def facts(profile: Profile, series: dict[Timeframe, SessionSeries], zones: bool = True, memo=None) -> list[Fact]:
    """lq-0.x liquidity facts (and, when the definition has them, the zone facts), ordered as observer.build_all.
    `memo`: facts/liquidity.LifecycleMemo (live, doc 96 B3c); the facts are identical."""
    u = profile.units
    out = liquidity_facts(series, u.pool_floor, u.tick, memo)
    if zones:
        with _market_tick(u.tick):
            zf = zone_facts(series)
        out = sorted(out + zf, key=lambda f: (f.confirmed_at, f.kind))
    return out


def fill_no_trade(profile: Profile, m1: Mapping[datetime, Bar]) -> tuple[dict[datetime, Bar], list[datetime]]:
    """The 1M minutes with the profile's no-trade minutes filled (owner decision D-NG6), and the filled (synthetic)
    minutes, oldest first. A run of at most `profile.no_trade_fill` missing minutes is filled only when every minute of
    it is open-market (lq-0.5 calendar) and the minutes just before and just after it are present and open-market: it
    then becomes flat candles at the previous close with volume 0. Causal: a run is filled only once the minute after it
    exists.

    With `profile.closed_fill` (owner decision D-NG7), a missing closed-window minute inside a mixed bucket of the
    largest aggregated timeframe (one that also holds open-market minutes; every smaller mixed bucket lies inside one)
    is filled the same way, after the isolated minutes, when a present minute exists before and after it.
    Gold (both off) is returned unchanged."""
    n = profile.no_trade_fill
    if not profile.fills or len(m1) < 2:
        return (m1 if isinstance(m1, dict) else dict(m1)), []  # off (gold): the same minutes, not copied
    out = dict(m1)
    filled = []
    keys = sorted(m1)
    with definition.active(definition.LQ05):
        for a, b in zip(keys, keys[1:]):
            gap = int((b - a) / MINUTE) - 1
            if not 1 <= gap <= n:
                continue
            run = [a + MINUTE * (k + 1) for k in range(gap)]
            if closed(a) is not None or closed(b) is not None or any(closed(t) is not None for t in run):
                continue
            c = m1[a].close
            for t in run:
                out[t] = Bar(Timeframe.M1, t, c, c, c, c, Decimal(0))
                filled.append(t)
        if profile.closed_fill:
            filled += _fill_closed_in_mixed(out, keys[0], keys[-1])
    return out, sorted(filled)


def _fill_closed_in_mixed(out: dict[datetime, Bar], first: datetime, last: datetime) -> list[datetime]:
    tf = max(AGGREGATED, key=lambda t: t.minutes)
    filled = []
    prev = None  # the newest minute at or before the one examined (present or filled)
    t = bucket_open(first, tf)
    while t <= last:
        opens = [t + MINUTE * k for k in range(tf.per_bucket)]
        mixed = bar_closed(t, tf) is None and any(closed(o) is not None for o in opens)
        for o in opens:
            if o in out:
                prev = out[o]
            elif mixed and prev is not None and first < o < last and closed(o) is not None:
                c = prev.close
                out[o] = prev = Bar(Timeframe.M1, o, c, c, c, c, Decimal(0))
                filled.append(o)
        t += tf.delta
    return filled


def fill_counts(filled: list[datetime]) -> dict:
    """The filled minutes split into open-market (D-NG6) and closed-window (D-NG7) minutes."""
    with definition.active(definition.LQ05):
        c = sum(closed(t) is not None for t in filled)
    return {"filled_minutes": len(filled), "open_market": len(filled) - c, "closed_window": c}


def entry_zones_day(profile: Profile, m1: Mapping[datetime, Bar], day_start: datetime, T: datetime) -> ez.Result:
    """ez-0.1 for one UTC day with the market's stop buffer."""
    return ez.final_window(m1, day_start, T, profile.units.ez_stop_buffer)


def fees(profile: Profile) -> CoinDcxFees:
    return CoinDcxFees(f"coindcx-fee-{profile.key}", profile.fee_rate)
