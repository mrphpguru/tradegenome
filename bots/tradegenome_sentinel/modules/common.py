"""Strategy-free helpers shared by the strategy modules. Nothing here is a strategy rule of its own.

- The take group (13_MODULE_SWEEP_RECLAIM_SR_0_1.md §11, O-2b): `bo-0.1` §5.1 #6 and §11 require "the same function"
  as `sr-0.1`, so it lives here once.
- Session-entry arithmetic over the context's completed entries (counting, open-market minutes, session starts).
- The lq-0.2 §3.3 evaluability requirements, evaluated from the context only (the frozen engine has no channel for
  them; 12_… §17).
- Target selection (lq-0.1 P23) and the record-only counter-evidence observations both modules share.

Pure functions of a `MarketContext` and fact views. Imports only `engine.contracts`; prices are compared, never
written as literals.
"""
from __future__ import annotations

from bisect import bisect_left, bisect_right
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.engine.contracts import LONG, Evidence

MINUTE = timedelta(minutes=1)
HOURS4 = timedelta(hours=4)
LIQUIDITY = frozenset({"liq.level", "liq.pool", "liq.pdh", "liq.pdl"})
ZONES = frozenset({"fvg", "ob"})
HTF = ("1H", "4H")
BUY, SELL, BULL, BEAR = "buy_side", "sell_side", "bull", "bear"
TERMINAL_ZONE_STATES = ("invalidated", "mitigated", "expired", "unknown")

# lq-0.1 §2.1 setup class from the 4H state
CLASS = {("BULLISH", "long"): "WITH_TREND", ("BULLISH", "short"): "COUNTERTREND",
         ("BEARISH", "long"): "COUNTERTREND", ("BEARISH", "short"): "WITH_TREND",
         ("TRANSITION_UP", "long"): "TRANSITION", ("TRANSITION_UP", "short"): "COUNTERTREND",
         ("TRANSITION_DOWN", "long"): "COUNTERTREND", ("TRANSITION_DOWN", "short"): "TRANSITION"}
OPPOSED = {"long": ("BEARISH", "TRANSITION_DOWN"), "short": ("BULLISH", "TRANSITION_UP")}
REGIME_OPPOSED = {"long": "trending_down", "short": "trending_up"}


# ---- session entries --------------------------------------------------------------------------------------------

def first_from(entries, t: datetime) -> int:
    """Index of the first entry opening at or after t."""
    return bisect_left(entries, t, key=lambda e: e.opened_at)


def closed_by(entries, t: datetime) -> int:
    """Number of entries closed by t."""
    return bisect_right(entries, t, key=lambda e: e.closes_at)


def count_between(entries, since: datetime, by: datetime) -> int:
    """Entries opened at/after `since` and closed by `by` (lq-0.2 §3.3 counting)."""
    return max(0, closed_by(entries, by) - first_from(entries, since))


def window(entries, since: datetime, n: int) -> list:
    """The first n entries opening at/after `since` that have closed (fewer while the window is still running)."""
    i = first_from(entries, since)
    return list(entries[i:i + n])


def containing(entries, t: datetime):
    """The entry whose bucket contains instant t (opened_at <= t < closes_at), or None."""
    i = bisect_right(entries, t, key=lambda e: e.opened_at) - 1
    return entries[i] if i >= 0 and entries[i].opened_at <= t < entries[i].closes_at else None


def closing_at(entries, t: datetime):
    """The completed entry that closes exactly at t, or None."""
    return entries[-1] if len(entries) and entries[-1].closes_at == t else None


def open_minutes(ctx, a: datetime, b: datetime) -> int:
    """Open-market minutes in [a, b): every open-market minute is a 1M session entry (lq-0.2 §0.3)."""
    return count_between(ctx.entries("1M"), a, b)


def session_starts(ctx, k: int = 2) -> list[tuple[datetime, bool]]:
    """The last k session starts at or before t, newest first, as (instant, is_series_start). A session starts after
    every closed window; closed windows start and end on whole hours, so 1H entries and the 1M entries after the
    last completed hour show every start."""
    m1, h1 = ctx.entries("1M"), ctx.entries("1H")
    out: list[tuple[datetime, bool]] = []
    if len(m1) and m1[-1].closes_at < ctx.t:  # t is a reopen instant: the minute ending at t was closed
        out.append((ctx.t, False))
        if len(out) == k:
            return out
    last_h = h1[-1].closes_at if len(h1) else None
    i = len(m1) - 1
    while i >= 0 and (last_h is None or m1[i].opened_at >= last_h):
        if i == 0 or m1[i].opened_at != m1[i - 1].closes_at:
            out.append((m1[i].opened_at, i == 0))
            if len(out) == k or i == 0:
                return out
        i -= 1
    for j in range(len(h1) - 1, -1, -1):
        if j == 0 or h1[j].opened_at != h1[j - 1].closes_at:
            out.append((h1[j].opened_at, j == 0))
            if len(out) == k:
                break
    return out


