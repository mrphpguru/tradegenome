"""lq-0.2 §0.2 session calendar with the lq-0.3 closed trading day. Times are epoch minutes (UTC)."""
from __future__ import annotations

from datetime import date, datetime, time, timedelta, timezone
from zoneinfo import ZoneInfo

UTC = timezone.utc
NY = ZoneInfo("America/New_York")
CLOSED_DAYS = frozenset({date(2026, 4, 3)})  # lq-0.3: Good Friday, closed whole
FIVE_PM, SIX_PM = time(17, 0), time(18, 0)


def to_dt(m: int) -> datetime:
    return datetime.fromtimestamp(m * 60, UTC)


def to_min(d: datetime) -> int:
    s = d.timestamp()
    assert s % 60 == 0, d
    return int(s // 60)


def parse(s: str) -> int:
    return to_min(datetime.fromisoformat(s.replace(" ", "T")))


def iso(m: int) -> str:
    return to_dt(m).isoformat()


def trading_day(m: int) -> date:
    """Trading day D runs 18:00 NY on the previous calendar day to 17:00 NY on D (Sunday 18:00 opens Monday)."""
    n = to_dt(m).astimezone(NY)
    return n.date() + timedelta(days=1) if n.time() >= SIX_PM else n.date()




def closed(m: int) -> str | None:
    """The closed window containing instant / minute-open `m`, half-open [start, end), or None (open market)."""
    n = to_dt(m).astimezone(NY)
    wd, tt = n.weekday(), n.time()
    if (wd == 4 and tt >= FIVE_PM) or wd == 5 or (wd == 6 and tt < SIX_PM):
        return "weekend"
    if wd <= 3 and FIVE_PM <= tt < SIX_PM:
        return "daily_break"
    if trading_day(m) in CLOSED_DAYS:
        return "closed_day"
    return None


def trading_day_start(d: date) -> int:
    """18:00 NY on the calendar day before D."""
    prev = d - timedelta(days=1)
    return to_min(datetime.combine(prev, SIX_PM, NY))


def previous_trading_day(d: date) -> date:
    """The previous trading day: weekdays only (Saturday and Sunday are never trading days), skipping closed days."""
    p = d - timedelta(days=1)
    while p.weekday() >= 5 or p in CLOSED_DAYS:
        p -= timedelta(days=1)
    return p
