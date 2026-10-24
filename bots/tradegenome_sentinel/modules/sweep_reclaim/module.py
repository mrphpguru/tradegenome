"""`sweep_reclaim` sr-0.1: the lq-0.1 4H → 3M strategy (§1.9–§2.7, lq-0.2 windows) behind the module contract.

Spec: docs/AiBot/TradeGenomeSentinel/13_MODULE_SWEEP_RECLAIM_SR_0_1.md (approved 2026-10-14). Section numbers in
comments refer to it. The module is stateless: every step re-derives the candidate's context from the facts, the
completed bars and its own transition history. A rule fixed "at the first instant" (O-7 break, §6.1 zone) is
re-derived as of the recorded transition instant, which is exact because every input is causal.

Phases (§4.1): take → context_confirmed → htf_confirmed → ltf_break → zone_set → zone_retest.

Implementation notes (recorded in 12_… §17):
- The 240-minute lifetime runs from the context start (§6.5), which never follows detection, so the module measures
  it itself and declares no engine lifetime: at a tie the engine's detection-based limit would hide the module code.
- The lq-0.2 §3.3 requirements are evaluated here (codes namespaced `sr.`); seeds are suppressed while one fails.
- Until the engine's entry path exists (P6), an ACTIONABLE candidate stays `sr.ENTRY_PENDING`; its pre-entry
  invalidations (anchor, zone far side) and the context lifetime keep applying, the trigger timeout does not.
"""
from __future__ import annotations

from dataclasses import dataclass, field, replace
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import (
    ACTIONABLE, AWAITING, DETECTED, DEVELOPING, EXPIRED, INVALIDATED, LONG, SHORT, UNEVALUABLE, Evidence, Levels,
    ModuleManifest, ReasonCode, Requirements, Seed, Step, Target)
from bots.tradegenome_sentinel.modules import common as cm
from bots.tradegenome_sentinel.modules.sweep_reclaim.params import HTF_COMPLETE_BARS, LTF_REQUIREMENTS, SCHEMA

P = "sr"
M3, M5 = timedelta(minutes=3), timedelta(minutes=5)

WAIT_CODES = ("TAKE_UNDECIDED", "NO_CONTEXT", "COUNTERTREND_NEEDS_SWEEP", "NO_TARGET", "CONFLICT_CONTEXT",
              "EMA_AGAINST", "COUNTERTREND_NEEDS_15M_BREAK", "NO_5M_BREAK", "NO_DISPLACEMENT", "NO_3M_ZONE",
              "NO_RETEST", "NO_CONFIRMING_CANDLE",
              "CONTEXT_CONFIRMED",  # implementation: the seed reason of a POI context (stage 3 follows in-instant)
              "ENTRY_PENDING")  # implementation: ACTIONABLE until the engine's entry path exists (P6)
U_CODES = ("ATR_WARMUP_3M", "ATR_WARMUP_5M", "EMA_WARMUP_15M", "HTF_FACTS_INCOMPLETE_1H", "HTF_FACTS_INCOMPLETE_4H",
           "PREVIOUS_DAY_INCOMPLETE", "HTF_STATE_UNKNOWN_4H", "AFTER_DATA_GAP_RESET", "PARITY_EXCLUDED", "FLAT_DATA",
           "DATA_GAP")
INVALIDATED_CODES = ("LIQUIDITY_RUN", "CONTEXT_INVALIDATED", "POI_INVALIDATED", "ZONE_INVALIDATED",
                     "CONFLUENCE_ABSORBED")
EXPIRED_CODES = ("POI_EXPIRED", "CONFIRMATION_EXPIRED", "SETUP_EXPIRED", "TRIGGER_EXPIRED", "CONTEXT_EXPIRED")

PHASES = (("take", DETECTED), ("context_confirmed", DEVELOPING), ("htf_confirmed", DEVELOPING),
          ("ltf_break", DEVELOPING), ("zone_set", AWAITING), ("zone_retest", ACTIONABLE))

MANIFEST = ModuleManifest(
    module_id="sweep_reclaim", version="sr-0.1", family="liquidity_sweep_reclaim",
    spec_doc="docs/AiBot/TradeGenomeSentinel/13_MODULE_SWEEP_RECLAIM_SR_0_1.md", reason_prefix=P,
    params_schema=SCHEMA,
    requires=Requirements(timeframes=frozenset({"1M", "3M", "5M", "15M", "1H", "4H"}), evaluate_on=frozenset({"3M"}),
                          derived=frozenset({"atr", "ema5", "structure", "fvg", "ob"}), warmup={},
                          max_lifetime_minutes=None),  # module-measured from the context start (docstring)
    phases=PHASES,
    reason_codes=tuple(ReasonCode(f"{P}.{c}", "WAIT") for c in WAIT_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "UNEVALUABLE") for c in U_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "INVALIDATED") for c in INVALIDATED_CODES)
    + tuple(ReasonCode(f"{P}.{c}", "EXPIRED") for c in EXPIRED_CODES)
    + (ReasonCode(f"{P}.CONTEXT_USED", "SEED_REFUSED"),),
    counter_checks=("against.htf_class", "against.h1_state", "against.obstacle_poi", "against.dealing_range",
                    "against.conflict_context", "against.regime", "for.poi_confluence"),
    anchor_used_code=f"{P}.CONTEXT_USED",
    conflict_from_phase="context_confirmed",
    conflict_code=f"{P}.CONFLICT_CONTEXT",
)

SWEEP, POI = "sweep", "poi"
SEED_LOOKBACK = timedelta(days=7)  # a cheap prefilter only; the 240 open-market-minute test decides


def code(name: str) -> str:
    return f"{P}.{name}"


def _dir_of_take(side: str) -> str:
    return LONG if side == cm.SELL else SHORT


def _dir_of_zone(side: str) -> str:
    return LONG if side == cm.BULL else SHORT


def _beyond(direction: str, a: Decimal, b: Decimal) -> bool:
    """a is on the trade side of b."""
    return a > b if direction == LONG else a < b