def bar_flat(ctx, entry) -> bool:
    """lq-0.1 §1.11: a 15M bar made entirely of flat 1M bars (high == low)."""
    if not entry.valid:
        return False
    m1 = ctx.entries("1M")
    minutes = m1[first_from(m1, entry.opened_at):closed_by(m1, entry.closes_at)]
    return bool(minutes) and all(e.valid and e.bar.high == e.bar.low for e in minutes)


# ---- lq-0.2 §3.3 evaluability -----------------------------------------------------------------------------------

def last_reset(ctx, span_from: datetime) -> datetime | None:
    """The latest lq-0.2 §3.2 data-gap reset (close of an invalid open-market 1M entry) at or after `span_from`, or
    None. A 1H bucket is never mixed, so it is invalid exactly when it holds an invalid 1M entry; only those hours
    and the minutes after the last completed hour are read."""
    m1, h1 = ctx.entries("1M"), ctx.entries("1H")
    start = closed_by(m1, h1[-1].closes_at) if len(h1) else 0
    for e in reversed(m1[start:]):
        if not e.valid:
            return e.closes_at
    for j in range(len(h1) - 1, -1, -1):
        h = h1[j]
        if h.closes_at <= span_from:
            break
        if not h.valid:
            inner = m1[first_from(m1, h.opened_at):closed_by(m1, h.closes_at)]
            bad = [e.closes_at for e in inner if not e.valid]
            if bad:
                return bad[-1]
    return None


def evaluability(ctx, ltf: dict[str, tuple[int, str]], htf_bars: int, need_h4_state: bool,
                 flat_extra=()) -> tuple[tuple[str, ...], datetime | None]:
    """The unmet lq-0.2 §3.3 requirements at t, in the gate's order, and the data-gap reset R (None when R is the
    history start). `ltf`: timeframe → (entries closed by L, code). `flat_extra`: further 15M entries the decision
    rests on (O-14). AFTER_DATA_GAP_RESET is a tag: it is added only to other codes."""
    t = ctx.t
    m1 = ctx.entries("1M")
    if not len(m1):
        return ("PREVIOUS_DAY_INCOMPLETE",), None
    history_start = m1[0].opened_at
    h4 = ctx.entries("4H")
    span_from = h4[len(h4) - htf_bars].opened_at if len(h4) >= htf_bars else history_start
    gap = last_reset(ctx, span_from)
    r = max(history_start, gap) if gap is not None else history_start
    starts = session_starts(ctx, 2)
    session_start = starts[0][0]
    lo = max(t - HOURS4, session_start, r)
    codes = [code for tf, (lead, code) in ltf.items() if count_between(ctx.entries(tf), r, lo) < lead]
    codes += [f"HTF_FACTS_INCOMPLETE_{tf}" for tf in HTF if count_between(ctx.entries(tf), r, t) < htf_bars]
    if len(starts) < 2 or starts[1][1] or starts[1][0] < r:
        codes.append("PREVIOUS_DAY_INCOMPLETE")
    if need_h4_state and ctx.structure_state("4H") is None:
        codes.append("HTF_STATE_UNKNOWN_4H")
    m15 = ctx.entries("15M")
    if (len(m15) and bar_flat(ctx, m15[-1])) or any(bar_flat(ctx, e) for e in flat_extra):
        codes.append("FLAT_DATA")
    reset = gap if gap is not None and gap > history_start else None
    if codes and reset is not None:
        codes.append("AFTER_DATA_GAP_RESET")
    return tuple(codes), reset


# ---- facts ------------------------------------------------------------------------------------------------------

def event(view, kind: str):
    return next((e for e in view.events if e.kind == kind), None)


def is_anchor_kind(f) -> bool:
    """lq-0.1 P3 / SR-1 / BO-1: 1H/4H levels and pools, PDH and PDL."""
    return f.kind in ("liq.pdh", "liq.pdl") or (f.kind in ("liq.level", "liq.pool") and f.tf in HTF)


def active_before_take(f, taken) -> bool:
    """sr-0.1 §5.1 S1 #3 (§17.3): `state_at(take minute open) == active`. For a liquidity fact every lifecycle event
    changes its state, so that is: confirmed by then, and no event at or before then."""
    take_open = taken.at - MINUTE
    return f.confirmed_at <= take_open and all(e.at > take_open for e in f.events)


def primary_order(f) -> tuple:
    """O-2b: pool > level > PDH/PDL, then 4H > 1H, then the lowest fact id."""
    return {"liq.pool": 0, "liq.level": 1}.get(f.kind, 2), {"4H": 0, "1H": 1}.get(f.tf, 2), f.id


