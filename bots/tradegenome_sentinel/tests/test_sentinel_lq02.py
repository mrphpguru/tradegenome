"""lq-0.2 session-aware policy: series construction, closures, open-market gaps, mixed buckets, lifecycle timing,
structure/swing causality, the January cut, no future data / no synthetic prices, DST, and the exclusion gate.
Every price is hand-built and deterministic."""
from datetime import datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.data import gate_lq02
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, Entry, SessionSeries, build
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.state import lifecycle as lc
from bots.tradegenome_sentinel.state.indicators import atr_as_of, ema_at
from bots.tradegenome_sentinel.state.structure import ALL, BEARISH, BULLISH, DOWN, RESET, TRANSITION_DOWN, UP, structure
from bots.tradegenome_sentinel.state.swings import HIGH, LOW, swings

M = timedelta(minutes=1)


def utc(*a):
    return datetime(*a, tzinfo=UTC)


def price(t: datetime) -> Decimal:
    """Deterministic saw-tooth price by minute of the epoch."""
    n = int(t.timestamp() // 60)
    return Decimal(4000) + Decimal(n % 97) / 10 - Decimal(n % 13) / 5


def minutes(start, end, skip=(), override=None):
    out, t = {}, start
    while t < end:
        if t not in skip:
            p = (override or {}).get(t, price(t))
            out[t] = Bar(Timeframe.M1, t, p, p + Decimal("0.3"), p - Decimal("0.3"), p + Decimal("0.1"), Decimal(1))
        t += M
    return out


def series_for(m1, tf, start, end):
    aggs = {x: aggregate(m1, x) for x in AGGREGATED}
    return build(tf, m1, aggs, end, start=start)


# A week around the 2026-04-10/12 weekend (EDT): Thu 04-09 18:00 UTC → Tue 04-14 00:00 UTC
W0, W1 = utc(2026, 4, 9, 20, 0), utc(2026, 4, 14, 0, 0)
WEEKEND = (utc(2026, 4, 10, 21, 0), utc(2026, 4, 12, 22, 0))


def weekend_minutes():
    t, out = WEEKEND[0], []
    while t < WEEKEND[1]:
        out.append(t)
        t += M
    return out


# --- series construction, closures, DST ----------------------------------------------------------------------------


def test_closed_buckets_are_omitted_and_open_ones_kept_including_dst_boundaries():
    m1 = minutes(utc(2026, 2, 26, 20), utc(2026, 3, 10, 0))
    s = series_for(m1, Timeframe.M15, utc(2026, 2, 26, 20), utc(2026, 3, 10, 0))
    opens = {e.opened_at for e in s.entries}
    assert all(closed(o) is None for o in opens)
    # EST weekend 02-27 22:00 → 03-01 23:00 UTC; DST weekend 03-06 21:00 (EST 22:00!) → 03-08 22:00 UTC (EDT)
    assert utc(2026, 2, 27, 21, 45) in opens and utc(2026, 2, 27, 22, 0) not in opens
    assert utc(2026, 3, 1, 22, 45) not in opens and utc(2026, 3, 1, 23, 0) in opens
    assert utc(2026, 3, 6, 21, 45) in opens and utc(2026, 3, 6, 22, 0) not in opens  # still EST on Friday 03-06
    assert utc(2026, 3, 8, 21, 45) not in opens and utc(2026, 3, 8, 22, 0) in opens  # EDT reopen on the DST Sunday
    assert utc(2026, 3, 9, 21, 0) not in opens and utc(2026, 3, 9, 22, 0) in opens  # EDT daily break 21–22 UTC


def test_indicators_continue_across_a_scheduled_closure_and_ignore_weekend_prices():
    base = minutes(W0, W1)
    altered = dict(base)
    for t in weekend_minutes():  # wild weekend prices: must not matter for any non-mixed bucket
        p = Decimal(9000)
        altered[t] = Bar(Timeframe.M1, t, p, p + 50, p - 50, p, Decimal(99))
    for tf in (Timeframe.M15, Timeframe.H1):
        a, b = series_for(base, tf, W0, W1), series_for(altered, tf, W0, W1)
        assert [e.opened_at for e in a.entries] == [e.opened_at for e in b.entries]
        assert not a.invalid()
        assert atr_as_of(a) == atr_as_of(b) and ema_at(a) == ema_at(b)
        reopen = utc(2026, 4, 12, 22, 0)
        assert atr_as_of(a)[reopen] is not None  # no restart at the closure: Friday's bars carry the ATR
        friday_last = max(e.opened_at for e in a.entries if e.opened_at < WEEKEND[0])
        prev = a.entries[a.index_of(reopen) - 1]
        assert prev.opened_at == friday_last  # the first session bar after the reopen follows Friday's last


def test_mixed_4h_bucket_is_an_ordinary_input_built_from_all_its_minutes():
    base = minutes(W0, W1)
    s = series_for(base, Timeframe.H4, W0, W1)
    mixed = {e.opened_at for e in s.entries if e.mixed}
    assert utc(2026, 4, 10, 20, 0) in mixed and utc(2026, 4, 12, 20, 0) in mixed  # Friday close, Sunday reopen
    assert utc(2026, 4, 9, 20, 0) in mixed  # weekday 20:00 holds the 21–22 UTC daily break
    assert utc(2026, 4, 11, 0, 0) not in {e.opened_at for e in s.entries}  # wholly closed Saturday bucket omitted
    # rule: its closed minutes are part of the bar (not generalised exclusion)
    altered = dict(base)
    t = utc(2026, 4, 10, 22, 0)
    altered[t] = Bar(Timeframe.M1, t, Decimal(9000), Decimal(9001), Decimal(8999), Decimal(9000), Decimal(1))
    a = series_for(altered, Timeframe.H4, W0, W1)
    assert a.entries[a.index_of(utc(2026, 4, 10, 20, 0))].bar.high == Decimal(9001)


def test_a_missing_minute_in_the_closed_part_of_a_mixed_bucket_invalidates_it():
    m1 = minutes(W0, W1, skip=(utc(2026, 4, 12, 21, 30),))  # Sunday, closed part of the 20:00 4H bucket
    s = series_for(m1, Timeframe.H4, W0, W1)
    [bad] = s.invalid()
    assert bad.opened_at == utc(2026, 4, 12, 20, 0) and bad.mixed
    assert not series_for(m1, Timeframe.H1, W0, W1).invalid()  # the 21:00 1H bucket is wholly closed: omitted


# --- open-market gaps are strict -------------------------------------------------------------------------------------


def test_open_market_missing_minute_invalidates_and_restarts_everything():
    gap = utc(2026, 4, 13, 10, 7)  # Monday, open market
    m1 = minutes(W0, W1, skip=(gap,))
    s = series_for(m1, Timeframe.M15, W0, W1)
    [bad] = s.invalid()
    assert bad.opened_at == utc(2026, 4, 13, 10, 0)
    atr, ema = atr_as_of(s), ema_at(s)
    after = [e.opened_at for e in s.entries if e.opened_at > bad.opened_at]
    assert all(atr[o] is None for o in after[:15]) and atr[after[15]] is not None  # restart: 15 bars before use
    assert all(ema[o] is None for o in after[:49]) and ema[after[49]] is not None
    for w in swings(s):  # no swing window spans the invalid entry
        i, b = s.index_of(w.opened_at), s.index_of(bad.opened_at)
        assert abs(i - b) > 2
    m1_series = series_for(m1, Timeframe.M1, W0, W1)
    out = lc.taken(m1_series, Decimal(10000), lc.BUY_SIDE, utc(2026, 4, 13, 10, 0))  # level never reached …
    assert out.kind == lc.GAP and out.at == gap + M  # … but the gap makes the outcome unknowable


def test_structure_resets_at_an_invalid_entry():
    entries = _entries([10, 12, 15, 12, 10, 8, 10, 13, 17], tf=Timeframe.H1)
    entries.insert(5, Entry(Timeframe.H1, entries[4].opened_at + Timeframe.H1.delta, None))
    entries = _reindex(entries, Timeframe.H1)
    tl = structure(SessionSeries(Timeframe.H1, entries))
    assert any(e.kind == RESET and e.states == ALL for e in tl.events)


# --- lifecycle across closures --------------------------------------------------------------------------------------


def _m1_with(levels: dict, start=W0, end=W1):
    """Minutes whose high/low are pinned at given instants: {t: (low, high)}."""
    m1 = minutes(start, end)
    for t, (lo, hi) in levels.items():
        m1[t] = Bar(Timeframe.M1, t, lo, hi, lo, lo, Decimal(1))
    return m1


LEVEL = Decimal(5000)  # far above the saw-tooth prices


@pytest.mark.parametrize("weekend_high, reopen_high, expected", [
    (Decimal(5010), Decimal(5005), utc(2026, 4, 12, 22, 1)),  # still beyond at the first open minute → taken then
    (Decimal(5010), Decimal(4000), None),  # back below by the reopen → not taken (weekend excursion invisible)
])
def test_level_crossed_during_a_closure_is_taken_at_the_first_open_minute_still_beyond(weekend_high, reopen_high,
                                                                                         expected):
    reopen = utc(2026, 4, 12, 22, 0)
    pins = {t: (Decimal(4990), weekend_high) for t in weekend_minutes()}
    pins[reopen] = (Decimal(4000), reopen_high)
    m1 = series_for(_m1_with(pins), Timeframe.M1, W0, W1)
    out = lc.taken(m1, LEVEL, lc.BUY_SIDE, utc(2026, 4, 10, 12, 0))
    assert (out.at if out else None) == expected


def test_take_boundaries_at_the_friday_close_and_sunday_reopen():
    last_open, first_closed = utc(2026, 4, 10, 20, 59), utc(2026, 4, 10, 21, 0)  # 16:59 / 17:00 New York (EDT)
    m1 = series_for(_m1_with({last_open: (Decimal(4000), Decimal(5001))}), Timeframe.M1, W0, W1)
    assert lc.taken(m1, LEVEL, lc.BUY_SIDE, W0).at == utc(2026, 4, 10, 21, 0)  # 16:59 minute counts, closes 17:00
    m1 = series_for(_m1_with({first_closed: (Decimal(4000), Decimal(5001))}), Timeframe.M1, W0, W1)
    assert lc.taken(m1, LEVEL, lc.BUY_SIDE, W0) is None  # 17:00 minute is closed: invisible
    pre, at = utc(2026, 4, 12, 21, 59), utc(2026, 4, 12, 22, 0)  # 17:59 closed / 18:00 open
    m1 = series_for(_m1_with({pre: (Decimal(4000), Decimal(5001))}), Timeframe.M1, W0, W1)
    assert lc.taken(m1, LEVEL, lc.BUY_SIDE, W0) is None
    m1 = series_for(_m1_with({at: (Decimal(4000), Decimal(5001))}), Timeframe.M1, W0, W1)
    assert lc.taken(m1, LEVEL, lc.BUY_SIDE, W0).at == utc(2026, 4, 12, 22, 1)
    m1 = series_for(_m1_with({at: (Decimal(3000), Decimal(4000))}), Timeframe.M1, W0, W1)
    assert lc.taken(m1, Decimal(3001), lc.SELL_SIDE, W0).at == utc(2026, 4, 12, 22, 1)  # sell-side mirror


def test_poi_touch_invalidation_age_and_window_across_a_closure():
    weekend_touch = {t: (Decimal(4950), Decimal(4960)) for t in weekend_minutes()}
    m1_bars = _m1_with(weekend_touch)
    m1 = series_for(m1_bars, Timeframe.M1, W0, W1)
    zone_top, zone_bottom = Decimal(4970), Decimal(4940)
    assert lc.touched(m1, zone_top, zone_bottom, utc(2026, 4, 10, 12, 0)) is None  # weekend touch invisible
    s15 = series_for(m1_bars, Timeframe.M15, W0, W1)
    # bullish zone above all session closes → invalidated by the first session close below its bottom, never by
    # a weekend bucket (not in the series)
    out = lc.invalidated(s15, zone_top, zone_bottom, True, utc(2026, 4, 10, 20, 30))
    assert out.at == utc(2026, 4, 10, 20, 45)
    out = lc.invalidated(s15, zone_top, zone_bottom, True, utc(2026, 4, 10, 21, 0))
    assert out.at == utc(2026, 4, 12, 22, 15)  # first session 15M close after the reopen
    # age counts session bars only: the closure does not age a fact
    assert lc.age_bars(s15, utc(2026, 4, 10, 20, 0), utc(2026, 4, 12, 22, 30)) == 6  # 4 Friday + 2 Sunday
    assert lc.open_minutes(utc(2026, 4, 10, 20, 0), utc(2026, 4, 12, 23, 0)) == 120  # 60 Fri + 60 Sun


# --- structure state and swing confirmation causality ---------------------------------------------------------------


def _entries(highs, tf=Timeframe.H1, start=utc(2026, 4, 13, 0, 0)):
    out = []
    for i, h in enumerate(highs):
        h = Decimal(h)
        out.append(Entry(tf, start + tf.delta * i, Bar(tf, start + tf.delta * i, h - 1, h, h - 2, h - 1, Decimal(1))))
    return out


def _reindex(entries, tf):
    start = entries[0].opened_at
    return [Entry(tf, start + tf.delta * i, None if e.bar is None else
                  Bar(tf, start + tf.delta * i, *e.bar.ohlc, e.bar.volume)) for i, e in enumerate(entries)]


def test_swing_confirmed_only_at_the_close_of_bar_i_plus_k():
    s = SessionSeries(Timeframe.H1, _entries([10, 12, 15, 12, 11, 13]))
    [hi] = [w for w in swings(s) if w.kind == HIGH]
    assert hi.price == Decimal(15) and hi.confirmed_at == s.entries[4].closes_at
    assert not [w for w in swings(SessionSeries(Timeframe.H1, s.entries[:4])) if w.kind == HIGH]  # bar i+2 missing


def test_plateau_gives_one_pivot_at_its_rightmost_bar():
    s = SessionSeries(Timeframe.H1, _entries([10, 12, 15, 15, 12, 11, 9]))
    [hi] = [w for w in swings(s) if w.kind == HIGH]
    assert hi.opened_at == s.entries[3].opened_at


def test_state_is_a_set_until_two_breaks_agree():
    # swing high 15 (bar 2), swing low (bar 5, low 6), then closes above 15, new high, pullback, above again
    highs = [10, 12, 15, 12, 10, 8, 10, 13, 17, 20, 18, 16, 15, 17, 22, 25]
    s = SessionSeries(Timeframe.H1, _entries(highs))
    tl = structure(s)
    ups = [e for e in tl.events if e.kind == UP]
    assert ups[0].states == frozenset({BULLISH, "TRANSITION_UP"})
    assert len(ups) >= 2 and ups[1].states == frozenset({BULLISH})
    assert tl.first_known() == ups[1].at
    for e in tl.events:  # causality: each event at the close of an entry, after its reference confirmed
        assert e.at in {x.closes_at for x in s.entries}


def test_up_then_down_stays_ambiguous_then_resolves():
    highs = [10, 12, 15, 12, 10, 8, 10, 13, 17, 20, 18, 16, 14, 12, 10, 6, 5, 4, 6, 5, 3, 2, 1]
    tl = structure(SessionSeries(Timeframe.H1, _entries(highs)))
    kinds = [e.kind for e in tl.events]
    assert UP in kinds and DOWN in kinds
    first_down = next(e for e in tl.events if e.kind == DOWN)
    assert first_down.states == frozenset({TRANSITION_DOWN, BEARISH})


def test_structure_and_indicators_are_truncation_invariant():
    m1 = minutes(W0, W1)
    full = series_for(m1, Timeframe.H1, W0, W1)
    cut = utc(2026, 4, 13, 12, 0)
    short = series_for({t: b for t, b in m1.items() if t < cut}, Timeframe.H1, W0, cut)
    a, b = structure(full), structure(short)
    assert [e for e in a.events if e.at <= cut] == b.events
    atr_f, atr_s = atr_as_of(full), atr_as_of(short)
    assert all(atr_f[o] == v for o, v in atr_s.items())


# --- January cut, no future data, no synthetic prices -----------------------------------------------------------------


def test_history_cut_isolation():
    start, end = utc(2026, 1, 16, 0, 0), utc(2026, 1, 21, 0, 0)
    base = minutes(start, end)
    tampered = {t: (Bar(Timeframe.M1, t, Decimal(1), Decimal(2), Decimal(1), Decimal(1), Decimal(1))
                    if t < HISTORY_START else b) for t, b in base.items()}
    for tf in (Timeframe.M1, Timeframe.M15, Timeframe.H4):
        a = series_for(base, tf, HISTORY_START, end)
        b = series_for(tampered, tf, HISTORY_START, end)
        assert a.entries[0].opened_at >= HISTORY_START
        assert [(e.opened_at, e.bar) for e in a.entries] == [(e.opened_at, e.bar) for e in b.entries]
        assert atr_as_of(a) == atr_as_of(b) and structure(a).events == structure(b).events


def test_upto_exposes_only_closed_entries_and_bars_are_the_aggregation_objects():
    m1 = minutes(W0, W1)
    aggs = {x: aggregate(m1, x) for x in AGGREGATED}
    s = build(Timeframe.M15, m1, aggs, W1, start=W0)
    for t in (utc(2026, 4, 13, 10, 14, 59), utc(2026, 4, 13, 10, 15)):
        assert all(e.closes_at <= t for e in s.upto(t))
    assert s.upto(utc(2026, 4, 13, 10, 15))[-1].opened_at == utc(2026, 4, 13, 10, 0)
    assert all(e.bar is aggs[Timeframe.M15].bars[e.opened_at] for e in s.entries)  # nothing synthesised


# --- exclusion counts, denominators, 2% gate --------------------------------------------------------------------------


def test_exclusion_counts_denominators_and_the_two_percent_gate(monkeypatch):
    a, b = utc(2026, 4, 13, 0, 0), utc(2026, 4, 14, 0, 0)  # Monday: 480 instants, 20 closed (21:00–22:00 UTC)
    excluded = {a + Timeframe.M3.delta * k for k in range(1, 10)}  # 9 instants

    def fake(t, *args):
        return None if closed(t) else (["HTF_STATE_UNKNOWN_4H"] if t in excluded else [])

    monkeypatch.setattr(gate_lq02, "evaluability", fake)
    r = gate_lq02.period_counts(a, b)
    assert r["decision_instants"] == 480 and r["closed_window_instants"] == 20 and r["open_market_instants"] == 460
    assert r["unevaluable"] == 9 and r["pct_of_open_market"] == "1.96" and r["pct_of_all"] == "1.88"
    assert r["passes_2pct"] is True
    excluded.add(a + Timeframe.M3.delta * 10)
    r = gate_lq02.period_counts(a, b)
    assert r["pct_of_open_market"] == "2.17" and r["passes_2pct"] is False
    assert r["first_reason"] == {"HTF_STATE_UNKNOWN_4H": 10}


def test_evaluability_counts_the_htf_fact_set_and_state_requirements():
    m1 = minutes(W0, W1)
    aggs = {x: aggregate(m1, x) for x in AGGREGATED}
    series = {tf: build(tf, m1, aggs, W1, start=W0) for tf in (Timeframe.M1, *AGGREGATED)}
    clocks = {tf: gate_lq02.Clock.of(s) for tf, s in series.items()}
    monkey_start = W0
    reasons = _evaluate_with_start(utc(2026, 4, 13, 12, 0), series, clocks, monkey_start)
    assert "HTF_FACTS_INCOMPLETE_4H" in reasons and "HTF_FACTS_INCOMPLETE_1H" in reasons
    assert gate_lq02.evaluability(utc(2026, 4, 10, 22, 0), series, clocks, [], structure(series[Timeframe.H4])) is None


def _evaluate_with_start(t, series, clocks, start):
    import bots.tradegenome_sentinel.data.gate_lq02 as g

    original = g.HISTORY_START
    g.HISTORY_START = start
    try:
        return g.evaluability(t, series, clocks, [], structure(series[Timeframe.H4]))
    finally:
        g.HISTORY_START = original


def test_lq02_periods_are_contiguous_and_development_opens_after_every_warmup_milestone():
    p = gate_lq02.PERIODS
    assert p["development"][0].astimezone(UTC) == utc(2026, 2, 18, 18, 30)  # 2026-02-19 00:00 IST
    assert p["warm-up"][0] == HISTORY_START
    end = utc(2026, 10, 10, 11, 44)
    ok = gate_lq02.period_checks(p, end, {"4H_fact_set_complete_utc": "2026-02-18T16:00:00+00:00"})
    assert all(v for v in ok.values() if isinstance(v, bool))
    late = gate_lq02.period_checks(p, end, {"4H_fact_set_complete_utc": "2026-02-18T18:31:00+00:00"})
    assert late["development_starts_after_all_warmup"] is False
    overlap = dict(p, validation=(utc(2026, 6, 23, 0, 0), p["validation"][1]))
    assert gate_lq02.period_checks(overlap, end, {})["contiguous_no_overlap"] is False
