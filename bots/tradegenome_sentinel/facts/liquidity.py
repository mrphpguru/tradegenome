"""Liquidity facts, lq-0.2 (01_DEFINITIONS.md §1.4–1.5 as amended by 01_DEFINITIONS_LQ_0_2.md §1.4–1.5).

  liq.level   every confirmed 1H / 4H swing (high → buy-side above price, low → sell-side below)
  liq.pool    equal highs / lows: a newly confirmed swing within T of earlier active same-side swings of the same
              timeframe, where price has not traded beyond those earlier swings by more than T since they confirmed;
              T = max(0.10 × ATR(tf) through the confirming entry, 0.20); price = the most extreme member
  liq.pdh/pdl previous complete trading day's high / low (NY trading day, open-market minutes only)

Lifecycle events, each stamped when it became knowable:
  taken        first open-market 1M bar trading ≥ 1 tick beyond (lifecycle.taken)
  sweep / run  judged on the next W = 3 session 15M closes: the first close back on the original side → sweep;
               all W beyond → run
  sweep_failed after a sweep, the first session 15M close beyond the sweep extreme — from lq-0.4 only within the
               first 96 session 15M entries after the sweep (definition.sweep_fail_window())
  sweep_unresolved  (lq-0.4) that window ended without a failure: stamped at the close of its last entry; the sweep
               is not failed and no later close changes that
  expired      120 session bars of its own timeframe without a take (PDH/PDL: one trading day)
  pooled       a level absorbed into a pool (the pool becomes the liquidity; earlier events are not rewritten —
               a retroactive "un-take" would not be causal)
  gap          an invalid open-market entry before the event (state unknown; never present after the cut so far)
"""
from __future__ import annotations

from collections import defaultdict
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe, bucket_open
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.data.sessions import next_trading_day, trading_day, trading_day_close
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.state import lifecycle as lc
from bots.tradegenome_sentinel.state.indicators import atr_through
from bots.tradegenome_sentinel.state.swings import HIGH, swings

LEVEL_TFS = (Timeframe.H1, Timeframe.H4)
MAX_AGE_BARS = 120
POOL_ATR_FRACTION, POOL_FLOOR = Decimal("0.10"), Decimal("0.20")
SWEEP_W = 3
BUY, SELL = lc.BUY_SIDE, lc.SELL_SIDE


def expiry_at(series: SessionSeries, confirmed_at: datetime, bars: int = MAX_AGE_BARS) -> datetime | None:
    i = series.first_index_from(confirmed_at)
    j = i + bars - 1
    return series.entries[j].closes_at if j < len(series.entries) else None


def _excursion(m1: SessionSeries, a: datetime, b: datetime, side: str) -> Decimal | None:
    """Most extreme open-market 1M price in [a, b): max high (buy side) / min low (sell side)."""
    entries = m1.entries
    best = None
    for i in range(m1.first_index_from(a), len(entries)):
        e = entries[i]
        if e.opened_at >= b:
            break
        if not e.valid:
            continue
        v = e.bar.high if side == BUY else e.bar.low
        if best is None or (v > best if side == BUY else v < best):
            best = v
    return best


TERMINAL = frozenset({"expired", "gap", "run", "sweep_failed", "sweep_unresolved"})


class LifecycleMemo:
    """Finished lifecycles kept between live builds (doc 96 B3c, 3 Dec 2026). A lifecycle whose last event is terminal
    has read only entries closing at or before that event, so it cannot change while no minute before then changes.
    The caller states, each build, the first instant whose data may differ from the previous build (`advance(cut)`:
    LiveSource._series' reuse cut; None = everything); every kept lifecycle reaching that far is dropped. Exact: the
    facts equal the full computation (tests/test_sentinel_liquidity_memo.py; the live viewer checks it every 15 builds)."""

    def __init__(self) -> None:
        self.done: dict[tuple, tuple[tuple[Event, ...], datetime]] = {}
        self.hits = self.misses = 0

    def advance(self, cut: datetime | None) -> None:
        if cut is None:
            self.done.clear()
        else:
            self.done = {k: v for k, v in self.done.items() if v[1] < cut}


