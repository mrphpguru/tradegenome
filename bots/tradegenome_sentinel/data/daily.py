"""1D trading-day series (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §1; owner decision 2026-11-12).

One entry per CME trading day of data/sessions.py — 18:00 New York on the previous calendar day → 17:00 New York on
the day, the same day as the PDH / PDL facts (facts/liquidity.py::previous_day_levels). Built from the 1H session
series, so it never sees anything the 1H series did not:
  · a day is listed once it has closed (its last 1H bucket closes at trading_day_close(d) at or before the data end);
  · it is VALID only when every 1H entry of the day is valid and the entries run without a hole from the day's open
    (18:00 New York) to its close; otherwise it is an INVALID entry (a new regime run starts after it, as for any
    timeframe — nothing is filled or bridged);
  · the first, partial day after the history start is therefore INVALID.
`closes_at` is the real close (17:00 New York), so a 1D regime row is stamped when the day's data was complete — never
earlier, also on the DST change days (22 h / 24 h sessions). Display context only: no fact, gate or engine reads it.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import date, datetime, timedelta

from bots.tradegenome_sentinel.data.bars import UTC, Bar
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.data.sessions import trading_day, trading_day_close

LABEL = "1D"


@dataclass(frozen=True)
class DayTf:
    """Stands in for a Timeframe where the regime / structure code reads `.label` (a trading day is not a fixed number
    of minutes, so it is not a data.bars.Timeframe)."""
    label: str = LABEL
    minutes: int = 1380
    delta: timedelta = timedelta(hours=23)  # nominal; DayEntry.closes_at is the calendar close


D1 = DayTf()


@dataclass(frozen=True)
class DayEntry:
    tf: DayTf
    opened_at: datetime
    closes_at: datetime
    bar: Bar | None
    day: date
    mixed: bool = False

    @property
    def valid(self) -> bool:
        return self.bar is not None


def day_open(d: date) -> datetime:
    """Where trading day d opens on the ACTIVE calendar (gold / CoinDCX: 18:00 New York the evening before; NSE: the
    09:15 IST session open). Was CME-only until 10 Dec 2026, so NIFTY's 1D row never had a day (owner: "Nifty
    higher-timeframe context, why is data not coming")."""
    from bots.tradegenome_sentinel.data import calendars
    return calendars.current().trading_day_open(d)


def series_1d(h1: SessionSeries, end: datetime) -> SessionSeries:
    """The 1D series of the trading days whose close is at or before `end`, from the 1H session series `h1`."""
    days: dict[date, list] = {}
    for e in h1.entries:
        d = trading_day(e.opened_at)
        if d is not None:
            days.setdefault(d, []).append(e)
    entries = []
    for d in sorted(days):
        hours, close = days[d], trading_day_close(d)
        if close > end:
            continue
        opened = day_open(d)
        # the last hour reaches the close: CME's ends at it; an anchored NSE 1H bar keeps its fixed length (15:15–16:15)
        # while the session closes at 15:30 inside it (doc 103 N2)
        whole = (hours[0].opened_at == opened and hours[-1].opened_at < close <= hours[-1].closes_at
                 and all(b.opened_at == a.closes_at for a, b in zip(hours, hours[1:])))
        bar = None
        if whole and all(e.valid for e in hours):
            vols = [e.bar.volume for e in hours]
            bar = Bar(hours[0].bar.tf, opened, hours[0].bar.open, max(e.bar.high for e in hours),
                      min(e.bar.low for e in hours), hours[-1].bar.close,
                      None if any(v is None for v in vols) else sum(vols))
        entries.append(DayEntry(D1, opened, close, bar, d))
    return SessionSeries(D1, entries)


def bar_rows(series: SessionSeries) -> list[dict]:
    """The viewer's bar shape (live/source.py::bar_row) for the valid days, plus `day` (the trading day)."""
    return [{"t": int(e.opened_at.timestamp()), "ct": int(e.closes_at.timestamp()), "o": str(e.bar.open),
             "h": str(e.bar.high), "l": str(e.bar.low), "c": str(e.bar.close),
             "v": None if e.bar.volume is None else str(e.bar.volume), "day": e.day.isoformat()}
            for e in series.entries if e.valid]

