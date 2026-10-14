"""lq-0.5: 1H / 4H zone facts (FVG, order block) with lifecycle, and regime-0.2 two-way ranging
(01_DEFINITIONS_LQ_0_5.md). Deterministic hand-built prices only."""
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts import zones as zn
from bots.tradegenome_sentinel.facts.regime import REGIME_01, REGIME_02, regime
from bots.tradegenome_sentinel.state.structure import DOWN, UP, structure
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

D = Decimal
H0 = utc(2026, 4, 13, 0, 0)
BASE = [(99, 100, 97, 99)] * 16  # TR 3 → ATR 3 once 14 true ranges are in
GAP_UP = [(99, 100, 97, 99), (100, 108, "99.5", "107.5"), (107, 109, 102, 108)]  # bullish FVG 100–102, middle bar displaced


def h1(rows):
    out = []
    for n, (o, h, l, c) in enumerate(rows):
        t = H0 + Timeframe.H1.delta * n
        out.append(Entry(Timeframe.H1, t, Bar(Timeframe.H1, t, D(str(o)), D(str(h)), D(str(l)), D(str(c)), D(1))))
    return SessionSeries(Timeframe.H1, out)


def m1(start, n, price=D(108), pins=None):
    out = []
    for k in range(n):
        t = start + M * k
        lo = (pins or {}).get(k, price)
        out.append(Entry(Timeframe.M1, t, Bar(Timeframe.M1, t, price, price, lo, price, D(1))))
    return SessionSeries(Timeframe.M1, out)


def fvg_of(rows):
    return [f for f, _ in zn._fvgs(h1(rows))]


def kinds(f):
    return [(e.kind, e.at) for e in f.events]


CONFIRMED = H0 + Timeframe.H1.delta * 19  # close of the third gap bar (index 18)


def test_qualified_bullish_fvg_is_formed_at_the_middle_bar_and_confirmed_at_the_third_close():
    [f] = fvg_of(BASE + GAP_UP)
    assert (f.kind, f.side, f.attributes["bottom"], f.attributes["top"], f.price) == ("fvg", "bull", "100", "102", D(101))
    assert f.formed_at == H0 + Timeframe.H1.delta * 17 and f.confirmed_at == CONFIRMED
    assert f.attributes["atr"] == "3" and f.attributes["spans_closure"] is False


def test_small_or_undisplaced_gaps_are_not_created():
    assert fvg_of(BASE + [(99, 100, 97, 99), (100, 108, "99.5", "107.5"), (107, 109, "100.3", 108)]) == []  # 0.3 < 0.45
    assert fvg_of(BASE + [(99, 100, 97, 99), (101, 108, "99.5", 102), (107, 109, 102, 108)]) == []  # body 1 < 4.25
    assert fvg_of(BASE[:10] + GAP_UP) == []  # ATR warm-up


def test_touch_ce_fill_then_invalid_on_the_own_timeframe_close():
    own = h1(BASE + GAP_UP + [(108, 108, 105, 106), (106, 106, 99, "99.5")])  # index 20 closes 99.5 < 100
    [f] = [f for f, _ in zn._fvgs(own)]
    mins = m1(CONFIRMED, 120, pins={10: D("101.5"), 20: D("100.9"), 30: D("99.99")})
    zn.zone_lifecycle(f, own, mins)
    at = lambda k: CONFIRMED + M * (k + 1)  # noqa: E731
    assert kinds(f) == [("touch", at(10)), ("ce", at(20)), ("fill", at(30)), ("invalid", H0 + Timeframe.H1.delta * 21)]
    assert f.state_at(at(25)) == "touched" and f.state_at(H0 + Timeframe.H1.delta * 21) == "invalidated"


def test_usable_window_ends_480_open_minutes_after_the_first_touch():
    own = h1(BASE + GAP_UP + [(108, 108, 105, 106)] * 3)
    [f] = [f for f, _ in zn._fvgs(own)]
    zn.zone_lifecycle(f, own, m1(CONFIRMED, 600, pins={10: D("101.5")}))
    assert kinds(f) == [("touch", CONFIRMED + M * 11), ("mitigated", CONFIRMED + M * 491)]
    assert f.state_at(CONFIRMED + M * 491) == "mitigated"


def test_untouched_zone_expires_after_120_own_bars_and_stays_open_when_data_ends_first():
    own = h1(BASE + GAP_UP + [(108, 108, 105, 106)] * 125)
    [f] = [f for f, _ in zn._fvgs(own)]
    zn.zone_lifecycle(f, own, m1(CONFIRMED, 130 * 60))
    assert kinds(f) == [("expired", CONFIRMED + Timeframe.H1.delta * 120)]
    [g] = [f for f, _ in zn._fvgs(own)]
    zn.zone_lifecycle(g, own, m1(CONFIRMED, 60))
    assert g.events == []


