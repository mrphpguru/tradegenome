"""THE expiry rules library (SC-1 R19; config/option_rules.json › expiries): which listed expiry a leg's rule picks
on a day. The listed dates come from their owner (options/kotak_chain.expiries / the chain warehouse), never a list
here. Weekly = the n-th listed expiry on or after the day; monthly = the last listed expiry of a month; quarterly =
the monthly of Mar / Jun / Sep / Dec, the first one in a month AFTER the day's month (RSI 52/32 rule 2, doc 104).
"""
from __future__ import annotations

from datetime import date, timedelta
from functools import lru_cache


def monthly(expiries: list[date], y: int, m: int) -> date | None:
    es = [e for e in expiries if e.year == y and e.month == m]
    return max(es) if es else None


def _next_month(y: int, m: int) -> tuple[int, int]:
    return (y + 1, 1) if m == 12 else (y, m + 1)


def quarterly_after(expiries: list[date], d: date, skip: int = 0) -> date | None:
    y, m, found = d.year, d.month, []
    for _ in range(15):
        y, m = _next_month(y, m)
        if m in (3, 6, 9, 12):
            e = monthly(expiries, y, m)
            if e:
                found.append(e)
                if len(found) > skip:
                    return found[skip]
    return None


def month_n(expiries: list[date], d: date, n: int = 0) -> date | None:
    """This month's monthly expiry (n = 0) if it is still to come on day d, else next month's; n months later."""
    y, m = d.year, d.month
    e = monthly(expiries, y, m)
    if e is None or e < d:
        y, m = _next_month(y, m)
    for _ in range(n):
        y, m = _next_month(y, m)
    return monthly(expiries, y, m)


@lru_cache(maxsize=1)
def _holidays() -> dict[str, frozenset[str]]:
    from bots.tradegenome_sentinel import session_catalog
    return {v: frozenset(session_catalog.market(v).get("holidays") or []) for v in ("nse", "mcx")}


def holiday(market: str | None, d: date) -> bool:
    """The exchange is closed that whole day, by its own list (config/sessions.json › markets › holidays). Stored prices show a past
    holiday; a trade held on paper has to know the next one before it comes."""
    m = str(market or "")
    venue = "mcx" if m.startswith("mcx") else "nse" if m in ("nse", "nifty", "banknifty", "sensex") else None
    return venue is not None and d.isoformat() in _holidays()[venue]


def close_day(expiry: date, n: int, is_open=None) -> date:
    """The n-th trading day before the expiry (n = 0: the expiry day itself). Weekends never trade; is_open(day) says so of a
    weekday (an exchange holiday). A Monday expiry is left on Friday, never on the Monday itself (natural gas, 24 Aug 2026)."""
    d = expiry
    for _ in range(n):
        d -= timedelta(days=1)
        for _ in range(10):  # a longer closure than that is missing data, not a holiday
            if d.weekday() < 5 and (is_open is None or is_open(d)):
                break
            d -= timedelta(days=1)
    return d


def last_day(market: str | None, exits: list[dict], legs: list[dict]) -> tuple[date, int] | None:
    """(the day an open trade closes at the latest, trading days before its nearest expiry), by the exchange's calendar; None when
    the rule has no such exit or no leg carries its expiry."""
    n = next((int(x["value"]) for x in exits if x["kind"] == "before_expiry_days"), None)
    exps = [date.fromisoformat(str(lg["expiry"])[:10]) for lg in legs if lg.get("expiry")]
    return (close_day(min(exps), n, lambda d: not holiday(market, d)), n) if n is not None and exps else None


def resolve(rule: dict, expiries: list[date], d: date) -> date | None:
    """The expiry a leg's rule ({"rule": "week" | "month" | "quarter", "n": int}) picks on day d, or None."""
    xs = sorted(set(expiries))
    n = int(rule.get("n", 0))
    r = rule.get("rule")
    if r == "week":
        ahead = [e for e in xs if e >= d]
        return ahead[n] if n < len(ahead) else None
    if r == "month":
        return month_n(xs, d, n)
    if r == "quarter":
        return quarterly_after(xs, d, n)
    return None
