"""SMC sweep -> CHoCH -> order block + fib zone, rule 0.1 (PREREGISTRATION.md §1), development data only.

Detection runs on closed candles of one side at a time; the sell side runs the buy logic on mirrored prices
(o, h, l, c) -> (-o, -l, -h, -c), so both sides follow exactly the same code. Fills and exits are walked on 1M in real
prices (numba). One trade at a time per market across both sides.
"""
from __future__ import annotations

import bisect
import sys
from dataclasses import dataclass, field
from pathlib import Path

import numpy as np
from numba import njit

sys.path.insert(0, str(Path(__file__).resolve().parent))
import load  # noqa: E402  (the hammer / EMA20 studies' CoinDCX loader, read-only caches)

MIN = 60_000
DAY = 86_400_000
CACHE = Path("/tmp/smc-cache")


@dataclass
class Market:
    name: str
    t: np.ndarray
    o: np.ndarray
    h: np.ndarray
    l: np.ndarray
    c: np.ndarray
    tick: float
    fee: float  # per fill, share of price
    slip: float  # points, charged twice a trade
    day: np.ndarray  # day key of each minute
    offset: int  # candle bucket offset, minutes (NSE: 09:15 IST on the boundary)
    sha: str = ""


def market(name: str) -> Market:
    if name == "nifty":
        z = np.load(CACHE / "nifty_dev.npz")
        t = z["t"]
        day = (t + 19_800_000) // DAY  # IST date
        return Market("nifty", t, z["o"], z["h"], z["l"], z["c"], 0.05, 0.00006, 0.60, day, 225, str(z["sha"]))
    m = load.minutes(name)
    keep = (m.t >= m.dev[0]) & (m.t < m.dev[1])
    t = m.t[keep]
    day = (t + 2 * 3_600_000) // DAY  # CME session day: the 22:00 UTC boundary
    return Market(name, t, m.o[keep], m.h[keep], m.l[keep], m.c[keep], m.tick, m.fee_rate, m.slip, day, 0, m.sha256)


@dataclass
class Candles:
    t: np.ndarray
    o: np.ndarray
    h: np.ndarray
    l: np.ndarray
    c: np.ndarray
    m0: np.ndarray
    m1: np.ndarray
    day: np.ndarray


