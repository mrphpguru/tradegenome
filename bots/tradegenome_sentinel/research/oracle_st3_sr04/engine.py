"""The straight-line oracle: sr-0.2 and bo-0.2 under eng-0.2, over the development instants (doc 19 §2).

Every place where the sources admit more than one behaviour is a named *reading*. A candidate-instant is evaluated
under the primary readings; every reading whose alternative would change something there is flipped one at a time,
and the distinct outcomes form the admissible set. The ledger's outcome is accepted only if it is in that set (then
the verdict is AMBIGUOUS when the set has more than one member); otherwise the verdict is DISCREPANCY and the oracle
continues with its primary outcome. No ledger value outside an admissible set is ever adopted.
"""
from __future__ import annotations

from bisect import bisect_left
from collections import defaultdict
from dataclasses import dataclass, field, replace
from decimal import Decimal

from . import derived as dv
from . import facts as fx
from .calendar import closed, previous_trading_day, trading_day, trading_day_start
from .inputs import DEV_FROM, DEV_TO, HISTORY_START

LIFETIME = 240
CONFLUENCE = 60
S3_WINDOW, S4_WINDOW, TRIGGER, HOLD_WINDOW = 8, 12, 10, 10
BUF_ATR, BUF_FLOOR = Decimal("0.10"), Decimal("0.20")
MIN_ROOM, MIN_RR, SANITY = Decimal("10.00"), Decimal("1.5"), Decimal("0.25")
SR_PHASES = [("take", "DETECTED"), ("context_confirmed", "DEVELOPING"), ("htf_confirmed", "DEVELOPING"),
             ("ltf_break", "DEVELOPING"), ("zone_set", "AWAITING_CONFIRMATION"), ("zone_retest", "ACTIONABLE")]
BO_PHASES = [("break", "DETECTED"), ("run_confirmed", "DEVELOPING"), ("retest", "AWAITING_CONFIRMATION"),
             ("hold", "ACTIONABLE")]
STAGE = {"DETECTED": 0, "DEVELOPING": 1, "AWAITING_CONFIRMATION": 2, "ACTIONABLE": 3}
TERMINAL = {"INVALIDATED", "EXPIRED", "UNEVALUABLE"}
UNSPEC = "UNSPECIFIED"  # a reason the sources leave undetermined

# Deviations: behaviours the documents do not admit, tried only to name the cause of a discrepancy (doc 19 §4).
DEVIATIONS = {
    "D1_window_pass_after_last_entry": "a window's own pass test (stage 3, stage 4, the confirming candle, the hold "
                                       "candle) still applied after the window's last entry, on evidence inside "
                                       "the window; seen when a C4 hold spans the window end",
    "D2_poi_group_reranked": "a POI group's primary re-ranked after its candidate was seeded, so a second candidate "
                             "is seeded for the same group (13_… §5.1: the group forms one candidate)",
}

READINGS = {
    "ltf_break_expires_at_trigger_end": "at the trigger timeout's last entry a candidate still at ltf_break expires "
                                        "without trying zone_set and the confirming candle in the same instant "
                                        "(primary: the C3 chain may still reach the SETUP, 13_… §5.2 C3, O-13)",
    "zone_set_no_target": "zone_set with no target reports sr.NO_TARGET and keeps its levels (13_… §6.3 "
                          "re-selection) rather than the retest / confirming-candle code (primary)",
    "bo_retest_no_target": "bo retest phase with no target reports bo.NO_TARGET (14_… §6.3) rather than the hold "
                           "candle code (primary)",
    "poi_far_side_strict": "POI far-side 15M closes counted from closes_at > touch.at (primary: >= touch.at)",
    "zone_inval_since_confirmed": "zone far-side 3M closes counted from the zone's confirmation (primary: from the "
                                  "zone_set instant)",
    "window_pass_only_at_exact_close": "pass-before-expiry only at t == the last entry's close (primary: at the "
                                       "first instant >= it)",
    "stage4_from_passing_bar": "stage-4 window counted from the passing 15M bar's close (primary: from the stage-3 "
                               "transition instant)",
    "first_eval_clamped": "O-2 'seeded first' with first evaluation instants clamped to the development start "
                          "(primary: unclamped)",
    "window_expiry_before_lifetime": "a window expiry reported before a simultaneous lifetime expiry (primary: "
                                     "lifetime first)",
    "zone_set_target_from_close": "zone_set target measured from the latest 3M close (primary: from the entry "
                                  "reference, the zone's near edge)",
    "absorb_after_progress": "O-2 absorption evaluated after phase progress (primary: before)",
    "ct_break_from_context_start": "countertrend 15M break counted from context_start (primary: inside the stage-3 "
                                   "window)",
}