# ---- seed instants, groups and confluence (§5.1, O-2, O-2b) ---------------------------------------------------

def seed_instant(ctx, x: datetime) -> datetime | None:
    """The first evaluation instant at or after x: the first session 3M close >= x that is not a closed instant
    (a close is closed when the next entry does not open at it; t itself is being evaluated, so it is open)."""
    m3 = ctx.entries("3M")
    i = cm.bisect_left(m3, x, key=lambda e: e.closes_at)
    while i < len(m3):
        c = m3[i].closes_at
        if c == ctx.t or (i + 1 < len(m3) and m3[i + 1].opened_at == c):
            return c
        i += 1
    return None


def poi_candidates(ctx, since: datetime | None = None) -> list:
    """S2 #1–#2: 1H/4H FVGs and OBs with a visible first touch."""
    out = []
    for z in ctx.facts(cm.ZONES):
        if z.tf not in cm.HTF:
            continue
        touch = cm.event(z, "touch")
        if touch is not None and (since is None or touch.at >= since):
            out.append(z)
    return out


def poi_confluence(ctx, z, params, ranger=cm.dealing_range) -> tuple[int, list[str]]:
    """lq-0.1 §1.8 confluence count of a POI: overlapping FVG+OB · a liquidity level inside or within T of the zone ·
    the zone in 4H discount (long) / premium (short). Recorded and used for ranking only."""
    top, bottom = cm.zone_edges(z)
    items = []
    other = "ob" if z.kind == "fvg" else "fvg"
    for o in ctx.facts({other}):
        if o.tf in cm.HTF and o.side == z.side and o.state not in cm.TERMINAL_ZONE_STATES:
            ot, ob = cm.zone_edges(o)
            if ob <= top and ot >= bottom:
                items.append("fvg_ob_overlap")
                break
    atr = ctx.atr(z.tf)
    tol = params["poi_level_tolerance_floor"] if atr is None else \
        max(params["poi_level_tolerance_atr"] * atr, params["poi_level_tolerance_floor"])
    if any(f.state == "active" and cm.is_anchor_kind(f) and bottom - tol <= f.price <= top + tol
           for f in ctx.facts(cm.LIQUIDITY)):
        items.append("level_within_T")
    dr = ranger(ctx)
    if dr is not None:
        mid, zmid = (dr[0].price + dr[1].price) / 2, (top + bottom) / 2
        if (zmid < mid) if z.side == cm.BULL else (zmid > mid):
            items.append("htf_discount" if z.side == cm.BULL else "htf_premium")
    return len(items), items


def poi_groups(ctx, params, since: datetime | None = None, ranger=cm.dealing_range) -> list[list]:
    """O-2: same-direction POIs first visible at the same instant form one candidate. Primary = the lq-0.1 §1.8 rank:
    4H > 1H, then fresh (every member is a first touch), then confluence, then newer, then the lowest id."""
    groups: dict[tuple, list] = {}
    for z in poi_candidates(ctx, since):
        groups.setdefault((_dir_of_zone(z.side), seed_instant(ctx, cm.event(z, "touch").at)), []).append(z)
    out = []
    for key in sorted(groups, key=lambda k: (k[0], k[1] or ctx.t)):
        members = groups[key]
        if len(members) > 1:
            conf = {z.id: poi_confluence(ctx, z, params, ranger)[0] for z in members}
            members = sorted(members, key=lambda z: (0 if z.tf == "4H" else 1, -conf[z.id],
                                                     -z.formed_at.timestamp(), z.id))
        out.append(members)
    return out


@dataclass
class Context:
    """The candidate's context at t (§5.1, O-2): path, start, confirmation, confluence partners."""
    path: str
    anchor: object
    start: datetime
    confirmed: datetime | None
    start_event: object  # take (sweep path) or touch (POI path)
    judging: list = field(default_factory=list)  # the sweep's W judging 15M entries (O-14)
    partners: list = field(default_factory=list)  # (path, fact view, seed instant) of visible confluence partners
    absorbed_by: tuple | None = None
    absorbs: list = field(default_factory=list)


def _sweep_partner_info(ctx, f):
    taken, sweep = cm.event(f, "taken"), cm.event(f, "sweep")
    return taken, sweep


