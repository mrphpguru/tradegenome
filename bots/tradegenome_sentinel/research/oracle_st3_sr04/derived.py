"""As-of derived context, written from lq-0.1 §0, §1.1, §1.3, §1.6, §1.7, lq-0.2 §0.4, §1.1, §1.3 and lq-0.5 §1.

Every value is computed once over the whole series by a causal walk and indexed by the entry whose close made it
knowable, so a value used at `t` depends only on entries closed by `t`. Arithmetic is exact decimal at 60 digits.
"""
from __future__ import annotations

import decimal
from dataclasses import dataclass
from decimal import Decimal

from .series import Series

CTX = decimal.Context(prec=60)
ATR_LEN = 14
EMA_LEN = 5
K = 2
ALL_STATES = frozenset({"UNKNOWN", "BULLISH", "BEARISH", "TRANSITION_UP", "TRANSITION_DOWN"})
UP = {"UNKNOWN": "BULLISH", "BULLISH": "BULLISH", "BEARISH": "TRANSITION_UP", "TRANSITION_UP": "BULLISH",
      "TRANSITION_DOWN": "BULLISH"}
DOWN = {"UNKNOWN": "BEARISH", "BULLISH": "TRANSITION_DOWN", "BEARISH": "BEARISH", "TRANSITION_UP": "BEARISH",
        "TRANSITION_DOWN": "BEARISH"}


def atr(s: Series) -> list:
    """ATR after entry i (known at its close), Wilder 14 within one contiguous valid run: the first value at the
    run's 15th entry is the mean of 14 true ranges, then (13 · previous + TR) / 14. None before that."""
    out, cur, trs = [None] * len(s.opens), None, []
    for i in range(len(s.opens)):
        if not s.valid[i]:
            cur, trs = None, []
            continue
        if i == 0 or not s.same_run(i - 1, i):
            cur, trs = None, []
            continue
        pc = s.c[i - 1]
        tr = max(s.h[i] - s.l[i], abs(s.h[i] - pc), abs(s.l[i] - pc))
        if cur is None:
            trs.append(tr)
            if len(trs) == ATR_LEN:
                cur = CTX.divide(sum(trs), ATR_LEN)
        else:
            cur = CTX.divide(CTX.add(CTX.multiply(cur, ATR_LEN - 1), tr), ATR_LEN)
        out[i] = cur
    return out


def atr_known_at(s: Series, atrs: list, t: int):
    """ATR through the last completed entry with closes_at <= t (13_… O-11)."""
    i = s.upto(t) - 1
    return atrs[i] if i >= 0 else None


def ema5(s: Series) -> tuple[list, list]:
    """Standard EMA(5), alpha = 2/6, seeded with the SMA of the run's first 5 closes; returns (value after entry i,
    1-based position of i in its run)."""
    out, pos = [None] * len(s.opens), [0] * len(s.opens)
    cur, closes, k = None, [], 0
    alpha = CTX.divide(2, EMA_LEN + 1)
    for i in range(len(s.opens)):
        if not s.valid[i] or (i > 0 and not s.same_run(i - 1, i)):
            cur, closes, k = None, [], 0
            if not s.valid[i]:
                continue
        k += 1
        pos[i] = k
        if cur is None:
            closes.append(s.c[i])
            if len(closes) == EMA_LEN:
                cur = CTX.divide(sum(closes), EMA_LEN)
        else:
            cur = CTX.add(cur, CTX.multiply(alpha, s.c[i] - cur))
        out[i] = cur
    return out, pos


@dataclass(frozen=True)
class Swing:
    side: str        # "high" | "low"
    pivot: int       # entry index
    price: Decimal
    confirmed: int   # entry index whose close confirms it (pivot + K)


def swings(s: Series) -> list[Swing]:
    """k = 2: high[i] >= the 2 entries before and > the 2 after (mirror for lows), 5 consecutive valid entries of one
    run (lq-0.1 §1.1, P2; lq-0.2 §1.1)."""
    out = []
    for i in range(K, len(s.opens) - K):
        if not s.same_run(i - K, i + K):
            continue
        hs, ls = s.h, s.l
        if all(hs[i] >= hs[j] for j in range(i - K, i)) and all(hs[i] > hs[j] for j in range(i + 1, i + K + 1)):
            out.append(Swing("high", i, hs[i], i + K))
        if all(ls[i] <= ls[j] for j in range(i - K, i)) and all(ls[i] < ls[j] for j in range(i + 1, i + K + 1)):
            out.append(Swing("low", i, ls[i], i + K))
    return out


@dataclass(frozen=True)
class Event:
    kind: str     # "up" | "down" | "ambiguous"
    bar: int      # entry index of the breaking close
    at: int       # its close
    ref: Swing | None


@dataclass
class Structure:
    events: list[Event]
    state_after: list[frozenset]   # state set after entry i
    refs_after: list[tuple]        # (high ref, low ref) after entry i


