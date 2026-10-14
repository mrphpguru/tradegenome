"""Point-in-time market context (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §7.1): a read-only projection over prebuilt
facts and session series. `MarketHistory.at(t)` is the only way in; a `MarketContext` answers for its own `t` only
and has no method that takes another time.

At `t` a context exposes:
- completed session entries and bars, `closes_at <= t`;
- the forming bar of a timeframe, as a separate type (`data/asof.FormingBar`), never as a completed bar;
- facts with `confirmed_at <= t`, carrying only their events with `at <= t` and the state `Fact.state_at(t)`;
- regime rows with `at <= t`;
- declared derived providers. Each is computed by the existing function on the series truncated at `t`, so a
  provider cannot read a bar that closes after `t`.

No fact is detected or stored here. Lower-timeframe FVG and OB values are the as-of use of `facts/zones` that lq-0.5
§1 reserves for the candidate layer. They are never persisted.
"""
from __future__ import annotations

import bisect
from collections.abc import Iterable, Mapping
from dataclasses import dataclass
from datetime import datetime
from decimal import Decimal
from types import MappingProxyType

from bots.tradegenome_sentinel.context.snapshot import Snapshot
from bots.tradegenome_sentinel.data.asof import FormingBar, MarketData
from bots.tradegenome_sentinel.data.bars import Bar, require_utc
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts import zones
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.facts.regime import RegimeRow
from bots.tradegenome_sentinel.state.indicators import atr_through, ema_at
from bots.tradegenome_sentinel.state.structure import Event as StructureEvent
from bots.tradegenome_sentinel.state.structure import structure

CONTEXT_VERSION = "ctx-0.1"
PROVIDERS = frozenset({"atr", "ema5", "structure", "fvg", "ob"})


class ProviderNotDeclared(LookupError):
    pass


@dataclass(frozen=True)
class FactView:
    id: str
    kind: str
    tf: str
    side: str
    price: Decimal
    formed_at: datetime
    confirmed_at: datetime
    derived_from: tuple[str, ...]
    attributes: Mapping[str, object]
    events: tuple[Event, ...]  # only those with at <= t
    state: str  # Fact.state_at(t)


def _view(fid: str, f: Fact, t: datetime) -> FactView:
    events = tuple(Event(e.kind, e.at, MappingProxyType(dict(e.attributes))) for e in f.events if e.at <= t)
    return FactView(fid, f.kind, f.tf, f.side, f.price, f.formed_at, f.confirmed_at, tuple(f.derived_from),
                    MappingProxyType(dict(f.attributes)), events, f.state_at(t))


class MarketHistory:
    """Everything a context may project from, built once. `series` are the calendar's session series by timeframe
    label; `m1` the 1M bars they were built from (for forming bars); `snapshot` the verified Observer snapshot."""

    def __init__(self, series: Mapping[str, SessionSeries], m1: Mapping[datetime, Bar], snapshot: Snapshot,
                 declared: Iterable[str] = ()) -> None:
        declared = frozenset(declared)
        if declared - PROVIDERS:
            raise ValueError(f"unknown providers {sorted(declared - PROVIDERS)}; known: {sorted(PROVIDERS)}")
        self._declared = declared
        self._series = dict(series)
        self._forming = MarketData(m1)
        self._facts = sorted(snapshot.facts, key=lambda p: p[1].confirmed_at)  # stable: keeps snapshot order on ties
        self._fact_times = [f.confirmed_at for _, f in self._facts]
        self._by_id = {fid: f for fid, f in self._facts}
        self._regime = {tf: tuple(sorted(rows, key=lambda r: r.at)) for tf, rows in snapshot.regime.items()}
        self._regime_times = {tf: [r.at for r in rows] for tf, rows in self._regime.items()}
        self._version = snapshot.definition
        self._memo: dict[tuple[str, str], tuple[int, object]] = {}
        self.versions = MappingProxyType({"facts": snapshot.definition, "facts_sha256": snapshot.facts_sha256,
                                          "regime": snapshot.regime_version, "dataset": snapshot.dataset_id,
                                          "context": CONTEXT_VERSION})

    def at(self, t: datetime) -> MarketContext:
        return MarketContext(self, require_utc(t))