class SweepReclaim:
    manifest = MANIFEST
    ranger = staticmethod(cm.dealing_range)  # sr-0.1's historical 4H dealing range (12_… §19)

    # ---- seeds (§5.1) -------------------------------------------------------------------------------------------
    def seed(self, ctx, params):
        if self._requirements(ctx, ())[0]:
            return []
        life = params["context_lifetime_minutes"]
        since = ctx.t - SEED_LOOKBACK
        out = []
        for (side, _), members in cm.take_groups(ctx).items():
            f = members[0]
            taken = cm.event(f, "taken")
            if taken.at < since or cm.open_minutes(ctx, taken.at, ctx.t) >= life:
                continue
            ev = (Evidence(code("take"), "for", "fact", taken.at, (f.id,), provider="facts",
                           inputs={"price": str(f.price), "minute_utc": taken.attributes["minute_utc"]}),) + tuple(
                Evidence(code("also_taken"), "neutral", "fact", cm.event(m, "taken").at, (m.id,), provider="facts")
                for m in members[1:])
            out.append(Seed((f.id,), _dir_of_take(side), "take", code("TAKE_UNDECIDED"), ev,
                            tuple(m.id for m in members[1:])))
        for members in self._poi_groups(ctx, params, since):
            z = members[0]
            touch = cm.event(z, "touch")
            if cm.open_minutes(ctx, touch.at, ctx.t) >= life:
                continue
            ev = (Evidence(code("poi_touch"), "for", "fact", touch.at, (z.id,), provider="facts",
                           inputs={"top": z.attributes["top"], "bottom": z.attributes["bottom"]}),)
            out.append(Seed((z.id,), _dir_of_zone(z.side), "context_confirmed", code("CONTEXT_CONFIRMED"), ev,
                            tuple(m.id for m in members[1:])))
        return out

    def _poi_groups(self, ctx, params, since):
        """POI groups with their primary first; sr-0.1 / sr-0.2 rank by the full lq-0.1 §1.8 rank at t."""
        return poi_groups(ctx, params, since, self.ranger)

    def unevaluable(self, ctx) -> tuple[str, ...]:
        """The module's unmet lq-0.2 §3.3 requirements at t (for the replay report; seeds are suppressed then)."""
        return self._requirements(ctx, ())[0]

    # ---- one step (§5.2, order O-13) ----------------------------------------------------------------------------
    def step(self, cand, ctx, params):
        anchor = ctx.fact(cand.anchors[0])
        c = self._context(cand, ctx, anchor, params)
        d = cand.direction

        # 1. data and evaluability
        codes, reset = self._requirements(ctx, c.judging)
        if reset is not None and reset > c.start:
            return Step("end", code("DATA_GAP"), to_state=UNEVALUABLE, evidence=(
                Evidence(code("after_data_gap_reset"), "neutral", "derived", ctx.t, inputs={"reset_at": reset.isoformat()},
                         provider="context:entries(1M)"),))
        if codes:
            return Step("stay", code(codes[0]), evidence=(
                Evidence(code("unevaluable"), "neutral", "absence", ctx.t, inputs={"codes": ",".join(codes)}),))

        # 2. anchor terminal events, then confluence absorption
        end = self._anchor_terminal(cand, ctx, c)
        if end is not None:
            return end
        if c.absorbed_by is not None:
            path, view, _ = c.absorbed_by
            return Step("end", code("CONFLUENCE_ABSORBED"), to_state=INVALIDATED, evidence=(
                Evidence(code("absorbed_into"), "neutral", "fact", ctx.t, (view.id,), provider="facts",
                         inputs={"survivor_path": path}),))

        if cand.phase == "take":
            if cm.open_minutes(ctx, c.start, ctx.t) >= params["context_lifetime_minutes"]:
                return Step("end", code("CONTEXT_EXPIRED"), to_state=EXPIRED)
            return self._take(c)
        counter = self._counter(cand, ctx, c, params)

        # 3. the zone's far side
        if cand.phase in ("zone_set", "zone_retest"):
            zone, _, _ = self._zone_fixed(cand, ctx, c, params)
            if zone is not None:
                top, bottom = cm.zone_edges(zone)
                m3 = ctx.entries("3M")
                for e in m3[cm.first_from(m3, zone.confirmed_at):]:
                    if e.valid and (e.bar.close < bottom if d == LONG else e.bar.close > top):
                        return Step("end", code("ZONE_INVALIDATED"), to_state=INVALIDATED, evidence=(
                            Evidence(code("zone_far_side_close"), "against", "derived", ctx.t, provider="context:bars(3M)",
                                     inputs={"close": str(e.bar.close), "bar": e.opened_at.isoformat()}),) + counter)

        # 4. lifetime (O-12) and window expiries come before stage progress, except a window's last entry (O-13)
        if cm.open_minutes(ctx, c.start, ctx.t) >= params["context_lifetime_minutes"]:
            return Step("end", code("CONTEXT_EXPIRED"), to_state=EXPIRED, evidence=counter)

        # 6. stage progress (5. conflict is the engine's C4 hold)
        if cand.phase == "context_confirmed":
            return self._stage3(cand, ctx, c, params, counter)
        if cand.phase == "htf_confirmed":
            return self._stage4(cand, ctx, c, params, counter)
        if cand.phase == "ltf_break":
            return self._zone(cand, ctx, c, params, counter)
        if cand.phase == "zone_set":
            return self._trigger(cand, ctx, c, params, counter)
        return Step("stay", code("ENTRY_PENDING"), evidence=counter)

    # ---- context ------------------------------------------------------------------------------------------------
    def _context(self, cand, ctx, anchor, params) -> Context:
        win = timedelta(minutes=params["confluence_window_minutes"])
        if anchor.kind in cm.LIQUIDITY:
            taken, sweep = _sweep_partner_info(ctx, anchor)
            c = Context(SWEEP, anchor, taken.at, sweep.at if sweep else None, taken)
            m15 = ctx.entries("15M")
            first = cm.containing(m15, taken.at - cm.MINUTE)
            if first is not None:
                i = cm.first_from(m15, first.opened_at)
                c.judging = [e for e in m15[i:i + 3] if sweep is None or e.closes_at <= sweep.at]
            if sweep is not None:
                lo, hi = sweep.at - win, sweep.at + win
                for members in self._poi_groups(ctx, params, lo - win):
                    z = members[0]
                    touch = cm.event(z, "touch")
                    if _dir_of_zone(z.side) == cand.direction and lo <= touch.at <= hi:
                        c.partners.append((POI, z, seed_instant(ctx, touch.at)))
        else:
            touch = cm.event(anchor, "touch")
            c = Context(POI, anchor, touch.at, touch.at, touch)
            lo, hi = touch.at - win, touch.at + win
            for (side, _), members in cm.take_groups(ctx).items():
                f = members[0]
                taken, sweep = _sweep_partner_info(ctx, f)
                if _dir_of_take(side) == cand.direction and sweep is not None and lo <= sweep.at <= hi:
                    c.partners.append((SWEEP, f, seed_instant(ctx, taken.at)))
        own = seed_instant(ctx, c.start)
        order = {SWEEP: 0, POI: 1}
        earlier = [p for p in c.partners if p[2] < own or (p[2] == own and order[p[0]] < order[c.path])]
        if earlier:
            c.absorbed_by = min(earlier, key=lambda p: (p[2], order[p[0]], p[1].id))
        else:
            c.absorbs = c.partners
            for path, view, _ in c.absorbs:
                s = cm.event(view, "taken" if path == SWEEP else "touch").at
                conf = cm.event(view, "sweep").at if path == SWEEP else s
                c.start = min(c.start, s)
                c.confirmed = conf if c.confirmed is None else max(c.confirmed, conf)
        return c

    def _requirements(self, ctx, judging) -> tuple[tuple[str, ...], datetime | None]:
        return cm.evaluability(ctx, LTF_REQUIREMENTS, HTF_COMPLETE_BARS, need_h4_state=True, flat_extra=judging)

    def _anchor_terminal(self, cand, ctx, c: Context) -> Step | None:
        a, d = c.anchor, cand.direction
        if cm.event(a, "gap") is not None:
            return Step("end", code("DATA_GAP"), to_state=UNEVALUABLE, evidence=(
                Evidence(code("anchor_gap"), "neutral", "fact", cm.event(a, "gap").at, (a.id,), provider="facts"),))
        if c.path == SWEEP:
            run = cm.event(a, "run")
            if cand.phase == "take" and run is not None:
                return Step("end", code("LIQUIDITY_RUN"), to_state=INVALIDATED, evidence=(
                    Evidence(code("run"), "against", "fact", run.at, (a.id,), provider="facts"),))
            failed = cm.event(a, "sweep_failed")
            if cand.phase != "take" and failed is not None:
                return Step("end", code("CONTEXT_INVALIDATED"), to_state=INVALIDATED, evidence=(
                    Evidence(code("sweep_failed"), "against", "fact", failed.at, (a.id,), provider="facts"),))
            return None
        top, bottom = cm.zone_edges(a)
        m15 = ctx.entries("15M")
        i = cm.bisect_right(m15, c.start_event.at, key=lambda e: e.closes_at)
        for e in m15[i:]:
            if e.valid and (e.bar.close < bottom if d == LONG else e.bar.close > top):
                return Step("end", code("CONTEXT_INVALIDATED"), to_state=INVALIDATED, evidence=(
                    Evidence(code("poi_far_side_close"), "against", "derived", ctx.t, provider="context:bars(15M)",
                             inputs={"close": str(e.bar.close), "bar": e.opened_at.isoformat()}),))
        inv, mit = cm.event(a, "invalid"), cm.event(a, "mitigated")
        if inv is not None:
            return Step("end", code("POI_INVALIDATED"), to_state=INVALIDATED, evidence=(
                Evidence(code("poi_invalid"), "against", "fact", inv.at, (a.id,), provider="facts"),))
        if mit is not None:
            return Step("end", code("POI_EXPIRED"), to_state=EXPIRED, evidence=(
                Evidence(code("poi_mitigated"), "neutral", "fact", mit.at, (a.id,), provider="facts"),))
        return None

    # ---- phase 1: take ------------------------------------------------------------------------------------------
    def _take(self, c: Context) -> Step:
        sweep = cm.event(c.anchor, "sweep")
        if sweep is None:
            return Step("stay", code("TAKE_UNDECIDED"), conditions=(0, 1))
        return Step("advance", "", to_state=DEVELOPING, to_phase="context_confirmed", conditions=(1, 1), evidence=(
            Evidence(code("sweep"), "for", "fact", sweep.at, (c.anchor.id,), provider="facts",
                     inputs={k: str(v) for k, v in sweep.attributes.items()}),))

    # ---- phase 2: stage 3 (§5.3) --------------------------------------------------------------------------------
    def _stage3(self, cand, ctx, c: Context, params, counter) -> Step:
        d = cand.direction
        cls = cm.setup_class(ctx, d)
        countertrend = cls == "COUNTERTREND"
        confluence = c.path == SWEEP or bool(c.partners)
        m15 = ctx.entries("15M")
        i = cm.bisect_left(m15, c.confirmed, key=lambda e: e.closes_at)
        win = list(m15[i:i + params["stage3_window"]])
        complete = len(win) == params["stage3_window"]
        latest = win[-1] if win else None
        ema = ctx.ema5("15M")
        ema_ok = latest is not None and latest is m15[-1] and latest.valid and ema is not None and \
            _beyond(d, latest.bar.close, ema)
        ref = self._last_close(ctx)
        target = None if ref is None else cm.nearest_target(ctx, d, ref)
        ct_break = None
        if countertrend:
            bound = win[-1].closes_at if complete else ctx.t
            kind = "up" if d == LONG else "down"
            ct_break = next((e for e in reversed(ctx.structure_events("15M"))
                             if e.kind == kind and c.start <= e.at <= bound), None)
        blockers = []
        if countertrend and not confluence:
            blockers.append("COUNTERTREND_NEEDS_SWEEP")
        if target is None:
            blockers.append("NO_TARGET")
        if not ema_ok:
            blockers.append("EMA_AGAINST")
        if countertrend and ct_break is None:
            blockers.append("COUNTERTREND_NEEDS_15M_BREAK")
        declared = 4 if countertrend else 2
        inputs = {"class": cls or "unknown", "window_entries": str(len(win)),
                  "close": "none" if latest is None or not latest.valid else str(latest.bar.close),
                  "ema5": "none" if ema is None else str(ema)}
        ev = counter + (Evidence(code("stage3"), "for" if ema_ok else "neutral", "derived", ctx.t, inputs=inputs,
                                 provider="context:ema5(15M)"),)
        if not blockers:
            return Step("advance", "", to_state=DEVELOPING, to_phase="htf_confirmed", evidence=ev,
                        conditions=(declared, declared))
        if complete:
            return Step("end", code("CONFIRMATION_EXPIRED"), to_state=EXPIRED, evidence=ev)
        return Step("stay", code(blockers[0]), evidence=ev, conditions=(declared - len(blockers), declared))

    # ---- phase 3: stage 4 (§5.3) --------------------------------------------------------------------------------
    def _stage3_pass_close(self, cand, ctx) -> datetime:
        at = next(h.at for h in cand.history if h.phase == "htf_confirmed")
        m15 = ctx.entries("15M")
        return m15[cm.closed_by(m15, at) - 1].closes_at

    def _breaks(self, cand, ctx, c: Context, params, asof: datetime) -> tuple[list, bool, datetime]:
        """Every 5M break in the setup direction inside the stage-4 bounds as of `asof`: (event, O, b, displacement)."""
        x3 = self._stage3_pass_close(cand, ctx)
        m5 = ctx.entries("5M")
        w4 = cm.window(m5, x3, params["stage4_window"])
        w4 = [e for e in w4 if e.closes_at <= asof]
        complete = len(w4) == params["stage4_window"]
        bound = w4[-1].closes_at if complete else asof
        kind = "up" if cand.direction == LONG else "down"
        out = []
        events = ctx.structure_events("5M")
        j = cm.bisect_left(events, c.start, key=lambda e: e.at)
        for ev in events[j:]:
            if ev.at > bound:
                break
            if ev.kind != kind or ev.ref is None:
                continue
            bi = cm.closed_by(m5, ev.at) - 1
            hi = cm.first_from(m5, ev.ref)
            leg = range(hi, bi + 1)
            if cand.direction == LONG:
                o = min(leg, key=lambda n: (m5[n].bar.low, -n))
            else:
                o = min(leg, key=lambda n: (-m5[n].bar.high, -n))
            disp = self._displacement(ctx, cand.direction, m5[o], m5[bi])
            out.append((ev, m5[o], m5[bi], disp))
        return out, complete, bound

    def _inside_leg(self, ctx, fvgs, origin, b):
        """FVGs whose three bars all lie in [O, b] (O-8)."""
        lo, hi = cm.bisect_left(fvgs, origin.opened_at, key=lambda f: f.confirmed_at), \
            cm.bisect_right(fvgs, b.closes_at, key=lambda f: f.confirmed_at)
        out = []
        for f in fvgs[lo:hi]:
            span = cm.fvg_span(ctx, f)
            if span is not None and span[0] >= origin.opened_at and span[1] <= b.closes_at:
                out.append(f)
        return out

    def _displacement(self, ctx, direction, origin, b):
        side = cm.BULL if direction == LONG else cm.BEAR
        for tf in ("5M", "3M"):
            found = [f for f in self._inside_leg(ctx, ctx.fvgs(tf), origin, b) if f.side == side]
            if found:
                return found[-1]
        return None

    def _stage4(self, cand, ctx, c: Context, params, counter) -> Step:
        breaks, complete, _ = self._breaks(cand, ctx, c, params, ctx.t)
        good = [x for x in breaks if x[3] is not None]
        if good:
            ev, o, b, disp = good[-1]
            px = o.bar.low if cand.direction == LONG else o.bar.high
            return Step("advance", "", to_state=DEVELOPING, to_phase="ltf_break", conditions=(2, 2), evidence=counter + (
                Evidence(code("ltf_break"), "for", "derived", ctx.t, provider="context:structure(5M)",
                         inputs={"break_at": ev.at.isoformat(), "leg_origin": o.opened_at.isoformat(), "px": str(px),
                                 "displacement": disp.id}),))
        if complete:
            return Step("end", code("SETUP_EXPIRED"), to_state=EXPIRED, evidence=counter)
        return Step("stay", code("NO_DISPLACEMENT" if breaks else "NO_5M_BREAK"), evidence=counter,
                    conditions=(1 if breaks else 0, 2))

    def _fixed_break(self, cand, ctx, c: Context, params):
        """O-7: the most recent qualifying break at the first instant stage 4 held (the ltf_break transition)."""
        at = next(h.at for h in cand.history if h.phase == "ltf_break")
        breaks, _, _ = self._breaks(cand, ctx, c, params, at)
        return [x for x in breaks if x[3] is not None][-1]

    # ---- phase 4: zone (§6.1) -----------------------------------------------------------------------------------
    def _select_zone(self, ctx, direction, origin, b, asof):
        side = cm.BULL if direction == LONG else cm.BEAR
        fvgs = [f for f in self._inside_leg(ctx, ctx.fvgs("3M"), origin, b) if f.side == side and f.confirmed_at <= asof]
        if fvgs:
            return max(fvgs, key=lambda f: (f.confirmed_at, f.id))
        obs = [o for o in ctx.order_blocks("3M") if o.side == side and o.confirmed_at <= asof
               and origin.opened_at <= o.formed_at < b.closes_at]
        return max(obs, key=lambda o: (o.confirmed_at, o.id)) if obs else None

    def _trigger_window(self, ctx, b, params):
        w = cm.window(ctx.entries("3M"), b.closes_at, params["trigger_timeout"])
        n = params["trigger_timeout"]
        if len(w) < n:
            return "open", ctx.t + M3 * (n - len(w)) + cm.MINUTE
        return ("last" if w[-1].closes_at == ctx.t else "over"), w[-1].closes_at + cm.MINUTE

    def _zone_fixed(self, cand, ctx, c, params):
        _, o, b, _ = self._fixed_break(cand, ctx, c, params)
        at = next((h.at for h in cand.history if h.phase == "zone_set"), ctx.t)
        return self._select_zone(ctx, cand.direction, o, b, at), o, b

    def _levels(self, cand, ctx, c, params, zone, o, entry_ref, target, bound) -> Levels | None:
        atr5 = ctx.atr("5M")
        if atr5 is None:
            return None
        buffer = max(params["stop_buffer_atr"] * atr5, params["stop_buffer_floor"])
        d = cand.direction
        px = o.bar.low if d == LONG else o.bar.high
        stop = px - buffer if d == LONG else px + buffer
        top, bottom = cm.zone_edges(zone)
        life_end = ctx.t + cm.MINUTE * (params["context_lifetime_minutes"] - cm.open_minutes(ctx, c.start, ctx.t))
        inval = [{"close_beyond": str(bottom if d == LONG else top), "tf": "3M", "side": "below" if d == LONG else "above"}]
        if c.path == SWEEP:
            sweep = cm.event(c.anchor, "sweep")
            inval.append({"close_beyond": sweep.attributes["sweep_extreme"], "tf": "15M",
                          "side": "below" if d == LONG else "above"})
        else:
            at, ab = cm.zone_edges(c.anchor)
            inval.append({"close_beyond": str(ab if d == LONG else at), "tf": "15M",
                          "side": "below" if d == LONG else "above"})
        return Levels(entry_ref, stop, "protected_extreme", (Target(target.price, target.id),),
                      cm.expires_at(ctx.t, bound, life_end), (top, bottom), tuple(inval))

    def _zone(self, cand, ctx, c: Context, params, counter) -> Step:
        _, o, b, _ = self._fixed_break(cand, ctx, c, params)
        state, bound = self._trigger_window(ctx, b, params)
        if state == "over":
            return Step("end", code("TRIGGER_EXPIRED"), to_state=EXPIRED, evidence=counter)
        zone = self._select_zone(ctx, cand.direction, o, b, ctx.t)
        target = levels = None
        if zone is not None:
            top, bottom = cm.zone_edges(zone)
            near = top if cand.direction == LONG else bottom
            target = cm.nearest_target(ctx, cand.direction, near)
            if target is not None:
                levels = self._levels(cand, ctx, c, params, zone, o, near, target, bound)
        if levels is not None:
            return Step("advance", "", to_state=AWAITING, to_phase="zone_set", levels=levels, conditions=(2, 2),
                        evidence=counter + (Evidence(code("entry_zone"), "for", "derived", ctx.t,
                                                     provider=f"context:{zone.kind}(3M)",
                                                     inputs={"zone": zone.id, "kind": zone.kind,
                                                             "top": zone.attributes["top"],
                                                             "bottom": zone.attributes["bottom"]}),))
        if state == "last":
            return Step("end", code("TRIGGER_EXPIRED"), to_state=EXPIRED, evidence=counter)
        if zone is not None and target is not None:
            return Step("stay", code("ATR_WARMUP_5M"), evidence=counter)
        return Step("stay", code("NO_3M_ZONE" if zone is None else "NO_TARGET"), evidence=counter,
                    conditions=(0 if zone is None else 1, 2))

    # ---- phase 5: trigger (§6.2) --------------------------------------------------------------------------------
    def _trigger(self, cand, ctx, c: Context, params, counter) -> Step:
        d = cand.direction
        zone, o, b = self._zone_fixed(cand, ctx, c, params)
        state, bound = self._trigger_window(ctx, b, params)
        if state == "over":
            return Step("end", code("TRIGGER_EXPIRED"), to_state=EXPIRED, evidence=counter)
        top, bottom = cm.zone_edges(zone)
        near = top if d == LONG else bottom
        m1 = ctx.entries("1M")
        retest = next((e for e in m1[cm.first_from(m1, zone.confirmed_at):]
                       if e.valid and e.bar.low <= top and e.bar.high >= bottom), None)
        bar = cm.closing_at(ctx.entries("3M"), ctx.t)
        confirming = retest is not None and bar is not None and bar.valid and bar.opened_at >= zone.confirmed_at and \
            bar.bar.low <= top and bar.bar.high >= bottom and _beyond(d, bar.bar.close, bar.bar.open) and \
            _beyond(d, bar.bar.close, near)
        if confirming:
            target = cm.nearest_target(ctx, d, bar.bar.close)
            levels = None if target is None else \
                self._levels(cand, ctx, c, params, zone, o, bar.bar.close, target, bound)
            if levels is not None:
                return Step("advance", "", to_state=ACTIONABLE, to_phase="zone_retest", levels=levels,
                            conditions=(3, 3), evidence=counter + (
                                Evidence(code("confirming_candle"), "for", "derived", ctx.t, provider="context:bars(3M)",
                                         inputs={"open": str(bar.bar.open), "close": str(bar.bar.close),
                                                 "low": str(bar.bar.low), "high": str(bar.bar.high),
                                                 "retest_at": retest.closes_at.isoformat()}),))
        if state == "last":
            return Step("end", code("TRIGGER_EXPIRED"), to_state=EXPIRED, evidence=counter)
        target = cm.nearest_target(ctx, d, near)
        if confirming or target is None:  # a confirming candle with no target beyond its close, or none beyond the zone
            return Step("stay", code("NO_TARGET"), evidence=counter, conditions=(2, 3))
        levels = self._levels(cand, ctx, c, params, zone, o, near, target, bound)
        if retest is None:
            return Step("stay", code("NO_RETEST"), evidence=counter, levels=levels, conditions=(0, 3))
        return Step("stay", code("NO_CONFIRMING_CANDLE"), evidence=counter, levels=levels, conditions=(1, 3))

    # ---- helpers ------------------------------------------------------------------------------------------------
    def _last_close(self, ctx) -> Decimal | None:
        m3 = ctx.entries("3M")
        return m3[-1].bar.close if len(m3) and m3[-1].valid else None

    def _counter(self, cand, ctx, c: Context, params) -> tuple[Evidence, ...]:
        """§8: every check on every step from phase 2; a check that finds nothing records an absence."""
        d = cand.direction
        cand_levels = cand.levels
        ref = cand_levels.entry_ref if cand_levels is not None else self._last_close(ctx)
        target = None
        if ref is not None:
            target = cm.nearest_target(ctx, d, ref)
        cls = cm.setup_class(ctx, d)
        out = [cm.ev_htf_class(ctx, d, P, blocking=cls == "COUNTERTREND" and cand.phase == "context_confirmed"),
               cm.ev_h1_state(ctx, d, P)]
        if ref is not None:
            out.append(cm.ev_obstacle(ctx, d, ref, target, P))
            out.append(cm.ev_dealing_range(ctx, d, ref, P, self.ranger))
        out.append(cm.ev_regime(ctx, d, P, ranging_against=False))
        pois = [c.anchor] if c.path == POI else [v for path, v, _ in c.absorbs if path == POI]
        if pois:
            n, items = poi_confluence(ctx, pois[0], params, self.ranger)
            out.append(Evidence("for.poi_confluence", "for" if n else "neutral", "fact", ctx.t, (pois[0].id,),
                                provider="facts", inputs={"count": str(n), "items": ",".join(items)}))
        else:
            out.append(Evidence("for.poi_confluence", "neutral", "absence", ctx.t, inputs={"count": "0", "poi": "none"}))
        if c.absorbs:
            out.append(Evidence(code("confluence"), "for", "fact", ctx.t, tuple(v.id for _, v, _ in c.absorbs),
                                provider="facts", inputs={"context_start": c.start.isoformat(),
                                                          "context_confirmed_at": c.confirmed.isoformat()}))
        return tuple(out)


