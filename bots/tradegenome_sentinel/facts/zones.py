"""Zone facts, lq-0.5 (01_DEFINITIONS_LQ_0_5.md; lq-0.1 §1.6–1.8 with the lq-0.2 §1.6–1.8 session rules).

  fvg   three consecutive session entries i−1, i, i+1 of one contiguous run. Bullish: high[i−1] < low[i+1], zone
        (top = low[i+1], bottom = high[i−1]); bearish mirrored. Created only when qualified: size ≥ 0.15 × ATR and
        the middle bar is a displacement bar (range ≥ 1.0 × ATR, body ≥ 0.5 × range, body in the gap direction),
        ATR = Wilder ATR known when entry i−1 opens. formed_at = open of i, confirmed_at = close of i+1.
  ob    on every structure break of the timeframe: leg = [broken swing's pivot entry, break entry b]; origin O = the
        entry with the most extreme opposite price in the leg (rightmost on ties); the OB candle = the last opposite
        candle (bullish OB: close < open) in [O − 3, O] of the same run; the leg [O, b] must contain a qualified
        same-direction FVG. Zone = the candle's full range. confirmed_at = close of b. One OB per candle and side.

Both are POIs (1H / 4H, displacement-qualified). price = zone midpoint (consequent encroachment); top / bottom are
attributes. Confluence and ranking are as-of values of the candidate layer (lq-0.1 §3) and are not stored here.

Lifecycle events, each stamped when it became knowable, observed until the zone ends:
  touch      first open-market 1M bar after confirmation whose range enters the zone
  ce / fill  (fvg) first 1M bar from the touch reaching the midpoint / trading ≥ 1 tick through the far side
  invalid    first session close of the zone's own timeframe beyond the far side (permanent)
  mitigated  480 open-market minutes after the first touch without invalidation: the POI's usable window is over
  expired    120 session bars of its own timeframe without a touch
  gap        an invalid entry before the next event (outcome unknown; the zone is dropped)
"""
from __future__ import annotations

from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.facts.liquidity import expiry_at
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.state import lifecycle as lc
from bots.tradegenome_sentinel.state.indicators import atr_as_of, segments
from bots.tradegenome_sentinel.state.structure import DOWN, UP, structure

ZONE_TFS = (Timeframe.H1, Timeframe.H4)
BULL, BEAR = "bull", "bear"
FVG_MIN_ATR, DISPLACEMENT_ATR, BODY_SHARE = Decimal("0.15"), Decimal("1.0"), Decimal("0.5")
OB_SEARCH_BARS = 3
USABLE_MINUTES = 480
MINUTE = timedelta(minutes=1)


def _fvgs(s: SessionSeries) -> list[tuple[Fact, int]]:
    """Qualified FVGs with the series index of their middle entry."""
    atr = atr_as_of(s)
    index = {e.opened_at: n for n, e in enumerate(s.entries)}
    out = []
    for run in segments(s):
        for i in range(1, len(run) - 1):
            a, m, c = run[i - 1], run[i], run[i + 1]
            x = atr.get(a.opened_at)
            if x is None:
                continue
            bm = m.bar
            rng, body = bm.high - bm.low, abs(bm.close - bm.open)
            for side, top, bottom, up in ((BULL, c.bar.low, a.bar.high, True), (BEAR, a.bar.low, c.bar.high, False)):
                if not top > bottom or top - bottom < FVG_MIN_ATR * x:
                    continue
                if rng < DISPLACEMENT_ATR * x or body < BODY_SHARE * rng or (bm.close > bm.open) != up or body == 0:
                    continue
                f = Fact("fvg", s.tf.label, side, (top + bottom) / 2, m.opened_at, c.closes_at,
                         attributes={"top": str(top), "bottom": str(bottom), "size": str(top - bottom), "atr": str(x),
                                     "middle_range": str(rng), "poi": True,
                                     "spans_closure": a.closes_at != m.opened_at or m.closes_at != c.opened_at})
                out.append((f, index[m.opened_at]))
    return out


