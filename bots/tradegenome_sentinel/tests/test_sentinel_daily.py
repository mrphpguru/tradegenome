"""1D trading-day series (data/daily.py; 72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §1, owner decision 2026-11-12)."""
from __future__ import annotations

from datetime import date, datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data import daily
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.data.sessions import trading_day_close
from bots.tradegenome_sentinel.facts.liquidity import previous_day_levels  # noqa: F401  same calendar as PDH/PDL

H = timedelta(hours=1)


def h1(day: date, skip: set[int] = frozenset(), invalid: set[int] = frozenset(), base: str = "100") -> list[Entry]:
    """The 1H entries of trading day `day`, hour n = n-th hour after the 18:00 New York open."""
    o, close, out, n = daily.day_open(day), trading_day_close(day), [], 0
    while o < close:
        if n not in skip:
            p = Decimal(base) + n
            bar = None if n in invalid else Bar(Timeframe.H1, o, p, p + 2, p - 1, p + 1, Decimal(1))
            out.append(Entry(Timeframe.H1, o, bar))
        o, n = o + H, n + 1
    return out


def test_one_entry_per_trading_day_with_the_cme_boundaries():
    d = date(2026, 4, 14)  # Tuesday: 18:00 EDT Mon = 22:00 UTC → 17:00 EDT Tue = 21:00 UTC, 23 hours
    s = daily.series_1d(SessionSeries(Timeframe.H1, h1(d)), datetime(2026, 4, 15, tzinfo=UTC))
    assert len(s.entries) == 1
    e = s.entries[0]
    assert e.opened_at == datetime(2026, 4, 13, 22, tzinfo=UTC) and e.closes_at == datetime(2026, 4, 14, 21, tzinfo=UTC)
    assert e.valid and e.bar.open == Decimal("100") and e.bar.close == Decimal("123") and e.bar.high == Decimal("124")
    assert e.bar.low == Decimal("99") and e.bar.volume == Decimal(23) and s.tf.label == "1D"
    row = daily.bar_rows(s)[0]
    assert row["t"] == int(e.opened_at.timestamp()) and row["ct"] == int(e.closes_at.timestamp()) and row["day"] == "2026-04-14"


def test_a_missing_or_invalid_hour_makes_the_day_invalid_never_filled():
    for kw in ({"skip": {5}}, {"invalid": {5}}, {"skip": {0}}, {"skip": {22}}):
        s = daily.series_1d(SessionSeries(Timeframe.H1, h1(date(2026, 4, 14), **kw)), datetime(2026, 4, 15, tzinfo=UTC))
        assert [e.valid for e in s.entries] == [False], kw
        assert daily.bar_rows(s) == []


def test_a_day_is_listed_only_once_it_has_closed():
    d = date(2026, 4, 14)
    hours = SessionSeries(Timeframe.H1, h1(d))
    close = trading_day_close(d)
    assert daily.series_1d(hours, close - timedelta(minutes=1)).entries == []
    assert len(daily.series_1d(hours, close).entries) == 1


def test_dst_change_day_keeps_the_real_close():
    d = date(2026, 11, 2)  # Monday after the fall-back Sunday: opens Sun 18:00 EST, 23 h later 17:00 EST
    s = daily.series_1d(SessionSeries(Timeframe.H1, h1(d)), datetime(2026, 11, 3, tzinfo=UTC))
    e = s.entries[0]
    assert e.closes_at == trading_day_close(d) == datetime(2026, 11, 2, 22, tzinfo=UTC) and e.valid


def test_consecutive_days_feed_the_regime_rules_as_one_run():
    from bots.tradegenome_sentinel.facts.regime import REGIME_04, regime
    days, d = [], date(2026, 4, 13)
    while len(days) < 30:
        if d.weekday() < 5:
            days.append(d)
        d += timedelta(days=1)
    wave = [0, 30, 60, 40, 20, 50]  # higher highs and higher lows: swings exist, breaks go up
    entries = [e for n, day in enumerate(days) for e in h1(day, base=str(1000 + 25 * (n // 6) + wave[n % 6]))]
    s = daily.series_1d(SessionSeries(Timeframe.H1, entries), datetime(2026, 6, 1, tzinfo=UTC))
    assert len(s.entries) == 30 and all(e.valid for e in s.entries)
    rows = regime(s, REGIME_04)
    assert len(rows) == 30 and all(r.tf == "1D" for r in rows)
    assert rows[-1].label in ("trending_up", "ranging") and rows[-1].label != "unknown"
    assert "trending_up" in {r.label for r in rows}


def test_nse_days_run_from_the_0915_open_to_the_1530_close():
    """owner 10 Dec 2026 ("Nifty higher-timeframe context, why is data not coming"): the 1D series used gold's 18:00 New
    York day for every market, so a NIFTY day was never whole and the 1D row had no data. NSE days now run on the active
    calendar: 09:15 → 15:30 IST, the anchored 1H bars 09:15 … 15:15 (a short last bar, doc 103 N2); a holiday has no day
    and a missing hour still makes the day invalid (never filled)."""
    from datetime import time, timezone
    from bots.tradegenome_sentinel.data import calendars
    from bots.tradegenome_sentinel.data.nse_calendar import IST, Day, NseCalendar
    days = [date(2026, 4, 13) + timedelta(days=k) for k in range(4)]  # Mon, Tue = holiday, Wed, Thu
    cal = NseCalendar({d: Day(d != date(2026, 4, 14), time(9, 15), time(15, 30)) for d in days},
                      {"open": "09:15", "close": "15:30"})

    def hours(d: date, drop: int | None = None) -> list[Entry]:
        out = []
        for n in range(7):  # 09:15 … 15:15
            o = datetime.combine(d, time(9 + n, 15), IST).astimezone(timezone.utc)
            p = Decimal(100 + n)
            out.append(Entry(Timeframe.H1, o, None if n == drop else Bar(Timeframe.H1, o, p, p + 2, p - 1, p + 1, Decimal(1))))
        return out

    with calendars.active(cal):
        entries = hours(days[0]) + hours(days[2], drop=6) + hours(days[3])
        s = daily.series_1d(SessionSeries(Timeframe.H1, entries), datetime(2026, 4, 17, tzinfo=UTC))
    assert [e.day for e in s.entries] == [days[0], days[2], days[3]]
    mon = s.entries[0]
    assert mon.opened_at == datetime(2026, 4, 13, 3, 45, tzinfo=UTC) and mon.closes_at == datetime(2026, 4, 13, 10, tzinfo=UTC)
    assert mon.valid and mon.bar.open == Decimal("100") and mon.bar.close == Decimal("107") and mon.bar.high == Decimal("108")
    assert not s.entries[1].valid and s.entries[2].valid  # Wed's 15:15 bar missing → invalid, never filled
    assert daily.day_open(days[0]) == datetime(2026, 4, 12, 22, tzinfo=UTC)  # outside the block: gold's day again
