"""Fake module alpha: four phases, one per progress state, reaching ACTIONABLE.

seen (DETECTED) → confirmed (DEVELOPING) → retest (AWAITING_CONFIRMATION) → trigger (ACTIONABLE)

It seeds on any liquidity level with a visible `taken` event, in the direction of the take, and reads only the
context: `run` → confirmed, a `retest` event → retest (levels proposed), a `hold` event → trigger. A `sweep` ends it
INVALIDATED; an `expire` event ends it EXPIRED.
"""
from __future__ import annotations

from datetime import timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, DETECTED, DEVELOPING, EXPIRED, INVALIDATED, LONG, SHORT, Evidence, Levels, ModuleManifest,
    ParamSpec, ReasonCode, Requirements, Seed, Step, Target)

P = "fa"
MANIFEST = ModuleManifest(
    module_id="fake_alpha", version="fa-0.1", family="test", spec_doc="tests/fakes/fake_alpha.py", reason_prefix=P,
    params_schema=(ParamSpec("stop_points", "price", Decimal("2.00"), "D"),
                   ParamSpec("expiry_minutes", "minutes", 120, "D")),
    requires=Requirements(frozenset({"3M", "15M"}), frozenset({"3M"}), frozenset(), {"15M": 4}, 300),
    phases=(("seen", DETECTED), ("confirmed", DEVELOPING), ("retest", AWAITING), ("trigger", ACTIONABLE)),
    reason_codes=tuple(ReasonCode(f"{P}.{c}", k) for c, k in (
        ("UNDECIDED", "WAIT"), ("NO_RETEST", "WAIT"), ("NO_TARGET", "WAIT"), ("NO_HOLD", "WAIT"), ("ACTIVE", "WAIT"),
        ("SWEPT", "INVALIDATED"), ("DONE", "EXPIRED"), ("ANCHOR_USED", "SEED_REFUSED"))),
    counter_checks=("against.none_checked",),
    anchor_used_code=f"{P}.ANCHOR_USED",
)


def _event(view, kind):
    return next((e for e in view.events if e.kind == kind), None)


def _target(ctx, direction, entry):
    side = "buy_side" if direction == LONG else "sell_side"
    beyond = [f for f in ctx.facts(kinds={"liq.level"}) if f.side == side and f.state == "active"
              and (f.price > entry if direction == LONG else f.price < entry)]
    if not beyond:
        return None
    return min(beyond, key=lambda f: (abs(f.price - entry), f.id))


class FakeAlpha:
    manifest = MANIFEST

    def seed(self, ctx, params):
        out = []
        for f in ctx.facts(kinds={"liq.level"}):
            taken = _event(f, "taken")
            if taken is None:
                continue
            ev = Evidence(f"{P}.taken", "for", "fact", taken.at, (f.id,), provider="facts")
            out.append(Seed((f.id,), LONG if f.side == "buy_side" else SHORT, "seen", f"{P}.UNDECIDED", (ev,)))
        return out

    def step(self, cand, ctx, params):
        anchor = ctx.fact(cand.anchors[0])
        if _event(anchor, "sweep"):
            return Step("end", f"{P}.SWEPT", to_state=INVALIDATED,
                        evidence=(Evidence(f"{P}.swept", "against", "fact", _event(anchor, "sweep").at, (anchor.id,)),))
        if _event(anchor, "expire"):
            return Step("end", f"{P}.DONE", to_state=EXPIRED)
        if cand.phase == "seen":
            run = _event(anchor, "run")
            if run is None:
                return Step("stay", f"{P}.UNDECIDED", conditions=(0, 1))
            return Step("advance", f"{P}.NO_RETEST", to_state=DEVELOPING, to_phase="confirmed",
                        evidence=(Evidence(f"{P}.run", "for", "fact", run.at, (anchor.id,)),), conditions=(1, 1))
        if cand.phase == "confirmed":
            if _event(anchor, "retest") is None:
                return Step("stay", f"{P}.NO_RETEST", conditions=(0, 1))
            levels = self._levels(cand, ctx, params)
            if levels is None:
                return Step("stay", f"{P}.NO_TARGET", conditions=(1, 2))
            return Step("advance", f"{P}.NO_HOLD", to_state=AWAITING, to_phase="retest", levels=levels,
                        conditions=(2, 2))
        if cand.phase == "retest":
            levels = self._levels(cand, ctx, params)
            if _event(anchor, "hold") is None or levels is None:
                return Step("stay", f"{P}.NO_HOLD", levels=levels, conditions=(0, 1))
            return Step("advance", "", to_state=ACTIONABLE, to_phase="trigger", levels=levels, conditions=(1, 1))
        return Step("stay", f"{P}.ACTIVE")

    def _levels(self, cand, ctx, params):
        bars = ctx.bars("3M")
        if not bars:
            return None
        entry = bars[-1].close
        target = _target(ctx, cand.direction, entry)
        if target is None:
            return None
        stop = entry - params["stop_points"] if cand.direction == LONG else entry + params["stop_points"]
        return Levels(entry, stop, "fixed_offset", (Target(target.price, target.id),),
                      ctx.t + timedelta(minutes=params["expiry_minutes"]))
