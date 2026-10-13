from datetime import timedelta
from decimal import Decimal

import pytest
from helpers import MINUTE, T0, minute_bar, minutes

from bots.tradegenome_sentinel.data.asof import FormingBar, MarketData
from bots.tradegenome_sentinel.data.bars import AGGREGATED, Bar, Timeframe

DAY = 24 * 60
CUTS = [T0 + timedelta(minutes=m, seconds=s) for m in (0, 1, 3, 59, 60, 61, 239, 240, 241, 727, 1439)
        for s in (0, 1, 59)]


@pytest.fixture(scope="module")
def data():
    return MarketData(minutes(DAY))


@pytest.mark.parametrize("tf", (Timeframe.M1, *AGGREGATED))
def test_completed_never_contains_a_bar_closing_after_t(data, tf):
    for t in CUTS:
        bars = data.as_of(t).completed(tf)
        assert all(b.closes_at <= t for b in bars)
        expected = int((t - T0) / tf.delta)  # complete buckets fully closed by t
        assert len(bars) == expected, (tf, t)


def test_exact_close_boundary(data):
    close = T0 + timedelta(minutes=15)
    assert data.as_of(close).last(Timeframe.M15)[0].opened_at == T0
    assert data.as_of(close - timedelta(seconds=1)).completed(Timeframe.M15) == ()


def test_htf_bars_visible_only_when_closed(data):
    v = data.as_of(T0 + timedelta(hours=10, minutes=47))
    assert v.last(Timeframe.H4)[0].opened_at == T0 + timedelta(hours=4)  # 08:00 bucket still forming
    assert v.last(Timeframe.H1)[0].opened_at == T0 + timedelta(hours=9)
    assert v.last(Timeframe.M15)[0].opened_at == T0 + timedelta(hours=10, minutes=30)


def test_forming_is_a_separate_type_from_closed_minutes_only(data):
    t = T0 + timedelta(hours=10, minutes=47, seconds=30)
    f = data.as_of(t).forming(Timeframe.H4)
    assert isinstance(f, FormingBar) and not isinstance(f, Bar)
    start = 8 * 60
    closed = 167  # 08:00 .. 10:46 closed; 10:47 still open at 10:47:30
    assert f.opened_at == T0 + timedelta(hours=8) and f.minutes_closed == closed and f.complete_so_far
    assert f.open == minute_bar(start).open and f.close == minute_bar(start + closed - 1).close
    assert f.high == minute_bar(start + closed - 1).high
    assert f.volume == Decimal("1.001") * closed


def test_forming_none_on_boundary_and_for_1m(data):
    assert data.as_of(T0 + timedelta(hours=4)).forming(Timeframe.H4) is None
    assert data.as_of(T0 + timedelta(minutes=5, seconds=10)).forming(Timeframe.M1) is None


def test_forming_reports_a_hole():
    d = MarketData(minutes(60, skip=(2,)))
    f = d.as_of(T0 + timedelta(minutes=10)).forming(Timeframe.H1)
    assert f.minutes_closed == 10 and f.minutes_present == 9 and not f.complete_so_far


def test_future_data_cannot_change_a_past_view():
    base = minutes(DAY)
    changed = dict(base)
    cut = T0 + timedelta(hours=10, minutes=47)
    for t in list(changed):
        if t + MINUTE > cut:
            b = changed[t]
            changed[t] = Bar(b.tf, b.opened_at, b.open + 50, b.high + 90, b.low - 90, b.close - 50, Decimal(7))
    a, b = MarketData(base).as_of(cut), MarketData(changed).as_of(cut)
    for tf in (Timeframe.M1, *AGGREGATED):
        assert a.completed(tf) == b.completed(tf)
        assert a.forming(tf) == b.forming(tf)


def test_truncated_input_gives_identical_views():
    full, short = MarketData(minutes(DAY)), MarketData(minutes(11 * 60))
    for t in CUTS:
        if t <= T0 + timedelta(hours=11):
            for tf in (Timeframe.M1, *AGGREGATED):
                assert full.as_of(t).completed(tf) == short.as_of(t).completed(tf)


def test_view_requires_utc(data):
    with pytest.raises(ValueError):
        data.as_of(T0.replace(tzinfo=None))