MANIFEST_02 = replace(MANIFEST, version="sr-0.2")


class SweepReclaim02(SweepReclaim):
    """sr-0.2: every sr-0.1 rule unchanged; the 4H dealing range (`against.dealing_range` and the POI confluence
    item) is the current 4H structure-reference range that §3.3 and lq-0.1 §1.3 specify (13_… §18)."""
    manifest = MANIFEST_02
    ranger = staticmethod(cm.reference_range)


# ---- sr-0.3 (13_… §19): window expiry while held (D1) and stable POI-group identity (D2) ---------------------------

def poi_groups_static(ctx, since: datetime | None = None) -> list[list]:
    """§19.4: the same groups as `poi_groups`, primary first by time-invariant keys only: 4H before 1H, then the newer
    `formed_at`, then the lowest fact id. A group therefore always proposes the same candidate key."""
    groups: dict[tuple, list] = {}
    for z in poi_candidates(ctx, since):
        groups.setdefault((_dir_of_zone(z.side), seed_instant(ctx, cm.event(z, "touch").at)), []).append(z)
    return [sorted(groups[key], key=lambda z: (0 if z.tf == "4H" else 1, -z.formed_at.timestamp(), z.id))
            for key in sorted(groups, key=lambda k: (k[0], k[1] or ctx.t))]


