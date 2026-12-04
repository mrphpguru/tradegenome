"""Spot-gold session calendar (01_DEFINITIONS.md §1.11), DST-aware via `America/New_York` (needs the `tzdata`
package on Windows; pinned in bots/tradegenome_sentinel/requirements.txt).

Closed windows: weekend Fri 17:00 → Sun 18:00 New York; daily break Mon–Thu 17:00 → 18:00 New York; and, from
lq-0.3, every trading day listed for the definition in force (definition.closed_trading_days(), e.g. Good Friday
2026-04-03 → `thin_market`), closed as a whole: 18:00 New York the evening before → 17:00 New York.
Trading day D runs from 18:00 New York on the previous calendar day to 17:00 on D (Sunday 18:00 opens Monday).
Calendar only: it classifies instants and bars, and changes no data.
"""
from __future__ import annotations

from datetime import date, datetime, time, timedelta
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe, require_utc

from bots.tradegenome_sentinel import session_catalog as _sc  # noqa: E402  the one session catalog (doc 75)

_CME = _sc.market("cme")
NEW_YORK = ZoneInfo(_CME["tz"])
CLOSE, OPEN = (time(*map(int, x.split(":"))) for x in _CME["daily_break"])
WEEKEND, DAILY_BREAK = "weekend", "daily_break"
MON, THU, FRI, SAT, SUN = 0, 3, 4, 5, 6
SESSION_OPEN_DAYS = (SUN, MON, 1, 2, THU)  # 18:00 New York opens a session Sun–Thu (Friday 18:00 is weekend)


# closed(t) is constant within a UTC hour: every boundary (17:00 / 18:00 New York, weekend, a listed closed trading day)
# falls on a whole New York hour and New York's UTC offset is a whole number of hours. So the answer is computed once
# per (UTC hour, definition in force) and reused (doc 96 B1, 2 Dec 2026: 1.65 M calls, 40 % of a live zone build).
# The cache is exact (tests/test_sentinel_sessions_cache.py checks it against the direct calculation minute by minute)
# and small (one entry per hour); it is off if the session times ever stop being whole hours.
# The active market calendar (doc 103 N1): None = this module's own CME calendar (gold and the CoinDCX markets), the
# default in every process. data/calendars.py sets another (NSE) for a process / block; the functions below then ask it.
_ACTIVE: list = [None]

_HOURLY = CLOSE.minute == OPEN.minute == 0 and CLOSE.second == OPEN.second == 0
_BY_HOUR: dict[tuple[datetime, str], str | None] = {}
_MISS = object()


def closed(t: datetime) -> str | None:
    """`weekend`, `daily_break`, a listed closed trading day's kind (`thin_market`), or None when the spot market is
    open at instant `t` (UTC)."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].closed(t)
    t = require_utc(t)
    if not _HOURLY:
        return _closed(t)
    key = (t.replace(minute=0, second=0, microsecond=0), definition.current())
    hit = _BY_HOUR.get(key, _MISS)
    if hit is _MISS:
        if len(_BY_HOUR) > 100_000:  # ~11 years of hours per definition; never reached in practice
            _BY_HOUR.clear()
        hit = _BY_HOUR[key] = _closed(key[0])
    return hit


def _closed(t: datetime) -> str | None:
    """The direct calculation behind closed()."""
    ny = t.astimezone(NEW_YORK)
    wd, clock = ny.weekday(), ny.time()
    if (wd == FRI and clock >= CLOSE) or wd == SAT or (wd == SUN and clock < OPEN):
        return WEEKEND
    if MON <= wd <= THU and CLOSE <= clock < OPEN:
        return DAILY_BREAK
    return definition.closed_trading_days().get(ny.date() + timedelta(days=1) if clock >= OPEN else ny.date())


def bar_closed(opened_at: datetime, tf: Timeframe) -> str | None:
    """The closed window a whole bucket lies in (the kind of its first minute), or None if any of its minutes is
    open-market. Closed windows are separated by at least 23 open hours and a listed closed trading day joins the
    adjacent daily break and weekend into one contiguous window, so a bucket of at most 4 h is wholly closed exactly
    when its first and last minutes are both closed."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].bar_closed(opened_at, tf)
    first, last = closed(opened_at), closed(opened_at + tf.delta - timedelta(minutes=1))
    return first if first is not None and last is not None else None


def last_open_start(t: datetime) -> datetime:
    """The most recent instant <= t at which the market (re)opened — i.e. the start of the current session.
    For an instant inside a closed window, the session that will open next is not returned; callers check `closed`."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].last_open_start(t)
    ny = require_utc(t).astimezone(NEW_YORK)
    for back in range(0, 8):
        d = ny.date() - timedelta(days=back)
        start = datetime.combine(d, OPEN, NEW_YORK)
        if start <= ny and d.weekday() in SESSION_OPEN_DAYS and d + timedelta(days=1) not in definition.closed_trading_days():
            return start.astimezone(UTC)
    raise ValueError(f"no session open found before {t}")


_DAY_BY_HOUR: dict[tuple[datetime, str], date | None] = {}


def trading_day(t: datetime) -> date | None:
    """Trading day of instant `t`, or None inside a closed window. Constant within a UTC hour like closed() (the day
    turns at 18:00 New York, a whole hour), so cached the same way (doc 96 B3a; exact, tests/test_sentinel_sessions_cache.py)."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].trading_day(t)
    t = require_utc(t)
    if not _HOURLY:
        return _trading_day(t)
    key = (t.replace(minute=0, second=0, microsecond=0), definition.current())
    hit = _DAY_BY_HOUR.get(key, _MISS)
    if hit is _MISS:
        if len(_DAY_BY_HOUR) > 100_000:
            _DAY_BY_HOUR.clear()
        hit = _DAY_BY_HOUR[key] = _trading_day(key[0])
    return hit


def _trading_day(t: datetime) -> date | None:
    """The direct calculation behind trading_day()."""
    if _closed(t):
        return None
    ny = t.astimezone(NEW_YORK)
    return ny.date() + timedelta(days=1) if ny.time() >= OPEN else ny.date()


def trading_day_close(d: date) -> datetime:
    """17:00 New York on trading day d (UTC)."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].trading_day_close(d)
    return datetime.combine(d, CLOSE, NEW_YORK).astimezone(UTC)


def next_trading_day(d: date) -> date:
    """Trading days are Monday–Friday (Monday's session opens Sunday 18:00 New York), minus the listed closed days."""
    if _ACTIVE[0] is not None:
        return _ACTIVE[0].next_trading_day(d)
    n = d + timedelta(days=3 if d.weekday() == FRI else 1)
    return next_trading_day(n) if n in definition.closed_trading_days() else n


def is_bar_open_market(bar: Bar) -> bool:
    return bar_closed(bar.opened_at, bar.tf) is None
