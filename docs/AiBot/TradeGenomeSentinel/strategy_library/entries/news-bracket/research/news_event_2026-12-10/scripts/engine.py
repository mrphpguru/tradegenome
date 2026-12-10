"""The three pre-registered families on 1M bars (PREREGISTRATION.md §3) with the conservative / neutral fill rules (§2).
Every function returns a Trade or None; prices are floats (research measurement only)."""
from __future__ import annotations

from bisect import bisect_right
from dataclasses import dataclass, field

MIN = 60_000
IST = 19_800_000


@dataclass
class Cost:
    slip: float          # price units a fill
    fee: float = 0.0001  # rate a fill


@dataclass
class Trade:
    event_ms: int
    kind: str
    side: int
    entry_ms: int
    fill: float
    stop: float
    exit_ms: int
    exit_px: float
    why: str
    pnl: float = 0.0
    risk: float = 0.0
    r: float = 0.0
    bias: dict = field(default_factory=dict)


def atr15(b: dict, t0: int, n: int = 14) -> float | None:
    """Wilder ATR(14) of 15M bars (built from 1M) that closed before t0."""
    start = (t0 // (15 * MIN)) * 15 * MIN - 120 * 15 * MIN
    bars15 = []
    for s in range(start, (t0 // (15 * MIN)) * 15 * MIN, 15 * MIN):
        xs = [b[t] for t in range(s, s + 15 * MIN, MIN) if t in b]
        if xs:
            bars15.append((xs[0][0], max(x[1] for x in xs), min(x[2] for x in xs), xs[-1][3]))
    if len(bars15) < n + 5:
        return None
    trs = [bars15[0][1] - bars15[0][2]] + [max(h - lo, abs(h - pc), abs(lo - pc))
                                         for (_, h, lo, _), (_, _, _, pc) in zip(bars15[1:], bars15[:-1])]
    a = sum(trs[:n]) / n
    for x in trs[n:]:
        a = (a * (n - 1) + x) / n
    return a


def last_close(b: dict, t: int, look: int = 10) -> float | None:
    for d in range(look):
        x = b.get(t - d * MIN)
        if x:
            return x[3]
    return None


def oco(b: dict, up: float, dn: float, a: int, z: int, cost: Cost, conservative: bool):
    """First side of an OCO stop pair hit in minutes [a, z). → (side, fill, minute ms) or None."""
    for t in range(a, z, MIN):
        x = b.get(t)
        if not x:
            continue
        o, h, lo, c = x
        hit_up, hit_dn = h >= up, lo <= dn
        if hit_up and hit_dn:
            side = (-1 if c >= o else 1) if conservative else (1 if c >= o else -1)
        elif hit_up:
            side = 1
        elif hit_dn:
            side = -1
        else:
            continue
        trig = up if side > 0 else dn
        fill = (max(trig, o) if side > 0 else min(trig, o)) + side * cost.slip
        return side, fill, t
    return None


def manage(b: dict, ev: int, kind: str, side: int, fill: float, stop: float, entry_ms: int, exit_ms: int,
           cost: Cost, conservative: bool) -> Trade | None:
    """Hold until the stop or exit_ms (close of the minute before exit_ms)."""
    last = None
    for t in range(entry_ms, exit_ms, MIN):
        x = b.get(t)
        if not x:
            continue
        o, h, lo, c = x
        hit = lo <= stop if side > 0 else h >= stop
        if hit and t == entry_ms and not conservative:
            hit = c <= stop if side > 0 else c >= stop
        if hit:
            gap = (min(stop, o) if side > 0 else max(stop, o))  # a later bar may open through the stop
            px = stop if t == entry_ms else gap
            return _close(ev, kind, side, entry_ms, fill, stop, t, px - side * cost.slip, "stop", cost)
        last = (t, c)
    if last is None:
        return None
    return _close(ev, kind, side, entry_ms, fill, stop, last[0] + MIN, last[1] - side * cost.slip, "time", cost)


def _close(ev, kind, side, entry_ms, fill, stop, exit_ms, exit_px, why, cost: Cost) -> Trade:
    fees = cost.fee * (abs(fill) + abs(exit_px))
    pnl = (exit_px - fill) * side - fees
    risk = abs(fill - stop) + cost.slip + cost.fee * 2 * abs(fill)
    return Trade(ev, kind, side, entry_ms, fill, stop, exit_ms, exit_px, why, pnl, risk, pnl / risk)


# ---- family A: release bracket -------------------------------------------------------------------------------------
def fam_a(b, t0, typ, A, X, S, H, cost, conservative=True):
    p = last_close(b, t0 - MIN)
    if p is None:
        return None
    hit = oco(b, p + X * A, p - X * A, t0, t0 + 10 * MIN, cost, conservative)
    if not hit:
        return None
    side, fill, te = hit
    end = t0 + (min(H, 29) if typ == "fomc_decision" else H) * MIN
    if te >= end:
        return None
    return manage(b, t0, "A", side, fill, fill - side * S * A, te, end, cost, conservative)


# ---- family B: first-minutes range breakout ------------------------------------------------------------------------
def fam_b(b, t0, typ, A, N, stop_mode, H, cost, conservative=True):
    s0 = t0 + (30 * MIN if typ == "fomc_decision" else 0)
    xs = [b[t] for t in range(s0, s0 + N * MIN, MIN) if t in b]
    if len(xs) < N - 1:
        return None
    hi, lo = max(x[1] for x in xs), min(x[2] for x in xs)
    hit = oco(b, hi + 0.1 * A, lo - 0.1 * A, s0 + N * MIN, s0 + 60 * MIN, cost, conservative)
    if not hit:
        return None
    side, fill, te = hit
    stop = (lo - 0.1 * A if side > 0 else hi + 0.1 * A) if stop_mode == "range" else fill - side * 1.5 * A
    if (fill - stop) * side <= 0:
        return None
    return manage(b, t0, "B", side, fill, stop, te, s0 + H * MIN, cost, conservative)


# ---- family C: next-morning move -----------------------------------------------------------------------------------
def fam_c(b, t0, typ, A, k, ist_hhmm, mode, cost, conservative=True):
    p = last_close(b, t0 - MIN)
    p4 = last_close(b, t0 + 240 * MIN)
    if p is None or p4 is None:
        return None
    d = p4 - p
    if abs(d) < k * A:
        return None
    day0 = ((t0 + IST) // 86_400_000 + 1) * 86_400_000 - IST  # next IST midnight
    hh, mm = ist_hhmm
    te = day0 + (hh * 60 + mm) * MIN
    if te <= t0 + 240 * MIN:
        return None
    for _ in range(30):  # first recorded minute at or after T
        if te in b:
            break
        te += MIN
    else:
        return None
    side = (-1 if d > 0 else 1) * (1 if mode == "fade" else -1)
    fill = b[te][0] + side * cost.slip
    return manage(b, t0, "C", side, fill, fill - side * 2 * A, te, te + 360 * MIN, cost, conservative)


def bias_at(runs: dict, t: int) -> dict:
    out = {}
    for tf, rows in runs.items():
        i = bisect_right([r[0] for r in rows], t) - 1
        if i >= 0:
            out[tf] = f"{rows[i][1]}/{rows[i][2]}"
    return out