def lifecycle(fact: Fact, m1: SessionSeries, m15: SessionSeries, expires: datetime | None,
              tick: Decimal = lc.TICK, memo: LifecycleMemo | None = None) -> None:
    if memo is None:
        return _lifecycle(fact, m1, m15, expires, tick)
    key = (fact.kind, fact.tf, fact.side, fact.price, fact.confirmed_at, expires, tick, definition.current())
    hit = memo.done.get(key)
    if hit is not None:
        fact.events.extend(hit[0])
        memo.hits += 1
        return
    n0 = len(fact.events)
    _lifecycle(fact, m1, m15, expires, tick)
    memo.misses += 1
    new = fact.events[n0:]
    if new and new[-1].kind in TERMINAL:
        memo.done[key] = (tuple(new), new[-1].at)


def _lifecycle(fact: Fact, m1: SessionSeries, m15: SessionSeries, expires: datetime | None,
               tick: Decimal = lc.TICK) -> None:
    out = lc.taken(m1, fact.price, fact.side, fact.confirmed_at, until=expires, tick=tick)
    if out is None:
        if expires is not None and expires <= m1.entries[-1].closes_at:
            fact.events.append(Event("expired", expires))
        return
    if out.kind == lc.GAP:
        fact.events.append(Event("gap", out.at))
        return
    take_minute = out.at - timedelta(minutes=1)
    take_bar = m1.entries[m1.index_of(take_minute)].bar
    fact.events.append(Event("taken", out.at, {"minute_utc": take_minute.isoformat(),
                                               "extreme": str(take_bar.high if fact.side == BUY else take_bar.low)}))
    start = m15.index_of(bucket_open(take_minute, Timeframe.M15))
    if start is None:
        return
    beyond = (lambda c: c > fact.price) if fact.side == BUY else (lambda c: c < fact.price)
    sweep_at = None
    for k in range(SWEEP_W):
        if start + k >= len(m15.entries):
            return  # undecided at the end of the data
        e = m15.entries[start + k]
        if not e.valid:
            fact.events.append(Event("gap", e.closes_at))
            return
        if not beyond(e.bar.close):
            sweep_at = e.closes_at
            break
    if sweep_at is None:
        fact.events.append(Event("run", m15.entries[start + SWEEP_W - 1].closes_at))
        return
    extreme = _excursion(m1, take_minute, sweep_at, fact.side)
    fact.events.append(Event("sweep", sweep_at, {"sweep_extreme": str(extreme),
                                                 "depth": str(abs(extreme - fact.price))}))
    fail = (lambda c: c > extreme) if fact.side == BUY else (lambda c: c < extreme)
    first, window = m15.first_index_from(sweep_at), definition.sweep_fail_window()
    last = len(m15.entries) if window is None else min(len(m15.entries), first + window)
    for i in range(first, last):
        e = m15.entries[i]
        if not e.valid:
            fact.events.append(Event("gap", e.closes_at))
            return
        if fail(e.bar.close):
            fact.events.append(Event("sweep_failed", e.closes_at))
            return
    if window is not None and first + window <= len(m15.entries):  # else undecided at the end of the data
        fact.events.append(Event("sweep_unresolved", m15.entries[first + window - 1].closes_at, {"window_bars": window}))


