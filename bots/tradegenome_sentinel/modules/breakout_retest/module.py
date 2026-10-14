"""`breakout_retest` bo-0.1: a liquidity `run`, a return to the broken level, and a 3M hold candle away from it.

Spec: docs/AiBot/TradeGenomeSentinel/14_MODULE_BREAKOUT_RETEST_BO_0_1.md (approved 2026-10-14). Section numbers in
comments refer to it. Stateless: each step re-derives the retest, its extreme and the hold window from the anchor
fact and the completed bars. Retest, hold and invalidation are as-of computations on bars, never new facts (§2).

Phases (§4): break → run_confirmed → retest → hold.

Implementation notes (recorded in 12_… §17): the lifetime runs from the take, so the module measures it and declares
no engine lifetime; the lq-0.2 §3.3 requirements are evaluated here (codes namespaced `bo.`); until P6 an ACTIONABLE
candidate stays `bo.ENTRY_PENDING`, with `CLOSE_BACK_INSIDE` (O-B5, "until TRIGGERED") and the lifetime applying.
"""
from __future__ import annotations

from dataclasses import replace
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, DETECTED, DEVELOPING, EXPIRED, INVALIDATED, LONG, SHORT, UNEVALUABLE, Evidence, Levels,
    ModuleManifest, ReasonCode, Requirements, Seed, Step, Target)
from bots.tradegenome_sentinel.modules import common as cm
from bots.tradegenome_sentinel.modules.breakout_retest.params import HTF_COMPLETE_BARS, LTF_REQUIREMENTS, SCHEMA

P = "bo"
M3 = timedelta(minutes=3)

WAIT_CODES = ("RUN_UNDECIDED", "NO_RETEST", "NO_TARGET", "NO_HOLD_CANDLE",
              "ENTRY_PENDING")  # implementation: ACTIONABLE until the engine's entry path exists (P6)
U_CODES = ("ATR_WARMUP_5M", "ATR_WARMUP_15M", "HTF_FACTS_INCOMPLETE_1H", "HTF_FACTS_INCOMPLETE_4H",
           "PREVIOUS_DAY_INCOMPLETE", "AFTER_DATA_GAP_RESET", "PARITY_EXCLUDED", "FLAT_DATA", "DATA_GAP")
INVALIDATED_CODES = ("SWEPT_NOT_RUN", "CLOSE_BACK_INSIDE")
EXPIRED_CODES = ("HOLD_EXPIRED", "LIFETIME_EXPIRED")

MANIFEST = ModuleManifest(
    module_id="breakout_retest", version="bo-0.1", family="breakout_retest",
    spec_doc="docs/AiBot/TradeGenomeSentinel/14_MODULE_BREAKOUT_RETEST_BO_0_1.md", reason_prefix=P,
    params_schema=SCHEMA,
    requires=Requirements(timeframes=frozenset({"1M", "3M", "5M", "15M", "1H", "4H"}), evaluate_on=frozenset({"3M"}),
                          derived=frozenset({"atr", "structure"}), warmup={},
                          max_lifetime_minutes=None),  # module-measured from the take (docstring)
    phases=(("break", DETECTED), ("run_confirmed", DEVELOPING), ("retest", AWAITING), ("hold", ACTIONABLE)),
    reason_codes=tuple(ReasonCode(f"{P}.{c}", "WAIT") for c in WAIT_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "UNEVALUABLE") for c in U_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "INVALIDATED") for c in INVALIDATED_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "EXPIRED") for c in EXPIRED_CODES)
    + (ReasonCode(f"{P}.ANCHOR_USED", "SEED_REFUSED"),),
    counter_checks=("against.htf_class", "against.h1_state", "against.regime", "against.obstacle_poi",
                    "against.dealing_range", "neutral.extension", "neutral.anchor_kind"),
    anchor_used_code=f"{P}.ANCHOR_USED",
)

SEED_LOOKBACK = timedelta(days=7)  # a cheap prefilter only; the 240 open-market-minute test decides


def code(name: str) -> str:
    return f"{P}.{name}"


def _beyond(direction: str, a: Decimal, b: Decimal) -> bool:
    return a > b if direction == LONG else a < b