def take_groups(ctx) -> dict[tuple[str, str], list]:
    """Take groups visible at t (O-2b): eligible anchors (S1 #1–#3) on the same side taken in the same 1M minute.
    Each list is ordered with the primary anchor first; the key is (side, take minute)."""
    groups: dict[tuple[str, str], list] = {}
    for f in ctx.facts(LIQUIDITY):
        taken = event(f, "taken")
        if taken is None or not is_anchor_kind(f) or not active_before_take(f, taken):
            continue
        groups.setdefault((f.side, taken.attributes["minute_utc"]), []).append(f)
    return {k: sorted(v, key=primary_order) for k, v in sorted(groups.items())}


def group_of(ctx, anchor_id: str) -> list:
    for members in take_groups(ctx).values():
        if members[0].id == anchor_id:
            return members
    return []


def nearest_target(ctx, direction: str, ref: Decimal):
    """lq-0.1 P23 / §1.10: the nearest active trade-side 1H/4H level or pool, or PDH (long) / PDL (short), beyond the
    reference; never skipped for room. Ties by fact id."""
    side = BUY if direction == LONG else SELL
    beyond = [f for f in ctx.facts(LIQUIDITY) if f.side == side and f.state == "active" and is_anchor_kind(f)
              and (f.price > ref if direction == LONG else f.price < ref)]
    return min(beyond, key=lambda f: (abs(f.price - ref), f.id), default=None)


def zone_edges(view) -> tuple[Decimal, Decimal]:
    return Decimal(view.attributes["top"]), Decimal(view.attributes["bottom"])


def fvg_span(ctx, view) -> tuple[datetime, datetime] | None:
    """(open of bar i−1, close of bar i+1) of an FVG: its three consecutive entries."""
    entries = ctx.entries(view.tf)
    i = first_from(entries, view.formed_at)
    if i == 0 or i >= len(entries) or entries[i].opened_at != view.formed_at:
        return None
    return entries[i - 1].opened_at, view.confirmed_at


# ---- counter-evidence shared by both modules (record-only) ------------------------------------------------------

def setup_class(ctx, direction: str) -> str | None:
    state = ctx.structure_state("4H")
    return None if state is None else CLASS.get((state, direction), "UNKNOWN")


def ev_htf_class(ctx, direction: str, p: str, blocking: bool = False) -> Evidence:
    cls = setup_class(ctx, direction)
    inputs = {"class": cls or "unknown", "h4_state": ctx.structure_state("4H") or "unknown"}
    if cls == "COUNTERTREND":
        return Evidence("against.htf_class", "against", "derived", ctx.t, inputs=inputs,
                        provider="context:structure(4H)", blocking=blocking)
    return Evidence("against.htf_class", "neutral", "absence", ctx.t, inputs=inputs, provider=p)


def ev_h1_state(ctx, direction: str, p: str) -> Evidence:
    state = ctx.structure_state("1H")
    inputs = {"h1_state": state or "unknown"}
    if state in OPPOSED[direction]:
        return Evidence("against.h1_state", "against", "derived", ctx.t, inputs=inputs, provider="context:structure(1H)")
    return Evidence("against.h1_state", "neutral", "absence", ctx.t, inputs=inputs, provider=p)


def regime_labels(ctx) -> dict[str, str]:
    out = {}
    for tf in ("15M", "1H"):
        rows = ctx.regime(tf)
        out[tf] = rows[-1].label if rows else "unknown"
    return out


def ev_regime(ctx, direction: str, p: str, ranging_against: bool) -> Evidence:
    labels = regime_labels(ctx)
    bad = {REGIME_OPPOSED[direction]} | ({"ranging"} if ranging_against else set())
    inputs = {f"regime_{tf}": v for tf, v in labels.items()}
    if any(v in bad for v in labels.values()):
        return Evidence("against.regime", "against", "derived", ctx.t, inputs=inputs, provider="context:regime")
    return Evidence("against.regime", "neutral", "absence", ctx.t, inputs=inputs, provider=p)


def dealing_range(ctx) -> tuple | None:
    """sr-0.1 / bo-0.1 only, kept unchanged so their records stay reproducible: the latest confirmed 4H swing high and
    low (4H `liq.level` facts, any state). It does not apply consumption, so it can report a range whose reference
    was already broken (12_… §19); sr-0.2 / bo-0.2 use `reference_range`."""
    hi = lo = None
    for f in ctx.facts({"liq.level"}):
        if f.tf != "4H":
            continue
        if f.side == BUY and (hi is None or (f.confirmed_at, f.id) >= (hi.confirmed_at, hi.id)):
            hi = f
        if f.side == SELL and (lo is None or (f.confirmed_at, f.id) >= (lo.confirmed_at, lo.id)):
            lo = f
    if hi is None or lo is None or hi.price <= lo.price:
        return None
    return hi, lo


