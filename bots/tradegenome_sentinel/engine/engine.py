"""The opportunity engine core (architecture §4–§5, §7.1, §8; amendments C3 and C4 of §14).

`Engine.evaluate(ctx)` runs one evaluation instant `t = ctx.t`:
1. inside a closed window → WAIT `MARKET_CLOSED`; no module is called;
2. per module (ordered by module id):
   - its declared warm-up is checked; if unmet, the module is UNEVALUABLE at t and is not called;
   - candidates past the declared lifetime end EXPIRED (`ENGINE.LIFETIME`);
   - seeds are validated, deduplicated by key and refused on used anchors;
   - each open candidate is stepped, re-stepped within the same t until `stay` or `end` (C3);
3. one assessment: candidates ranked by the exposed key, conflicts, clusters and an explicit decision with reasons.

Every proposal is validated (engine/lifecycle.py). An invalid one changes nothing and is logged as `module_defect`.
Times are stamped by the engine (`at = t`). Candidates are immutable records; a transition replaces the record.
The engine has no market literal, no clock and no order path. ACTIONABLE → TRIGGERED / CANCELLED (the entry recheck)
and CLOSED (simulation) belong to P6.
"""
from __future__ import annotations

import hashlib
import json
from collections.abc import Mapping
from dataclasses import dataclass, field, replace
from datetime import datetime, timedelta
from decimal import Decimal
from typing import Any

from bots.tradegenome_sentinel.engine import lifecycle
from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, EXPIRED, LONG, PROGRESS, REASON_KINDS, SEED_STATES, SHORT, TERMINAL, U, CandidateView, Evidence,
    Levels, ModuleManifest,
    Seed, Step, StrategyModule, TransitionView, default_params, params_hash)
from bots.tradegenome_sentinel.engine.ledger import Ledger, jsonable
from bots.tradegenome_sentinel.engine.rank import rank_key, rank_key_03, rank_view, rank_view_03
from bots.tradegenome_sentinel.engine.risk import RiskView, risk_view

ENGINE_VERSION = "eng-0.2"  # eng-0.1 → 0.2: a held candidate's stay reports the conflict code (C4; §20)
# eng-0.3 (§23): rank key 4 counts a pending condition as neither met nor failed. Only module sets that ask for it run
# under it; the default stays eng-0.2, so every earlier run replays unchanged.
RANKERS = {"eng-0.2": (rank_key, rank_view), "eng-0.3": (rank_key_03, rank_view_03)}
MINUTE = timedelta(minutes=1)
LIFETIME_CODE = "ENGINE.LIFETIME"


@dataclass(frozen=True)
class Candidate:
    id: str  # = candidate_key
    module_id: str
    module_version: str
    params_hash: str
    instrument: str
    direction: str
    anchors: tuple[str, ...]  # primary, sorted
    secondary_anchors: tuple[str, ...]
    overlap_group: str
    detected_at: datetime
    state: str
    phase: str
    last_reason: str
    levels: Levels | None
    evidence: tuple[Evidence, ...]  # from the latest applied step
    conditions: tuple[int, int] | None
    history: tuple[TransitionView, ...]

    def view(self) -> CandidateView:
        return CandidateView(self.id, self.direction, self.state, self.phase, self.detected_at, self.anchors,
                             self.secondary_anchors, self.levels, self.history)


@dataclass(frozen=True)
class Conflict:
    a: str
    b: str
    kind: str  # "direction" (cross-candidate, opposite directions) | "held" (same-module hold, C4)
    shared_anchor: bool
    blocking: bool


@dataclass(frozen=True)
class Assessment:
    instrument: str
    t: datetime
    available_at: datetime
    decision: str  # SETUP | WATCH | WAIT | UNEVALUABLE
    reasons: tuple[str, ...]
    best: str | None
    ranked: tuple[str, ...]
    rank_keys: tuple[Mapping[str, Any], ...]
    risk: Mapping[str, Any]  # by candidate id (candidates with levels)
    conflicts: tuple[Conflict, ...]
    clusters: tuple[tuple[str, ...], ...]
    unevaluable: Mapping[str, tuple[str, ...]]  # module id → codes
    closed_since_last: tuple[Mapping[str, str], ...]
    defects: int  # module-defect records written at t
    versions: Mapping[str, Any]


def candidate_key(module_id: str, version: str, phash: str, instrument: str, direction: str, anchors) -> str:
    body = json.dumps([module_id, version, phash, instrument, direction, sorted(anchors)])
    return hashlib.sha256(body.encode()).hexdigest()[:16]