class BreakoutRetest:
    manifest = MANIFEST
    ranger = staticmethod(cm.dealing_range)  # bo-0.1's historical 4H dealing range (12_… §19)

    # ---- seed (§5.1) --------------------------------------------------------------------------------------------
    def seed(self, ctx, params):
        if self._requirements(ctx, ())[0]:
            return []
        since = ctx.t - SEED_LOOKBACK
        out = []
        for (side, _), members in cm.take_groups(ctx).items():
            f = members[0]
            taken = cm.event(f, "taken")
            if taken.at < since or cm.open_minutes(ctx, taken.at, ctx.t) >= params["lifetime_minutes"]:
                continue
            ev = (Evidence(code("take"), "for", "fact", taken.at, (f.id,), provider="facts",
                           inputs={"price": str(f.price), "minute_utc": taken.attributes["minute_utc"]}),) + tuple(
                Evidence(code("also_taken"), "neutral", "fact", cm.event(m, "taken").at, (m.id,), provider="facts")
                for m in members[1:])
            out.append(Seed((f.id,), LONG if side == cm.BUY else SHORT, "break", code("RUN_UNDECIDED"), ev,
                            tuple(m.id for m in members[1:])))
        return out

    def unevaluable(self, ctx) -> tuple[str, ...]:
        """The module's unmet lq-0.2 §3.3 requirements at t (for the replay report; seeds are suppressed then)."""
        return self._requirements(ctx, ())[0]

    # ---- one step (§5.2 and its order) --------------------------------------------------------------------------
    def step(self, cand, ctx, params):
        a = ctx.fact(cand.anchors[0])
        d, level = cand.direction, a.price
        taken = cm.event(a, "taken")
        run, sweep = cm.event(a, "run"), cm.event(a, "sweep")
        judging = self._judging(ctx, taken, run or sweep)

        # 1. data and evaluability
        codes, reset = self._requirements(ctx, judging)
        if reset is not None and reset > taken.at:
            return Step("end", code("DATA_GAP"), to_state=UNEVALUABLE, evidence=(
                Evidence(code("after_data_gap_reset"), "neutral", "derived", ctx.t, provider="context:entries(1M)",
                         inputs={"reset_at": reset.isoformat()}),))
        if codes:
            return Step("stay", code(codes[0]), evidence=(
                Evidence(code("unevaluable"), "neutral", "absence", ctx.t, inputs={"codes": ",".join(codes)}),))

        # 2. anchor terminal events
        gap = cm.event(a, "gap")
        if gap is not None:
            return Step("end", code("DATA_GAP"), to_state=UNEVALUABLE, evidence=(
                Evidence(code("anchor_gap"), "neutral", "fact", gap.at, (a.id,), provider="facts"),))
        if cand.phase == "break" and sweep is not None:
            return Step("end", code("SWEPT_NOT_RUN"), to_state=INVALIDATED, evidence=(
                Evidence(code("sweep"), "against", "fact", sweep.at, (a.id,), provider="facts"),))

        # 3. a 15M close back at or through the level after the run (O-B5, O-B13), until TRIGGERED
        if cand.phase != "break":
            m15 = ctx.entries("15M")
            for e in m15[cm.first_from(m15, run.at):]:
                if e.valid and not _beyond(d, e.bar.close, level):
                    return Step("end", code("CLOSE_BACK_INSIDE"), to_state=INVALIDATED, evidence=(
                        Evidence(code("close_back_inside"), "against", "derived", ctx.t, provider="context:bars(15M)",
                                 inputs={"close": str(e.bar.close), "level": str(level),
                                         "bar": e.opened_at.isoformat()}),))

        # 4. lifetime (the hold window is checked with phase progress: its last entry passes first)
        if cm.open_minutes(ctx, taken.at, ctx.t) >= params["lifetime_minutes"]:
            return Step("end", code("LIFETIME_EXPIRED"), to_state=EXPIRED)

        # 5. phase progress
        if cand.phase == "break":
            if run is None:
                return Step("stay", code("RUN_UNDECIDED"), conditions=(0, 1))
            return Step("advance", "", to_state=DEVELOPING, to_phase="run_confirmed", conditions=(1, 1), evidence=(
                Evidence(code("run"), "for", "fact", run.at, (a.id,), provider="facts"),))
        retest = self._retest(ctx, d, level, run.at, params)
        counter = self._counter(cand, ctx, a, run, retest, params)
        if cand.phase == "run_confirmed":
            return self._run_confirmed(cand, ctx, a, taken, retest, params, counter)
        if cand.phase == "retest":
            return self._hold(cand, ctx, a, taken, retest, params, counter)
        return Step("stay", code("ENTRY_PENDING"), evidence=counter)

    # ---- phases -------------------------------------------------------------------------------------------------
    def _run_confirmed(self, cand, ctx, a, taken, retest, params, counter) -> Step:
        if retest is None:
            return Step("stay", code("NO_RETEST"), evidence=counter, conditions=(0, 2))
        ref = self._last_close(ctx)
        levels = None if ref is None else self._levels(cand, ctx, a, taken, retest, ref, params)
        if levels is None:
            return Step("stay", code("NO_TARGET"), evidence=counter, conditions=(1, 2))
        return Step("advance", "", to_state=AWAITING, to_phase="retest", levels=levels, conditions=(2, 2),
                    evidence=counter + (Evidence(code("retest"), "for", "derived", ctx.t, provider="context:bars(1M)",
                                                 inputs={"retest_minute": retest.opened_at.isoformat(),
                                                         "low": str(retest.bar.low), "high": str(retest.bar.high)}),))

    def _hold(self, cand, ctx, a, taken, retest, params, counter) -> Step:
        d, level = cand.direction, a.price
        state, _ = self._hold_window(ctx, retest, params)
        if state == "over":
            return Step("end", code("HOLD_EXPIRED"), to_state=EXPIRED, evidence=counter)
        start = cm.containing(ctx.entries("3M"), retest.opened_at).opened_at
        bar = cm.closing_at(ctx.entries("3M"), ctx.t)
        if bar is not None and bar.valid and bar.opened_at >= start and _beyond(d, bar.bar.close, bar.bar.open) and \
                _beyond(d, bar.bar.close, level):
            levels = self._levels(cand, ctx, a, taken, retest, bar.bar.close, params)
            if levels is not None:
                return Step("advance", "", to_state=ACTIONABLE, to_phase="hold", levels=levels, conditions=(1, 1),
                            evidence=counter + (Evidence(code("hold_candle"), "for", "derived", ctx.t,
                                                         provider="context:bars(3M)",
                                                         inputs={"open": str(bar.bar.open), "close": str(bar.bar.close)}),))
        if state == "last":
            return Step("end", code("HOLD_EXPIRED"), to_state=EXPIRED, evidence=counter)
        ref = self._last_close(ctx)
        levels = None if ref is None else self._levels(cand, ctx, a, taken, retest, ref, params)
        if levels is None:
            return Step("stay", code("NO_TARGET"), evidence=counter, conditions=(0, 1))
        return Step("stay", code("NO_HOLD_CANDLE"), evidence=counter, levels=levels, conditions=(0, 1))

    # ---- rules --------------------------------------------------------------------------------------------------
    def _requirements(self, ctx, judging):
        return cm.evaluability(ctx, LTF_REQUIREMENTS, HTF_COMPLETE_BARS, need_h4_state=False, flat_extra=judging)

    def _judging(self, ctx, taken, decided) -> list:
        """The W judging 15M entries of the take (O-14 scope, as sr-0.1 §3.4)."""
        m15 = ctx.entries("15M")
        first = cm.containing(m15, taken.at - cm.MINUTE)
        if first is None:
            return []
        i = cm.first_from(m15, first.opened_at)
        return [e for e in m15[i:i + 3] if decided is None or e.closes_at <= decided.at]

    def _retest(self, ctx, d, level, run_at, params):
        """§6.1 (O-B1, O-B2): the first 1M session entry opening at or after the run that reaches the level."""
        tol = params["retest_tolerance"]
        m1 = ctx.entries("1M")
        for e in m1[cm.first_from(m1, run_at):]:
            if e.valid and (e.bar.low <= level + tol if d == LONG else e.bar.high >= level - tol):
                return e
        return None

    def _extreme(self, ctx, d, retest) -> Decimal:
        """O-B12: lowest low (long) / highest high (short) from the retest minute through the last 1M closed by t."""
        m1 = ctx.entries("1M")
        bars = [e.bar for e in m1[cm.first_from(m1, retest.opened_at):] if e.valid]
        return min(b.low for b in bars) if d == LONG else max(b.high for b in bars)

    def _hold_window(self, ctx, retest, params):
        """O-B3: 10 session 3M entries starting with the retest's 3M bucket; inclusive of the last entry."""
        m3 = ctx.entries("3M")
        n = params["hold_window"]
        first = cm.containing(m3, retest.opened_at)
        start = first.opened_at if first is not None else retest.opened_at
        w = cm.window(m3, start, n)
        if len(w) < n:
            return "open", ctx.t + M3 * (n - len(w)) + cm.MINUTE
        return ("last" if w[-1].closes_at == ctx.t else "over"), w[-1].closes_at + cm.MINUTE

    def _levels(self, cand, ctx, a, taken, retest, entry_ref, params) -> Levels | None:
        d, level = cand.direction, a.price
        target = cm.nearest_target(ctx, d, entry_ref)
        atr5 = ctx.atr("5M")
        if target is None or atr5 is None:
            return None
        buffer = max(params["stop_buffer_atr"] * atr5, params["stop_buffer_floor"])
        extreme = self._extreme(ctx, d, retest)
        stop = extreme - buffer if d == LONG else extreme + buffer
        life_end = ctx.t + cm.MINUTE * (params["lifetime_minutes"] - cm.open_minutes(ctx, taken.at, ctx.t))
        hold_end = self._hold_window(ctx, retest, params)[1]
        return Levels(entry_ref, stop, "retest_extreme", (Target(target.price, target.id),),
                      cm.expires_at(ctx.t, hold_end, life_end), None,
                      ({"close_at_or_beyond": str(level), "tf": "15M", "side": "below" if d == LONG else "above"},))

    def _last_close(self, ctx) -> Decimal | None:
        m3 = ctx.entries("3M")
        return m3[-1].bar.close if len(m3) and m3[-1].valid else None

    def _counter(self, cand, ctx, a, run, retest, params) -> tuple[Evidence, ...]:
        """§8: all record-only (O-B7); a check that finds nothing records an absence."""
        d = cand.direction
        ref = cand.levels.entry_ref if cand.levels is not None else self._last_close(ctx)
        out = [cm.ev_htf_class(ctx, d, P), cm.ev_h1_state(ctx, d, P), cm.ev_regime(ctx, d, P, ranging_against=True)]
        if ref is not None:
            out.append(cm.ev_obstacle(ctx, d, ref, cm.nearest_target(ctx, d, ref), P))
            out.append(cm.ev_dealing_range(ctx, d, ref, P, self.ranger))
        m1 = ctx.entries("1M")
        upto = retest.opened_at if retest is not None else ctx.t
        bars = [e.bar for e in m1[cm.first_from(m1, run.at):cm.first_from(m1, upto)] if e.valid]
        if bars:
            far = max(b.high for b in bars) if d == LONG else min(b.low for b in bars)
            points = abs(far - a.price)
            atr15 = ctx.atr("15M")
            inputs = {"points": str(points), "atr_15m": "none" if atr15 is None else str(atr15),
                      "atr_multiple": "none" if not atr15 else str(points / atr15)}
        else:
            inputs = {"points": "none"}
        out.append(Evidence("neutral.extension", "neutral", "derived", ctx.t, inputs=inputs, provider="context:bars(1M)"))
        members = cm.group_of(ctx, a.id)
        out.append(Evidence("neutral.anchor_kind", "neutral", "fact", ctx.t, (a.id,), provider="facts",
                            inputs={"kind": a.kind, "tf": a.tf, "also_taken": ",".join(m.id for m in members[1:])}))
        return tuple(out)


MANIFEST_02 = replace(MANIFEST, version="bo-0.2")


class BreakoutRetest02(BreakoutRetest):
    """bo-0.2: every bo-0.1 rule unchanged; `against.dealing_range` uses the current 4H structure references that §8
    ("4H references at t") and lq-0.1 §1.3 specify (14_… §18)."""
    manifest = MANIFEST_02
    ranger = staticmethod(cm.reference_range)
