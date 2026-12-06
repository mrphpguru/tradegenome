"""doc 103 N2 / N3: the NSE calendar reader. Session and holiday rules from the trading_calendar rows + the catalog's
special sessions (with breaks); bars anchored to the 09:15 open like Kite / TradingView; the pre-open never enters a bar."""
from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal as D

from bots.tradegenome_sentinel.data import calendars
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.nse_calendar import BREAK, HOLIDAY, IST, OUTSIDE, WEEKEND, Day, NseCalendar
from bots.tradegenome_sentinel.data.session_series import build

UTC = timezone.utc
N = (time(9, 15), time(15, 30))
ROWS = {
    date(2026, 12, 1): Day(True, *N),                                   # Tuesday
    date(2026, 12, 2): Day(False, *N),                                  # Wednesday: a holiday row
    date(2026, 12, 3): Day(True, *N),                                   # Thursday (the last known date)
    date(2026, 11, 8): Day(True, time(14, 20), time(15, 30), True),     # Sunday muhurat
    date(2024, 3, 2): Day(True, time(9, 15), time(12, 30), True),       # special Saturday (break from the catalog)
}
CAL = NseCalendar(ROWS)


def ist(d: date, h: int, m: int) -> datetime:
    return datetime(d.year, d.month, d.day, h, m, tzinfo=IST).astimezone(UTC)


TUE, WED, THU = date(2026, 12, 1), date(2026, 12, 2), date(2026, 12, 3)


def test_session_edges_pre_open_holidays_weekends_and_special_sessions():
    assert CAL.closed(ist(TUE, 9, 7)) == OUTSIDE            # the 09:00-09:08 pre-open is not the session
    assert CAL.closed(ist(TUE, 9, 15)) is None and CAL.closed(ist(TUE, 15, 29)) is None
    assert CAL.closed(ist(TUE, 15, 30)) == OUTSIDE           # close is exclusive
    assert CAL.closed(ist(WED, 11, 0)) == HOLIDAY
    assert CAL.closed(ist(date(2026, 11, 28), 11, 0)) == WEEKEND
    sat = date(2024, 3, 2)                                   # 09:15-10:00 primary site, 11:30-12:30 DR site
    assert CAL.closed(ist(sat, 9, 59)) is None and CAL.closed(ist(sat, 10, 30)) == BREAK
    assert CAL.closed(ist(sat, 11, 30)) is None and CAL.closed(ist(sat, 12, 30)) == OUTSIDE
    sun = date(2026, 11, 8)
    assert CAL.closed(ist(sun, 14, 19)) == OUTSIDE and CAL.closed(ist(sun, 14, 20)) is None
    assert CAL.trading_day(ist(sun, 15, 0)) == sun and CAL.trading_day(ist(TUE, 9, 7)) is None


def test_bars_start_where_kite_starts_them():
    def opens(t, tf):
        return CAL.bucket_open(t, tf).astimezone(IST).strftime("%H:%M")
    assert opens(ist(TUE, 9, 20), Timeframe.H1) == "09:15" and opens(ist(TUE, 10, 14), Timeframe.H1) == "09:15"
    assert opens(ist(TUE, 10, 15), Timeframe.H1) == "10:15" and opens(ist(TUE, 15, 20), Timeframe.H1) == "15:15"
    assert opens(ist(TUE, 9, 50), Timeframe.M30) == "09:45" and opens(ist(TUE, 9, 31), Timeframe.M15) == "09:30"
    assert opens(ist(TUE, 14, 0), Timeframe.H4) == "13:15" and opens(ist(TUE, 12, 0), Timeframe.H4) == "09:15"
    assert opens(ist(TUE, 9, 7), Timeframe.H1) == "08:15"     # the pre-open falls in a closed bucket, never 09:15's
    assert opens(ist(date(2026, 11, 8), 14, 30), Timeframe.H1) == "14:20"   # a special session anchors to its own open


