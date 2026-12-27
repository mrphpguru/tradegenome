"""An option chain with live prices laid over the stored one (owner 27 Dec 2026: "watch the live price of each leg every
second"). The rule itself stays in options/position.py, once: it only asks a chain source for moments and prices, so the
same evaluator gives the every-minute result on history.Chain and the every-second one on SecondsChain.

A row is [ms, {"<expiry>|<strike>|<CE/PE>": [bid, ask, last]}], already steadied: each number is the middle one of the last
few seconds (Steady), so one odd print closes nothing and a real move counts from its second second.
Settings: config/option_rules.json › seconds."""
from __future__ import annotations

from bisect import bisect_right
from collections import deque
from datetime import date
from statistics import median_low

from bots.tradegenome_sentinel.options import catalog, history


def settings() -> dict:
    return catalog.rules()["seconds"]


def name(lg: dict) -> str:
    return f"{lg['expiry']}|{float(lg['strike']):g}|{lg['kind']}"


class Steady:
    """The last few prices of one leg, one a second."""

    def __init__(self, n: int) -> None:
        self.n, self.q = n, deque(maxlen=n)

    def add(self, bid, ask, last) -> list | None:
        """The middle bid, ask and last price once there are enough, else None."""
        self.q.append((bid, ask, last))
        if len(self.q) < self.n:
            return None
        cols = [[v for v in col if v] for col in zip(*self.q)]
        return [median_low(c) if len(c) * 2 > self.n else None for c in cols]


class SecondsChain:
    """history.Chain with `rows` (oldest first) laid over it. Where the live prices have a gap the stored chain answers alone."""

    def __init__(self, base, rows: list, alive_ms: int) -> None:
        self.base, self.rows, self.alive = base, rows, alive_ms
        self.at = [r[0] for r in rows]
        self.conn = getattr(base, "conn", None)
        if hasattr(base, "focus"):
            self.focus, self.unfocus = base.focus, base.unfocus

    def expiries(self, day: date) -> list[date]:
        return self.base.expiries(day)

    def latest_ms(self, before: int) -> int | None:
        i = bisect_right(self.at, before) - 1
        stored = self.base.latest_ms(before) if hasattr(self.base, "latest_ms") else before
        return max(stored or 0, self.at[i] if i >= 0 else 0) or None

    def times(self, expiry: date, lo: int, hi: int) -> list[int]:
        a, b = bisect_right(self.at, lo - 1), bisect_right(self.at, hi)
        return sorted({*self.base.times(expiry, lo, hi), *self.at[a:b]})

    def snapshot(self, ms: int, expiry: date):
        snap, i = self.base.snapshot(ms, expiry), bisect_right(self.at, ms) - 1
        if i < 0 or ms - self.at[i] > self.alive:
            return snap
        chain = dict(snap.chain) if snap else {}
        for k, (bid, ask, last) in self.rows[i][1].items():
            exp, strike, kind = k.split("|")
            if exp == expiry.isoformat():
                chain[float(strike)] = {**chain.get(float(strike), {"CE": None, "PE": None}), kind: {"ltp": last, "bid": bid, "ask": ask, "oi": None}}
        return history.Snap(ms=ms, chain=chain, future=snap.future if snap else None, source="live")