class Reading:
    def __init__(self, flips=frozenset()):
        self.flips = flips
        self.sensitive: set[str] = set()

    def pick(self, flag, primary, alternative):
        if primary != alternative:
            self.sensitive.add(flag)
        return alternative if flag in self.flips else primary


# --------------------------------------------------------------------------------------------------- the market

class Market:
    def __init__(self, series, derived, facts):
        self.s = series
        self.d = derived
        self.facts = facts
        self.by_id = {f.id: f for f in facts}
        m1 = series["1M"]
        self.open_minutes = m1.opens  # every open-market minute (the 1M series)
        s3 = series["3M"]
        self.open_3m_closes = [c for c in s3.closes if closed(c) is None]
        self.instants = [c for c in self.open_3m_closes if DEV_FROM < c <= DEV_TO]
        liq = [f for f in facts if (f.kind in ("liq.level", "liq.pool") and f.tf in ("1H", "4H"))
               or f.kind in ("liq.pdh", "liq.pdl")]
        self.target_pool = {"long": [], "short": []}
        for f in liq:
            change = next((e.at for e in f.events if e.kind in fx.LIQ_STATE), None)
            until = change if change is not None else 10 ** 12
            if (f.kind in ("liq.level", "liq.pool") and f.side == "buy_side") or f.kind == "liq.pdh":
                self.target_pool["long"].append((f.price, f.confirmed_at, until, f.id))
            if (f.kind in ("liq.level", "liq.pool") and f.side == "sell_side") or f.kind == "liq.pdl":
                self.target_pool["short"].append((f.price, f.confirmed_at, until, f.id))
        self.flat15 = {}
        self._fvg = {}
        for tf in ("3M", "5M"):
            ser = series[tf]
            for side in ("bull", "bear"):
                zs = sorted((z for z in derived.fvg[tf] if z.side == side), key=lambda z: z.first)
                self._fvg[(tf, side)] = ([ser.opens[z.first] for z in zs], zs)

    def fvgs_inside(self, tf: str, side: str, t0: int, t1: int) -> list:
        """Qualified FVGs of `tf` whose three bars all lie in [t0, t1] (13_… O-8)."""
        opens, zs = self._fvg[(tf, side)]
        ser, out = self.s[tf], []
        for k in range(bisect_left(opens, t0), len(zs)):
            if opens[k] > t1:
                break
            if ser.closes[zs[k].last] <= t1:
                out.append(zs[k])
        return out

    def fvg_inside(self, tf, side, t0, t1) -> bool:
        return bool(self.fvgs_inside(tf, side, t0, t1))

    # time ------------------------------------------------------------------------------------------------
    def first_instant_ge(self, x: int) -> int | None:
        i = bisect_left(self.open_3m_closes, x)
        return self.open_3m_closes[i] if i < len(self.open_3m_closes) else None

    def om_boundary(self, start: int, n: int = LIFETIME) -> int:
        """The instant at which n open-market minutes have elapsed since `start` (minutes opening >= start)."""
        k = bisect_left(self.open_minutes, start)
        j = k + n - 1
        if j < len(self.open_minutes):
            return self.open_minutes[j] + 1
        return self.open_minutes[-1] + 1 + (j - len(self.open_minutes) + 1)

    def om_projected(self, start: int, t: int, n: int = LIFETIME) -> int:
        """12_… §17 item 5: a bound still in the future at t is projected with no closure after t."""
        k = bisect_left(self.open_minutes, start)
        used = bisect_left(self.open_minutes, t) - k
        b = self.om_boundary(start, n)
        return b if b <= t else t + (n - used)

    def window(self, tf: str, first_idx: int, n: int, t: int) -> tuple[int, int | None]:
        """(projected close of the n-th entry from `first_idx`, its known close or None)."""
        s = self.s[tf]
        last = first_idx + n - 1
        if last < len(s.opens) and s.closes[last] <= t:
            return s.closes[last], s.closes[last]
        k = s.upto(t)
        if k > first_idx:
            base, remaining = s.closes[k - 1], last - (k - 1)
        else:
            base, remaining = (s.opens[first_idx] if first_idx < len(s.opens) else
                               -(-t // s.n) * s.n), n
            return base + remaining * s.n, (s.closes[last] if last < len(s.opens) else None)
        return base + remaining * s.n, (s.closes[last] if last < len(s.opens) else None)

    def window_end(self, tf: str, first_idx: int, n: int) -> int | None:
        s = self.s[tf]
        last = first_idx + n - 1
        return s.closes[last] if last < len(s.opens) else None

    # prices ----------------------------------------------------------------------------------------------
    def last_close(self, tf: str, t: int):
        s = self.s[tf]
        i = s.upto(t) - 1
        return s.c[i] if i >= 0 else None

    def atr_at(self, tf: str, t: int):
        return dv.atr_known_at(self.s[tf], self.d.atr[tf], t)

    def buffer(self, t: int):
        a = self.atr_at("5M", t)
        if a is None:
            return None
        return max(dv.CTX.multiply(BUF_ATR, a), BUF_FLOOR)

    def targets(self, direction: str, ref, t: int):
        pool = self.target_pool[direction]
        if direction == "long":
            c = [x for x in pool if x[0] > ref and x[1] <= t < x[2]]
            if not c:
                return None, ()
            best = min(x[0] for x in c)
        else:
            c = [x for x in pool if x[0] < ref and x[1] <= t < x[2]]
            if not c:
                return None, ()
            best = max(x[0] for x in c)
        return best, tuple(sorted(x[3] for x in c if x[0] == best))

    def state4h(self, t):
        return dv.state_at(self.s["4H"], self.d.structure["4H"], t)

    def flat_15m(self, i: int) -> bool:
        if i not in self.flat15:
            s15, m1 = self.s["15M"], self.s["1M"]
            a = m1.first_opening_at_or_after(s15.opens[i])
            b = m1.first_opening_at_or_after(s15.closes[i])
            self.flat15[i] = b - a == 15 and all(m1.h[k] == m1.l[k] for k in range(a, b))
        return self.flat15[i]

    def session_start(self, t: int) -> int:
        """The latest open-market reopen at or before t within the last 4 h, else t - 4 h (only L needs it)."""
        for s in range(t, t - LIFETIME, -1):
            if closed(s - 1) is not None and closed(s) is None:
                return s
        return t - LIFETIME

    def count_closed_by(self, tf: str, x: int) -> int:
        s = self.s[tf]
        return s.upto(x) - s.first_opening_at_or_after(HISTORY_START)


# --------------------------------------------------------------------------------------------- evaluability

def evaluability(mk: Market, module: str, t: int) -> str | None:
    """13_… §3.4 / 14_… §3.3 (lq-0.2 §3.3), first failing requirement in declared order. R is the history start:
    the re-derived series has no invalid open-market minute in the development period (checked at run start)."""
    R = HISTORY_START
    L = max(t - LIFETIME, mk.session_start(t), R)
    prev_day_ok = trading_day_start(previous_trading_day(trading_day(t))) >= R
    i15 = mk.s["15M"].upto(t) - 1
    flat = i15 >= 0 and mk.flat_15m(i15)
    if module == "sr":
        checks = [("ATR_WARMUP_3M", mk.count_closed_by("3M", L) >= 16),
                  ("ATR_WARMUP_5M", mk.count_closed_by("5M", L) >= 16),
                  ("EMA_WARMUP_15M", mk.count_closed_by("15M", L) >= 50),
                  ("HTF_FACTS_INCOMPLETE_1H", mk.count_closed_by("1H", t) >= 137),
                  ("HTF_FACTS_INCOMPLETE_4H", mk.count_closed_by("4H", t) >= 137),
                  ("PREVIOUS_DAY_INCOMPLETE", prev_day_ok),
                  ("HTF_STATE_UNKNOWN_4H", len(mk.state4h(t)) == 1),
                  ("FLAT_DATA", not flat)]
    else:
        checks = [("HTF_FACTS_INCOMPLETE_1H", mk.count_closed_by("1H", t) >= 137),
                  ("HTF_FACTS_INCOMPLETE_4H", mk.count_closed_by("4H", t) >= 137),
                  ("PREVIOUS_DAY_INCOMPLETE", prev_day_ok),
                  ("ATR_WARMUP_5M", mk.count_closed_by("5M", L) >= 16),
                  ("ATR_WARMUP_15M", mk.count_closed_by("15M", L) >= 16),
                  ("FLAT_DATA", not flat)]
    return next((code for code, ok in checks if not ok), None)


# ------------------------------------------------------------------------------------------------- anchors

@dataclass
class Anchor:
    module: str
    path: str               # "sweep" | "poi" | "bo"
    direction: str
    fact: fx.Fact
    members: tuple          # secondary fact ids
    vis: int                # take.at or touch.at
    take_minute: int | None
    end: int                # seeding bound: vis + 240 open-market minutes
    admissible_primaries: tuple = ()

    @property
    def id(self):
        return self.fact.id


def build_anchors(mk: Market):
    sr, bo = [], []
    for (side, minute), members in fx.take_groups(mk.facts).items():
        p = members[0]
        _, at = fx.take_info(p)
        end = mk.om_boundary(at)
        sec = tuple(f.id for f in members[1:])
        sr.append(Anchor("sr", "sweep", "long" if side == "sell_side" else "short", p, sec, at, minute, end))
        bo.append(Anchor("bo", "bo", "long" if side == "buy_side" else "short", p, sec, at, minute, end))
    groups = defaultdict(list)
    for f in mk.facts:
        if f.kind in fx.ZONE_KINDS and f.tf in ("1H", "4H"):
            touch = f.first("touch")
            if touch is not None:
                groups[(f.side, mk.first_instant_ge(touch.at))].append(f)
    for (side, _fe), members in groups.items():
        # 13_… §20 (sr-0.4): one candidate per group, primary = the lq-0.1 §1.8 rank at the seed instant. The sources
        # leave the confluence key underdetermined (12_… §17 item 7), so as in oracle_st3 every top-timeframe member is
        # an admissible primary and such a group is AMBIGUOUS, never assumed
        top_tf = min(fx.TF_RANK[f.tf] for f in members)
        top = [f for f in members if fx.TF_RANK[f.tf] == top_tf]
        top.sort(key=lambda f: f.id)
        p = top[0]
        touch = p.first("touch").at
        sr.append(Anchor("sr", "poi", "long" if side == "bull" else "short", p,
                         tuple(sorted(f.id for f in members if f is not p)), touch, None, mk.om_boundary(touch),
                         tuple(f.id for f in top)))
    return sr, bo


# --------------------------------------------------------------------------------------------- candidates

@dataclass
class Cand:
    module: str
    anchor: Anchor
    direction: str
    detected_at: int
    phase: int
    state: str
    reason: str
    levels: dict | None = None
    entered: dict = field(default_factory=dict)   # phase -> instant
    s3_bar_close: int | None = None
    brk: tuple | None = None                      # (event, O index) of the 5M break
    zone: dv.Zone | None = None

    @property
    def key(self):
        return (self.module, self.direction, self.anchor.id)

    @property
    def open(self):
        return self.state not in TERMINAL

    def phases(self):
        return SR_PHASES if self.module == "sr" else BO_PHASES


def phase_name(c: Cand, p: int) -> str:
    return c.phases()[p][0]


def state_of(c: Cand, p: int) -> str:
    return c.phases()[p][1]


# ------------------------------------------------------------------------------------------- sr: context

class SrContext:
    def __init__(self, mk: Market, idx: dict, c: Cand, t: int, rd: Reading):
        a, self.a = c.anchor, c.anchor
        self.absorbed_by = None
        if a.path == "sweep":
            sweep = a.fact.first("sweep", t)
            self.start, self.ccat = a.vis, (sweep.at if sweep else None)
            partners = []
            if sweep:
                partners = [p for p in idx["poi"][c.direction] if p.vis <= t and abs(sweep.at - p.vis) <= CONFLUENCE]
            pair = lambda p: (sweep.at, p.vis)
        else:
            self.start = self.ccat = a.vis
            partners = []
            for p in idx["sweep"][c.direction]:
                ps = p.fact.first("sweep", t)
                if ps and abs(ps.at - a.vis) <= CONFLUENCE:
                    partners.append(p)
        clamp = "first_eval_clamped" in rd.flips
        fe = lambda x: idx["fe"](x, clamp)
        fe_alt = lambda x: idx["fe"](x, not clamp)

        def earlier(p, f):
            return f(p) < f(a) or (f(p) == f(a) and p.path == "sweep" and a.path == "poi")

        early = [p for p in partners if earlier(p, fe)]
        early_alt = [p for p in partners if earlier(p, fe_alt)]
        if bool(early) != bool(early_alt):
            rd.sensitive.add("first_eval_clamped")
        if early:
            self.absorbed_by = min(early, key=lambda p: (fe(p), p.path != "sweep", p.id))
        later = [p for p in partners if p not in early]
        self.has_sweep = a.path == "sweep" or any(p.path == "sweep" for p in later)
        for p in later:
            if p.path == "sweep":
                ps = p.fact.first("sweep", t)
                self.start = min(self.start, p.vis)
                self.ccat = max(self.ccat, ps.at)
            else:
                self.start = min(self.start, p.vis)
                if self.ccat is not None:
                    self.ccat = max(self.ccat, p.vis)


# ----------------------------------------------------------------------------------------------- outcomes

@dataclass
class Out:
    kind: str                 # "advance" | "stay" | "end"
    phase: int | None = None  # advance target
    state: str | None = None  # end state
    reason: str = ""
    levels: dict | None = None
    fix: dict = field(default_factory=dict)  # facts fixed at an advance (s3 bar, break, zone)
    expire_code: str | None = None            # set when only pass-before-expiry keeps the candidate alive


def lv(entry_zone, entry_ref, stop, target, basis, invalidation, expires_at):
    return {"entry_zone": entry_zone, "entry_ref": entry_ref, "stop": stop, "target": target, "basis": basis,
            "invalidation": tuple(sorted(invalidation)), "expires_at": expires_at}


# ------------------------------------------------------------------------------------------------ sr: step

def sr_step(mk: Market, idx, c: Cand, t: int, rd: Reading) -> Out:
    ctx = SrContext(mk, idx, c, t, rd)
    a, p, long_ = c.anchor, c.phase, c.direction == "long"
    s15, s3, s5 = mk.s["15M"], mk.s["3M"], mk.s["5M"]

    def absorb():
        if ctx.absorbed_by is not None:
            return Out("end", state="INVALIDATED", reason="sr.CONFLUENCE_ABSORBED")
        return None

    after = "absorb_after_progress" in rd.flips
    if ctx.absorbed_by is not None and p == 0 and a.path == "sweep":
        rd.sensitive.add("absorb_after_progress")
    if not after:
        o = absorb()
        if o:
            return o

    # 2 · anchor terminal events
    f = a.fact
    if p == 0:
        if f.first("run", t):
            return Out("end", state="INVALIDATED", reason="sr.LIQUIDITY_RUN")
        if f.first("gap", t):
            return Out("end", state="UNEVALUABLE", reason="DATA_GAP")
    else:
        if a.path == "sweep":
            if f.first("sweep_failed", t):
                return Out("end", state="INVALIDATED", reason="sr.CONTEXT_INVALIDATED")
        else:
            lo, hi = s15.upto(a.vis - 1), s15.upto(t)
            ge = [i for i in range(s15.first_opening_at_or_after(a.vis - 15), hi) if s15.closes[i] >= a.vis]
            gt = [i for i in ge if s15.closes[i] > a.vis]
            beyond = (lambda i: s15.c[i] < f.bottom) if long_ else (lambda i: s15.c[i] > f.top)
            hit = rd.pick("poi_far_side_strict", any(beyond(i) for i in ge), any(beyond(i) for i in gt))
            if hit:
                return Out("end", state="INVALIDATED", reason="sr.CONTEXT_INVALIDATED")
            if f.first("invalid", t):
                return Out("end", state="INVALIDATED", reason="sr.POI_INVALIDATED")
            if f.first("mitigated", t):
                return Out("end", state="EXPIRED", reason="sr.POI_EXPIRED")

    # 3 · the zone's far side (zone_set and the pre-entry ACTIONABLE phase)
    if p >= 4 and c.zone is not None:
        z = c.zone
        far = (lambda i: s3.c[i] < z.bottom) if long_ else (lambda i: s3.c[i] > z.top)
        hi = s3.upto(t)
        from_set = s3.first_opening_at_or_after(c.entered[4] - 3)
        from_conf = s3.first_opening_at_or_after(z.confirmed_at)
        a1 = any(far(i) for i in range(from_set, hi) if s3.closes[i] >= c.entered[4])
        a2 = any(far(i) for i in range(from_conf, hi))
        if rd.pick("zone_inval_since_confirmed", a1, a2):
            return Out("end", state="INVALIDATED", reason="sr.ZONE_INVALIDATED")

    # 4 · lifetime and window expiries (pass test first at a window's last entry)
    life = mk.om_boundary(ctx.start)
    life_hit = t >= life
    win_hit, pass_allowed = False, True
    win_code = None
    if p == 1 and ctx.ccat is not None:
        w0 = s15.first_opening_at_or_after(ctx.ccat - 15)
        while w0 < len(s15.closes) and s15.closes[w0] < ctx.ccat:
            w0 += 1
        e = mk.window_end("15M", w0, S3_WINDOW)
        win_code = "sr.CONFIRMATION_EXPIRED"
    elif p == 2:
        x = c.entered[2] if "stage4_from_passing_bar" not in rd.flips else c.s3_bar_close
        if c.s3_bar_close != c.entered[2]:
            rd.sensitive.add("stage4_from_passing_bar")
        e = mk.window_end("5M", s5.first_opening_at_or_after(x), S4_WINDOW)
        win_code = "sr.SETUP_EXPIRED"
    elif p in (3, 4):
        e = mk.window_end("3M", s3.first_opening_at_or_after(c.brk[0].at), TRIGGER)
        win_code = "sr.TRIGGER_EXPIRED"
    if win_code is not None and e is not None and t >= e:
        win_hit = True
        first = mk.first_instant_ge(e)
        pass_allowed = rd.pick("window_pass_only_at_exact_close", t == first, t == e)
        if p == 3:
            # at ltf_break the trigger window's pass is the SETUP, reachable only through zone_set (C3)
            pass_allowed = rd.pick("ltf_break_expires_at_trigger_end", pass_allowed, False)
        elif not pass_allowed:
            rd.sensitive.add("D1_window_pass_after_last_entry")
            pass_allowed = "D1_window_pass_after_last_entry" in rd.flips
    if life_hit and win_hit:
        rd.sensitive.add("window_expiry_before_lifetime")
    if life_hit and not (win_hit and "window_expiry_before_lifetime" in rd.flips):
        return Out("end", state="EXPIRED", reason="sr.CONTEXT_EXPIRED")

    # 6 · stage progress (the conflict hold, 5, is the engine's)
    prog = sr_progress(mk, c, ctx, t, rd)
    if win_hit:
        if prog.kind == "advance" and pass_allowed:
            prog.expire_code = win_code
            return prog
        return Out("end", state="EXPIRED", reason=win_code)
    if after and prog.kind == "stay":
        o = absorb()
        if o:
            return o
    return prog


def sr_class(state: frozenset, long_: bool) -> str | None:
    if len(state) != 1:
        return None
    s = next(iter(state))
    table = {"BULLISH": ("WITH_TREND", "COUNTERTREND"), "BEARISH": ("COUNTERTREND", "WITH_TREND"),
             "TRANSITION_UP": ("TRANSITION", "COUNTERTREND"), "TRANSITION_DOWN": ("COUNTERTREND", "TRANSITION")}
    if s not in table:
        return None
    return table[s][0 if long_ else 1]


def sr_levels(mk: Market, c: Cand, ctx: SrContext, t: int, entry_ref, target, basis, rd) -> dict:
    z, long_ = c.zone, c.direction == "long"
    s5 = mk.s["5M"]
    ev, o_idx = c.brk
    px = s5.l[o_idx] if long_ else s5.h[o_idx]
    buf = mk.buffer(t)
    stop = None if buf is None else (dv.CTX.subtract(px, buf) if long_ else dv.CTX.add(px, buf))
    side = "below" if long_ else "above"
    inval = [("3M", z.bottom if long_ else z.top, side)]
    if c.anchor.path == "sweep":
        sw = c.anchor.fact.first("sweep", t)
        inval.append(("15M", Decimal(str(sw.attrs["sweep_extreme"])), side))
    else:
        inval.append(("15M", c.anchor.fact.bottom if long_ else c.anchor.fact.top, side))
    trig_end, _ = mk.window("3M", mk.s["3M"].first_opening_at_or_after(ev.at), TRIGGER, t)
    exp = min(trig_end + 1, mk.om_projected(ctx.start, t))
    return lv((z.top, z.bottom), entry_ref, stop, target, basis, inval, exp)


def sr_progress(mk: Market, c: Cand, ctx: SrContext, t: int, rd: Reading) -> Out:
    a, p, long_ = c.anchor, c.phase, c.direction == "long"
    s15, s3, s5 = mk.s["15M"], mk.s["3M"], mk.s["5M"]
    if p == 0:
        if a.fact.first("sweep", t):
            return Out("advance", phase=1)
        return Out("stay", reason="sr.TAKE_UNDECIDED")
    if p == 1:
        cls = sr_class(mk.state4h(t), long_)
        if not ctx.has_sweep and cls == "COUNTERTREND":
            return Out("stay", reason="sr.COUNTERTREND_NEEDS_SWEEP")
        ref = mk.last_close("3M", t)
        tgt, _ = mk.targets(c.direction, ref, t)
        if tgt is None:
            return Out("stay", reason="sr.NO_TARGET")
        w0 = s15.first_opening_at_or_after(ctx.ccat - 15)
        while w0 < len(s15.closes) and s15.closes[w0] < ctx.ccat:
            w0 += 1
        j = s15.upto(t) - 1
        if j < w0:
            return Out("stay", reason=UNSPEC + ":no_stage3_bar_yet")  # CTO 2026-10-17: §19.3 not ratified (PO-1 … PO-3)
        jj = min(j, w0 + S3_WINDOW - 1)
        ema = mk.d.ema15[jj]
        ok = (s15.c[jj] > ema) if long_ else (s15.c[jj] < ema)
        if not ok:
            return Out("stay", reason="sr.EMA_AGAINST")
        if cls == "COUNTERTREND":
            want = "up" if long_ else "down"
            lo_win, hi_win = s15.closes[w0], s15.closes[min(w0 + S3_WINDOW - 1, len(s15.closes) - 1)]
            evs = [e for e in mk.d.structure["15M"].events if e.kind == want and ctx.start <= e.at <= t]
            in_win = any(lo_win <= e.at <= hi_win for e in evs)
            any_ = bool(evs)
            if not rd.pick("ct_break_from_context_start", in_win, any_):
                return Out("stay", reason="sr.COUNTERTREND_NEEDS_15M_BREAK")
        return Out("advance", phase=2, fix={"s3_bar_close": s15.closes[jj]})
    if p == 2:
        x = c.entered[2] if "stage4_from_passing_bar" not in rd.flips else c.s3_bar_close
        e4 = mk.window_end("5M", s5.first_opening_at_or_after(x), S4_WINDOW)
        cap = t if e4 is None else min(t, e4)
        want = "up" if long_ else "down"
        evs = [e for e in mk.d.structure["5M"].events if e.kind == want and ctx.start <= e.at <= cap]
        if not evs:
            return Out("stay", reason="sr.NO_5M_BREAK")
        side = "bull" if long_ else "bear"
        for e in reversed(evs):
            b, pv = e.bar, e.ref.pivot
            leg = range(pv, b + 1)
            o_idx = (min(leg, key=lambda i: (s5.l[i], -i)) if long_ else min(leg, key=lambda i: (-s5.h[i], -i)))
            t0, t1 = s5.opens[o_idx], s5.closes[b]
            disp5 = mk.fvg_inside("5M", side, t0, t1)
            disp3 = mk.fvg_inside("3M", side, t0, t1)
            if disp5 or disp3:
                return Out("advance", phase=3, fix={"brk": (e, o_idx)})
        return Out("stay", reason="sr.NO_DISPLACEMENT")
    if p == 3:
        e, o_idx = c.brk
        t0, t1 = s5.opens[o_idx], s5.closes[e.bar]
        side = "bull" if long_ else "bear"
        fv = [z for z in mk.fvgs_inside("3M", side, t0, t1) if z.confirmed_at <= t]
        if fv:
            zone = max(fv, key=lambda z: z.confirmed_at)
        else:
            obs = [z for z in mk.d.ob["3M"] if z.side == side and t0 <= s3.opens[z.first] < t1
                   and z.confirmed_at <= t]
            if not obs:
                return Out("stay", reason="sr.NO_3M_ZONE")
            zone = max(obs, key=lambda z: z.confirmed_at)
        near = zone.top if long_ else zone.bottom
        r1 = mk.targets(c.direction, near, t)
        r2 = mk.targets(c.direction, mk.last_close("3M", t), t)
        tgt, basis = rd.pick("zone_set_target_from_close", r1, r2)
        if tgt is None:
            return Out("stay", reason="sr.NO_TARGET")
        c2 = replace(c, zone=zone)
        return Out("advance", phase=4, fix={"zone": zone},
                   levels=sr_levels(mk, c2, ctx, t, near, tgt, basis, rd))
    if p == 4:
        z = c.zone
        near = z.top if long_ else z.bottom
        m1 = mk.s["1M"]
        lo = m1.first_opening_at_or_after(z.confirmed_at)
        hi = m1.upto(t)
        retest = any(m1.l[i] <= z.top and m1.h[i] >= z.bottom for i in range(lo, hi))
        r1 = mk.targets(c.direction, near, t)
        r2 = mk.targets(c.direction, mk.last_close("3M", t), t)
        tgt, basis = rd.pick("zone_set_target_from_close", r1, r2)
        stay_lv = sr_levels(mk, c, ctx, t, near, tgt, basis, rd)
        if tgt is None and rd.pick("zone_set_no_target", False, True):
            return Out("stay", reason="sr.NO_TARGET")
        if not retest:
            return Out("stay", reason="sr.NO_RETEST", levels=stay_lv)
        i = s3.index_closing_at(t)
        ok = i is not None and s3.l[i] <= z.top and s3.h[i] >= z.bottom and (
            (s3.c[i] > s3.o[i] and s3.c[i] > z.top) if long_ else (s3.c[i] < s3.o[i] and s3.c[i] < z.bottom))
        if not ok:
            return Out("stay", reason="sr.NO_CONFIRMING_CANDLE", levels=stay_lv)
        ref = s3.c[i]
        tgt, basis = mk.targets(c.direction, ref, t)
        return Out("advance", phase=5, levels=sr_levels(mk, c, ctx, t, ref, tgt, basis, rd))
    return Out("stay", reason="sr.ENTRY_PENDING")


# ------------------------------------------------------------------------------------------------ bo: step

def bo_step(mk: Market, idx, c: Cand, t: int, rd: Reading) -> Out:
    a, p, long_ = c.anchor, c.phase, c.direction == "long"
    f, L = a.fact, a.fact.price
    s15, s3, m1 = mk.s["15M"], mk.s["3M"], mk.s["1M"]
    if p == 0:
        if f.first("sweep", t):
            return Out("end", state="INVALIDATED", reason="bo.SWEPT_NOT_RUN")
        if f.first("gap", t):
            return Out("end", state="UNEVALUABLE", reason="DATA_GAP")
    run = f.first("run", t)
    if p >= 1:
        hi = s15.upto(t)
        for i in range(s15.first_opening_at_or_after(run.at), hi):
            if (s15.c[i] <= L) if long_ else (s15.c[i] >= L):
                return Out("end", state="INVALIDATED", reason="bo.CLOSE_BACK_INSIDE")
    life = mk.om_boundary(a.vis)
    life_hit = t >= life
    win_hit, pass_allowed = False, True
    retest = None
    if p >= 1:
        lo, hi = m1.first_opening_at_or_after(run.at), m1.upto(t)
        retest = next((i for i in range(lo, hi) if (m1.l[i] <= L if long_ else m1.h[i] >= L)), None)
    if p == 2:
        bucket = (m1.opens[retest] // 3) * 3
        e = mk.window_end("3M", s3.first_opening_at_or_after(bucket), HOLD_WINDOW)
        if e is not None and t >= e:
            win_hit = True
            first = mk.first_instant_ge(e)
            pass_allowed = rd.pick("window_pass_only_at_exact_close", t == first, t == e)
            if not pass_allowed:
                rd.sensitive.add("D1_window_pass_after_last_entry")
                pass_allowed = "D1_window_pass_after_last_entry" in rd.flips
    if life_hit and win_hit:
        rd.sensitive.add("window_expiry_before_lifetime")
    if life_hit and not (win_hit and "window_expiry_before_lifetime" in rd.flips):
        return Out("end", state="EXPIRED", reason="bo.LIFETIME_EXPIRED")
    prog = bo_progress(mk, c, t, run, retest, rd)
    if win_hit:
        if prog.kind == "advance" and pass_allowed:
            prog.expire_code = "bo.HOLD_EXPIRED"
            return prog
        return Out("end", state="EXPIRED", reason="bo.HOLD_EXPIRED")
    return prog


def bo_levels(mk: Market, c: Cand, t: int, retest: int, ref):
    long_, L = c.direction == "long", c.anchor.fact.price
    m1, s3 = mk.s["1M"], mk.s["3M"]
    hi = m1.upto(t)
    ext = min(m1.l[i] for i in range(retest, hi)) if long_ else max(m1.h[i] for i in range(retest, hi))
    buf = mk.buffer(t)
    stop = None if buf is None else (dv.CTX.subtract(ext, buf) if long_ else dv.CTX.add(ext, buf))
    tgt, basis = mk.targets(c.direction, ref, t)
    bucket = (m1.opens[retest] // 3) * 3
    hold_end, _ = mk.window("3M", s3.first_opening_at_or_after(bucket), HOLD_WINDOW, t)
    exp = min(hold_end + 1, mk.om_projected(c.anchor.vis, t))
    return lv(None, ref, stop, tgt, basis, [("15M", L, "below" if long_ else "above")], exp)


def bo_progress(mk: Market, c: Cand, t: int, run, retest, rd: Reading) -> Out:
    p, long_, L = c.phase, c.direction == "long", c.anchor.fact.price
    s3, m1 = mk.s["3M"], mk.s["1M"]
    if p == 0:
        if run:
            return Out("advance", phase=1)
        return Out("stay", reason="bo.RUN_UNDECIDED")
    if p == 1:
        if retest is None:
            return Out("stay", reason="bo.NO_RETEST")
        ref = mk.last_close("3M", t)
        tgt, _ = mk.targets(c.direction, ref, t)
        if tgt is None:
            return Out("stay", reason="bo.NO_TARGET")
        return Out("advance", phase=2, levels=bo_levels(mk, c, t, retest, ref))
    if p == 2:
        bucket = (m1.opens[retest] // 3) * 3
        i = s3.index_closing_at(t)
        ok = i is not None and s3.opens[i] >= bucket and (
            (s3.c[i] > s3.o[i] and s3.c[i] > L) if long_ else (s3.c[i] < s3.o[i] and s3.c[i] < L))
        ref = mk.last_close("3M", t)
        tgt_now, _ = mk.targets(c.direction, s3.c[i] if ok else ref, t)
        if tgt_now is None and rd.pick("bo_retest_no_target", False, True):
            return Out("stay", reason="bo.NO_TARGET")
        if not ok:
            return Out("stay", reason="bo.NO_HOLD_CANDLE", levels=bo_levels(mk, c, t, retest, ref))
        return Out("advance", phase=3, levels=bo_levels(mk, c, t, retest, s3.c[i]))
    return Out("stay", reason="bo.ENTRY_PENDING")


# ---------------------------------------------------------------------------------------------- risk gate

def risk_codes(mk: Market, levels: dict, t: int) -> list[str]:
    """12_… §5.2 / 13_… §6.4: every failing policy check (the documents order them differently, so more than one
    failing code is an admissible set, not one answer)."""
    if levels["target"] is None or levels["stop"] is None:
        return [UNSPEC + ":risk_without_target_or_stop"]
    ref, stop, tgt = levels["entry_ref"], levels["stop"], levels["target"]
    sd = abs(dv.CTX.subtract(ref, stop))
    room = abs(tgt - ref)
    out = []
    if room < MIN_ROOM:
        out.append("RISK.TARGET_TOO_CLOSE")
    if room < dv.CTX.multiply(MIN_RR, sd):
        out.append("RISK.RR_TOO_LOW")
    a15 = mk.atr_at("15M", t)
    if a15 is None or sd < dv.CTX.multiply(SANITY, a15):
        out.append("RISK.STOP_TOO_TIGHT")
    return out