def overlap_group(direction: str, anchors) -> str:
    return hashlib.sha256(json.dumps([direction, sorted(anchors)]).encode()).hexdigest()[:16]


@dataclass
class _Registered:
    module: StrategyModule
    params: dict
    params_hash: str


@dataclass
class _Instant:
    defects: int = 0
    closed: list = field(default_factory=list)
    unevaluable: dict = field(default_factory=dict)


class Engine:
    def __init__(self, instrument_id: str, calendar, costs, policy, decision_delay: timedelta,
                 slippage_per_fill: Decimal, ledger: Ledger, context_versions: Mapping[str, Any],
                 version: str = ENGINE_VERSION) -> None:
        self.version = version
        self._rank_key, self._rank_view = RANKERS[version]
        self.instrument_id, self.calendar, self.costs, self.policy = instrument_id, calendar, costs, policy
        self.decision_delay, self.slippage = decision_delay, slippage_per_fill
        self.ledger = ledger
        self._modules: dict[str, _Registered] = {}
        self._candidates: dict[str, Candidate] = {}
        self._context_versions = dict(context_versions)
        self._last_t: datetime | None = None
        self._refused: set[tuple] = set()

    # ---- registration -------------------------------------------------------------------------------------------
    def register(self, module: StrategyModule, params: Mapping[str, Any] | None = None) -> str:
        m: ModuleManifest = module.manifest
        if m.module_id in self._modules:
            raise ValueError(f"module {m.module_id} is already registered")
        merged = default_params(m) | dict(params or {})
        unknown = set(merged) - {p.name for p in m.params_schema}
        if unknown:
            raise ValueError(f"{m.module_id}: undeclared parameters {sorted(unknown)}")
        for code in [m.anchor_used_code] + ([m.conflict_code] if m.conflict_code else []):
            if m.reason(code) is None:
                raise ValueError(f"{m.module_id}: {code} is not a declared reason code")
        states = [s for _, s in m.phases]
        if not states or states[0] not in SEED_STATES or any(s not in PROGRESS for s in states) or any(
                PROGRESS.index(b) - PROGRESS.index(a) not in (0, 1) for a, b in zip(states, states[1:])):
            raise ValueError(f"{m.module_id}: phase states must start DETECTED/DEVELOPING and move forward one state "
                             f"at a time: {states}")
        if len({p for p, _ in m.phases}) != len(m.phases):
            raise ValueError(f"{m.module_id}: duplicate phase names")
        bad = [r.code for r in m.reason_codes if not r.code.startswith(m.reason_prefix + ".") or r.kind not in REASON_KINDS]
        if bad:
            raise ValueError(f"{m.module_id}: reason codes outside the namespace or of unknown kind: {bad}")
        if m.conflict_from_phase is not None and m.conflict_from_phase not in [p for p, _ in m.phases]:
            raise ValueError(f"{m.module_id}: conflict phase {m.conflict_from_phase} is not declared")
        ph = params_hash(m.module_id, m.version, merged)
        self._modules[m.module_id] = _Registered(module, merged, ph)
        self.ledger.write("module", {"module_id": m.module_id, "version": m.version, "params_hash": ph,
                                     "params": merged, "phases": m.phases, "spec_doc": m.spec_doc})
        return ph

    @property
    def versions(self) -> dict[str, Any]:
        return {"engine": self.version, "instrument": self.instrument_id, "calendar": self.calendar.version,
                "cost_model": self.costs.version, "risk_policy": self.policy.version,
                "slippage_per_fill": str(self.slippage), "context": self._context_versions,
                "modules": {f"{r.module.manifest.module_id}@{r.module.manifest.version}": r.params_hash
                            for _, r in sorted(self._modules.items())}}

    def candidates(self) -> tuple[Candidate, ...]:
        return tuple(sorted(self._candidates.values(), key=lambda c: (c.detected_at, c.id)))

    # ---- one evaluation instant ---------------------------------------------------------------------------------
    def evaluate(self, ctx) -> Assessment:
        t = ctx.t
        if self._last_t is not None and t <= self._last_t:
            raise ValueError(f"evaluation instants must increase: {t.isoformat()} after {self._last_t.isoformat()}")
        self._last_t = t
        inst = _Instant()
        closed = self.calendar.closed(t)
        if closed is None:
            for module_id in sorted(self._modules):
                self._evaluate_module(self._modules[module_id], ctx, inst)
        return self._assess(ctx, inst, closed)

    def apply_step(self, candidate_id: str, ctx, st: Step, inst: _Instant | None = None) -> bool:
        """Validate and apply one proposed step (the path every module step takes). False = rejected and logged."""
        inst = inst or _Instant()
        c = self._candidates[candidate_id]
        m = self._modules[c.module_id].module.manifest
        violations = lifecycle.step(m, c.view(), st, ctx)
        if violations:
            self._defect(m, ctx.t, "step", c.id, violations, st, inst)
            return False
        self._apply(c, st, ctx.t, inst)
        return True

    def _evaluate_module(self, reg: _Registered, ctx, inst: _Instant) -> None:
        m, t = reg.module.manifest, ctx.t
        codes = self._warmup(m, ctx)
        if codes:
            inst.unevaluable[m.module_id] = codes
            return
        for c in self._open(m.module_id):
            if m.requires.max_lifetime_minutes is not None and \
                    self._open_minutes(c.detected_at, t, m.requires.max_lifetime_minutes) >= m.requires.max_lifetime_minutes:
                self._transition(c, EXPIRED, c.phase, LIFETIME_CODE, t, inst, end=True)
        try:
            seeds = list(reg.module.seed(ctx, reg.params))
        except Exception as e:  # a module defect, never a crash of the engine
            self._defect(m, t, "seed", None, [("module_exception", f"{type(e).__name__}: {e}")], None, inst)
            seeds = []
        for s in seeds:
            self._accept_seed(reg, s, ctx, inst)
        for c in self._open(m.module_id):
            self._run_steps(reg, c.id, ctx, inst)

    def _accept_seed(self, reg: _Registered, s: Seed, ctx, inst: _Instant) -> None:
        m, t = reg.module.manifest, ctx.t
        violations = lifecycle.seed(m, s, ctx)
        if violations:
            self._defect(m, t, "seed", None, violations, s, inst)
            return
        anchors = tuple(sorted(s.anchors))
        key = candidate_key(m.module_id, m.version, reg.params_hash, self.instrument_id, s.direction, anchors)
        if key in self._candidates and self._candidates[key].state not in TERMINAL:
            return  # idempotent: re-detection of an open hypothesis is a no-op
        used = next((c for c in self._candidates.values() if c.module_id == m.module_id and c.anchors == anchors
                     and c.state in TERMINAL), None)
        if used is not None:
            refusal = (m.module_id, anchors, s.direction)
            if refusal in self._refused:
                return  # logged once; a stateless module re-proposes it at every instant
            self._refused.add(refusal)
            self.ledger.write("seed_refused", {"t": t, "module_id": m.module_id, "code": m.anchor_used_code,
                                               "anchors": anchors, "direction": s.direction, "used_by": used.id})
            return
        state = m.state_of(s.phase)
        c = Candidate(key, m.module_id, m.version, reg.params_hash, self.instrument_id, s.direction, anchors,
                      tuple(sorted(s.secondary_anchors)), overlap_group(s.direction, anchors), t, state, s.phase,
                      s.reason, None, tuple(s.evidence), None, (TransitionView(t, state, s.phase, s.reason),))
        self._candidates[key] = c
        self.ledger.write("candidate", {"t": t, "candidate": {k: getattr(c, k) for k in (
            "id", "module_id", "module_version", "params_hash", "instrument", "direction", "anchors",
            "secondary_anchors", "overlap_group", "detected_at", "state", "phase")}, "reason": s.reason,
            "evidence": s.evidence})

    def _run_steps(self, reg: _Registered, cid: str, ctx, inst: _Instant) -> None:
        m = reg.module.manifest
        for _ in range(len(m.phases) + 1):  # C3: re-step within the instant, bounded by the phase count
            c = self._candidates[cid]
            if c.state in TERMINAL:
                return
            try:
                st = reg.module.step(c.view(), ctx, reg.params)
            except Exception as e:
                self._defect(m, ctx.t, "step", cid, [("module_exception", f"{type(e).__name__}: {e}")], None, inst)
                return
            violations = lifecycle.step(m, c.view(), st, ctx)
            if violations:
                self._defect(m, ctx.t, "step", cid, violations, st, inst)
                return
            if st.kind == "advance" and self._held(m, c):
                self.ledger.write("held", {"t": ctx.t, "candidate": cid, "code": m.conflict_code, "proposal": st})
                self._apply(c, Step("stay", m.conflict_code, evidence=st.evidence), ctx.t, inst)
                return
            if st.kind == "stay" and self._held(m, c) and getattr(m.reason(st.reason), "kind", None) != U:
                # C4: while held no stage result is reported; levels, conditions and evidence are kept, and an
                # evaluability (U) code still outranks the conflict (13_… §5.2, O-13 order)
                self._apply(c, replace(st, reason=m.conflict_code), ctx.t, inst)
                return
            if st.kind == "advance" and st.to_state == ACTIONABLE:
                rv = self._risk(c.direction, st.levels, ctx)
                if not rv.passed:
                    self._apply(c, Step("stay", rv.failing_codes()[0], evidence=st.evidence, levels=st.levels,
                                        conditions=st.conditions), ctx.t, inst, reason_is_engine=True)
                    return
            self._apply(c, st, ctx.t, inst)
            if st.kind != "advance":
                return

    # ---- state changes ------------------------------------------------------------------------------------------
    def _apply(self, c: Candidate, st: Step, t: datetime, inst: _Instant, reason_is_engine: bool = False) -> None:
        if st.kind == "stay":
            new = replace(c, last_reason=st.reason, evidence=tuple(st.evidence), conditions=st.conditions,
                          levels=st.levels if st.levels is not None else c.levels)
            self._candidates[c.id] = new
            if st.reason != c.last_reason or (st.levels is not None and st.levels != c.levels):
                self.ledger.write("stay", {"t": t, "candidate": c.id, "state": c.state, "phase": c.phase,
                                           "reason": st.reason, "engine_reason": reason_is_engine,
                                           "levels": st.levels, "evidence": st.evidence})
            return
        if st.kind == "end":
            self._transition(c, st.to_state, c.phase, st.reason, t, inst, end=True, evidence=st.evidence)
            return
        self._transition(c, st.to_state, st.to_phase, st.reason, t, inst, levels=st.levels, evidence=st.evidence,
                         conditions=st.conditions)

    def _transition(self, c: Candidate, state: str, phase: str, reason: str, t: datetime, inst: _Instant,
                    end: bool = False, levels: Levels | None = None, evidence=(), conditions=None) -> None:
        new = replace(c, state=state, phase=phase, last_reason=reason, levels=levels if levels is not None else c.levels,
                      evidence=tuple(evidence), conditions=conditions,
                      history=c.history + (TransitionView(t, state, phase, reason),))
        self._candidates[c.id] = new
        self.ledger.write("transition", {"t": t, "candidate": c.id, "from": [c.state, c.phase], "to": [state, phase],
                                         "reason": reason, "levels": new.levels, "evidence": evidence})
        if state in TERMINAL:
            inst.closed.append({"id": c.id, "module": f"{c.module_id}@{c.module_version}", "state": state,
                                "reason": reason, "at": t.isoformat()})

    def _defect(self, m: ModuleManifest, t: datetime, where: str, cid: str | None, violations, proposal,
                inst: _Instant) -> None:
        inst.defects += 1
        self.ledger.write("module_defect", {"t": t, "module_id": m.module_id, "version": m.version, "where": where,
                                            "candidate": cid, "violations": [list(v) for v in violations],
                                            "proposal": proposal})

    # ---- helpers ------------------------------------------------------------------------------------------------
    def _open(self, module_id: str) -> list[Candidate]:
        return [c for c in self.candidates() if c.module_id == module_id and c.state not in TERMINAL]

    def _held(self, m: ModuleManifest, c: Candidate) -> bool:
        """C4: a same-module candidate in the opposite direction, both at or past the module's conflict phase."""
        if m.conflict_from_phase is None:
            return False
        k = m.phase_index(m.conflict_from_phase)
        if m.phase_index(c.phase) < k:
            return False
        return any(o.id != c.id and {o.direction, c.direction} == {LONG, SHORT} and m.phase_index(o.phase) >= k
                   for o in self._open(m.module_id))

    def _warmup(self, m: ModuleManifest, ctx) -> tuple[str, ...]:
        codes = []
        for tf, n in sorted(m.requires.warmup.items()):
            run = 0
            for e in reversed(ctx.entries(tf)):
                if not e.valid:
                    break
                run += 1
                if run >= n:
                    break
            if run < n:
                codes.append(f"WARMUP_{tf}")
        return tuple(codes)

    def _open_minutes(self, a: datetime, b: datetime, cap: int) -> int:
        n, t = 0, a
        while t < b and n < cap:
            n += self.calendar.closed(t) is None
            t += MINUTE
        return n

    def _risk(self, direction: str, lv: Levels, ctx) -> RiskView:
        tf = self.policy.stop_sanity_atr[0]
        return risk_view(lv, "buy" if direction == LONG else "sell", self.costs, self.policy, ctx.atr(tf),
                         self.slippage)

    # ---- assessment ---------------------------------------------------------------------------------------------
    def _assess(self, ctx, inst: _Instant, closed: str | None) -> Assessment:
        t = ctx.t
        open_ = [c for c in self.candidates() if c.state not in TERMINAL]
        risks: dict[str, RiskView] = {}
        if closed is None:
            for c in open_:
                if c.levels is not None and c.direction in (LONG, SHORT) and c.state in (AWAITING, ACTIONABLE):
                    risks[c.id] = self._risk(c.direction, c.levels, ctx)
        ranked = sorted(open_, key=lambda c: self._rank_key(c, risks.get(c.id)))
        conflicts = self._conflicts(open_)
        clusters = self._clusters(open_)
        reasons: list[str] = []
        best = ranked[0] if ranked else None
        u = {k: v for k, v in sorted(inst.unevaluable.items())}
        if closed is not None:
            decision, reasons = "WAIT", ["MARKET_CLOSED"]
        elif self._modules and len(u) == len(self._modules):
            decision = "UNEVALUABLE"
            reasons = [f"{mid}:{code}" for mid, codes in u.items() for code in codes]
        else:
            u_reasons = [f"{mid}:{code}" for mid, codes in u.items() for code in codes]
            if best is None:
                decision, reasons = "WAIT", ["NO_CANDIDATE"] + u_reasons
            elif any(x.blocking and x.kind == "direction" for x in conflicts):
                decision, reasons = "WAIT", ["CONFLICT_DIRECTION", best.last_reason] + u_reasons
            elif best.state == ACTIONABLE:
                decision, reasons = "SETUP", u_reasons
            elif best.state == AWAITING:
                decision, reasons = "WATCH", [best.last_reason] + u_reasons
            else:
                decision, reasons = "WAIT", [best.last_reason] + u_reasons
        a = Assessment(self.instrument_id, t, t + self.decision_delay, decision, tuple(r for r in reasons if r),
                       None if best is None else best.id, tuple(c.id for c in ranked),
                       tuple(self._rank_view(c, risks.get(c.id)) for c in ranked), risks, tuple(conflicts),
                       tuple(clusters), u, tuple(inst.closed), inst.defects, self.versions)
        self.ledger.write("assessment", jsonable(a))
        return a

    def _conflicts(self, open_: list[Candidate]) -> list[Conflict]:
        out = []
        for i, a in enumerate(open_):
            for b in open_[i + 1:]:
                if {a.direction, b.direction} != {LONG, SHORT}:
                    continue
                shared = bool(set(a.anchors) & set(b.anchors))
                late = PROGRESS.index(a.state) >= PROGRESS.index(AWAITING) and \
                    PROGRESS.index(b.state) >= PROGRESS.index(AWAITING)
                same = a.module_id == b.module_id
                m = self._modules[a.module_id].module.manifest
                held = same and m.conflict_from_phase is not None and \
                    min(m.phase_index(a.phase), m.phase_index(b.phase)) >= m.phase_index(m.conflict_from_phase)
                if held:
                    out.append(Conflict(a.id, b.id, "held", shared, True))
                elif late or shared:
                    out.append(Conflict(a.id, b.id, "direction", shared, late))
        return out

    def _clusters(self, open_: list[Candidate]) -> list[tuple[str, ...]]:
        """Same direction and the same primary anchors (overlap group), or the same direction, overlapping entry zones
        and an identical stop basis. A cluster is a view only; its members stay separate records."""
        parent = {c.id: c.id for c in open_}

        def root(x):
            while parent[x] != x:
                x = parent[x]
            return x

        for i, a in enumerate(open_):
            for b in open_[i + 1:]:
                if a.direction != b.direction:
                    continue
                zones = a.levels and b.levels and a.levels.entry_zone and b.levels.entry_zone and \
                    a.levels.stop_basis == b.levels.stop_basis and \
                    a.levels.entry_zone[1] <= b.levels.entry_zone[0] and b.levels.entry_zone[1] <= a.levels.entry_zone[0]
                if a.overlap_group == b.overlap_group or zones:
                    parent[root(b.id)] = root(a.id)
        groups: dict[str, list[str]] = {}
        for c in open_:
            groups.setdefault(root(c.id), []).append(c.id)
        return sorted(tuple(sorted(g)) for g in groups.values() if len(g) > 1)
