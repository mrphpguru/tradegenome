"""Clock (time-family) marks (Mark Library, SB-4 §7d): lines from the clock. open-1: the open of the market's trading day, of the
week's first trading day, of the month's first trading day. The trading day is the market's day window of
config/levels.json (CME day / NSE day / MCX session), resolved by the session catalog (THUMB RULE: no clock time here).
A week / month owns the trading days that END in it (the CME day opens the evening before)."""
from __future__ import annotations

from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import session_catalog

MIN = 60_000


def day_window(market: str) -> str:
    from bots.tradegenome_sentinel.strategies import levels
    dw = levels.registry()["kinds"]["prev_day"]["day_window"]
    return dw.get(session_catalog.set_of(market), dw["world"])


def _days(wid: str, tz: str, at: int, back: int) -> list[tuple[int, int]]:
    """Trading-day instances (start, end) that started by `at`, newest first."""
    z = ZoneInfo(tz)
    d0 = datetime.fromtimestamp(at / 1000, z).date()
    seen, out = set(), []
    for k in range(-1, back + 1):
        r = session_catalog.resolve(wid, d0 - timedelta(days=k), tz)
        if r and r[0] <= at and r not in seen:
            seen.add(r)
            out.append(r)
    return sorted(out, reverse=True)


def open_price(period: str, f: dict, market: str, tz: str, at: int) -> dict | None:
    wid = day_window(market)
    days = _days(wid, tz, at, 40 if period == "month" else 10)
    if not days:
        return None
    z = ZoneInfo(tz)
    end_date = lambda r: datetime.fromtimestamp((r[1] - 1) / 1000, z).date()  # noqa: E731
    cur = days[0]
    if period == "day":
        pick = [cur]
    else:  # the first trading day of the week / month that traded (a holiday's empty instance is skipped)
        key = (lambda r: end_date(r).isocalendar()[:2]) if period == "week" else (lambda r: (end_date(r).year, end_date(r).month))
        pick = sorted((r for r in days if key(r) == key(cur)), key=lambda r: r[0])
    for r in pick:
        t = r[0] - r[0] % MIN
        for k in range(0, 15):  # the first minute that traded (a quiet open can miss a minute or two)
            c = f.get(t + k * MIN)
            if c is None:
                continue
            if t + (k + 1) * MIN > at:
                return None  # not known yet when the step starts
            o = float(c[0])
            from bots.tradegenome_sentinel import marks
            return {"name": marks.name(f"open:{period}"), "high": o, "low": o, "mid": o, "range": 0.0,
                    "start_ms": None, "from_ms": t + (k + 1) * MIN}
    return None


def opening_gap(period: str, f: dict, market: str, tz: str, at: int) -> dict | None:
    """gap-1 (owner 28 Dec 2026, the 5 videos: "New Day / New Week Opening Gap", NDOG / NWOG; on NSE the overnight gap):
    the band between the last close BEFORE the trading day (day) or the week (week) opened and its first traded open. The
    open is open_price's (same trading day, same first traded minute); the close is the last traded minute before that open,
    at most 4 days back (a weekend, a holiday). high / low = the band's edges; one price when nothing gapped. Known once
    the open's first minute has closed."""
    o = open_price(period, f, market, tz, at)
    if o is None:
        return None
    t_open = o["from_ms"] - MIN
    prev = next(((t, c) for k in range(1, 4 * 1440 + 1) if (c := f.get((t := t_open - k * MIN))) is not None), None)
    if prev is None:
        return None
    close = float(prev[1][3])
    hi, lo = max(close, o["high"]), min(close, o["high"])
    from bots.tradegenome_sentinel import marks
    return {"name": marks.name(f"gap:{period}"), "high": hi, "low": lo, "mid": (hi + lo) / 2, "range": hi - lo,
            "start_ms": prev[0] + MIN, "from_ms": o["from_ms"], "close": close, "open": o["high"]}
