"""Observer facts: liquidity lifecycle (taken / sweep / run / sweep_failed / expired), pools, PDH/PDL, regime, and
point-in-time truncation invariance. Deterministic hand-built prices only."""
from datetime import date, datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries, build
from bots.tradegenome_sentinel.facts import liquidity as lq
from bots.tradegenome_sentinel.facts.model import Fact
from bots.tradegenome_sentinel.facts.regime import regime

M = timedelta(minutes=1)
D = Decimal


def utc(*a):
    return datetime(*a, tzinfo=UTC)


def flat_minutes(start, end, base=D(100), pins=None):
    """Minutes at a flat price; pins = {minute: (open, high, low, close)}."""
    out, t = {}, start
    while t < end:
        o, h, l, c = (pins or {}).get(t, (base, base, base, base))
        out[t] = Bar(Timeframe.M1, t, o, h, l, c, D(1))
        t += M
    return out


def series_from(m1, start, end):
    aggs = {tf: aggregate(m1, tf) for tf in AGGREGATED}
    return {tf: build(tf, m1, aggs, end, start=start) for tf in (Timeframe.M1, *AGGREGATED)}


S0, S1 = utc(2026, 4, 13, 8, 0), utc(2026, 4, 13, 14, 0)  # Monday, open market
LEVEL = D(105)


def _fact(confirmed=S0):
    return Fact("liq.level", "1H", lq.BUY, LEVEL, confirmed - timedelta(hours=1), confirmed)


def test_take_then_sweep_then_sweep_failed():
    pins = {utc(2026, 4, 13, 10, 7): (D(100), D("105.50"), D(100), D(100)),  # takes 105, closes back in the bar
            utc(2026, 4, 13, 11, 14): (D(100), D(106), D(100), D(106))}  # 11:00 15M closes above the extreme 105.50
    s = series_from(flat_minutes(S0, S1, pins=pins), S0, S1)
    f = _fact()
    lq.lifecycle(f, s[Timeframe.M1], s[Timeframe.M15], None)
    kinds = [(e.kind, e.at) for e in f.events]
    assert kinds == [("taken", utc(2026, 4, 13, 10, 8)), ("sweep", utc(2026, 4, 13, 10, 15)),
                     ("sweep_failed", utc(2026, 4, 13, 11, 15))]
    assert f.events[1].attributes["sweep_extreme"] == "105.50" and f.events[1].attributes["depth"] == "0.50"
    assert f.state_at(utc(2026, 4, 13, 10, 10)) == "taken" and f.state_at(utc(2026, 4, 13, 10, 15)) == "swept"
    assert f.state_at(S0 - M) == "pending"


def test_take_then_run_when_three_15m_closes_hold_beyond():
    pins = {}
    t = utc(2026, 4, 13, 10, 7)
    while t < utc(2026, 4, 13, 10, 45):
        pins[t] = (D(106), D(107), D(106), D(106))
        t += M
    s = series_from(flat_minutes(S0, S1, pins=pins), S0, S1)
    f = _fact()
    lq.lifecycle(f, s[Timeframe.M1], s[Timeframe.M15], None)
    assert [(e.kind, e.at) for e in f.events] == [("taken", utc(2026, 4, 13, 10, 8)), ("run", utc(2026, 4, 13, 10, 45))]


def test_untaken_level_expires_and_undecided_take_stays_undecided():
    s = series_from(flat_minutes(S0, S1), S0, S1)
    f = _fact()
    lq.lifecycle(f, s[Timeframe.M1], s[Timeframe.M15], utc(2026, 4, 13, 12, 0))
    assert [(e.kind, e.at) for e in f.events] == [("expired", utc(2026, 4, 13, 12, 0))]
    late = {utc(2026, 4, 13, 13, 50) + M * k: (D(106), D(106), D(106), D(106)) for k in range(10)}  # held above to the end
    s = series_from(flat_minutes(S0, S1, pins=late), S0, S1)
    f = _fact()
    lq.lifecycle(f, s[Timeframe.M1], s[Timeframe.M15], None)
    assert [e.kind for e in f.events] == ["taken"]


def _h1(highs, start=utc(2026, 4, 14, 0, 0)):
    out = []
    for i, h in enumerate(highs):
        t = start + Timeframe.H1.delta * i
        h = D(str(h))
        out.append(Entry(Timeframe.H1, t, Bar(Timeframe.H1, t, h - 1, h, h - 3, h - 1, D(1))))
    return SessionSeries(Timeframe.H1, out)


def _empty(tf):
    return SessionSeries(tf, [])


def _levels(h1, m1=None):
    series = {Timeframe.M1: m1 or _empty(Timeframe.M1), Timeframe.M15: _empty(Timeframe.M15), Timeframe.H1: h1,
              Timeframe.H4: _empty(Timeframe.H4)}
    return lq.levels_and_pools(series)


BASE = [100] * 16  # ATR warm-up: every bar has range 3 → ATR 3, tolerance max(0.30, 0.20) = 0.30


