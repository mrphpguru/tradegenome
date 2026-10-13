"""America/New_York across the 2026 DST transitions (2026-03-08 and 2026-11-01) and every session boundary."""
from datetime import date, datetime, timedelta

import pytest

from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.data.sessions import DAILY_BREAK, NEW_YORK, WEEKEND, bar_closed, closed, last_open_start, trading_day


def utc(*a):
    return datetime(*a, tzinfo=UTC)


def test_tzdata_is_available_and_dst_transitions_are_correct():
    # spring forward: 2026-03-08 02:00 EST -> 03:00 EDT (07:00 UTC)
    assert utc(2026, 3, 8, 6, 59).astimezone(NEW_YORK).strftime("%H:%M %Z") == "01:59 EST"
    assert utc(2026, 3, 8, 7, 0).astimezone(NEW_YORK).strftime("%H:%M %Z") == "03:00 EDT"
    # fall back: 2026-11-01 02:00 EDT -> 01:00 EST (06:00 UTC)
    assert utc(2026, 11, 1, 5, 59).astimezone(NEW_YORK).strftime("%H:%M %Z") == "01:59 EDT"
    assert utc(2026, 11, 1, 6, 0).astimezone(NEW_YORK).strftime("%H:%M %Z") == "01:00 EST"


@pytest.mark.parametrize("t, expected", [
    # Friday close: 17:00 NY = 22:00 UTC (EST, before 03-08) / 21:00 UTC (EDT)
    (utc(2026, 3, 6, 21, 59), None), (utc(2026, 3, 6, 22, 0), WEEKEND),
    (utc(2026, 4, 10, 20, 59), None), (utc(2026, 4, 10, 21, 0), WEEKEND),
    # Sunday reopen: 18:00 NY = 23:00 UTC (EST) / 22:00 UTC (EDT)
    (utc(2026, 1, 11, 22, 59), WEEKEND), (utc(2026, 1, 11, 23, 0), None),
    (utc(2026, 4, 12, 21, 59), WEEKEND), (utc(2026, 4, 12, 22, 0), None),
    # the DST weekend itself: Sunday 2026-03-08 reopens at 18:00 EDT = 22:00 UTC
    (utc(2026, 3, 8, 21, 59), WEEKEND), (utc(2026, 3, 8, 22, 0), None),
    # the fall-back weekend: Sunday 2026-11-01 reopens at 18:00 EST = 23:00 UTC
    (utc(2026, 11, 1, 22, 59), WEEKEND), (utc(2026, 11, 1, 23, 0), None),
    # daily break Mon–Thu 17:00–18:00 NY
    (utc(2026, 2, 3, 21, 59), None), (utc(2026, 2, 3, 22, 0), DAILY_BREAK), (utc(2026, 2, 3, 22, 59), DAILY_BREAK),
    (utc(2026, 2, 3, 23, 0), None),
    (utc(2026, 7, 16, 20, 59), None), (utc(2026, 7, 16, 21, 0), DAILY_BREAK), (utc(2026, 7, 16, 22, 0), None),
    # Saturday is closed all day
    (utc(2026, 6, 20, 12, 0), WEEKEND),
])
def test_session_boundaries(t, expected):
    assert closed(t) == expected


def test_the_four_missing_minutes_are_in_the_weekend():
    for t in (utc(2026, 4, 12, 18, 38), utc(2026, 6, 20, 22, 15), utc(2026, 7, 11, 20, 52), utc(2026, 7, 11, 21, 51)):
        assert closed(t) == WEEKEND


def test_whole_bars():
    assert bar_closed(utc(2026, 4, 12, 16, 0), Timeframe.H4) == WEEKEND
    assert bar_closed(utc(2026, 4, 12, 20, 0), Timeframe.H4) is None  # 20:00–24:00 UTC holds the 22:00 reopen
    assert bar_closed(utc(2026, 7, 16, 21, 0), Timeframe.H1) == DAILY_BREAK
    assert bar_closed(utc(2026, 7, 16, 20, 0), Timeframe.H4) is None


def test_session_start_and_trading_day():
    assert last_open_start(utc(2026, 4, 13, 9, 0)) == utc(2026, 4, 12, 22, 0)  # Monday morning: Sunday's open
    assert last_open_start(utc(2026, 4, 14, 9, 0)) == utc(2026, 4, 13, 22, 0)
    assert last_open_start(utc(2026, 1, 12, 9, 0)) == utc(2026, 1, 11, 23, 0)  # EST
    assert trading_day(utc(2026, 4, 12, 22, 30)) == date(2026, 4, 13)
    assert trading_day(utc(2026, 4, 13, 20, 59)) == date(2026, 4, 13)
    assert trading_day(utc(2026, 4, 13, 21, 30)) is None
    assert trading_day(utc(2026, 4, 13, 22, 0)) == date(2026, 4, 14)
    assert trading_day(utc(2026, 4, 13, 22, 0) - timedelta(seconds=1)) is None