def test_next_trading_day_and_the_days_beyond_the_known_range():
    assert CAL.next_trading_day(TUE) == THU                  # skips the holiday
    assert CAL.trading_day_close(TUE) == ist(TUE, 15, 30)
    assert CAL.last_open_start(ist(THU, 12, 0)) == ist(THU, 9, 15)
    assert CAL.last_open_start(ist(THU, 9, 0)) == ist(TUE, 9, 15)   # before Thursday's open: Tuesday's session
    assert CAL.closed(ist(date(2026, 11, 27), 11, 0)) == HOLIDAY     # inside the known range, no row = closed
    assert CAL.closed(ist(date(2026, 12, 7), 11, 0)) is None         # beyond it: a weekday with default hours
    assert CAL.closed(ist(date(2026, 12, 5), 11, 0)) == WEEKEND


def _minutes(d: date, start: tuple, end: tuple) -> dict:
    out, t, n = {}, ist(d, *start), 0
    while t < ist(d, *end):
        p = D(26000) + n
        out[t] = Bar(Timeframe.M1, t, p, p + 2, p - 1, p + 1, D(1))
        t, n = t + timedelta(minutes=1), n + 1
    return out


def test_one_day_of_minutes_builds_kites_1h_bars_and_the_pre_open_never_enters():
    m1 = _minutes(TUE, (9, 0), (15, 30))                     # includes the 09:00-09:14 pre-open minutes
    end = ist(TUE, 15, 30)
    with calendars.active(CAL):
        h1 = build(Timeframe.H1, m1, {Timeframe.H1: aggregate(m1, Timeframe.H1)}, end, start=ist(TUE, 9, 0))
    starts = [e.opened_at.astimezone(IST).strftime("%H:%M") for e in h1.entries]
    assert starts == ["09:15", "10:15", "11:15", "12:15", "13:15", "14:15", "15:15"]
    first = h1.entries[0].bar
    assert first.open == m1[ist(TUE, 9, 15)].open            # opens at 09:15's price, not the pre-open's
    assert first.high == max(b.high for t, b in m1.items() if ist(TUE, 9, 15) <= t < ist(TUE, 10, 15))
    assert h1.entries[-1].bar.close == m1[ist(TUE, 15, 29)].close   # the short last bar ends at 15:29's close
    assert calendars.current() is calendars.CME                    # and gold's calendar is back afterwards


def _series(m1, tf, end, start):
    with calendars.active(CAL):
        return build(tf, m1, {tf: aggregate(m1, tf)}, end, start=start)


def _hm(e):
    return e.opened_at.astimezone(IST).strftime("%H:%M")


def test_four_hour_bars_and_a_holiday_between_two_sessions():
    m1 = {**_minutes(TUE, (9, 15), (15, 30)), **_minutes(THU, (9, 15), (15, 30))}   # Wednesday is a holiday
    h4 = _series(m1, Timeframe.H4, ist(THU, 15, 30), ist(TUE, 9, 15))
    assert [(e.opened_at.astimezone(IST).date(), _hm(e)) for e in h4.entries] == [
        (TUE, "09:15"), (TUE, "13:15"), (THU, "09:15"), (THU, "13:15")]
    assert all(e.valid for e in h4.entries)


def test_a_missing_session_minute_makes_its_bar_invalid_but_not_its_neighbours():
    m1 = _minutes(TUE, (9, 15), (15, 30))
    del m1[ist(TUE, 10, 40)]
    h1 = _series(m1, Timeframe.H1, ist(TUE, 15, 30), ist(TUE, 9, 15))
    assert [(_hm(e), e.valid) for e in h1.entries][:3] == [("09:15", True), ("10:15", False), ("11:15", True)]