def levels_and_pools(series: dict[Timeframe, SessionSeries], pool_floor: Decimal = POOL_FLOOR,
                     tick: Decimal = lc.TICK, memo: LifecycleMemo | None = None) -> list[Fact]:
    """`pool_floor` / `tick`: the market's price-unit values (instrument/profile.py); the defaults are gold's."""
    m1, m15 = series[Timeframe.M1], series[Timeframe.M15]
    facts: list[Fact] = []
    for tf in LEVEL_TFS:
        s = series[tf]
        atr = atr_through(s)
        levels: dict[str, list[Fact]] = defaultdict(list)
        pools: dict[str, list[Fact]] = defaultdict(list)
        for w in swings(s):
            side = BUY if w.kind == HIGH else SELL
            level = Fact("liq.level", tf.label, side, w.price, w.opened_at, w.confirmed_at)
            a = atr.get(w.confirmed_at)
            tol = None if a is None else max(POOL_ATR_FRACTION * a, pool_floor)
            members = []
            if tol is not None:
                for earlier in levels[side]:
                    exp = expiry_at(s, earlier.confirmed_at)
                    if exp is not None and exp <= w.confirmed_at:
                        continue
                    if abs(w.price - earlier.price) > tol:
                        continue
                    ex = _excursion(m1, earlier.confirmed_at, w.confirmed_at, side)
                    over = Decimal(0) if ex is None else (ex - earlier.price if side == BUY else earlier.price - ex)
                    if over <= tol:
                        members.append(earlier)
            levels[side].append(level)
            facts.append(level)
            if members:
                group = members + [level]
                price = max(m.price for m in group) if side == BUY else min(m.price for m in group)
                pool = Fact("liq.pool", tf.label, side, price, min(m.formed_at for m in group), w.confirmed_at,
                            tuple(m.id for m in group), {"tolerance": str(tol), "atr": str(a), "members": len(group)})
                for m in group:
                    m.events.append(Event("pooled", w.confirmed_at, {"pool": pool.id}))
                for old in pools[side]:
                    if set(old.derived_from) & set(pool.derived_from):
                        old.events.append(Event("pooled", w.confirmed_at, {"superseded_by": pool.id}))
                pools[side].append(pool)
                facts.append(pool)
    for f in facts:
        s = series[Timeframe.H1 if f.tf == "1H" else Timeframe.H4]
        pending = sorted(f.events, key=lambda e: e.at)  # pooled events (known later) kept alongside
        f.events = []
        lifecycle(f, m1, m15, expiry_at(s, f.confirmed_at), tick=tick, memo=memo)
        f.events = sorted(f.events + pending, key=lambda e: e.at)
    return facts


def previous_day_levels(series: dict[Timeframe, SessionSeries], tick: Decimal = lc.TICK,
                        memo: LifecycleMemo | None = None) -> list[Fact]:
    m1, m15 = series[Timeframe.M1], series[Timeframe.M15]
    days: dict = defaultdict(list)
    for e in m1.entries:
        d = trading_day(e.opened_at)
        if d is not None:
            days[d].append(e)
    ordered = sorted(days)
    facts = []
    for n, d in enumerate(ordered):
        entries = days[d]
        last = entries[-1]
        complete = all(e.valid for e in entries) and last.closes_at == trading_day_close(d)
        if not complete or n == 0:  # the first day may have begun before the history start
            continue
        hi = max(entries, key=lambda e: (e.bar.high, -e.opened_at.timestamp()))
        lo = min(entries, key=lambda e: (e.bar.low, e.opened_at.timestamp()))
        expires = trading_day_close(next_trading_day(d))  # calendar, never inferred from the data's last bar
        for kind, side, e, price in (("liq.pdh", BUY, hi, hi.bar.high), ("liq.pdl", SELL, lo, lo.bar.low)):
            f = Fact(kind, "1D", side, price, e.opened_at, last.closes_at, attributes={"trading_day": d.isoformat()})
            lifecycle(f, m1, m15, expires, tick=tick, memo=memo)
            facts.append(f)
    return facts


def liquidity_facts(series: dict[Timeframe, SessionSeries], pool_floor: Decimal = POOL_FLOOR,
                    tick: Decimal = lc.TICK, memo: LifecycleMemo | None = None) -> list[Fact]:
    """`memo` (live, doc 96 B3c): finished lifecycles kept between builds; the facts are identical."""
    return sorted(levels_and_pools(series, pool_floor, tick, memo) + previous_day_levels(series, tick, memo),
                  key=lambda f: (f.confirmed_at, f.kind))
