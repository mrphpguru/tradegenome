"""Validation of module proposals (architecture §4.1 rules 1–5, §5.1, §5.2; amendment C3).

Each function returns a list of violations `(rule, detail)`; an empty list means valid. The engine applies a
proposal only when it has none, and otherwise logs a module-defect record. Nothing is repaired.
"""
from __future__ import annotations

from datetime import timedelta
from typing import Any

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, KIND_FOR_END, LONG, MODULE_ENDS, PROGRESS, SEED_STATES, SHORT, TERMINAL, U, UNDECIDED, WAIT,
    CandidateView, Evidence, Levels, ModuleManifest, Seed, Step)

Violation = tuple[str, str]
DIRECTIONS = (LONG, SHORT, UNDECIDED)


def _utc(t) -> bool:
    return getattr(t, "tzinfo", None) is not None and t.utcoffset() == timedelta(0)


def evidence(ev: Evidence, ctx: Any) -> list[Violation]:
    out: list[Violation] = []
    if not isinstance(ev, Evidence):
        return [("evidence_type", repr(type(ev)))]
    if not _utc(ev.observed_at):
        return [("evidence_time_not_utc", ev.code)]
    if ev.observed_at > ctx.t:
        out.append(("future_evidence", f"{ev.code}: observed_at {ev.observed_at.isoformat()} > t {ctx.t.isoformat()}"))
    if ev.polarity not in ("for", "against", "neutral"):
        out.append(("evidence_polarity", f"{ev.code}: {ev.polarity}"))
    if ev.kind not in ("fact", "derived", "absence", "inference"):
        out.append(("evidence_kind", f"{ev.code}: {ev.kind}"))
    if ev.kind in ("fact", "inference"):
        if not ev.fact_ids:
            out.append(("evidence_without_fact", ev.code))
        for fid in ev.fact_ids:
            view = ctx.fact(fid)
            if view is None:
                out.append(("evidence_fact_not_visible", f"{ev.code}: {fid} is not confirmed at t"))
            elif ev.observed_at < view.confirmed_at:
                out.append(("evidence_predates_fact", f"{ev.code}: {fid} confirmed {view.confirmed_at.isoformat()}"))
    if ev.kind == "inference" and not ev.basis:
        out.append(("inference_without_basis", ev.code))
    if ev.kind == "derived" and not ev.provider:
        out.append(("derived_without_provider", ev.code))
    return out


def levels(direction: str, lv: Levels | None, t) -> list[Violation]:
    if lv is None:
        return [("levels_missing", "required from AWAITING_CONFIRMATION on")]
    out: list[Violation] = []
    if direction not in (LONG, SHORT):
        out.append(("levels_without_direction", direction))
    if not _utc(lv.expires_at) or lv.expires_at <= t:
        out.append(("levels_expired", str(lv.expires_at)))
    if not lv.targets:
        out.append(("levels_without_target", ""))
    if lv.entry_zone is not None and lv.entry_zone[0] < lv.entry_zone[1]:
        out.append(("entry_zone_inverted", str(lv.entry_zone)))
    above = (lambda a, b: a > b) if direction == LONG else (lambda a, b: a < b)
    if direction in (LONG, SHORT):
        if not above(lv.entry_ref, lv.stop):
            out.append(("stop_on_wrong_side", f"entry {lv.entry_ref} stop {lv.stop} ({direction})"))
        for tg in lv.targets:
            if not above(tg.price, lv.entry_ref):
                out.append(("target_on_wrong_side", f"entry {lv.entry_ref} target {tg.price} ({direction})"))
    return out


def _reason(m: ModuleManifest, code: str, kinds: tuple[str, ...]) -> list[Violation]:
    rc = m.reason(code)
    if rc is None or not code.startswith(m.reason_prefix + "."):
        return [("undeclared_reason", code)]
    if rc.kind not in kinds:
        return [("reason_kind", f"{code} is {rc.kind}, expected {'/'.join(kinds)}")]
    return []


