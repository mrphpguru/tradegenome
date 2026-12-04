"""zone-0.1 (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md revision 5): detection (§4 identity, §5, §6.5 B-1, §10.1 params; Phase
2B Slice 1) and the lifecycle over final data (§6; §8.2 deadlines with available_at = the minute's close; Slice 2).
No live arrival times, no formation withholding (Slice 3), no persistence.

Formation reuses the lq-0.5 detectors unchanged (`facts/zones._fvgs`, `_order_blocks`):
  fvg   `_fvgs`, minus every triple spanning a session discontinuity (Z-2; the `spans_closure` attribute), each
        rejection counted once as `fvg_rejected_discontinuity` and never kept.
  ob    `_order_blocks` fed only the kept FVGs (Z-5: same timeframe). B-1: an OB whose break bar is bar k ≥ 120 counted
        from the OB candle would expire at or before its confirmation; it is not created and is counted once as
        `ob_expired_before_available`.
A-6: `_order_blocks` does not expose its rejected breaks, so the same breaks are re-walked here with the same selection
to count `ob_duplicate_break`; the re-walk's created OBs must equal `_order_blocks`' output exactly (else
`RewalkMismatch`). Session logic runs under the lq-0.5 calendar (A-8). Every count is dated at the instant the
would-be zone would have been confirmed, so a build over a prefix of the data holds exactly the earlier counts.
"""
from __future__ import annotations

import bisect
import hashlib
import json
from collections.abc import Mapping
from dataclasses import dataclass, field
from datetime import datetime, timedelta
from decimal import Decimal
from functools import lru_cache

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import calendars
from bots.tradegenome_sentinel.data.aggregate import aggregate
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed
from bots.tradegenome_sentinel.facts import zones
from bots.tradegenome_sentinel.state.indicators import ATR_LENGTH, segments
from bots.tradegenome_sentinel.state.structure import ALL, DOWN, UP, structure
from bots.tradegenome_sentinel.state.structure_events import label_break
from bots.tradegenome_sentinel.state.swings import SWING_K

VERSION = "zone-0.1"
PAIR = "B-XAU_USDT"
CALENDAR = definition.LQ05  # A-8
ZONE_TFS = (Timeframe.M5, Timeframe.M15, Timeframe.M30, Timeframe.H1)
EXPIRY_BARS = 120  # Z-4
DEADLINE_OPEN_MINUTES = 60  # Z-13
SETTLE_SECONDS = 20  # A-1; pinned to live.feed.SETTLE_SECONDS by a test
FVG, OB = "fvg", "ob"
REJECTED_DISCONTINUITY = "fvg_rejected_discontinuity"
DUPLICATE_BREAK = "ob_duplicate_break"
EXPIRED_BEFORE_AVAILABLE = "ob_expired_before_available"


class RewalkMismatch(RuntimeError):
    """The A-6 re-walk disagrees with `facts/zones._order_blocks` — never papered over."""


def params() -> dict:
    """§10.1, from the code constants (a changed constant changes the hash)."""
    return {
        "fvg_min_atr": str(zones.FVG_MIN_ATR), "displacement_atr": str(zones.DISPLACEMENT_ATR),
        "body_share": str(zones.BODY_SHARE), "atr_length": ATR_LENGTH, "ob_search_bars": zones.OB_SEARCH_BARS,
        "swing_k": SWING_K, "zone_tfs": [tf.label for tf in ZONE_TFS], "expiry_bars": EXPIRY_BARS,
        "deadline_open_minutes": DEADLINE_OPEN_MINUTES, "settle_seconds": SETTLE_SECONDS,
        "history_start": HISTORY_START.isoformat(),
        "closed_days": [[d.isoformat(), kind] for d, kind in sorted(definition.CLOSED_TRADING_DAYS[CALENDAR].items())],
    }