def test_gap_before_the_touch_drops_the_zone():
    own = h1(BASE + GAP_UP + [(108, 108, 105, 106)] * 3)
    [f] = [f for f, _ in zn._fvgs(own)]
    mins = m1(CONFIRMED, 120, pins={30: D("101.5")})
    mins.entries[5] = Entry(Timeframe.M1, mins.entries[5].opened_at, None)
    zn.zone_lifecycle(f, own, SessionSeries(Timeframe.M1, mins.entries))
    assert kinds(f) == [("gap", CONFIRMED + M * 6)]


# --- order blocks, regime-0.2 and point in time, on deterministic irregular prices ------------------------------------

START, END = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)


def test_every_order_block_follows_the_rules():
    s = series_from(noisy(START, END), START, END)[Timeframe.M15]
    fvgs = zn._fvgs(s)
    obs = zn._order_blocks(s, fvgs)
    assert obs and fvgs
    breaks = {e.at: e for e in structure(s).events if e.kind in (UP, DOWN)}
    by_id = {f.id: (f, i) for f, i in fvgs}
    index = {e.opened_at: n for n, e in enumerate(s.entries)}
    for ob in obs:
        ev = breaks[ob.confirmed_at]
        assert (ev.kind == UP) == (ob.side == "bull")
        candle = s.entries[index[ob.formed_at]].bar
        assert (candle.close < candle.open) if ob.side == "bull" else (candle.close > candle.open)
        assert (D(ob.attributes["top"]), D(ob.attributes["bottom"])) == (candle.high, candle.low)
        fvg, i = by_id[ob.derived_from[0]]
        assert fvg.side == ob.side and fvg.confirmed_at <= ob.confirmed_at
        o = index[datetime.fromisoformat(ob.attributes["leg_origin"])]
        assert o - zn.OB_SEARCH_BARS <= index[ob.formed_at] <= o
        assert o <= i - 1 and i + 1 <= index[ob.confirmed_at - s.tf.delta]
    assert len({(o.side, o.formed_at) for o in obs}) == len(obs)


def test_regime_02_only_adds_ranging_labels():
    full = series_from(noisy(START, END), START, END)
    added = 0
    for tf in (Timeframe.M15, Timeframe.H1):
        a, b = regime(full[tf], REGIME_01), regime(full[tf], REGIME_02)
        assert [(r.at, r.structure, r.volatility, r.atr) for r in a] == [(r.at, r.structure, r.volatility, r.atr) for r in b]
        for x, y in zip(a, b):
            assert x.label == y.label or y.label == "ranging"
            added += x.label != y.label
    assert added > 0


def _signature(facts, cut):
    return {(f.kind, f.tf, f.side, str(f.price), f.confirmed_at): [(e.kind, e.at) for e in f.events if e.at <= cut]
            for f in facts if f.confirmed_at <= cut}


def test_zone_facts_and_regime_02_are_truncation_invariant():
    data = noisy(START, END)
    full = series_from(data, START, END)
    full_zones = zn.zone_facts(full) + [f for f, _ in zn._fvgs(full[Timeframe.M15])]
    assert len(full_zones) > 10
    for cut in (utc(2026, 4, 9, 13, 7), utc(2026, 4, 14, 2, 0), utc(2026, 4, 16, 9, 41)):
        short = series_from({t: b for t, b in data.items() if t + M <= cut}, START, cut)
        got = zn.zone_facts(short) + [f for f, _ in zn._fvgs(short[Timeframe.M15])]
        assert _signature(got, cut) == _signature(full_zones, cut), cut
        for tf in (Timeframe.M15, Timeframe.H1):
            assert [r for r in regime(full[tf], REGIME_02) if r.at <= cut] == regime(short[tf], REGIME_02), (cut, tf)


def test_definitions_select_zones_and_regime_and_leave_earlier_versions_alone():
    for v in (definition.LQ02, definition.LQ03, definition.LQ04):
        with definition.active(v):
            assert not definition.zone_facts() and definition.regime_version() == REGIME_01
    with definition.active(definition.LQ05):
        assert definition.zone_facts() and definition.regime_version() == REGIME_02
        assert definition.sweep_fail_window() == 96
        assert definition.closed_trading_days() == definition.CLOSED_TRADING_DAYS[definition.LQ04]


def test_every_zone_event_is_after_confirmation():
    for f in zn.zone_facts(series_from(noisy(START, END), START, END)):
        assert all(e.at > f.confirmed_at for e in f.events)
        assert [e.at for e in f.events] == sorted(e.at for e in f.events)
        assert timedelta(0) < f.confirmed_at - f.formed_at
