"""A replay-speed `MarketContext` that answers exactly as the P2 reference context does.

The P2 context recomputes every provider on the series truncated at `t` (12_… §15 "Known limits"): correct by
construction, but quadratic over a four-month replay. Every provider it calls is causal: an ATR, EMA, structure
event, FVG or OB stamped at or before `t` never depends on a bar that closes after `t`. So the same functions run
once on the full series, and each answer is the full result projected to `t`:

- entries: a view of the series bounded at the last entry closed by `t` (no copy);
- facts: views built only from events with `at <= t`, cached per (fact, visible event count);
- providers: values keyed at or before `t`; events, FVGs and OBs with `at` / `confirmed_at <= t`.

Sequences are returned as bounded views rather than tuples; their items are equal, in the same order.

`tests/test_sentinel_modules_p4.py` proves the equality method by method against the reference context. This is
the incremental version the P2 record requires to be "proven equal to it before it replaces it"; it replaces it
only inside the replay driver. `context/` is unchanged.
"""
from __future__ import annotations

import bisect
from collections.abc import Sequence
from itertools import islice
from datetime import datetime

from bots.tradegenome_sentinel.context.market_context import (
    FactView, MarketContext, MarketHistory, ProviderNotDeclared, _view)
from bots.tradegenome_sentinel.data.bars import require_utc
from bots.tradegenome_sentinel.facts import zones
from bots.tradegenome_sentinel.state.indicators import atr_through, ema_at
from bots.tradegenome_sentinel.state.structure import structure


class Prefix(Sequence):
    """The first `n` items of a list, without copying it."""

    __slots__ = ("_items", "_n")

    def __init__(self, items: list, n: int) -> None:
        self._items, self._n = items, n

    def __len__(self) -> int:
        return self._n

    def __getitem__(self, i):
        if isinstance(i, slice):
            return self._items[slice(*i.indices(self._n))]
        if i < 0:
            i += self._n
        if not 0 <= i < self._n:
            raise IndexError(i)
        return self._items[i]

    def __iter__(self):
        return islice(self._items, self._n)

    def __reversed__(self):
        for i in range(self._n - 1, -1, -1):
            yield self._items[i]


class ReplayHistory(MarketHistory):
    def __init__(self, series, m1, snapshot, declared=()) -> None:
        super().__init__(series, m1, snapshot, declared)
        self._closes = {tf: [e.closes_at for e in s.entries] for tf, s in self._series.items()}
        self._event_times = {fid: [e.at for e in f.events] for fid, f in self._facts}
        self._by_kind: dict[str, list[int]] = {}
        for i, (_, f) in enumerate(self._facts):
            self._by_kind.setdefault(f.kind, []).append(i)
        self._fact_views: dict[tuple[str, int], FactView] = {}
        self._full: dict[tuple[str, str], object] = {}

    def at(self, t: datetime) -> ReplayContext:
        return ReplayContext(self, require_utc(t))

    def full(self, name: str, tf: str):
        key = (name, tf)
        if key not in self._full:
            s = self._series[tf]
            if name == "atr":
                value = atr_through(s)
            elif name == "ema5":
                value = ema_at(s)
            elif name == "structure":
                tl = structure(s)
                value = (tl, [e.at for e in tl.events])
            elif name == "fvg":
                found = [f for f, _ in zones._fvgs(s)]
                value = (self._derived(found), [f.confirmed_at for f in found])
            else:
                found = zones._order_blocks(s, zones._fvgs(s))
                value = (self._derived(found), [f.confirmed_at for f in found])
            self._full[key] = value
        return self._full[key]

    def _derived(self, found) -> list[FactView]:
        out = []
        for f in found:
            f.version = self._version
            out.append(_view(f.id, f, f.confirmed_at))  # no events: the view is the same at every t >= confirmation
        return out

    def view(self, fid: str, t: datetime) -> FactView:
        n = bisect.bisect_right(self._event_times[fid], t)
        key = (fid, n)
        v = self._fact_views.get(key)
        if v is None:
            v = _view(fid, self._by_id[fid], t)
            self._fact_views[key] = v
        return v


class ReplayContext(MarketContext):
    __slots__ = ()

    def _n(self, tf: str) -> int:
        return bisect.bisect_right(self._h._closes[tf], self.t)

    def entries(self, tf: str) -> Prefix:
        return Prefix(self._h._series[tf].entries, self._n(tf))

    def bars(self, tf: str):
        return tuple(e.bar for e in self.entries(tf) if e.valid)

    def facts(self, kinds=None):
        h = self._h
        n = bisect.bisect_right(h._fact_times, self.t)
        if kinds is None:
            idx = range(n)
        else:
            idx = sorted(i for k in frozenset(kinds) for i in h._by_kind.get(k, ())[
                : bisect.bisect_right(h._by_kind.get(k, ()), n - 1)])
        return tuple(h.view(h._facts[i][0], self.t) for i in idx)

    def fact(self, fid: str):
        f = self._h._by_id.get(fid)
        return None if f is None or f.confirmed_at > self.t else self._h.view(fid, self.t)

    def _declared(self, name: str) -> None:
        if name not in self._h._declared:
            raise ProviderNotDeclared(f"provider {name!r} was not declared for this context")

    def atr(self, tf: str):
        self._declared("atr")
        n = self._n(tf)
        return self._h.full("atr", tf).get(self._h._series[tf].entries[n - 1].closes_at) if n else None

    def ema5(self, tf: str):
        self._declared("ema5")
        n = self._n(tf)
        if not n:
            return None
        last = self._h._series[tf].entries[n - 1]
        return self._h.full("ema5", tf).get(last.opened_at) if last.valid else None

    def structure_state(self, tf: str):
        self._declared("structure")
        return self._h.full("structure", tf)[0].known_at(self.t)

    def structure_events(self, tf: str):
        self._declared("structure")
        tl, times = self._h.full("structure", tf)
        return Prefix(tl.events, bisect.bisect_right(times, self.t))

    def fvgs(self, tf: str):
        self._declared("fvg")
        views, times = self._h.full("fvg", tf)
        return Prefix(views, bisect.bisect_right(times, self.t))

    def order_blocks(self, tf: str):
        self._declared("ob")
        views, times = self._h.full("ob", tf)
        return Prefix(views, bisect.bisect_right(times, self.t))
