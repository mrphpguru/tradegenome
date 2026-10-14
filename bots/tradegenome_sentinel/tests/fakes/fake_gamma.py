"""Fake module gamma: a scripted third phase graph that starts DEVELOPING (no DETECTED phase).

g_open (DEVELOPING) → g_mid (DEVELOPING) → g_armed (AWAITING_CONFIRMATION)

Its seeds and steps are a fixed script keyed by the evaluation instant `ctx.t`, so it stays a pure function of its
inputs. Tests use it to propose valid and deliberately invalid moves, and as the module added after the engine was
frozen (architecture T7).
"""
from __future__ import annotations

from bots.tradegenome_sentinel.engine.contracts import (
    AWAITING, DEVELOPING, ModuleManifest, ReasonCode, Requirements, Step)

P = "fg"


def manifest(lifetime: int | None = None, module_id: str = "fake_gamma") -> ModuleManifest:
    return ModuleManifest(
        module_id=module_id, version="fg-0.1", family="test", spec_doc="tests/fakes/fake_gamma.py", reason_prefix=P,
        params_schema=(),
        requires=Requirements(frozenset({"3M"}), frozenset({"3M"}), frozenset(), {}, lifetime),
        phases=(("g_open", DEVELOPING), ("g_mid", DEVELOPING), ("g_armed", AWAITING)),
        reason_codes=tuple(ReasonCode(f"{P}.{c}", k) for c, k in (
            ("WAITING", "WAIT"), ("NO_DATA", "UNEVALUABLE"), ("GONE", "INVALIDATED"), ("TIMEOUT", "EXPIRED"),
            ("USED", "SEED_REFUSED"))),
        counter_checks=(),
        anchor_used_code=f"{P}.USED",
    )


class FakeGamma:
    def __init__(self, seeds: dict, steps: dict, lifetime: int | None = None, module_id: str = "fake_gamma") -> None:
        self.manifest = manifest(lifetime, module_id)
        self._seeds, self._steps = seeds, steps  # {t: [Seed, ...]}, {t: {anchor id: Step}}

    def seed(self, ctx, params):
        return list(self._seeds.get(ctx.t, ()))

    def step(self, cand, ctx, params):
        st = self._steps.get(ctx.t, {}).get(cand.anchors[0])
        if st is None or (st.kind == "advance" and st.to_phase == cand.phase):
            return Step("stay", f"{P}.WAITING")  # the scripted move is done; the engine re-steps within t (C3)
        return st
