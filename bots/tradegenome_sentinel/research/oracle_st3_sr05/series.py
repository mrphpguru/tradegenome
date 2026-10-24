"""lq-0.2 §0.3–§0.4 session series, re-derived from the 1M bars (owner resolution 5).

Buckets are UTC-epoch aligned from HISTORY_START. A bucket wholly inside a closed window is omitted; any other bucket
is an entry, valid iff every one of its minutes exists (closed minutes included, for mixed buckets). The 1M series
is every open-market minute; a missing one is an invalid entry. An invalid entry ends a contiguous run.
"""
from __future__ import annotations

from bisect import bisect_left, bisect_right
from dataclasses import dataclass, field

from .calendar import closed

TFS = {"1M": 1, "3M": 3, "5M": 5, "15M": 15, "1H": 60, "4H": 240}


@dataclass
class Series:
    tf: str
    n: int  # minutes per bucket
    opens: list[int] = field(default_factory=list)
    closes: list[int] = field(default_factory=list)
    o: list = field(default_factory=list)
    h: list = field(default_factory=list)
    l: list = field(default_factory=list)
    c: list = field(default_factory=list)
    valid: list[bool] = field(default_factory=list)
    run: list[int] = field(default_factory=list)  # run index of each entry (-1 for an invalid entry)

    def upto(self, t: int) -> int:
        """Number of entries closed by t (the last closed entry is index upto(t) - 1)."""
        return bisect_right(self.closes, t)

    def index_closing_at(self, t: int) -> int | None:
        i = self.upto(t) - 1
        return i if i >= 0 and self.closes[i] == t else None

    def first_opening_at_or_after(self, t: int) -> int:
        return bisect_left(self.opens, t)

    def same_run(self, a: int, b: int) -> bool:
        return 0 <= a <= b < len(self.run) and self.run[a] >= 0 and self.run[a] == self.run[b]


def build(m1: dict, tf: str, start: int, end: int) -> Series:
    """Entries of `tf` opening at or after `start` and closing at or before `end`."""
    n = TFS[tf]
    s = Series(tf, n)
    first = -(-start // n) * n
    run, prev_valid = -1, False
    for b in range(first, end - n + 1, n):
        minutes = range(b, b + n)
        open_minutes = [m for m in minutes if closed(m) is None]
        if not open_minutes:
            continue  # wholly closed: omitted
        if n == 1:
            bars = [m1.get(b)]
        else:
            bars = [m1.get(m) for m in minutes]
        ok = all(x is not None for x in bars)
        s.opens.append(b)
        s.closes.append(b + n)
        if ok:
            s.o.append(bars[0].o)
            s.h.append(max(x.h for x in bars))
            s.l.append(min(x.l for x in bars))
            s.c.append(bars[-1].c)
            if not prev_valid:
                run += 1
            s.run.append(run)
        else:
            s.o.append(None); s.h.append(None); s.l.append(None); s.c.append(None)
            s.run.append(-1)
        s.valid.append(ok)
        prev_valid = ok
    return s


def build_all(m1: dict, start: int, end: int) -> dict[str, Series]:
    return {tf: build(m1, tf, start, end) for tf in TFS}

