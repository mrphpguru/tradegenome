"""doc 103 step 1: the market calendar abstraction. CME (gold) is the default everywhere and IS data/sessions.py's own
code; another calendar, once active, answers every session question and the bar anchor; switching back restores CME."""
from datetime import date, datetime, timedelta, timezone

from bots.tradegenome_sentinel.data import bars, calendars, sessions
from bots.tradegenome_sentinel.data.bars import Timeframe

UTC = timezone.utc


class Fake(calendars.Calendar):
    key, anchors_bars = "fake", True

    def closed(self, t): return "fake_closed"
    def bar_closed(self, opened_at, tf): return "fake_bar"
    def trading_day(self, t): return date(2000, 1, 1)
    def last_open_start(self, t): return datetime(2000, 1, 1, tzinfo=UTC)
    def trading_day_close(self, d): return datetime(2000, 1, 2, tzinfo=UTC)
    def next_trading_day(self, d): return date(2000, 1, 3)
    def bucket_open(self, t, tf):  # hourly bars that start at :30, like a session anchored half past the hour
        return (t - timedelta(minutes=30)).replace(minute=0, second=0, microsecond=0) + timedelta(minutes=30)


T = datetime(2026, 12, 3, 14, 37, tzinfo=UTC)


def test_cme_is_the_default_and_is_the_sessions_modules_own_code():
    assert calendars.current() is calendars.CME and sessions._ACTIVE[0] is None and bars._ANCHOR[0] is None
    t = T
    for _ in range(3 * 24 * 60):  # three days of minutes, through a daily break
        assert calendars.CME.closed(t) == sessions.closed(t) == sessions._closed(t)
        assert calendars.CME.trading_day(t) == sessions.trading_day(t)
        t += timedelta(minutes=1)
    assert calendars.CME.bucket_open(T, Timeframe.H1) == bars.bucket_open(T, Timeframe.H1) == datetime(2026, 12, 3, 14, tzinfo=UTC)
    assert calendars.CME.next_trading_day(date(2026, 12, 4)) == sessions.next_trading_day(date(2026, 12, 4)) == date(2026, 12, 7)


def test_an_active_calendar_answers_everything_and_the_previous_one_returns():
    fake = Fake()
    before = (sessions.closed(T), sessions.trading_day(T), bars.bucket_open(T, Timeframe.H1))
    with calendars.active(fake):
        assert calendars.current() is fake
        assert sessions.closed(T) == "fake_closed" and sessions.bar_closed(T, Timeframe.M5) == "fake_bar"
        assert sessions.trading_day(T) == date(2000, 1, 1) and sessions.next_trading_day(date(2026, 1, 1)) == date(2000, 1, 3)
        assert sessions.last_open_start(T).year == 2000 and sessions.trading_day_close(date(2026, 1, 1)).day == 2
        assert bars.bucket_open(T, Timeframe.H1) == datetime(2026, 12, 3, 14, 30, tzinfo=UTC)
        assert bars.is_aligned(datetime(2026, 12, 3, 14, 30, tzinfo=UTC), Timeframe.H1)
        # CME's own answers stay reachable inside another calendar's block
        assert calendars.CME.closed(T) == before[0] and calendars.CME.bucket_open(T, Timeframe.H1) == before[2]
        assert calendars.current() is fake  # and the block's calendar is still in force afterwards
    assert (sessions.closed(T), sessions.trading_day(T), bars.bucket_open(T, Timeframe.H1)) == before
    assert calendars.current() is calendars.CME


def test_use_sets_the_process_calendar_and_cme_clears_it():
    fake = Fake()
    try:
        calendars.use(fake)
        assert sessions._ACTIVE[0] is fake and bars._ANCHOR[0] is not None
    finally:
        calendars.use(calendars.CME)
    assert sessions._ACTIVE[0] is None and bars._ANCHOR[0] is None
