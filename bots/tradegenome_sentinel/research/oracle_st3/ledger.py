"""The authoritative ledger as the oracle's comparison target (never as a rule source).

Candidates are matched by natural key (module, direction, primary anchor), not by the ledger's hashed id. The
per-instant state of a candidate is reconstructed from its records: a stay is recorded only when its reason or
levels change (12_… §16), so the reason in force is the latest non-empty reason and the levels in force are the
latest non-null levels.
"""
from __future__ import annotations

import json
from collections import defaultdict
from dataclasses import dataclass, field
from pathlib import Path

from .calendar import parse

MODULES = {"sweep_reclaim": "sr", "breakout_retest": "bo"}


@dataclass
class LCand:
    id: str
    module: str
    direction: str
    anchor: str
    secondary: tuple
    detected_at: int
    seed_phase: str
    seed_state: str
    seed_reason: str
    by_t: dict = field(default_factory=lambda: defaultdict(list))  # t -> records in seq order

    @property
    def key(self):
        return (self.module, self.direction, self.anchor)


@dataclass
class Ledger:
    cands: dict[str, LCand]
    by_key: dict[tuple, LCand]
    assessments: dict[int, dict]
    refused: list[dict]
    held: dict[tuple, list]


def load(path: Path) -> Ledger:
    cands, by_key, assessments, refused, held = {}, {}, {}, [], defaultdict(list)
    for line in path.read_text(encoding="utf-8").splitlines():
        r = json.loads(line)
        typ = r["type"]
        if typ == "candidate":
            c = r["candidate"]
            lc = LCand(c["id"], MODULES[c["module_id"]], c["direction"], c["anchors"][0],
                       tuple(c["secondary_anchors"]), parse(c["detected_at"]), c["phase"], c["state"], r["reason"])
            cands[lc.id] = lc
            by_key[lc.key] = lc
            lc.by_t[parse(r["t"])].append(r)
        elif typ in ("transition", "stay"):
            cands[r["candidate"]].by_t[parse(r["t"])].append(r)
        elif typ == "held":
            cands[r["candidate"]].by_t[parse(r["t"])].append(r)
            held[(r["candidate"], parse(r["t"]))].append(r["proposal"]["to_phase"])
        elif typ == "assessment":
            assessments[parse(r["t"])] = r
        elif typ == "seed_refused":
            refused.append(r)
    return Ledger(cands, by_key, assessments, refused, held)


def instant_signature(lc: LCand, t: int, prev: tuple) -> tuple:
    """(transitions, final (state, phase, reason), held to_phases) of `lc` at instant t; `prev` is the (state,
    phase, reason) in force before t."""
    state, phase, reason = prev
    trans, held = [], []
    for r in lc.by_t.get(t, ()):
        if r["type"] == "candidate":
            state, phase, reason = r["candidate"]["state"], r["candidate"]["phase"], r["reason"]
        elif r["type"] == "transition":
            trans.append((tuple(r["from"]), tuple(r["to"]), r["reason"]))
            state, phase = r["to"]
            if r["reason"]:
                reason = r["reason"]
        elif r["type"] == "stay":
            state, phase, reason = r["state"], r["phase"], r["reason"]
        elif r["type"] == "held":
            held.append(r["proposal"]["to_phase"])
    return tuple(trans), (state, phase, reason), tuple(held)


def levels_at(lc: LCand, t: int, prev):
    """Levels in force at the end of instant t (carry forward over null-levels records)."""
    lv = prev
    for r in lc.by_t.get(t, ()):
        if r["type"] in ("transition", "stay") and r.get("levels"):
            lv = r["levels"]
    return lv