def test_the_dr_saturday_break_and_the_sunday_muhurat():
    sat = date(2024, 3, 2)
    m1 = {**_minutes(sat, (9, 15), (10, 0)), **_minutes(sat, (11, 30), (12, 30))}
    m30 = _series(m1, Timeframe.M30, ist(sat, 12, 30), ist(sat, 9, 15))
    # 09:45 holds 09:45-09:59; 10:15 and 10:45 lie in the break (no entry); 11:15 holds 11:30-11:44; 11:45, 12:15 normal
    assert [(_hm(e), e.valid) for e in m30.entries] == [("09:15", True), ("09:45", True), ("11:15", True),
                                                       ("11:45", True), ("12:15", True)]
    assert m30.entries[2].bar.open == m1[ist(sat, 11, 30)].open
    sun = date(2026, 11, 8)
    m1 = _minutes(sun, (14, 20), (15, 30))
    h1 = _series(m1, Timeframe.H1, ist(sun, 15, 30), ist(sun, 9, 0))
    assert [(_hm(e), e.valid) for e in h1.entries] == [("14:20", True), ("15:20", True)]   # the short last bar 15:20-15:29


def test_the_2026_closing_auction_era_makes_15_15_to_15_20_a_break_until_6_dec():
    rows = {date(2026, 12, 4): Day(True, *N), date(2026, 12, 7): Day(True, *N), date(2026, 7, 31): Day(True, *N)}
    cal = NseCalendar(rows)
    fri, mon, jul = date(2026, 12, 4), date(2026, 12, 7), date(2026, 7, 31)
    assert cal.closed(ist(fri, 15, 17)) == BREAK and cal.closed(ist(fri, 15, 20)) is None
    assert cal.closed(ist(mon, 15, 17)) is None and cal.closed(ist(jul, 15, 17)) is None   # after the era / before it
    m1 = {t: b for t, b in _minutes(fri, (9, 15), (15, 30)).items() if not ist(fri, 15, 15) <= t < ist(fri, 15, 20)}
    with calendars.active(cal):
        h1 = build(Timeframe.H1, m1, {Timeframe.H1: aggregate(m1, Timeframe.H1)}, ist(fri, 15, 30), start=ist(fri, 9, 15))
    last = h1.entries[-1]
    assert _hm(last) == "15:15" and last.valid and last.bar.open == m1[ist(fri, 15, 20)].open


def test_from_db_reads_laravels_text_flags_and_mysql_times():
    """special_session is a varchar holding '0' / '1'; MySQL TIME arrives as a timedelta (4 Dec 2026: '0' was read as
    special, so the closing-auction era never applied)."""
    from bots.tradegenome_sentinel.data import nse_calendar as nc

    class Cur:
        def __enter__(self): return self
        def __exit__(self, *a): return False
        def execute(self, *a): pass
        def fetchall(self):
            return [(date(2026, 12, 3), 1, timedelta(hours=9, minutes=15), timedelta(hours=15, minutes=30), "0"),
                    (date(2026, 11, 24), 0, timedelta(hours=9, minutes=15), timedelta(hours=15, minutes=30), "0"),
                    (date(2026, 11, 8), 1, timedelta(hours=14, minutes=20), timedelta(hours=15, minutes=30), "1")]

    class Conn:
        def cursor(self): return Cur()

    cal = nc.from_db(Conn())
    assert cal.rows[date(2026, 12, 3)] == Day(True, *N, False)
    assert cal.rows[date(2026, 11, 24)].trading is False
    assert cal.rows[date(2026, 11, 8)].special and cal.rows[date(2026, 11, 8)].open == time(14, 20)
    assert cal.closed(ist(date(2026, 12, 3), 15, 17)) == BREAK   # the era applies to a normal day


def test_session_at_or_after_gives_the_running_session_or_the_next_open():
    """The chart's ribbon (owner 6 Dec 2026: NIFTY said LIVE on a Sunday): open → this session; closed → the next one."""
    assert CAL.session_at_or_after(ist(TUE, 11, 0)) == (ist(TUE, 9, 15), ist(TUE, 15, 30))
    assert CAL.session_at_or_after(ist(TUE, 15, 30)) == (ist(THU, 9, 15), ist(THU, 15, 30))  # skips the holiday
    sat = date(2026, 12, 5)
    assert CAL.session_at_or_after(ist(sat, 12, 0)) == (ist(date(2026, 12, 7), 9, 15), ist(date(2026, 12, 7), 15, 30))