MANIFEST_03 = replace(MANIFEST, version="sr-0.3")


class SweepReclaim03(SweepReclaim02):
    """sr-0.3: sr-0.2 with two corrections (13_… §19), every rule, threshold, parameter and code otherwise unchanged.

    - §19.1 (D1): a stage-3 or stage-4 window whose last entry closed at E has ended at every instant after
      T = seed_instant(E); the candidate expires there without a pass test, held or not. At T itself the pass test
      still runs first (O-13), so a pass at T that the engine holds (C4) is followed by the expiry at the next instant.
    - §19.4 (D2): POI-group identity uses `poi_groups_static`; the full lq-0.1 §1.8 rank is reported each step as the
      record-only `sr.reported_poi` item and changes nothing else.
    """
    manifest = MANIFEST_03

    def _poi_groups(self, ctx, params, since):
        return poi_groups_static(ctx, since)

    def _stage3(self, cand, ctx, c: Context, params, counter) -> Step:
        n = params["stage3_window"]
        m15 = ctx.entries("15M")
        i = cm.bisect_left(m15, c.confirmed, key=lambda e: e.closes_at)
        win = list(m15[i:i + n])
        if len(win) == n and ctx.t > seed_instant(ctx, win[-1].closes_at):
            return Step("end", code("CONFIRMATION_EXPIRED"), to_state=EXPIRED, evidence=counter + (
                self._window_over("stage3", win[-1].closes_at, ctx),))
        return super()._stage3(cand, ctx, c, params, counter)

    def _stage4(self, cand, ctx, c: Context, params, counter) -> Step:
        n = params["stage4_window"]
        w4 = cm.window(ctx.entries("5M"), self._stage3_pass_close(cand, ctx), n)
        if len(w4) == n and ctx.t > seed_instant(ctx, w4[-1].closes_at):
            return Step("end", code("SETUP_EXPIRED"), to_state=EXPIRED, evidence=counter + (
                self._window_over("stage4", w4[-1].closes_at, ctx),))
        return super()._stage4(cand, ctx, c, params, counter)

    @staticmethod
    def _window_over(stage: str, last_close: datetime, ctx) -> Evidence:
        return Evidence(code("window_over"), "neutral", "derived", ctx.t, provider="context:entries",
                        inputs={"stage": stage, "last_entry_close": last_close.isoformat(),
                                "last_entry_instant": seed_instant(ctx, last_close).isoformat()})

    def _counter(self, cand, ctx, c: Context, params) -> tuple[Evidence, ...]:
        out = super()._counter(cand, ctx, c, params)
        pois = [c.anchor] if c.path == POI else [v for path, v, _ in c.absorbs if path == POI]
        if not pois:
            return out
        anchor = pois[0]
        key = seed_instant(ctx, cm.event(anchor, "touch").at)
        members = [z for z in poi_candidates(ctx) if z.side == anchor.side
                   and seed_instant(ctx, cm.event(z, "touch").at) == key]
        conf = {z.id: poi_confluence(ctx, z, params, self.ranger) for z in members}
        ranked = sorted(members, key=lambda z: (0 if z.tf == "4H" else 1, -conf[z.id][0], -z.formed_at.timestamp(),
                                                z.id))
        return out + (Evidence(code("reported_poi"), "neutral", "fact", ctx.t, tuple(z.id for z in ranked),
                               provider="facts", inputs={
                                   "identity": anchor.id, "reported": ranked[0].id,
                                   "rank_order": ",".join(z.id for z in ranked),
                                   "confluence": ";".join(f"{z.id}:{conf[z.id][0]}:{'+'.join(conf[z.id][1])}"
                                                          for z in ranked)}),)


