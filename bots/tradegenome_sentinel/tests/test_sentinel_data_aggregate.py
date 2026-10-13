from datetime import datetime, timedelta
from decimal import Decimal

import pytest
from helpers import MINUTE, T0, minute_bar, minutes

from bots.tradegenome_sentinel.data.aggregate import LEADING, MISSING, TRAILING, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, IST, UTC, Bar, Timeframe, bucket_open, is_aligned


@pytest.mark.parametrize("tf", AGGREGATED)
def test_bucket_open_is_epoch_aligned(tf):
    t = datetime(2026, 5, 13, 10, 47, 31, tzinfo=UTC)
    start = bucket_open(t, tf)
    assert is_aligned(start, tf)
    assert start <= t < start + tf.delta


def test_bucket_boundaries_in_utc_and_ist():
    t = datetime(2026, 5, 13, 10, 47, tzinfo=UTC)
    assert bucket_open(t, Timeframe.M3) == datetime(2026, 5, 13, 10, 45, tzinfo=UTC)
    assert bucket_open(t, Timeframe.M5) == datetime(2026, 5, 13, 10, 45, tzinfo=UTC)
    assert bucket_open(t, Timeframe.M15) == datetime(2026, 5, 13, 10, 45, tzinfo=UTC)
    assert bucket_open(t, Timeframe.H1) == datetime(2026, 5, 13, 10, 0, tzinfo=UTC)
    assert bucket_open(t, Timeframe.H4) == datetime(2026, 5, 13, 8, 0, tzinfo=UTC)
    # 1H opens at :30 IST and 4H at 01:30, 05:30, ... IST (the CoinDCX chart's own boundaries)
    assert bucket_open(t, Timeframe.H1).astimezone(IST).minute == 30
    assert bucket_open(t, Timeframe.H4).astimezone(IST).strftime("%H:%M") == "13:30"
    # an instant exactly on a boundary opens that bucket
    assert bucket_open(datetime(2026, 5, 13, 12, 0, tzinfo=UTC), Timeframe.H4) == datetime(2026, 5, 13, 12, 0, tzinfo=UTC)


def test_bar_requires_utc():
    with pytest.raises(ValueError):
        Bar(Timeframe.M1, datetime(2026, 3, 2), Decimal(1), Decimal(1), Decimal(1), Decimal(1), None)
    with pytest.raises(ValueError):
        Bar(Timeframe.M1, datetime(2026, 3, 2, tzinfo=IST), Decimal(1), Decimal(1), Decimal(1), Decimal(1), None)


@pytest.mark.parametrize("tf", AGGREGATED)
def test_complete_buckets_are_exact_aggregates(tf):
    n = tf.minutes * 3
    agg = aggregate(minutes(n), tf)
    assert len(agg.bars) == 3 and not agg.incomplete
    for k, (start, bar) in enumerate(agg.bars.items()):
        first, last = k * tf.minutes, (k + 1) * tf.minutes - 1
        assert start == T0 + MINUTE * first and bar.tf is tf
        assert bar.open == minute_bar(first).open
        assert bar.close == minute_bar(last).close
        assert bar.high == max(minute_bar(i).high for i in range(first, last + 1))
        assert bar.low == min(minute_bar(i).low for i in range(first, last + 1))
        assert bar.volume == Decimal("1.001") * tf.minutes  # exact Decimal sum
        assert bar.closes_at == start + tf.delta


@pytest.mark.parametrize("tf", AGGREGATED)
def test_a_missing_minute_makes_its_bucket_incomplete_and_nothing_is_filled(tf):
    hole = tf.minutes + 1  # inside the second bucket
    agg = aggregate(minutes(tf.minutes * 3, skip=(hole,)), tf)
    second = T0 + tf.delta
    assert second not in agg.bars
    assert list(agg.bars) == [T0, T0 + tf.delta * 2]
    [inc] = agg.incomplete
    assert inc.opened_at == second and inc.reason == MISSING
    assert inc.missing == (T0 + MINUTE * hole,) and inc.present == tf.minutes - 1
    assert agg.invalid_opens() == [second]


def test_whole_bucket_missing_is_reported():
    m = minutes(45, skip=tuple(range(15, 30)))
    agg = aggregate(m, Timeframe.M15)
    [inc] = agg.incomplete
    assert inc.opened_at == T0 + timedelta(minutes=15) and inc.present == 0 and len(inc.missing) == 15


def test_leading_and_trailing_partial_buckets_are_not_built():
    start = T0 + MINUTE * 7  # data starts mid-bucket and ends mid-bucket
    m = {b.opened_at: b for b in (minute_bar(i) for i in range(7, 37))}
    agg = aggregate(m, Timeframe.M15)
    assert list(agg.bars) == [T0 + timedelta(minutes=15)]
    reasons = {i.opened_at: i.reason for i in agg.incomplete}
    assert reasons == {T0: LEADING, T0 + timedelta(minutes=30): TRAILING}
    assert agg.invalid_opens() == []
    assert start == T0 + MINUTE * 7


def test_unknown_volume_propagates_and_is_never_guessed():
    m = minutes(15)
    m[T0 + MINUTE * 3] = minute_bar(3, volume=None)
    [bar] = aggregate(m, Timeframe.M15).bars.values()
    assert bar.volume is None


def test_aggregation_does_not_modify_input():
    m = minutes(30)
    snapshot = dict(m)
    aggregate(m, Timeframe.M15)
    assert m == snapshot
