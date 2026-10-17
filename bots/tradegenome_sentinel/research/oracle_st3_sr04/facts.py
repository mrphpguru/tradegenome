"""lq-0.5 facts as plain records (lq-0.1 §0.1, §1.4, §3; lq-0.5 §1), with as-of state and the shared take group
(13_… §11 O-2b; 14_… §11). Events after the development end are dropped on load."""
from __future__ import annotations

from dataclasses import dataclass, field
from decimal import Decimal

from .calendar import parse

LIQ_KINDS = ("liq.level", "liq.pool", "liq.pdh", "liq.pdl")
ZONE_KINDS = ("fvg", "ob")
KIND_RANK = {"liq.pool": 0, "liq.level": 1, "liq.pdh": 2, "liq.pdl": 2}
TF_RANK = {"4H": 0, "1H": 1}
LIQ_STATE = {"taken": "taken", "sweep": "swept", "run": "run", "sweep_failed": "failed", "expired": "expired",
             "pooled": "pooled", "gap": "unknown"}
ZONE_STATE = {"touch": "touched", "invalid": "invalidated", "mitigated": "mitigated", "expired": "expired",
              "gap": "unknown"}


@dataclass
class Ev:
    kind: str
    at: int
    attrs: dict


@dataclass
class Fact:
    id: str
    kind: str
    tf: str
    side: str
    price: Decimal
    confirmed_at: int
    attrs: dict
    events: list[Ev] = field(default_factory=list)
    formed_at: int = 0

    def first(self, kind: str, t: int | None = None) -> Ev | None:
        for e in self.events:
            if e.kind == kind and (t is None or e.at <= t):
                return e
        return None

    def state_at(self, t: int) -> str | None:
        """None before confirmation; otherwise the projection of the events with at <= t."""
        if self.confirmed_at > t:
            return None
        table = LIQ_STATE if self.kind in LIQ_KINDS else ZONE_STATE
        state = "active"
        for e in self.events:
            if e.at > t:
                break
            if e.kind in table:
                state = table[e.kind]
        return state

    @property
    def top(self) -> Decimal:
        return Decimal(str(self.attrs["top"]))

    @property
    def bottom(self) -> Decimal:
        return Decimal(str(self.attrs["bottom"]))


def load(snapshot: dict, end: int) -> list[Fact]:
    out = []
    for f in snapshot["facts"]:
        conf = parse(f["confirmed_at"])
        if conf > end:
            continue
        evs = [Ev(e["kind"], parse(e["at"]), e.get("attributes") or {}) for e in f["events"]]
        evs = sorted((e for e in evs if e.at <= end), key=lambda e: e.at)
        out.append(Fact(f["id"], f["kind"], f["tf"], f["side"], Decimal(str(f["price"])), conf,
                        f.get("attributes") or {}, evs, parse(f["formed_at"])))
    return out


def is_anchor_kind(f: Fact) -> bool:
    """SR-1 / BO-1: 1H / 4H levels and pools, PDH / PDL."""
    return (f.kind in ("liq.level", "liq.pool") and f.tf in ("1H", "4H")) or f.kind in ("liq.pdh", "liq.pdl")


def take_info(f: Fact):
    """(take minute open, taken.at) or None."""
    e = f.first("taken")
    if e is None:
        return None
    return parse(e.attrs["minute_utc"]), e.at


def active_before_take(f: Fact) -> bool:
    """13_… §5.1 S1 #3 with §17.3: state at the take minute's open is active."""
    ti = take_info(f)
    return ti is not None and f.state_at(ti[0]) == "active"


def primary_key(f: Fact):
    return (KIND_RANK[f.kind], TF_RANK.get(f.tf, 2), f.id)


def take_groups(facts: list[Fact]) -> dict[tuple, list[Fact]]:
    """Same-side anchor-kind facts meeting S1 #1–3, keyed by (side, take minute); members sorted primary first."""
    groups: dict[tuple, list[Fact]] = {}
    for f in facts:
        if not is_anchor_kind(f) or not active_before_take(f):
            continue
        groups.setdefault((f.side, take_info(f)[0]), []).append(f)
    return {k: sorted(v, key=primary_key) for k, v in groups.items()}