def test_equal_highs_form_a_pool_and_members_are_marked_pooled():
    facts = _levels(_h1(BASE + [101, 103, 101, 100, 101, 103.2, 101, 100]))
    pools = [f for f in facts if f.kind == "liq.pool" and f.side == lq.BUY]
    assert len(pools) == 1 and pools[0].price == D("103.2") and pools[0].attributes["members"] == 2
    members = [f for f in facts if f.kind == "liq.level" and f.side == lq.BUY and f.price in (D(103), D("103.2"))]
    assert all(any(e.kind == "pooled" for e in m.events) for m in members)


def test_no_pool_when_too_far_apart_or_when_price_ran_beyond_the_earlier_high():
    facts = _levels(_h1(BASE + [101, 103, 101, 100, 101, 104, 101, 100]))  # 1.0 apart > 0.30
    assert not [f for f in facts if f.kind == "liq.pool" and f.side == lq.BUY]
    h1 = _h1(BASE + [101, 103, 101, 100, 101, 103.2, 101, 100])
    first_conf = [f for f in _levels(h1) if f.price == D(103)][0].confirmed_at
    m1 = SessionSeries(Timeframe.M1, [Entry(Timeframe.M1, first_conf, Bar(Timeframe.M1, first_conf, D(103), D(104),
                                                                           D(103), D(103), D(1)))])
    assert not [f for f in _levels(h1, m1) if f.kind == "liq.pool" and f.side == lq.BUY]  # traded 1.0 beyond 103 before the second high


def test_previous_day_levels_skip_the_partial_first_day_and_expire_on_the_calendar():
    start, end = utc(2026, 4, 13, 0, 0), utc(2026, 4, 15, 23, 0)  # Mon 00:00 → Wed 23:00 UTC (EDT)
    pins = {utc(2026, 4, 14, 3, 0): (D(100), D(111), D(100), D(100)),  # Tuesday's trading day (Mon 22:00 → Tue 21:00)
            utc(2026, 4, 14, 15, 0): (D(100), D(100), D(95), D(100))}
    s = series_from(flat_minutes(start, end, pins=pins), start, end)
    facts = lq.previous_day_levels(s)
    days = {f.attributes["trading_day"] for f in facts}
    assert "2026-04-13" not in days and "2026-04-14" in days  # Monday began before the data
    pdh = next(f for f in facts if f.kind == "liq.pdh" and f.attributes["trading_day"] == "2026-04-14")
    pdl = next(f for f in facts if f.kind == "liq.pdl" and f.attributes["trading_day"] == "2026-04-14")
    assert pdh.price == D(111) and pdl.price == D(95)
    assert pdh.confirmed_at == utc(2026, 4, 14, 21, 0)  # 17:00 New York close
    assert [(e.kind, e.at) for e in pdh.events] == [("expired", utc(2026, 4, 15, 21, 0))]  # next trading day's close
    assert lq.next_trading_day(date(2026, 4, 17)) == date(2026, 4, 20)


# --- point in time ----------------------------------------------------------------------------------------------------


def noisy(start, end):
    """Deterministic, irregular prices from a fixed linear congruential sequence (no randomness, no period here)."""
    out, t, p, x = {}, start, D(4000), 20261013
    while t < end:
        x = (x * 1103515245 + 12345) % 2_147_483_648
        step = D(x % 41 - 20) / 10
        o, c = p, p + step
        out[t] = Bar(Timeframe.M1, t, o, max(o, c) + D("0.3"), min(o, c) - D("0.3"), c, D(1))
        p = c
        t += M
    return out


def _signature(facts, cut):
    return {(f.kind, f.tf, f.side, str(f.price), f.confirmed_at): [(e.kind, e.at) for e in f.events if e.at <= cut]
            for f in facts if f.confirmed_at <= cut}


def test_liquidity_facts_and_regime_are_truncation_invariant():
    start, end = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)
    data = noisy(start, end)
    full = series_from(data, start, end)
    full_facts = lq.liquidity_facts(full)
    assert len(full_facts) > 20
    for cut in (utc(2026, 4, 9, 13, 7), utc(2026, 4, 14, 2, 0), utc(2026, 4, 16, 9, 41)):
        short = series_from({t: b for t, b in data.items() if t + M <= cut}, start, cut)
        assert _signature(lq.liquidity_facts(short), cut) == _signature(full_facts, cut), cut
        for tf in (Timeframe.M15, Timeframe.H1):
            a = [r for r in regime(full[tf]) if r.at <= cut]
            b = regime(short[tf])
            assert a == b, (cut, tf)


def test_every_event_is_after_its_fact_confirmation():
    start, end = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)
    for f in lq.liquidity_facts(series_from(noisy(start, end), start, end)):
        assert f.confirmed_at > f.formed_at
        assert all(e.at > f.confirmed_at for e in f.events if e.kind != "pooled") or not f.events