# ---- sr-0.4 (13_… §20): sr-0.3's window expiry (D1) with the POI-group primary ranked once, at the seed instant ----

# Fact.state_at (facts/model.py), applied to a fact view's own events; parity with the fact model is tested.
_FACT_STATE = {"pooled": "pooled", "taken": "taken", "sweep": "swept", "run": "run", "expired": "expired",
               "gap": "unknown", "sweep_failed": "sweep_failed", "sweep_unresolved": "swept", "touch": "touched",
               "invalid": "invalidated", "mitigated": "mitigated"}
_ATR_LENGTH = 14  # state/indicators.py ATR_LENGTH; parity with atr_through is tested


def _state_at(view, s: datetime) -> str:
    if view.confirmed_at > s:
        return "pending"
    state = "active"
    for e in view.events:
        if e.at > s:
            break
        if state == "pooled":
            continue
        state = _FACT_STATE.get(e.kind, state)
    return state


def _atr_at(entries, s: datetime) -> Decimal | None:
    """Wilder ATR(14) through the last entry closed by s, as MarketContext.atr reports it at s."""
    n = cm.closed_by(entries, s)
    if n == 0 or not entries[n - 1].valid:
        return None
    i = n - 1
    while i > 0 and entries[i - 1].valid:
        i -= 1
    atr, trs = None, []
    for k in range(i + 1, n):
        b, prev = entries[k].bar, entries[k - 1].bar
        tr = max(b.high - b.low, abs(b.high - prev.close), abs(b.low - prev.close))
        if atr is None:
            trs.append(tr)
            if len(trs) == _ATR_LENGTH:
                atr = sum(trs, Decimal()) / _ATR_LENGTH
        else:
            atr = (atr * (_ATR_LENGTH - 1) + tr) / _ATR_LENGTH
    return atr