def structure(s: Series, sw: list[Swing]) -> Structure:
    """lq-0.1 §1.3 with lq-0.2 §1.3: a set of states, references confirmed in the run before the testing close, a
    reference consumed when broken, swings confirmed at a breaking close applied after the break (12_… §19)."""
    by_conf: dict[int, list[Swing]] = {}
    for x in sw:
        by_conf.setdefault(x.confirmed, []).append(x)
    st, hi, lo = ALL_STATES, None, None
    events, states, refs = [], [None] * len(s.opens), [None] * len(s.opens)
    for j in range(len(s.opens)):
        if not s.valid[j]:
            st, hi, lo = ALL_STATES, None, None
        else:
            if j > 0 and not s.same_run(j - 1, j):
                st, hi, lo = ALL_STATES, None, None
            c = s.c[j]
            up = hi is not None and c > hi.price
            down = lo is not None and c < lo.price
            if up and down:
                events.append(Event("ambiguous", j, s.closes[j], None))
                st, hi, lo = ALL_STATES, None, None
            elif up:
                events.append(Event("up", j, s.closes[j], hi))
                st, hi = frozenset(UP[x] for x in st), None
            elif down:
                events.append(Event("down", j, s.closes[j], lo))
                st, lo = frozenset(DOWN[x] for x in st), None
            for x in by_conf.get(j, ()):
                if x.side == "high":
                    hi = x
                else:
                    lo = x
        states[j], refs[j] = st, (hi, lo)
    return Structure(events, states, refs)


def state_at(s: Series, stc: Structure, t: int) -> frozenset:
    i = s.upto(t) - 1
    return stc.state_after[i] if i >= 0 else ALL_STATES


@dataclass(frozen=True)
class Zone:
    kind: str        # "fvg" | "ob"
    side: str        # "bull" | "bear"
    top: Decimal
    bottom: Decimal
    first: int       # first bar index (FVG: i-1; OB: the candle)
    last: int        # last bar index (FVG: i+1; OB: the candle)
    confirmed_at: int


def fvgs(s: Series, atrs: list) -> list[Zone]:
    """Qualified FVGs: three consecutive valid entries of one run; size >= 0.15·ATR, middle range >= 1.0·ATR, body
    >= 0.5·range in the gap direction; ATR known when entry i-1 opens (= after i-2). lq-0.1 §1.6, lq-0.5 §1."""
    out = []
    for i in range(2, len(s.opens) - 1):
        if not s.same_run(i - 1, i + 1):
            continue
        a = atrs[i - 2] if s.same_run(i - 2, i - 1) else None
        if a is None:
            continue
        rng = s.h[i] - s.l[i]
        body = s.c[i] - s.o[i]
        if rng < a or abs(body) < CTX.multiply(Decimal("0.5"), rng):
            continue
        if s.h[i - 1] < s.l[i + 1] and body > 0:
            top, bot, side = s.l[i + 1], s.h[i - 1], "bull"
        elif s.l[i - 1] > s.h[i + 1] and body < 0:
            top, bot, side = s.l[i - 1], s.h[i + 1], "bear"
        else:
            continue
        if top - bot >= CTX.multiply(Decimal("0.15"), a):
            out.append(Zone("fvg", side, top, bot, i - 1, i + 1, s.closes[i + 1]))
    return out


def order_blocks(s: Series, stc: Structure, fv: list[Zone]) -> list[Zone]:
    """lq-0.1 §1.7 / lq-0.5 §1 on this timeframe: each up / down break; leg from the broken reference's pivot to the
    break entry; O = lowest low (bull) / highest high (bear), rightmost on ties; last opposite candle in [O-3, O] of
    the run, never a doji; the leg [O, b] holds a qualified same-direction FVG with all three bars inside; full candle
    range; confirmed at b's close; one OB per candle and side (the first break wins)."""
    out, used = [], set()
    by_side = {"bull": [z for z in fv if z.side == "bull"], "bear": [z for z in fv if z.side == "bear"]}
    for e in stc.events:
        if e.kind == "ambiguous" or e.ref is None:
            continue
        b, p = e.bar, e.ref.pivot
        bull = e.kind == "up"
        leg = range(p, b + 1)
        if bull:
            o_ = min(leg, key=lambda i: (s.l[i], -i))
        else:
            o_ = min(leg, key=lambda i: (-s.h[i], -i))
        side = "bull" if bull else "bear"
        if not any(o_ <= z.first and z.last <= b for z in by_side[side]):
            continue
        cand = None
        for i in range(o_, max(o_ - 3, 0) - 1, -1):
            if not s.same_run(i, o_):
                break
            if (bull and s.c[i] < s.o[i]) or (not bull and s.c[i] > s.o[i]):
                cand = i
                break
        if cand is None or (cand, side) in used:
            continue
        used.add((cand, side))
        out.append(Zone("ob", side, s.h[cand], s.l[cand], cand, cand, s.closes[b]))
    return out


@dataclass
class Derived:
    series: dict[str, Series]
    atr: dict[str, list]
    ema15: list
    ema15_pos: list
    swings: dict[str, list]
    structure: dict[str, Structure]
    fvg: dict[str, list[Zone]]
    ob: dict[str, list[Zone]]


def build(series: dict[str, Series]) -> Derived:
    atrs = {tf: atr(series[tf]) for tf in ("3M", "5M", "15M", "1H", "4H")}
    e15, p15 = ema5(series["15M"])
    sws = {tf: swings(series[tf]) for tf in ("3M", "5M", "15M", "1H", "4H")}
    stcs = {tf: structure(series[tf], sws[tf]) for tf in sws}
    fv = {tf: fvgs(series[tf], atrs[tf]) for tf in ("3M", "5M")}
    ob = {"3M": order_blocks(series["3M"], stcs["3M"], fv["3M"])}
    return Derived(series, atrs, e15, p15, sws, stcs, fv, ob)