def _order_blocks(s: SessionSeries, fvgs: list[tuple[Fact, int]]) -> list[Fact]:
    index = {e.opened_at: n for n, e in enumerate(s.entries)}
    run_of = {e.opened_at: n for n, run in enumerate(segments(s)) for e in run}
    out, seen = [], set()
    for ev in structure(s).events:
        if ev.kind not in (UP, DOWN) or ev.ref is None:
            continue
        bull = ev.kind == UP
        b, h = index[ev.at - s.tf.delta], index[ev.ref]
        leg = range(h, b + 1)
        key = (lambda n: (s.entries[n].bar.low, -n)) if bull else (lambda n: (-s.entries[n].bar.high, -n))
        o = min(leg, key=key)
        run = run_of[s.entries[o].opened_at]
        origin = None
        for j in range(o, max(-1, o - OB_SEARCH_BARS - 1), -1):
            e = s.entries[j]
            if not e.valid or run_of.get(e.opened_at) != run:
                break
            if (e.bar.close < e.bar.open) if bull else (e.bar.close > e.bar.open):
                origin = e
                break
        if origin is None:
            continue
        side = BULL if bull else BEAR
        disp = next((f for f, i in fvgs if f.side == side and i - 1 >= o and i + 1 <= b), None)
        if disp is None or (side, origin.opened_at) in seen:
            continue
        seen.add((side, origin.opened_at))
        top, bottom = origin.bar.high, origin.bar.low
        out.append(Fact("ob", s.tf.label, side, (top + bottom) / 2, origin.opened_at, ev.at, (disp.id,),
                        {"top": str(top), "bottom": str(bottom), "break_at": ev.at.isoformat(),
                         "broken_swing": ev.ref.isoformat(), "leg_origin": s.entries[o].opened_at.isoformat(),
                         "poi": True}))
    return out


def zone_lifecycle(f: Fact, own: SessionSeries, m1: SessionSeries) -> None:
    top, bottom = Decimal(f.attributes["top"]), Decimal(f.attributes["bottom"])
    bull, mid = f.side == BULL, f.price
    data_end = m1.entries[-1].closes_at if m1.entries else None
    expires = expiry_at(own, f.confirmed_at)
    inv = lc.invalidated(own, top, bottom, bull, f.confirmed_at)
    inv_at = inv.at if inv is not None and inv.kind == lc.INVALIDATED else None
    own_gap = inv.at if inv is not None and inv.kind == lc.GAP else None
    stop = min((t for t in (expires, inv_at, own_gap) if t is not None), default=None)
    touch = lc.touched(m1, top, bottom, f.confirmed_at, until=stop)
    if touch is None:
        if inv_at is not None and inv_at == stop:
            f.events.append(Event("invalid", inv_at))
        elif own_gap is not None and own_gap == stop:
            f.events.append(Event("gap", own_gap))
        elif expires is not None and data_end is not None and expires <= data_end:
            f.events.append(Event("expired", expires))
        return
    if touch.kind == lc.GAP:
        f.events.append(Event("gap", touch.at))
        return
    f.events.append(Event("touch", touch.at))
    k = m1.first_index_from(touch.at - MINUTE)
    window = m1.entries[k + USABLE_MINUTES].closes_at if k + USABLE_MINUTES < len(m1.entries) else None
    ends = [t for t in (window, inv_at, own_gap) if t is not None]
    end = min(ends) if ends else None
    found = set()
    for e in m1.entries[k:]:
        if end is not None and e.closes_at > end:
            break
        if not e.valid:
            f.events.append(Event("gap", e.closes_at))
            return
        if f.kind != "fvg":
            continue
        b = e.bar
        if "ce" not in found and (b.low <= mid if bull else b.high >= mid):
            found.add("ce")
            f.events.append(Event("ce", e.closes_at))
        if "fill" not in found and (b.low <= bottom - lc.TICK if bull else b.high >= top + lc.TICK):
            found.add("fill")
            f.events.append(Event("fill", e.closes_at))
    if inv_at is not None and inv_at == end:
        f.events.append(Event("invalid", inv_at))
    elif own_gap is not None and own_gap == end:
        f.events.append(Event("gap", own_gap))
    elif window is not None and window == end:
        f.events.append(Event("mitigated", window))


def zone_facts(series: dict[Timeframe, SessionSeries]) -> list[Fact]:
    m1 = series[Timeframe.M1]
    facts: list[Fact] = []
    for tf in ZONE_TFS:
        s = series[tf]
        fvgs = _fvgs(s)
        for f in [f for f, _ in fvgs] + _order_blocks(s, fvgs):
            zone_lifecycle(f, s, m1)
            f.events.sort(key=lambda e: e.at)
            facts.append(f)
    return sorted(facts, key=lambda f: (f.confirmed_at, f.kind, f.tf, f.formed_at))
