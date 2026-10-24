"""The strategy-module contract (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §3–§5, amended by §14).

A module imports only this file. It declares a `ModuleManifest` and implements `seed` and `step` as pure functions of
the market context, the candidate's own view and its parameters. Nothing a module returns takes effect until the
engine has validated it. Modules never stamp time, create ids, compute risk or costs, rank, persist or simulate.
"""
from __future__ import annotations

import hashlib
import json
from collections.abc import Mapping, Sequence
from dataclasses import dataclass, field
from datetime import datetime
from decimal import Decimal
from typing import Any, Literal, Protocol

# ---- generic lifecycle (engine-owned; §4.1) ---------------------------------------------------------------------
DETECTED, DEVELOPING, AWAITING, ACTIONABLE = "DETECTED", "DEVELOPING", "AWAITING_CONFIRMATION", "ACTIONABLE"
TRIGGERED, CLOSED, CANCELLED = "TRIGGERED", "CLOSED", "CANCELLED"
INVALIDATED, EXPIRED, UNEVALUABLE = "INVALIDATED", "EXPIRED", "UNEVALUABLE"
PROGRESS = (DETECTED, DEVELOPING, AWAITING, ACTIONABLE)  # the states a module may move a candidate through
MODULE_ENDS = (INVALIDATED, EXPIRED, UNEVALUABLE)  # terminal states a module may propose
ENGINE_ONLY = (TRIGGERED, CLOSED, CANCELLED)  # reached only through the engine's entry/simulation path (P6+)
TERMINAL = MODULE_ENDS + (CLOSED, CANCELLED)
SEED_STATES = (DETECTED, DEVELOPING)

# ---- reason-code kinds ------------------------------------------------------------------------------------------
WAIT, U = "WAIT", "UNEVALUABLE"
KIND_FOR_END = {INVALIDATED: "INVALIDATED", EXPIRED: "EXPIRED", UNEVALUABLE: U}
REASON_KINDS = (WAIT, U, "INVALIDATED", "EXPIRED", "SEED_REFUSED")

LONG, SHORT, UNDECIDED = "long", "short", "undecided"


@dataclass(frozen=True)
class ParamSpec:
    name: str
    unit: str  # atr | r | bars | minutes | price | ratio | count | flag
    default: Any
    tag: Literal["F", "D", "S"]


@dataclass(frozen=True)
class ReasonCode:
    code: str  # namespaced: "<prefix>.NAME"
    kind: str  # one of REASON_KINDS


@dataclass(frozen=True)
class Requirements:
    timeframes: frozenset[str]
    evaluate_on: frozenset[str]  # timeframe closes on which the module is evaluated
    derived: frozenset[str]  # context providers the module calls
    warmup: Mapping[str, int] = field(default_factory=dict)  # contiguous valid entries per timeframe before any seed
    max_lifetime_minutes: int | None = None  # open-market minutes from detection; engine-enforced (§4.1 rule 6)


@dataclass(frozen=True)
class ModuleManifest:
    module_id: str
    version: str
    family: str
    spec_doc: str
    reason_prefix: str  # every reason code of the module starts with "<prefix>."
    params_schema: tuple[ParamSpec, ...]
    requires: Requirements
    phases: tuple[tuple[str, str], ...]  # ordered (phase, generic state)
    reason_codes: tuple[ReasonCode, ...]
    counter_checks: tuple[str, ...]
    anchor_used_code: str  # logged when a seed is refused because its anchors were already used (§4.1 rule 5)
    conflict_from_phase: str | None = None  # same-module opposite-direction hold from this phase on (§14 C4)
    conflict_code: str | None = None  # the WAIT code recorded while held

    def phase_index(self, phase: str) -> int:
        return [p for p, _ in self.phases].index(phase)

    def state_of(self, phase: str) -> str:
        return dict(self.phases)[phase]

    def reason(self, code: str) -> ReasonCode | None:
        return next((r for r in self.reason_codes if r.code == code), None)


@dataclass(frozen=True)
class Evidence:
    code: str
    polarity: Literal["for", "against", "neutral"]
    kind: Literal["fact", "derived", "absence", "inference"]
    observed_at: datetime
    fact_ids: tuple[str, ...] = ()
    inputs: Mapping[str, str] = field(default_factory=dict)
    provider: str = ""
    basis: tuple[str, ...] = ()  # inference: the evidence codes it rests on
    blocking: bool = False  # an unresolved `against` item that counts in rank key 2


@dataclass(frozen=True)
class Target:
    price: Decimal
    basis: str  # the fact id it rests on


@dataclass(frozen=True)
class Levels:
    entry_ref: Decimal
    stop: Decimal
    stop_basis: str
    targets: tuple[Target, ...]
    expires_at: datetime
    entry_zone: tuple[Decimal, Decimal] | None = None  # (top, bottom); None = market at trigger
    invalidation: tuple[Mapping[str, str], ...] = ()


@dataclass(frozen=True)
class WatchItem:
    code: str
    detail: Mapping[str, str] = field(default_factory=dict)


@dataclass(frozen=True)
class Seed:
    anchors: tuple[str, ...]  # primary anchor fact ids (visible at t)
    direction: str  # long | short | undecided
    phase: str
    reason: str
    evidence: tuple[Evidence, ...] = ()
    secondary_anchors: tuple[str, ...] = ()


@dataclass(frozen=True)
class Step:
    kind: Literal["stay", "advance", "end"]
    reason: str
    to_state: str | None = None
    to_phase: str | None = None
    evidence: tuple[Evidence, ...] = ()
    levels: Levels | None = None
    watch: tuple[WatchItem, ...] = ()
    # matched / declared conditions of the current phase (rank key 4); eng-0.3 also accepts (met, declared, pending)
    conditions: tuple[int, int] | tuple[int, int, int] | None = None


@dataclass(frozen=True)
class TransitionView:
    at: datetime
    state: str
    phase: str
    reason: str


@dataclass(frozen=True)
class CandidateView:
    """What a module sees of one of its candidates: never another candidate, never the ledger."""
    id: str
    direction: str
    state: str
    phase: str
    detected_at: datetime
    anchors: tuple[str, ...]
    secondary_anchors: tuple[str, ...]
    levels: Levels | None
    history: tuple[TransitionView, ...]


class StrategyModule(Protocol):
    manifest: ModuleManifest

    def seed(self, ctx: Any, params: Mapping[str, Any]) -> Sequence[Seed]: ...

    def step(self, cand: CandidateView, ctx: Any, params: Mapping[str, Any]) -> Step: ...


def params_hash(module_id: str, version: str, params: Mapping[str, Any]) -> str:
    body = json.dumps([module_id, version, sorted((k, str(v)) for k, v in params.items())])
    return hashlib.sha256(body.encode()).hexdigest()[:16]


def default_params(manifest: ModuleManifest) -> dict[str, Any]:
    return {p.name: p.default for p in manifest.params_schema}