class AsOf:
    """The inputs of the lq-0.1 §1.8 rank (poi_confluence, reference_range) as they were at an earlier evaluation
    instant s <= t: facts confirmed by s with their state at s, structure events closed by s, ATR through the last
    entry closed by s. Every input is causal, so this equals the context at s; it reads nothing after s."""

    def __init__(self, ctx, s: datetime) -> None:
        self._ctx, self.t = ctx, s

    def facts(self, kinds=None):
        s = self.t
        return tuple(replace(f, events=tuple(e for e in f.events if e.at <= s), state=_state_at(f, s))
                     for f in self._ctx.facts(kinds) if f.confirmed_at <= s)

    def atr(self, tf: str):
        return _atr_at(self._ctx.entries(tf), self.t)

    def structure_events(self, tf: str):
        return tuple(e for e in self._ctx.structure_events(tf) if e.at <= self.t)


def poi_groups_at_seed(ctx, params, since: datetime | None = None, ranger=cm.reference_range) -> list[list]:
    """§20 (D2, option (b)): the same groups as `poi_groups`; the primary of a multi-member group is the full lq-0.1
    §1.8 rank (4H > 1H, confluence, newer, lowest id) evaluated once, as of the group's seed instant, so later zone
    states, liquidity or dealing-range changes never change it and the group always proposes the same key."""
    groups: dict[tuple, list] = {}
    for z in poi_candidates(ctx, since):
        groups.setdefault((_dir_of_zone(z.side), seed_instant(ctx, cm.event(z, "touch").at)), []).append(z)
    out = []
    for key in sorted(groups, key=lambda k: (k[0], k[1] or ctx.t)):
        members = groups[key]
        if len(members) > 1:
            s = key[1] or ctx.t
            view = ctx if s == ctx.t else AsOf(ctx, s)
            conf = {z.id: poi_confluence(view, z, params, ranger)[0] for z in members}
            members = sorted(members, key=lambda z: (0 if z.tf == "4H" else 1, -conf[z.id],
                                                     -z.formed_at.timestamp(), z.id))
        out.append(members)
    return out


