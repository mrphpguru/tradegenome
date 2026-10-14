"""Fact and lifecycle-event records (lq-0.1 §0.1 shape). A fact's state at t is the projection of its events with
`at <= t`; facts and events are immutable."""
from __future__ import annotations

import hashlib
import json
from dataclasses import asdict, dataclass, field
from datetime import datetime
from decimal import Decimal

from bots.tradegenome_sentinel import definition


@dataclass(frozen=True)
class Event:
    kind: str  # taken | sweep | run | sweep_failed | sweep_unresolved (lq-0.4) | expired | gap
    #            zones (lq-0.5): touch | ce | fill | invalid | mitigated
    at: datetime
    attributes: dict = field(default_factory=dict)


@dataclass
class Fact:
    kind: str  # liq.level | liq.pool | liq.pdh | liq.pdl | fvg | ob (lq-0.5)
    tf: str
    side: str  # buy_side (above price) | sell_side (below price) | zones: bull | bear
    price: Decimal
    formed_at: datetime
    confirmed_at: datetime
    derived_from: tuple = ()
    attributes: dict = field(default_factory=dict)
    events: list[Event] = field(default_factory=list)
    version: str = field(default_factory=definition.current, init=False, repr=False, compare=False)  # at creation

    @property
    def id(self) -> str:
        body = [self.kind, self.tf, self.side, str(self.price), self.formed_at.isoformat(), self.version]
        if self.kind == "liq.pool":
            # A superseding pool can share its predecessor's extreme price and earliest formation time; its
            # confirmation time and (canonically ordered) members make it a different fact.
            body += [self.confirmed_at.isoformat(), sorted(self.derived_from)]
        return hashlib.sha256(json.dumps(body).encode()).hexdigest()[:16]

    def state_at(self, t: datetime) -> str:
        """pending (not yet confirmed) | active | taken | swept | run | sweep_failed | expired | pooled | unknown (gap)
        | zones: touched | invalidated | mitigated (ce / fill are recorded and leave the state unchanged)."""
        if self.confirmed_at > t:
            return "pending"
        state = "active"
        for e in self.events:
            if e.at > t:
                break
            if state == "pooled":
                continue  # absorbed into a pool: the pool carries the liquidity from here on
            state = {"pooled": "pooled", "taken": "taken", "sweep": "swept", "run": "run", "expired": "expired", "gap": "unknown",
                     "sweep_failed": "sweep_failed", "sweep_unresolved": "swept", "touch": "touched",
                     "invalid": "invalidated", "mitigated": "mitigated"}.get(e.kind, state)
        return state

    def to_json(self) -> dict:
        d = asdict(self)
        del d["version"]  # recorded once, as the snapshot's "definition"
        d["id"] = self.id
        return json.loads(json.dumps(d, default=str))