def seed(m: ModuleManifest, s: Seed, ctx: Any) -> list[Violation]:
    if not isinstance(s, Seed):
        return [("seed_type", repr(type(s)))]
    out: list[Violation] = []
    phases = [p for p, _ in m.phases]
    if s.phase not in phases:
        out.append(("undeclared_phase", s.phase))
    elif m.state_of(s.phase) not in SEED_STATES:
        out.append(("seed_state", f"{s.phase} is {m.state_of(s.phase)}; seeds start DETECTED or DEVELOPING"))
    if s.direction not in DIRECTIONS:
        out.append(("direction", s.direction))
    if not s.anchors:
        out.append(("seed_without_anchor", ""))
    for fid in s.anchors + s.secondary_anchors:
        if ctx.fact(fid) is None:
            out.append(("anchor_not_visible", f"{fid} is not confirmed at t"))
    out += _reason(m, s.reason, (WAIT,))
    for ev in s.evidence:
        out += evidence(ev, ctx)
    return out


def step(m: ModuleManifest, c: CandidateView, st: Step, ctx: Any) -> list[Violation]:
    if not isinstance(st, Step):
        return [("step_type", repr(type(st)))]
    if c.state in TERMINAL:
        return [("post_terminal", f"candidate {c.id} is {c.state}")]
    out: list[Violation] = []
    if st.kind == "stay":
        if st.to_state is not None or st.to_phase is not None:
            out.append(("stay_with_target", f"{st.to_state}/{st.to_phase}"))
        out += _reason(m, st.reason, (WAIT, U))
        if st.levels is not None:  # a refresh (e.g. a re-selected target) is validated like a new proposal
            out += levels(c.direction, st.levels, ctx.t)
    elif st.kind == "end":
        if st.to_state not in MODULE_ENDS:
            out.append(("end_state", str(st.to_state)))
        else:
            out += _reason(m, st.reason, (KIND_FOR_END[st.to_state],))
        if st.to_phase is not None:
            out.append(("end_with_phase", st.to_phase))
    elif st.kind == "advance":
        phases = [p for p, _ in m.phases]
        if st.to_phase not in phases:
            out.append(("undeclared_phase", str(st.to_phase)))
        else:
            cur, nxt = phases.index(c.phase), phases.index(st.to_phase)
            if nxt <= cur:
                out.append(("backward_phase", f"{c.phase} → {st.to_phase}"))
            elif nxt > cur + 1:
                out.append(("phase_skip", f"{c.phase} → {st.to_phase} skips {phases[cur + 1:nxt]}"))
            if st.to_state != m.state_of(st.to_phase):
                out.append(("state_phase_mismatch", f"{st.to_phase} is {m.state_of(st.to_phase)}, not {st.to_state}"))
        if st.to_state not in PROGRESS:
            out.append(("advance_state", f"{st.to_state} is not a module-reachable progress state"))
        else:
            gap = PROGRESS.index(st.to_state) - PROGRESS.index(c.state)
            if gap < 0:
                out.append(("backward_state", f"{c.state} → {st.to_state}"))
            elif gap > 1:
                out.append(("state_skip", f"{c.state} → {st.to_state}"))
            if st.to_state in (AWAITING, ACTIONABLE):
                out += levels(c.direction, st.levels, ctx.t)
        if st.reason:
            out += _reason(m, st.reason, (WAIT,))
    else:
        out.append(("step_kind", str(st.kind)))
    for ev in st.evidence:
        out += evidence(ev, ctx)
    if st.conditions is not None and not _conditions_ok(st.conditions):
        out.append(("conditions", str(st.conditions)))
    return out


def _conditions_ok(c) -> bool:
    """(met, declared) with 0 ≤ met ≤ declared, or eng-0.3's (met, declared, pending) with met + pending ≤ declared."""
    if len(c) == 2:
        return 0 <= c[0] <= c[1]
    return len(c) == 3 and 0 <= c[0] and 0 <= c[2] and c[0] + c[2] <= c[1]
