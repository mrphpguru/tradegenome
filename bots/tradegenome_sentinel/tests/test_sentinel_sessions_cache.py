"""sessions.closed() caches its answer per UTC hour (doc 96 B1, 2 Dec 2026). The cache must be exact: for every
definition version, every minute around every listed closed trading day and every New York DST change, and every
minute of a full sample month, the cached answer equals the direct calculation."""
from datetime import date, datetime, timedelta, timezone
from zoneinfo import ZoneInfo

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import sessions

UTC = timezone.utc
MIN = timedelta(minutes=1)


def _dst_days(years) -> list[date]:
    ny, out = ZoneInfo("America/New_York"), []
    for y in years:
        d, prev = date(y, 1, 1), None
        while d.year == y:
            off = datetime(d.year, d.month, d.day, 12, tzinfo=ny).utcoffset()
            if prev is not None and off != prev:
                out.append(d)
            prev, d = off, d + timedelta(days=1)
    return out


def _check(start: datetime, minutes: int) -> int:
    t, n = start, 0
    for _ in range(minutes):
        assert sessions.closed(t) == sessions._closed(t), (definition.current(), t)
        assert sessions.trading_day(t) == sessions._trading_day(t), (definition.current(), t)
        t += MIN
        n += 1
    return n


@pytest.mark.parametrize("version", sorted(definition.CLOSED_TRADING_DAYS))
def test_cached_closed_equals_the_direct_calculation_every_minute(version):
    sessions._BY_HOUR.clear()
    sessions._DAY_BY_HOUR.clear()
    with definition.active(version):
        days = sorted(set(definition.closed_trading_days()) | set(_dst_days(range(2025, 2028))))
        checked = 0
        for d in days:  # three days either side: the evening before, the day, the weekend it may join
            checked += _check(datetime(d.year, d.month, d.day, tzinfo=UTC) - timedelta(days=3), 6 * 24 * 60)
        checked += _check(datetime(2026, 3, 1, tzinfo=UTC), 31 * 24 * 60)  # a full month with the March DST change
    assert checked >= 31 * 24 * 60


def test_definitions_never_share_a_cached_answer():
    """The same hour under two definitions with different closed days is cached separately."""
    sessions._BY_HOUR.clear()
    versions = sorted(definition.CLOSED_TRADING_DAYS)
    for v in versions:
        with definition.active(v):
            for d in definition.closed_trading_days():
                t = datetime(d.year, d.month, d.day, 15, tzinfo=UTC)
                assert sessions.closed(t) == sessions._closed(t)
    keys_per_version = {v for _, v in sessions._BY_HOUR}
    assert keys_per_version <= set(versions)


def test_non_utc_input_is_still_refused():
    with pytest.raises(ValueError):
        sessions.closed(datetime(2026, 3, 1, 12))