MANIFEST_04 = replace(MANIFEST, version="sr-0.4")


class SweepReclaim04(SweepReclaim03):
    """sr-0.4: sr-0.3's §19.1 window expiry (D1, CTO-approved 2026-10-17) with POI-group identity by the full lq-0.1
    §1.8 rank frozen at the group's seed instant (D2 option (b), 13_… §20) instead of sr-0.3's time-invariant keys.
    The record-only `sr.reported_poi` item (the current rank) is kept. Every other rule is sr-0.3's."""
    manifest = MANIFEST_04

    def _poi_groups(self, ctx, params, since):
        return poi_groups_at_seed(ctx, params, since, self.ranger)


# ---- sr-0.5 (13_… §21): sr-0.4 with the stage-3 EMA condition PENDING until the window's first 15M entry closes ----

MANIFEST_05 = replace(MANIFEST, version="sr-0.5",
                      reason_codes=MANIFEST.reason_codes + (ReasonCode(code("STAGE3_PENDING"), "WAIT"),))


class SweepReclaim05(SweepReclaim04):
    """sr-0.5: sr-0.4 plus the approved pending-condition semantics (26_… §5; CTO 2026-10-17), nothing else.

    - The stage-3 EMA condition is PENDING while no entry of the stage-3 window has closed, then MET or UNMET; it never
      returns to PENDING. A pending condition is neither met nor failed: the step reports (met, declared, 1), which
      eng-0.3's rank key 4 reads.
    - `sr.STAGE3_PENDING` (WAIT) takes `sr.EMA_AGAINST`'s place in the §5.2 order. It is reported only when no earlier
      code applies, so `sr.EMA_AGAINST` always means an evaluated failure. Under a C4 hold the engine still reports
      `sr.CONFLICT_CONTEXT`.
    - The `sr.stage3` evidence item records `ema_state` (pending | met | unmet); record-only.
    - Window expiry (§19.1 / §20.1), stage 4 (no pending state there) and every other rule are sr-0.4's.
    """
    manifest = MANIFEST_05

    def _stage3(self, cand, ctx, c: Context, params, counter) -> Step:
        st = super()._stage3(cand, ctx, c, params, counter)
        m15 = ctx.entries("15M")
        pending = cm.bisect_left(m15, c.confirmed, key=lambda e: e.closes_at) >= len(m15)
        evidence = tuple(self._with_ema_state(e, pending) for e in st.evidence)
        if not pending or st.kind != "stay":
            return replace(st, evidence=evidence)
        reason = code("STAGE3_PENDING") if st.reason == code("EMA_AGAINST") else st.reason
        met, declared = st.conditions
        return replace(st, reason=reason, evidence=evidence, conditions=(met, declared, 1))

    @staticmethod
    def _with_ema_state(e: Evidence, pending: bool) -> Evidence:
        if e.code != code("stage3"):
            return e
        state = "pending" if pending else ("met" if e.polarity == "for" else "unmet")
        return replace(e, inputs={**e.inputs, "ema_state": state})