class MarketContext:
    __slots__ = ("_h", "t")

    def __init__(self, history: MarketHistory, t: datetime) -> None:
        self._h, self.t = history, t

    # ---- bars ---------------------------------------------------------------------------------------------------
    def entries(self, tf: str) -> tuple[Entry, ...]:
        """Completed session entries (valid bars and invalid markers), oldest first."""
        return tuple(self._h._series[tf].upto(self.t))

    def bars(self, tf: str) -> tuple[Bar, ...]:
        return tuple(e.bar for e in self._h._series[tf].upto(self.t) if e.valid)

    def forming(self, tf: str) -> FormingBar | None:
        """The bucket in progress at t, from the 1M bars closed by t. Never a completed bar."""
        return self._h._forming.as_of(self.t).forming(self._h._series[tf].tf)

    # ---- facts and regime ---------------------------------------------------------------------------------------
    def facts(self, kinds: Iterable[str] | None = None) -> tuple[FactView, ...]:
        wanted = None if kinds is None else frozenset(kinds)
        n = bisect.bisect_right(self._h._fact_times, self.t)
        return tuple(_view(fid, f, self.t) for fid, f in self._h._facts[:n] if wanted is None or f.kind in wanted)

    def fact(self, fid: str) -> FactView | None:
        f = self._h._by_id.get(fid)
        return None if f is None or f.confirmed_at > self.t else _view(fid, f, self.t)

    def regime(self, tf: str) -> tuple[RegimeRow, ...]:
        rows = self._h._regime.get(tf, ())
        return rows[: bisect.bisect_right(self._h._regime_times.get(tf, []), self.t)]

    # ---- declared derived providers -----------------------------------------------------------------------------
    def _prefix(self, name: str, tf: str):
        if name not in self._h._declared:
            raise ProviderNotDeclared(f"provider {name!r} was not declared for this context")
        series = self._h._series[tf]
        upto = series.upto(self.t)
        return SessionSeries(series.tf, list(upto)), (name, tf), len(upto)

    def _computed(self, name: str, tf: str, compute):
        prefix, key, n = self._prefix(name, tf)
        hit = self._h._memo.get(key)
        if hit is None or hit[0] != n:
            hit = (n, compute(prefix))
            self._h._memo[key] = hit
        return prefix, hit[1]

    def atr(self, tf: str) -> Decimal | None:
        """Wilder ATR(14) through the last completed entry of `tf` (None during warm-up or after an invalid entry)."""
        prefix, values = self._computed("atr", tf, atr_through)
        return values.get(prefix.entries[-1].closes_at) if prefix.entries else None

    def ema5(self, tf: str) -> Decimal | None:
        """EMA5 at the close of the last completed entry of `tf` (None until 50 contiguous entries)."""
        prefix, values = self._computed("ema5", tf, ema_at)
        if not prefix.entries or not prefix.entries[-1].valid:
            return None
        return values.get(prefix.entries[-1].opened_at)

    def structure_state(self, tf: str) -> str | None:
        """The known structure state at t, or None while more than one state is possible (lq-0.2 §1.3)."""
        _, timeline = self._computed("structure", tf, structure)
        return timeline.known_at(self.t)

    def structure_events(self, tf: str) -> tuple[StructureEvent, ...]:
        _, timeline = self._computed("structure", tf, structure)
        return tuple(timeline.events)

    def fvgs(self, tf: str) -> tuple[FactView, ...]:
        """Qualified FVGs of `tf` (lq-0.1 §1.6 / lq-0.5 §1 rules) confirmed by t; computed, never persisted."""
        _, found = self._computed("fvg", tf, zones._fvgs)
        return tuple(self._derived_view(f) for f, _ in found)

    def order_blocks(self, tf: str) -> tuple[FactView, ...]:
        """Order blocks of `tf` (lq-0.1 §1.7 / lq-0.5 §1 rules) confirmed by t; computed, never persisted."""
        _, found = self._computed("ob", tf, lambda s: zones._order_blocks(s, zones._fvgs(s)))
        return tuple(self._derived_view(f) for f in found)

    def _derived_view(self, f: Fact) -> FactView:
        f.version = self._h._version  # ids of derived values are stamped with the snapshot's definition, not the global
        return _view(f.id, f, self.t)
