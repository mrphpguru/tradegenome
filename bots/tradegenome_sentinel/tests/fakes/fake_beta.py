"""Fake module beta: five phases, two of them in the same generic state, never ACTIONABLE, with a same-module
conflict hold (amendment C4).

touch (DETECTED) → ce (DETECTED) → settle (DEVELOPING) → regime_ok (DEVELOPING) → ready (AWAITING_CONFIRMATION)

It seeds on a zone fact with a visible `touch`, long for bull and short for bear. `ce` → ce. `settle_bars` completed
15M bars after the `ce` event → settle. A latest 15M regime label of `ranging` → regime_ok. `ready_bars` 15M bars
after `ce` → ready (an entry zone, a stop beyond the zone and the nearest liquidity target). `invalid` ends it
INVALIDATED; `mitigated` ends it EXPIRED.
"""
from __future__ import annotations

from datetime import timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import (
    AWAITING, DETECTED, DEVELOPING, EXPIRED, INVALIDATED, LONG, SHORT, Evidence, Levels, ModuleManifest, ParamSpec,
    ReasonCode, Requirements, Seed, Step, Target)

P = "fb"
MANIFEST = ModuleManifest(
    module_id="fake_beta", version="fb-0.1", family="test", spec_doc="tests/fakes/fake_beta.py", reason_prefix=P,
    params_schema=(ParamSpec("settle_bars", "bars", 2, "D"), ParamSpec("ready_bars", "bars", 4, "D"),
                   ParamSpec("stop_points", "price", Decimal("1.50"), "D")),
    requires=Requirements(frozenset({"3M", "15M"}), frozenset({"3M"}), frozenset(), {"1H": 2}, None),
    phases=(("touch", DETECTED), ("ce", DETECTED), ("settle", DEVELOPING), ("regime_ok", DEVELOPING),
            ("ready", AWAITING)),
    reason_codes=tuple(ReasonCode(f"{P}.{c}", k) for c, k in (
        ("NO_CE", "WAIT"), ("SETTLING", "WAIT"), ("NOT_RANGING", "WAIT"), ("NOT_READY", "WAIT"), ("NO_TARGET", "WAIT"),
        ("WAITING", "WAIT"), ("CONFLICT", "WAIT"), ("ZONE_INVALID", "INVALIDATED"), ("MITIGATED", "EXPIRED"),
        ("ANCHOR_USED", "SEED_REFUSED"))),
    counter_checks=("against.regime_label",),
    anchor_used_code=f"{P}.ANCHOR_USED",
    conflict_from_phase="settle",
    conflict_code=f"{P}.CONFLICT",
)


def _event(view, kind):
    return next((e for e in view.events if e.kind == kind), None)


def _bars_after(ctx, at):
    return sum(1 for b in ctx.bars("15M") if b.opened_at >= at)


class FakeBeta:
    manifest = MANIFEST

    def seed(self, ctx, params):
        out = []
        for f in ctx.facts(kinds={"fvg"}):
            touch = _event(f, "touch")
            if touch is not None:
                out.append(Seed((f.id,), LONG if f.side == "bull" else SHORT, "touch", f"{P}.NO_CE",
                                (Evidence(f"{P}.touch", "for", "fact", touch.at, (f.id,)),)))
        return out

    def step(self, cand, ctx, params):
        zone = ctx.fact(cand.anchors[0])
        if _event(zone, "invalid"):
            return Step("end", f"{P}.ZONE_INVALID", to_state=INVALIDATED)
        if _event(zone, "mitigated"):
            return Step("end", f"{P}.MITIGATED", to_state=EXPIRED)
        ce = _event(zone, "ce")
        regime = ctx.regime("15M")
        label = regime[-1].label if regime else "unknown"
        checks = (Evidence("against.regime_label", "against" if label.startswith("trending") else "neutral",
                           "absence" if not regime else "derived", ctx.t,
                           inputs={"label": label}, provider="regime"),)
        if cand.phase == "touch":
            if ce is None:
                return Step("stay", f"{P}.NO_CE", evidence=checks)
            return Step("advance", f"{P}.SETTLING", to_state=DETECTED, to_phase="ce", evidence=checks)
        if cand.phase == "ce":
            if _bars_after(ctx, ce.at) < params["settle_bars"]:
                return Step("stay", f"{P}.SETTLING", evidence=checks)
            return Step("advance", f"{P}.NOT_RANGING", to_state=DEVELOPING, to_phase="settle", evidence=checks)
        if cand.phase == "settle":
            if label != "ranging":
                return Step("stay", f"{P}.NOT_RANGING", evidence=checks)
            return Step("advance", f"{P}.NOT_READY", to_state=DEVELOPING, to_phase="regime_ok", evidence=checks)
        if cand.phase == "regime_ok":
            if _bars_after(ctx, ce.at) < params["ready_bars"]:
                return Step("stay", f"{P}.NOT_READY", evidence=checks, conditions=(1, 2))
            levels = self._levels(cand, zone, ctx, params)
            if levels is None:
                return Step("stay", f"{P}.NO_TARGET", evidence=checks, conditions=(1, 2))
            return Step("advance", f"{P}.WAITING", to_state=AWAITING, to_phase="ready", levels=levels,
                        evidence=checks, conditions=(2, 2))
        return Step("stay", f"{P}.WAITING", evidence=checks, levels=self._levels(cand, zone, ctx, params))

    def _levels(self, cand, zone, ctx, params):
        top, bottom = Decimal(zone.attributes["top"]), Decimal(zone.attributes["bottom"])
        entry = ctx.bars("3M")[-1].close
        side = "buy_side" if cand.direction == LONG else "sell_side"
        beyond = [f for f in ctx.facts(kinds={"liq.level"}) if f.side == side and f.state == "active"
                  and (f.price > entry if cand.direction == LONG else f.price < entry)]
        if not beyond:
            return None
        target = min(beyond, key=lambda f: (abs(f.price - entry), f.id))
        stop = min(bottom, entry) - params["stop_points"] if cand.direction == LONG else \
            max(top, entry) + params["stop_points"]
        return Levels(entry, stop, "zone_far_side", (Target(target.price, target.id),), ctx.t + timedelta(hours=2),
                      entry_zone=(top, bottom))
