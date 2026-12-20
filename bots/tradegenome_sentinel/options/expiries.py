"""THE expiry rules library (SC-1 R19; config/option_rules.json › expiries): which listed expiry a leg's rule picks
on a day. The listed dates come from their owner (options/kotak_chain.expiries / the chain warehouse), never a list
here. Weekly = the n-th listed expiry on or after the day; monthly = the last listed expiry of a month; quarterly =
the monthly of Mar / Jun / Sep / Dec, the first one in a month AFTER the day's month (RSI 52/32 rule 2, doc 104).
"""
from __future__ import annotations

from datetime import date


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
