"""NSE market calendar for Sentinel (doc 103 N2 / N3). A READER only: the calendar itself is Laravel's `trading_calendar`
table (dates, open / close, special session; written by Laravel alone) plus config/sessions.json `markets.nse` (default
hours, curated special sessions with their breaks). Sentinel never keeps a calendar of its own.

Bars are anchored to the session open, as Kite / TradingView draw NSE: a `tf` bucket starts at open + k × tf; the last
bucket of a session is short (1H: 15:15–15:30; 4H: 13:15–15:30). Minutes outside the session (the 09:00–09:08 pre-open,
any break) are closed and never enter a bar.

Beyond the last date the table knows (today before the calendar keeper has written it, or the future), a weekday is a
session with the default hours and a weekend is closed — the same rule as Laravel's TradingCalendar::isTradingDay.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import date, datetime, time, timedelta, timezone

from bots.tradegenome_sentinel import session_catalog as _sc
from bots.tradegenome_sentinel.data.bars import Timeframe, require_utc
from bots.tradegenome_sentinel.data.calendars import Calendar

IST = timezone(timedelta(hours=5, minutes=30))  # India keeps no daylight saving
WEEKEND, HOLIDAY, OUTSIDE, BREAK = "weekend", "holiday", "outside_session", "session_break"


def _hm(s: str) -> time:
    h, m = s.split(":")[:2]
    return time(int(h), int(m))


@dataclass(frozen=True)
class Day:
    trading: bool
    open: time
    close: time  # exclusive
    special: bool = False
    breaks: tuple[tuple[time, time], ...] = ()


class NseCalendar(Calendar):
    key = "nse"
    anchors_bars = True

    def __init__(self, rows: dict[date, Day], catalog: dict | None = None) -> None:
        """`rows`: the trading_calendar rows of the segment (date -> Day); `catalog`: config/sessions.json markets.nse."""
        cat = catalog if catalog is not None else _sc.market("nse")
        self.default = (_hm(cat["open"]), _hm(cat["close"]))
        self.special = {date.fromisoformat(d): v for d, v in (cat.get("special_sessions") or {}).items()}
        self.eras = [(date.fromisoformat(e["from"]), date.fromisoformat(e["to"]), tuple((_hm(a), _hm(b)) for a, b in e["breaks"]))
                     for e in (cat.get("session_eras") or [])]
        self.rows = dict(rows)
        for d, sp in self.special.items():  # the catalog's breaks inside a special session (the table holds open/close)
            r = self.rows.get(d)
            if r is not None and r.trading:
                self.rows[d] = Day(True, r.open, r.close, True, tuple((_hm(a), _hm(b)) for a, b in sp.get("breaks", ())))
        self.known_to = max(self.rows) if self.rows else None

    # ---- one day ----------------------------------------------------------------------------------------------------
    def day(self, d: date) -> Day:
        r = self._day(d)
        if r.trading and not r.special:  # a dated era's breaks inside a normal day (session_eras: the 2026 closing auction)
            extra = tuple(b for lo, hi, br in self.eras if lo <= d <= hi for b in br)
            if extra:
                return Day(True, r.open, r.close, False, r.breaks + extra)
        return r

    def _day(self, d: date) -> Day:
        r = self.rows.get(d)
        if r is not None:
            return r
        if self.known_to is not None and d <= self.known_to:  # inside the known range, absence = closed (Laravel's rule)
            return Day(False, *self.default)
        return Day(d.weekday() < 5, *self.default)  # beyond it: a weekday guess with default hours

    def _session(self, d: date) -> tuple[datetime, datetime] | None:
        r = self.day(d)
        if not r.trading:
            return None
        return (datetime.combine(d, r.open, IST).astimezone(timezone.utc),
                datetime.combine(d, r.close, IST).astimezone(timezone.utc))

    # ---- the Calendar interface -------------------------------------------------------------------------------------
    def closed(self, t: datetime) -> str | None:
        ist = require_utc(t).astimezone(IST)
        r = self.day(ist.date())
        if not r.trading:
            return WEEKEND if ist.weekday() >= 5 else HOLIDAY
        clock = ist.time()
        if clock < r.open or clock >= r.close:
            return OUTSIDE
        if any(a <= clock < b for a, b in r.breaks):
            return BREAK
        return None

    def session_at_or_after(self, t: datetime) -> tuple[datetime, datetime] | None:
        """The session (open, close) running at `t`, else the next one to open (the chart's "closed · opens Mon 09:15")."""
        t = require_utc(t)
        d = t.astimezone(IST).date()
        for ahead in range(0, 30):
            s = self._session(d + timedelta(days=ahead))
            if s is not None and t < s[1]:
                return s
        return None

    def bar_closed(self, opened_at: datetime, tf: Timeframe) -> str | None:
        """Anchored buckets start inside the session, so a bucket is closed exactly when its first minute is."""
        return self.closed(opened_at)

    def trading_day(self, t: datetime) -> date | None:
        return None if self.closed(t) is not None else require_utc(t).astimezone(IST).date()

    def last_open_start(self, t: datetime) -> datetime:
        d = require_utc(t).astimezone(IST).date()
        for back in range(0, 15):
            s = self._session(d - timedelta(days=back))
            if s is not None and s[0] <= t:
                return s[0]
        raise ValueError(f"no NSE session open found before {t}")

    def trading_day_close(self, d: date) -> datetime:
        r = self.day(d)
        return datetime.combine(d, r.close, IST).astimezone(timezone.utc)

    def trading_day_open(self, d: date) -> datetime:
        r = self.day(d)
        return datetime.combine(d, r.open, IST).astimezone(timezone.utc)

    def next_trading_day(self, d: date) -> date:
        n = d + timedelta(days=1)
        for _ in range(30):
            if self.day(n).trading:
                return n
            n += timedelta(days=1)
        raise ValueError(f"no NSE trading day within 30 days after {d}")

    def session_minutes(self, o: datetime, tf: Timeframe) -> list[datetime]:
        """The session minutes of the bucket [o, o + tf), from the day's open / close / breaks (no per-minute lookups).
        A bucket only reaches past midnight IST in closed hours, so the day of `o` is the only session it can hold."""
        ist = require_utc(o).astimezone(IST)
        r = self.day(ist.date())
        if not r.trading:
            return []
        d = ist.date()
        lo = max(o, datetime.combine(d, r.open, IST).astimezone(timezone.utc))
        hi = min(o + tf.delta, datetime.combine(d, r.close, IST).astimezone(timezone.utc))
        out, step, t = [], timedelta(minutes=1), lo
        cuts = [(datetime.combine(d, a, IST).astimezone(timezone.utc), datetime.combine(d, b, IST).astimezone(timezone.utc))
                for a, b in r.breaks]
        while t < hi:
            if not any(a <= t < b for a, b in cuts):
                out.append(t)
            t += step
        return out

    def bucket_open(self, t: datetime, tf: Timeframe) -> datetime:
        """open + k × tf of the session of `t`'s IST date (k may be negative before the open: those minutes are closed
        anyway); a non-trading day keeps the default open as its anchor."""
        ist = require_utc(t).astimezone(IST)
        r = self.day(ist.date())
        anchor = datetime.combine(ist.date(), r.open, IST)
        if tf.minutes >= 24 * 60:
            return anchor.astimezone(timezone.utc)
        step = tf.minutes * 60
        k = int((ist - anchor).total_seconds() // step)
        return (anchor + timedelta(seconds=k * step)).astimezone(timezone.utc)


def from_db(conn, segment: str = "NSE_IDX") -> NseCalendar:
    """The segment's trading_calendar rows (read-only) as an NseCalendar. Raises if the table has none (a NIFTY viewer
    must not start on a guessed calendar, doc 103 section 5)."""
    with conn.cursor() as c:
        c.execute("SELECT tc.date, tc.is_trading_day, tc.session_open, tc.session_close, tc.special_session "
                  "FROM trading_calendar tc JOIN exchange_segments es ON es.id = tc.exchange_segment_id WHERE es.code = %s",
                  (segment,))
        rows = c.fetchall()
    if not rows:
        raise RuntimeError(f"trading_calendar has no rows for {segment}: run market:calendar-history (doc 103)")
    return NseCalendar({(d if isinstance(d, date) else date.fromisoformat(str(d)[:10])): _day_row(*r) for d, *r in rows})


def _day_row(trading, opens, closes, special) -> Day:
    def tm(v) -> time:
        if isinstance(v, timedelta):  # MySQL TIME comes back as a timedelta
            s = int(v.total_seconds())
            return time(s // 3600, (s % 3600) // 60)
        return time(0) if v is None else _hm(str(v))

    def flag(v) -> bool:  # special_session is a varchar holding '0' / '1' (Laravel's boolean); bool('0') would be True
        return str(v).strip().lower() not in ("", "0", "false", "none", "null")
    return Day(flag(trading), tm(opens), tm(closes), flag(special))


def one_day(conn, segment: str, d: date) -> Day | None:
    """That date's row, or None: a normal day of today has none until the night (market:calendar-keep writes only what is
    unusual, about 5 minutes after the open)."""
    with conn.cursor() as c:
        c.execute("SELECT tc.is_trading_day, tc.session_open, tc.session_close, tc.special_session "
                  "FROM trading_calendar tc JOIN exchange_segments es ON es.id = tc.exchange_segment_id WHERE es.code = %s AND tc.date = %s",
                  (segment, d))
        row = c.fetchone()
    return _day_row(*row) if row and (not row[0] or (row[1] is not None and row[2] is not None)) else None
