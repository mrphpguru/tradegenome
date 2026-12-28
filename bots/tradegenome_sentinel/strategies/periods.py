"""Report periods for the Strategies page (owner 5 Dec 2026: "give option to select yesterday, this week, last week,
current month, last month, a day range"; "5:30, for the Indian market nifty 3:30").

A trading day is the market's own day, ended at its venue's `trading_day_end_ist` (contracts/venues/<venue>.json):
CoinDCX 05:30 IST (00:00 UTC, the same day as the archive and the recorder), NSE 15:30 IST. Day D is the 24 hours
between two day ends that holds D's 12:00 IST, so a CoinDCX trade at 01:06 IST belongs to the evening before, and an NSE
day is the session that closes at 15:30 on D. Weeks run Monday to Sunday and months by calendar month, both as trading
days. "Yesterday" is the last weekday before today (on a Monday: Friday). Read-only; no market list here.
"""
from __future__ import annotations

from dataclasses import dataclass
from datetime import UTC, date, datetime, timedelta

from bots.tradegenome_sentinel import markets

IST = timedelta(hours=5, minutes=30)
DAY = timedelta(days=1)
NAMES = ("today", "yesterday", "this-week", "last-week", "this-month", "last-month", "custom")
LABELS = {"today": "Today", "yesterday": "Yesterday", "this-week": "This week", "last-week": "Last week",
          "this-month": "This month", "last-month": "Last month", "custom": "Custom"}
MAX_DAYS = 400


@dataclass(frozen=True)
class Period:
    key: str
    label: str
    first: date  # first trading day (inclusive)
    last: date  # last trading day (inclusive)
    from_ms: int
    to_ms: int  # exclusive
    day_end: str  # HH:MM IST

    def holds(self, ms: int | None) -> bool:
        return ms is not None and self.from_ms <= ms < self.to_ms

    def as_dict(self) -> dict:
        return {"key": self.key, "label": self.label, "first": self.first.isoformat(), "last": self.last.isoformat(),
                "from_ms": self.from_ms, "to_ms": self.to_ms, "day_end": self.day_end}


def day_end(market: str) -> str:
    """The market's trading-day end, HH:MM IST, from its venue contract."""
    venue = markets.get(market).venue if market in markets.keys() else "mcx"  # a market only builder rules trade (tracker.markets_shown)
    return markets._venue(venue)["trading_day_end_ist"]


def _end_offset(market: str) -> timedelta:
    h, m = (int(x) for x in day_end(market).split(":"))
    return timedelta(hours=h, minutes=m)


def _shift(market: str) -> timedelta:
    """Day D starts at (D 00:00 IST + shift): + end when the day ends in the morning, end − 24 h when after noon."""
    e = _end_offset(market)
    return e if e < timedelta(hours=12) else e - DAY


def trading_day(ms: int, market: str) -> date:
    t = datetime.fromtimestamp(ms / 1000, UTC).replace(tzinfo=None) + IST
    return (t - _shift(market)).date()


def day_start_ms(d: date, market: str) -> int:
    t = datetime(d.year, d.month, d.day) + _shift(market) - IST
    return int(t.replace(tzinfo=UTC).timestamp() * 1000)


def _weekday_before(d: date) -> date:
    d -= DAY
    while d.weekday() >= 5:
        d -= DAY
    return d


def resolve(key: str, market: str, now: datetime, first: str | None = None, last: str | None = None) -> Period:
    """key: one of NAMES; custom takes first / last as YYYY-MM-DD (trading days, inclusive). ValueError if bad."""
    if key not in NAMES:
        raise ValueError(f"unknown period {key!r}; use one of {', '.join(NAMES)}")
    today = trading_day(int(now.timestamp() * 1000), market)
    if key == "today":
        a = b = today
    elif key == "yesterday":
        a = b = _weekday_before(today)
    elif key == "this-week":
        a, b = today - timedelta(days=today.weekday()), today
    elif key == "last-week":
        a = today - timedelta(days=today.weekday() + 7)
        b = a + timedelta(days=6)
    elif key == "this-month":
        a, b = today.replace(day=1), today
    elif key == "last-month":
        b = today.replace(day=1) - DAY
        a = b.replace(day=1)
    else:
        try:
            a, b = date.fromisoformat(first or ""), date.fromisoformat(last or first or "")
        except ValueError:
            raise ValueError("custom period needs from=YYYY-MM-DD (and to=YYYY-MM-DD)") from None
        if b < a:
            a, b = b, a
        if (b - a).days > MAX_DAYS:
            raise ValueError(f"custom period longer than {MAX_DAYS} days")
    label = LABELS[key]
    if key == "custom":
        label = a.strftime("%d %b %Y") if a == b else f"{a.strftime('%d %b')} – {b.strftime('%d %b %Y')}"
    return Period(key, label, a, b, day_start_ms(a, market), day_start_ms(b + DAY, market), day_end(market))