def candles(mk: Market, tf: int) -> Candles:
    b = (mk.t // MIN - mk.offset) // tf
    s = np.flatnonzero(np.r_[True, (b[1:] != b[:-1]) | (mk.day[1:] != mk.day[:-1])])
    e = np.r_[s[1:], len(b)]
    return Candles(mk.t[s], mk.o[s], np.maximum.reduceat(mk.h, s), np.minimum.reduceat(mk.l, s), mk.c[e - 1], s, e, mk.day[s])


def atr14(C: Candles) -> np.ndarray:
    pc = np.r_[C.c[0], C.c[:-1]]
    tr = np.maximum(C.h - C.l, np.maximum(abs(C.h - pc), abs(C.l - pc)))
    out = np.empty_like(tr)
    a = tr[:14].mean()
    for i in range(len(tr)):
        a = a if i < 14 else (a * 13 + tr[i]) / 14
        out[i] = a
    return out


@dataclass
class Order:
    side: int  # +1 buy, -1 sell (real direction)
    sweep_i: int
    choch_j: int
    fill_min: int  # 1M index
    entry: float  # real prices
    stop: float
    t1: float
    t2: float
    risk: float


@dataclass
class Funnel:
    sweeps: int = 0
    chochs: int = 0
    no_ob: int = 0
    filled: int = 0
    cancelled: int = 0
    replaced: int = 0
    small_r: int = 0


def detect(mk: Market, C: Candles, side: int, entry: str, F: Funnel) -> list[Order]:
    """Every order the rule would fill on one side (before the one-trade-at-a-time pass)."""
    s = side
    o, h, l, c = (C.o, C.h, C.l, C.c) if s == 1 else (-C.o, -C.l, -C.h, -C.c)
    mh, ml, mo = (mk.h, mk.l, mk.o) if s == 1 else (-mk.l, -mk.h, -mk.o)
    n = len(c)
    atr = atr14(C)
    tick = mk.tick
    # swing lows / highs (in this side's space), known at k + 2
    sw_lo = [k for k in range(2, n - 2) if l[k] < min(l[k - 1], l[k - 2], l[k + 1], l[k + 2])]
    sw_hi = [k for k in range(2, n - 2) if h[k] > max(h[k - 1], h[k - 2], h[k + 1], h[k + 2])]
    lo_known = {}
    for k in sw_lo:
        lo_known.setdefault(k + 2, []).append(l[k])
    hi_known_at = np.full(n, -1)  # most recent known swing high index at each candle
    hi_list = []  # (known index, price)
    last = -1
    for k in sw_hi:
        hi_list.append((k + 2, h[k]))
    j = 0
    for i in range(n):
        while j < len(sw_hi) and sw_hi[j] + 2 <= i:
            last = sw_hi[j]
            j += 1
        hi_known_at[i] = last
    hk = np.array([x[0] for x in hi_list] or [0])
    hp = np.array([x[1] for x in hi_list] or [np.inf])
    # previous trading day's low (this side's space)
    days = C.day
    day_lo = {}
    for i in range(n):
        day_lo[days[i]] = min(day_lo.get(days[i], np.inf), l[i])
    order_days = sorted(day_lo)
    prev_lo = {d: day_lo[order_days[k - 1]] for k, d in enumerate(order_days) if k > 0}

    levels: list[float] = []
    setups = []  # (sweep i, L, ref, choch j)
    live = []  # candidates waiting for CHoCH: [sweep i, L, ref]
    cur_day = None
    for i in range(n):
        if days[i] != cur_day:
            cur_day = days[i]
            if cur_day in prev_lo:
                bisect.insort(levels, prev_lo[cur_day])
        # candidates first (this candle may kill / lower / CHoCH them)
        keep = []
        for cand in live:
            si, L, ref = cand
            if i - si > 12:
                continue
            if c[i] < L:
                continue
            if l[i] < L:
                cand[1] = L = l[i]
            if c[i] > ref:
                setups.append((si, cand[1], ref, i))
                F.chochs += 1
                continue
            keep.append(cand)
        live = keep
        # sweep of unused levels (kept sorted: the ones above this candle's low are the top slice)
        cut = bisect.bisect_right(levels, l[i])
        if cut < len(levels):
            hit = levels[cut:]
            del levels[cut:]
            if c[i] > max(hit):
                ref_k = hi_known_at[i]
                if ref_k >= 0:
                    F.sweeps += 1
                    live.append([i, l[i], h[ref_k]])
        for x in lo_known.get(i, []):
            if l[i] >= x:  # still untouched by the candle that confirms it
                bisect.insort(levels, x)
    # the same CHoCH candle for two sweeps: the newer sweep wins
    by_j = {}
    for st in setups:
        by_j[st[3]] = st
    setups = [by_j[k] for k in sorted(by_j)]
    out = []
    for q, (si, L, ref, cj) in enumerate(setups):
        end_j = setups[q + 1][3] if q + 1 < len(setups) else n - 1  # a newer setup replaces this one at its CHoCH close
        HH = h[si:cj + 1].max()
        ob = None
        for k in range(cj, max(si - 3, 0) - 1, -1):
            if c[k] < o[k] and h[k] < c[cj]:
                ob = (l[k], h[k])
                break
        if entry == "OB" and ob is None:
            F.no_ob += 1
            continue
        stop = L - tick
        done = False
        for m in range(cj + 1, min(cj + 25, n)):
            if days[m] != days[cj] or m > end_j:
                if days[m] == days[cj]:
                    F.replaced += 1
                else:
                    F.cancelled += 1
                done = True
                break
            lv50 = L + 0.5 * (HH - L)
            if entry == "FIB":
                px = lv50
            else:
                top, bot = min(ob[1], lv50), max(ob[0], L + 0.214 * (HH - L))
                px = top if top >= bot else None
            r = px - stop if px is not None else 0
            if px is not None and (r < 5 * tick - 1e-9 or r < 0.2 * atr[cj]):
                F.small_r += 1
                px = None
            if px is not None:
                for mm in range(C.m0[m], C.m1[m]):
                    if ml[mm] <= px:
                        fill = min(px, mo[mm])
                        # T2: nearest known swing high above HH within 400 candles
                        sel = (hk <= m - 1) & (hk >= m - 400) & (hp > HH)
                        t2 = hp[sel].min() if sel.any() else HH + (HH - fill)
                        e, sp, a1, a2 = (fill, stop, HH, t2)
                        if s == -1:
                            e, sp, a1, a2 = -e, -sp, -a1, -a2
                        out.append(Order(s, si, cj, mm, e, sp, a1, a2, fill - stop))
                        F.filled += 1
                        done = True
                        break
                if done:
                    break
            HH = max(HH, h[m])
            if c[m] < L:
                F.cancelled += 1
                done = True
                break
        if not done:
            F.cancelled += 1
    return out


@njit(cache=True)
def walk(o, h, l, c, day_end, fm, s, e, stop, t1, t2, mode, fee, slip):
    """One trade from its fill minute. mode 0 HALF, 1 all at T1, 2 all at T2. Returns (net pts, gross, exit minute)."""
    q = 1.0
    booked = 0.0
    fee_px = abs(e)
    last = day_end[fm]
    tg1 = t1 if mode != 2 else t2
    for mm in range(fm, last + 1):
        first = mm == fm
        oo, hh, ll, cc = o[mm], h[mm], l[mm], c[mm]
        hit_stop = (ll <= stop) if s == 1 else (hh >= stop)
        if hit_stop:
            px = stop if first else (min(stop, oo) if s == 1 else max(stop, oo))
            g = booked + q * (px - e) * s
            return g - fee * (fee_px + q * abs(px)) - 2 * slip, g, mm
        fav = cc if first else (hh if s == 1 else ll)
        if q == 1.0 and ((fav >= tg1) if s == 1 else (fav <= tg1)):
            if mode != 0:
                g = (tg1 - e) * s
                return g - fee * (fee_px + abs(tg1)) - 2 * slip, g, mm
            booked += 0.5 * (t1 - e) * s
            fee_px += 0.5 * abs(t1)
            q = 0.5
        if q == 0.5 and ((fav >= t2) if s == 1 else (fav <= t2)):
            g = booked + q * (t2 - e) * s
            return g - fee * (fee_px + q * abs(t2)) - 2 * slip, g, mm
    cc = c[last]
    g = booked + q * (cc - e) * s
    return g - fee * (fee_px + q * abs(cc)) - 2 * slip, g, last


@dataclass
class Trade:
    o: Order
    net: float
    gross: float
    exit_min: int
    r: float  # net R


@dataclass
class Run:
    trades: list[Trade]
    skipped: int
    funnel: Funnel = field(default_factory=Funnel)


def day_end_index(mk: Market) -> np.ndarray:
    s = np.flatnonzero(np.r_[True, mk.day[1:] != mk.day[:-1]])
    e = np.r_[s[1:], len(mk.day)] - 1
    out = np.empty(len(mk.day), dtype=np.int64)
    for a, b in zip(s, e):
        out[a:b + 1] = b
    return out


EXITS = {"HALF": 0, "T1": 1, "T2": 2}


def run(mk: Market, tf: int, entry: str, exit_: str, orders: list[Order] | None = None, F: Funnel | None = None) -> Run:
    F = F or Funnel()
    if orders is None:
        C = candles(mk, tf)
        orders = detect(mk, C, 1, entry, F) + detect(mk, C, -1, entry, F)
    orders.sort(key=lambda x: x.fill_min)
    de = day_end_index(mk)
    busy = -1
    trades, skipped = [], 0
    for od in orders:
        if od.fill_min <= busy:
            skipped += 1
            continue
        net, g, ex = walk(mk.o, mk.h, mk.l, mk.c, de, od.fill_min, od.side, od.entry, od.stop, od.t1, od.t2, EXITS[exit_], mk.fee, mk.slip)
        trades.append(Trade(od, net, g, ex, net / od.risk))
        busy = ex
    return Run(trades, skipped, F)


def random_control(mk: Market, R: Run, exit_: str, seeds: int = 200) -> np.ndarray:
    """Same fill minute and price, coin-flip side, same risk and target distances (mirrored), same exit."""
    de = day_end_index(mk)
    pfs = np.empty(seeds)
    for sd in range(seeds):
        rng = np.random.default_rng(sd)
        rs = []
        for tr in R.trades:
            od = tr.o
            s = od.side * (1 if rng.random() < 0.5 else -1)
            d1, d2 = abs(od.t1 - od.entry), abs(od.t2 - od.entry)
            net, _, _ = walk(mk.o, mk.h, mk.l, mk.c, de, od.fill_min, s, od.entry, od.entry - s * od.risk, od.entry + s * d1,
                             od.entry + s * d2, EXITS[exit_], mk.fee, mk.slip)
            rs.append(net / od.risk)
        rs = np.array(rs)
        pfs[sd] = pf(rs)
    return pfs


def pf(x: np.ndarray) -> float:
    w, lo = x[x > 0].sum(), -x[x < 0].sum()
    return float(w / lo) if lo > 0 else float("inf") if w > 0 else 0.0
