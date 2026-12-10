"""Market calendars (doc 103 N1, 4 Dec 2026): one calendar object per market, the way exchange-calendar libraries model
exchanges. A calendar answers when its market is closed, which trading day an instant belongs to, when a session opens
and closes, and where its bars begin (gold: UTC clock boundaries; NSE: the 09:15 session open, doc 103 N2).

The engines keep calling data/sessions.py (`closed`, `bar_closed`, `trading_day`, `last_open_start`,
`trading_day_close`, `next_trading_day`) and data/bars.bucket_open; those ask the ACTIVE calendar. The default in every
process is CME, which IS data/sessions.py's own code (gold and the CoinDCX markets; nothing changes for them). A viewer
process for another market sets its calendar once at start (`use`); code serving several markets switches it for a
block (`active`), as `definition.active()` does for definitions.
"""
from __future__ import annotations

from contextlib import contextmanager
from datetime import date, datetime, timedelta

from bots.tradegenome_sentinel.data import bars, sessions
from bots.tradegenome_sentinel.data.bars import Timeframe


class Calendar:
    """The interface (doc 103 N1). `anchors_bars`: False = epoch-aligned bars (data/bars.bucket_open's own rule)."""

    key: str = ""
    anchors_bars: bool = False

    def closed(self, t: datetime) -> str | None: raise NotImplementedError
    def bar_closed(self, opened_at: datetime, tf: Timeframe) -> str | None: raise NotImplementedError
    def trading_day(self, t: datetime) -> date | None: raise NotImplementedError
    def last_open_start(self, t: datetime) -> datetime: raise NotImplementedError
    def trading_day_close(self, d: date) -> datetime: raise NotImplementedError
    def next_trading_day(self, d: date) -> date: raise NotImplementedError
    def bucket_open(self, t: datetime, tf: Timeframe) -> datetime: raise NotImplementedError
    def trading_day_open(self, d: date) -> datetime: raise NotImplementedError  # where trading day d's session opens

    # anchored-bar calendars only (anchors_bars = True; doc 103 N2): bars keep their fixed length (closes_at = open + tf),
    # but only the SESSION minutes of a bucket must be present, and the next bucket follows the calendar's anchors.
    def next_bucket(self, o: datetime, tf: Timeframe) -> datetime:
        n = self.bucket_open(o + tf.delta, tf)
        return n if n > o else o + tf.delta

    def session_minutes(self, o: datetime, tf: Timeframe) -> list[datetime]:
        step = timedelta(minutes=1)
        return [t for t in (o + step * k for k in range(tf.per_bucket)) if self.closed(t) is None]

    def bucket_done(self, o: datetime, tf: Timeframe, end: datetime) -> bool:
        """Every session minute of the bucket closes by `end` (the last bar of a session is done when the session is)."""
        mins = self.session_minutes(o, tf)
        return bool(mins) and mins[-1] + timedelta(minutes=1) <= end


@contextmanager
def _own_cme():
    """Run data/sessions.py's own (CME) code even while another calendar is active."""
    prev, anchor = sessions._ACTIVE[0], bars._ANCHOR[0]
    sessions._ACTIVE[0], bars._ANCHOR[0] = None, None
    try:
        yield
    finally:
        sessions._ACTIVE[0], bars._ANCHOR[0] = prev, anchor


class CmeCalendar(Calendar):
    """Gold and the CoinDCX metals / energy / crypto markets: data/sessions.py as it is (CME hours, New York time,
    the definition's closed trading days), epoch-aligned bars."""

    key = "cme"
    anchors_bars = False

    def closed(self, t):
        with _own_cme():
            return sessions.closed(t)

    def bar_closed(self, opened_at, tf):
        with _own_cme():
            return sessions.bar_closed(opened_at, tf)

    def trading_day(self, t):
        with _own_cme():
            return sessions.trading_day(t)

    def last_open_start(self, t):
        with _own_cme():
            return sessions.last_open_start(t)

    def trading_day_close(self, d):
        with _own_cme():
            return sessions.trading_day_close(d)

    def trading_day_open(self, d):  # 18:00 New York on the previous calendar day
        return datetime.combine(d - timedelta(days=1), sessions.OPEN, sessions.NEW_YORK).astimezone(bars.UTC)

    def next_trading_day(self, d):
        with _own_cme():
            return sessions.next_trading_day(d)

    def bucket_open(self, t, tf):
        with _own_cme():
            return bars.bucket_open(t, tf)


CME = CmeCalendar()


def current() -> Calendar:
    return sessions._ACTIVE[0] or CME


def use(cal: Calendar) -> None:
    """Make `cal` the calendar of this process (a market viewer at start)."""
    if cal is CME:
        sessions._ACTIVE[0], bars._ANCHOR[0] = None, None
    else:
        sessions._ACTIVE[0] = cal
        bars._ANCHOR[0] = cal.bucket_open if cal.anchors_bars else None


@contextmanager
def active(cal: Calendar):
    """`cal` for the duration of a block (code serving several markets); the previous calendar afterwards."""
    prev, anchor = sessions._ACTIVE[0], bars._ANCHOR[0]
    use(cal)
    try:
        yield
    finally:
        sessions._ACTIVE[0], bars._ANCHOR[0] = prev, anchor