def structure_references(ctx, tf: str = "4H") -> tuple:
    """The current structure references of `tf` at t (lq-0.1 §1.3, lq-0.2 §1.3), as (high, low) `liq.level` views or
    None, read from the exposed structure events and swing facts (every confirmed 1H/4H swing is a `liq.level`):
    - a reference is the most recent swing confirmed inside the current run (pivot at or after the last reset);
    - an `up` break consumes the high, a `down` break the low, an `ambiguous` close or a `reset` both; only a swing
      confirmed at or after that close can replace it (a swing confirmed at the breaking close does: the walk breaks
      first, then applies the swings confirmed at that close), and a consumed swing never returns;
    - events and facts are those visible at t, so a forming bar never consumes and a swing counts from its
      `confirmed_at`.
    Parity with state/structure.py is tested at every 4H close of the gated data (12_… §19)."""
    events = ctx.structure_events(tf)
    reset = cleared_high = cleared_low = None
    for e in events:
        if e.kind in ("up", "ambiguous", "reset"):
            cleared_high = e.at
        if e.kind in ("down", "ambiguous", "reset"):
            cleared_low = e.at
        if e.kind == "reset":
            reset = e.at
    best = {BUY: None, SELL: None}
    for f in ctx.facts({"liq.level"}):
        if f.tf != tf or f.side not in best:
            continue
        cleared = cleared_high if f.side == BUY else cleared_low
        if (cleared is not None and f.confirmed_at < cleared) or (reset is not None and f.formed_at < reset):
            continue
        cur = best[f.side]
        if cur is None or (f.confirmed_at, f.formed_at, f.id) > (cur.confirmed_at, cur.formed_at, cur.id):
            best[f.side] = f
    return best[BUY], best[SELL]


def reference_range(ctx) -> tuple | None:
    """sr-0.2 / bo-0.2: the 4H dealing range `[L4, H4]` of lq-0.1 §1.3, from the current 4H references; None when
    either reference is missing (consumed and not yet replaced) or the two are inverted (no range to divide)."""
    hi, lo = structure_references(ctx, "4H")
    if hi is None or lo is None or hi.price <= lo.price:
        return None
    return hi, lo


def ev_dealing_range(ctx, direction: str, price: Decimal, p: str, ranger=dealing_range) -> Evidence:
    dr = ranger(ctx)
    if dr is None:
        return Evidence("against.dealing_range", "neutral", "absence", ctx.t, inputs={"range": "none"}, provider=p)
    hi, lo = dr
    mid = (hi.price + lo.price) / 2
    where = "premium" if price > mid else "discount" if price < mid else "equilibrium"
    inputs = {"high": str(hi.price), "low": str(lo.price), "price": str(price), "position": where}
    if (direction == LONG and where == "premium") or (direction != LONG and where == "discount"):
        return Evidence("against.dealing_range", "against", "fact", max(hi.confirmed_at, lo.confirmed_at),
                        (hi.id, lo.id), inputs=inputs, provider="facts")
    return Evidence("against.dealing_range", "neutral", "absence", ctx.t, inputs=inputs, provider=p)


def obstacles(ctx, direction: str, ref: Decimal, target: Decimal) -> list:
    """lq-0.1 §1.10: opposing, unmitigated 1H/4H POIs lying between the reference and the target."""
    want = BEAR if direction == LONG else BULL
    lo, hi = min(ref, target), max(ref, target)
    out = []
    for z in ctx.facts(ZONES):
        if z.tf not in HTF or z.side != want or z.state in TERMINAL_ZONE_STATES:
            continue
        top, bottom = zone_edges(z)
        if bottom < hi and top > lo:
            out.append(z)
    return sorted(out, key=lambda z: z.id)


def ev_obstacle(ctx, direction: str, ref: Decimal, target, p: str) -> Evidence:
    if target is None:
        return Evidence("against.obstacle_poi", "neutral", "absence", ctx.t, inputs={"target": "none"}, provider=p)
    found = obstacles(ctx, direction, ref, target.price)
    inputs = {"ref": str(ref), "target": str(target.price)}
    if found:
        return Evidence("against.obstacle_poi", "against", "fact", max(z.confirmed_at for z in found),
                        tuple(z.id for z in found), inputs=inputs, provider="facts")
    return Evidence("against.obstacle_poi", "neutral", "absence", ctx.t, inputs=inputs, provider=p)


def expires_at(t: datetime, *bounds: datetime | None) -> datetime:
    """The earliest still-future bound known at t (Levels.expires_at). Bounds projected from a count of remaining
    open-market minutes or entries assume no closure, so they are the earliest possible instant."""
    return min(b for b in bounds if b is not None and b > t)