def params_hash(p: dict | None = None) -> str:
    body = json.dumps(params() if p is None else p, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(body.encode()).hexdigest()[:16]


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def zone_key(kind: str, tf: str, side: str, anchor_open: datetime) -> str:
    """§4.1: no version, params, threshold, boundary, rank or row id."""
    return hashlib.sha256(json.dumps([PAIR, kind, tf, side, ms(anchor_open)]).encode()).hexdigest()[:16]


@dataclass(frozen=True)
class Zone:
    key: str
    kind: str  # fvg | ob
    tf: str
    side: str  # bull | bear
    top: Decimal
    bottom: Decimal
    formed_at: datetime  # open of the anchor (FVG middle candle / OB candle)
    confirmed_at: datetime  # close of the last bar the rule reads
    derived_from: tuple[str, ...] = ()  # OB: the displacement FVG's zone_key
    attributes: tuple[tuple[str, str], ...] = ()

    @property
    def price(self) -> Decimal:
        return (self.top + self.bottom) / 2


@dataclass(frozen=True)
class Count:
    kind: str  # fvg_rejected_discontinuity | ob_duplicate_break | ob_expired_before_available
    key: str  # the would-be zone_key
    at: datetime  # the would-be confirmation instant


@dataclass
class Detection:
    tf: str
    zones: list[Zone] = field(default_factory=list)
    counts: list[Count] = field(default_factory=list)

    def upto(self, t: datetime) -> Detection:
        """What a build over data ending at t holds (formation is prefix invariant)."""
        return Detection(self.tf, [z for z in self.zones if z.confirmed_at <= t], [c for c in self.counts if c.at <= t])


def _attrs(d: dict) -> tuple[tuple[str, str], ...]:
    return tuple(sorted((k, str(v)) for k, v in d.items()))


def _rewalk(s: SessionSeries, kept: list) -> list[tuple]:
    """Every qualifying break that finds an OB candle and a displacement FVG, in `_order_blocks`' order:
    (side, OB candle entry, break event, displacement Fact, label). Mirrors `zones._order_blocks` steps 1–5."""
    index = {e.opened_at: n for n, e in enumerate(s.entries)}
    run_of = {e.opened_at: n for n, run in enumerate(segments(s)) for e in run}
    out, before = [], ALL
    for ev in structure(s).events:
        states_before, before = before, ev.states
        if ev.kind not in (UP, DOWN) or ev.ref is None:
            continue
        bull = ev.kind == UP
        b, h = index[ev.at - s.tf.delta], index[ev.ref]
        key = (lambda n: (s.entries[n].bar.low, -n)) if bull else (lambda n: (-s.entries[n].bar.high, -n))
        o = min(range(h, b + 1), key=key)
        run = run_of[s.entries[o].opened_at]
        origin = None
        for j in range(o, max(-1, o - zones.OB_SEARCH_BARS - 1), -1):
            e = s.entries[j]
            if not e.valid or run_of.get(e.opened_at) != run:
                break
            if (e.bar.close < e.bar.open) if bull else (e.bar.close > e.bar.open):
                origin = e
                break
        if origin is None:
            continue
        side = zones.BULL if bull else zones.BEAR
        disp = next((f for f, i in kept if f.side == side and i - 1 >= o and i + 1 <= b), None)
        if disp is None:
            continue
        out.append((side, origin, ev, disp, label_break(states_before, ev.kind)[0]))
    return out


def detect(s: SessionSeries, tfs: tuple[Timeframe, ...] = ZONE_TFS) -> Detection:
    """zone-0.1 formations of one series (5M / 15M / 30M / 1H) over its completed entries. `tfs` widens the allowed
    timeframes for a layer that reuses these rules on others (facts/entry_zones.py); zone-0.1 itself never does."""
    if s.tf not in tfs:
        raise ValueError(f"zone-0.1 has no {s.tf.label} zones; timeframes: {[t.label for t in tfs]}")
    tf = s.tf.label
    out = Detection(tf)
    with definition.active(CALENDAR):
        kept, fvg_key = [], {}
        for f, i in zones._fvgs(s):
            key = zone_key(FVG, tf, f.side, f.formed_at)
            if f.attributes["spans_closure"]:
                out.counts.append(Count(REJECTED_DISCONTINUITY, key, f.confirmed_at))
                continue
            if f.id in fvg_key:
                raise RewalkMismatch(f"{tf}: two kept FVGs share the lq id {f.id}")
            fvg_key[f.id] = key
            kept.append((f, i))
            a = f.attributes
            out.zones.append(Zone(key, FVG, tf, f.side, Decimal(a["top"]), Decimal(a["bottom"]), f.formed_at,
                                  f.confirmed_at, (), _attrs({k: a[k] for k in ("size", "atr", "middle_range")})))
        obs = zones._order_blocks(s, kept)
        created, seen = [], set()
        for side, origin, ev, disp, label in _rewalk(s, kept):
            key = zone_key(OB, tf, side, origin.opened_at)
            if (side, origin.opened_at) in seen:
                out.counts.append(Count(DUPLICATE_BREAK, key, ev.at))
                continue
            seen.add((side, origin.opened_at))
            created.append((side, origin, ev, disp, label))
        mine = [(side, origin.opened_at, ev.at, (disp.id,)) for side, origin, ev, disp, _ in created]
        theirs = [(o.side, o.formed_at, o.confirmed_at, tuple(o.derived_from)) for o in obs]
        if mine != theirs:
            raise RewalkMismatch(f"{tf}: re-walk {len(mine)} OBs vs _order_blocks {len(theirs)}")
        for (side, origin, ev, disp, label), o in zip(created, obs):
            key = zone_key(OB, tf, side, origin.opened_at)
            k = s.index_of(ev.at - s.tf.delta) - s.index_of(origin.opened_at) + 1
            if k >= EXPIRY_BARS:  # B-1: E (close of bar 120) <= confirmed_at
                out.counts.append(Count(EXPIRED_BEFORE_AVAILABLE, key, o.confirmed_at))
                continue
            a = o.attributes
            out.zones.append(Zone(key, OB, tf, side, Decimal(a["top"]), Decimal(a["bottom"]), o.formed_at,
                                  o.confirmed_at, (fvg_key[disp.id],),
                                  _attrs({"break_at": a["break_at"], "broken_swing": a["broken_swing"],
                                          "leg_origin": a["leg_origin"], "break_label": label, "k": k})))
    out.zones.sort(key=lambda z: (z.confirmed_at, z.kind, z.formed_at, z.side))
    out.counts.sort(key=lambda c: (c.at, c.kind, c.key))
    return out


def build_series(m1: Mapping[datetime, Bar], end: datetime, start: datetime = HISTORY_START,
                 tfs: tuple[Timeframe, ...] = ZONE_TFS) -> dict[Timeframe, SessionSeries]:
    """5M / 15M / 30M / 1H session series under the zone-0.1 calendar (A-8); 30M via observer_mtf.series_m30 (Z-8)."""
    from bots.tradegenome_sentinel import observer_mtf
    with definition.active(CALENDAR):
        out = {tf: build(tf, m1, None if tf is Timeframe.M1 else {tf: aggregate(m1, tf)}, end, start=start)
               for tf in tfs if tf is not Timeframe.M30}
        if Timeframe.M30 in tfs:
            out[Timeframe.M30] = observer_mtf.series_m30(m1, end, start)
    return out


def detect_all(series: Mapping[Timeframe, SessionSeries]) -> dict[str, Detection]:
    return {tf.label: detect(series[tf]) for tf in ZONE_TFS}


# ---- lifecycle (§6, §8.2–8.3 over final data) ------------------------------------------------------------------------

Z_TOUCH, Z_PARTIAL, Z_FULL = "z_touch", "z_mit_partial", "z_mit_full"
Z_INVALID, Z_EXPIRED, Z_GAP = "z_invalid", "z_expired", "z_gap"
EVENT_ORDER = (Z_TOUCH, Z_PARTIAL, Z_FULL, Z_INVALID, Z_EXPIRED, Z_GAP)  # §6.4 rule 2: same-instant order
TERMINAL = frozenset({Z_INVALID, Z_EXPIRED, Z_GAP})
PENDING, ACTIVE, TOUCHED = "pending", "ACTIVE", "TOUCHED"
PARTIALLY_MITIGATED, FULLY_MITIGATED = "PARTIALLY_MITIGATED", "FULLY_MITIGATED"
INVALIDATED, EXPIRED, UNKNOWN = "INVALIDATED", "EXPIRED", "UNKNOWN"
STATE_OF = {Z_INVALID: INVALIDATED, Z_EXPIRED: EXPIRED, Z_GAP: UNKNOWN, Z_FULL: FULLY_MITIGATED,
            Z_PARTIAL: PARTIALLY_MITIGATED, Z_TOUCH: TOUCHED}
TF_OF = {tf.label: tf for tf in ZONE_TFS}
_ANY_TF = {tf.label: tf for tf in Timeframe}  # expiry of a zone of a reusing layer (facts/entry_zones.py)
MINUTE = timedelta(minutes=1)


@dataclass(frozen=True)
class ZoneEvent:
    kind: str
    at: datetime  # close of the observation bar; z_gap: the deadline D(m*)
    attributes: tuple[tuple[str, str], ...] = ()


@dataclass(frozen=True)
class Lifecycle:
    events: tuple[ZoneEvent, ...]
    observation_pending: bool  # evaluation stopped at a minute still inside its recovery window (§8.3.1)


@lru_cache(maxsize=None)
def _expiry(tf: Timeframe, anchor_open: datetime, calendar_key: str = "cme") -> datetime:
    """`calendar_key`: the active market calendar (doc 103) is part of the cache key — the answer depends on it."""
    with definition.active(CALENDAR):
        o, n = anchor_open, 0
        while True:
            if bar_closed(o, tf) is None:  # a session entry, valid or not: the calendar ignores the data
                n += 1
                if n == EXPIRY_BARS:
                    return o + tf.delta
            o += tf.delta


def expiry_at(z: Zone) -> datetime:
    """Z-4: E = the close of the 120th session entry of the zone's own timeframe, the anchor being entry 1."""
    return _expiry(_ANY_TF[z.tf], z.formed_at, calendars.current().key)


def deadline(minute_open: datetime) -> datetime:
    """Z-13: D(m) = the close of the 60th open-market minute counted from m (closed minutes never count; A-9)."""
    return _deadline(minute_open, calendars.current().key)


@lru_cache(maxsize=None)
def _deadline(minute_open: datetime, calendar_key: str) -> datetime:
    """deadline() per market calendar (doc 103: the answer depends on the active calendar, so it is in the key)."""
    with definition.active(CALENDAR):
        t, n = minute_open, 0
        while True:
            if closed(t) is None:
                n += 1
                if n == DEADLINE_OPEN_MINUTES:
                    return t + MINUTE
            t += MINUTE


def _check_horizon(m1: SessionSeries, T: datetime) -> None:
    """`m1` must hold every open-market minute closing at or before T (built with end >= T)."""
    if not m1.entries:
        return
    with definition.active(CALENDAR):
        t = m1.entries[-1].closes_at
        while closed(t) is not None:
            t += MINUTE
    if t + MINUTE <= T:
        raise ValueError(f"m1 ends at {m1.entries[-1].closes_at}; it does not cover T = {T}")


def lifecycle(z: Zone, own: SessionSeries, m1: SessionSeries, T: datetime) -> Lifecycle:
    """Events of `z` knowable at processing instant T over final data (available_at = each minute's close).

    One time-ordered pass over the 1M minutes opening at or after `confirmed_at` and closing by T. Per minute:
    touch, partial, full (1M, from the touch bar on), then z_invalid if an own-timeframe bar closes here beyond the
    far edge (Z-7), then z_expired if this is E. A missing minute m*: before D(m*) evaluation pauses (no event at or
    after m*.open); at or after D(m*) the zone ends UNKNOWN with z_gap at D(m*)."""
    if own.tf.label != z.tf or m1.tf is not Timeframe.M1:
        raise ValueError(f"zone {z.tf}: own series {own.tf.label}, observation series {m1.tf.label}")
    _check_horizon(m1, T)
    bull = z.side == zones.BULL
    mid, E = z.price, expiry_at(z)
    delta = own.tf.delta
    out: list[ZoneEvent] = []
    seen: set[str] = set()

    def emit(kind: str, at: datetime, **attributes) -> None:
        seen.add(kind)
        out.append(ZoneEvent(kind, at, _attrs(attributes)))

    closes = m1._closes  # Entry.closes_at precomputed by SessionSeries; recomputing it per minute was the 5M hot path
    entries = m1.entries
    for j in range(m1.first_index_from(z.confirmed_at), bisect.bisect_right(closes, T)):
        e, x = entries[j], closes[j]
        if not e.valid:
            d = deadline(e.opened_at)
            if T < d:
                return Lifecycle(tuple(out), True)
            emit(Z_GAP, d, minute=e.opened_at.isoformat())
            return Lifecycle(tuple(out), False)
        b = e.bar
        if Z_TOUCH not in seen and b.low <= z.top and b.high >= z.bottom:
            emit(Z_TOUCH, x)
        if Z_TOUCH in seen:
            if Z_PARTIAL not in seen and (b.low <= mid if bull else b.high >= mid):
                emit(Z_PARTIAL, x)
            if Z_FULL not in seen and (b.low <= z.bottom if bull else b.high >= z.top):
                emit(Z_FULL, x)
        i = own.index_of(x - delta)  # the own-timeframe bar closing at x, if one does
        o = own.entries[i] if i is not None and x - delta >= z.confirmed_at else None
        if o is not None:
            if not o.valid:
                raise ValueError(f"{z.tf} bar {o.opened_at} is invalid although its minutes are present")
            if o.bar.close < z.bottom if bull else o.bar.close > z.top:
                emit(Z_INVALID, x)
                return Lifecycle(tuple(out), False)
        if x == E:  # z_invalid at the same instant has already ended the zone (§6.4 rule 3)
            emit(Z_EXPIRED, x, touched=Z_TOUCH in seen)
            return Lifecycle(tuple(out), False)
    return Lifecycle(tuple(out), False)


def lifecycles(det: Detection, own: SessionSeries, m1: SessionSeries, T: datetime) -> dict[str, Lifecycle]:
    """Lifecycles at T of the zones of one detection confirmed by T."""
    return {z.key: lifecycle(z, own, m1, T) for z in det.zones if z.confirmed_at <= T}


def state_at(z: Zone, events: tuple[ZoneEvent, ...], t: datetime) -> str:
    """§6.3: a pure projection of the events with at <= t."""
    if t < z.confirmed_at:
        return PENDING
    kinds = {e.kind for e in events if e.at <= t}
    for kind in (Z_INVALID, Z_EXPIRED, Z_GAP, Z_FULL, Z_PARTIAL, Z_TOUCH):
        if kind in kinds:
            return STATE_OF[kind]
    return ACTIVE


@dataclass(frozen=True)
class Overlap:
    bottom: Decimal
    top: Decimal
    share_a: Decimal  # the intersection's share of zone a's height
    share_b: Decimal


def overlaps(a: Zone, a_events: tuple[ZoneEvent, ...], b: Zone, b_events: tuple[ZoneEvent, ...], t: datetime
             ) -> Overlap | None:
    """§9: computed as of t, never stored. Both zones visible and non-terminal at t, and their price intervals
    intersecting with a positive height."""
    for z, ev in ((a, a_events), (b, b_events)):
        if state_at(z, ev, t) in (PENDING, INVALIDATED, EXPIRED, UNKNOWN):
            return None
    lo, hi = max(a.bottom, b.bottom), min(a.top, b.top)
    if not lo < hi:
        return None
    return Overlap(lo, hi, (hi - lo) / (a.top - a.bottom), (hi - lo) / (b.top - b.bottom))


# ---- consumer view over a point-in-time context (Slice 4) -------------------------------------------------------------

@dataclass(frozen=True)
class ZoneState:
    zone: Zone
    events: tuple[ZoneEvent, ...]  # at <= t
    state: str
    observation_pending: bool
    layer: str = VERSION  # a surface showing zones names its layer; never mixed with lq-0.5 fvgs / order_blocks


def zones_at(ctx, tf: str) -> tuple[ZoneState, ...]:
    """zone-0.1 zones of `tf` confirmed by `ctx.t`, with their lifecycle at `ctx.t` over final data (Slices 1–2).

    Reads only the context's point-in-time API (`ctx.t`, `ctx.entries`: entries closed by t), so nothing closing after
    t can be seen, and the frozen context core (`context/`, P3 freeze) is not changed. The context's series must be
    built on the lq-0.5 calendar (A-8) and include `tf` and `1M` (30M is not in the instrument calendar's default
    set). No overlap, no formation withholding (R5-X1, open), never persisted."""
    own = SessionSeries(TF_OF[tf], list(ctx.entries(tf)))
    m1 = SessionSeries(Timeframe.M1, list(ctx.entries("1M")))
    out = []
    for z in detect(own).zones:
        lc = lifecycle(z, own, m1, ctx.t)
        out.append(ZoneState(z, lc.events, state_at(z, lc.events, ctx.t), lc.observation_pending))
    return tuple(out)
