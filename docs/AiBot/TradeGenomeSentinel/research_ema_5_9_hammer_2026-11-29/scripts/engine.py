"""EMA 5/9 cross hammer — the backtest (PREREGISTRATION.md §1). Defaults of `Params` = rule 0.1.

Walk: every trade is walked minute by minute from its entry minute. A price stop is checked before the target in the
same minute (conservative); the EMA exit is decided on the timeframe candle's close (its last minute).
"""
from __future__ import annotations

from dataclasses import dataclass

import numpy as np

import load

IST_MS = 19_800_000


@dataclass(frozen=True)
class Params:
    tf: int = 3
    fast: int = 5
    slow: int = 9
    window: int = 7
    wick: float = 2.0  # main wick >= wick * body
    opp: float = 1.0  # other wick <= opp * body
    touch: str = "body"  # body | wick
    rr: float | None = 2.0  # None = no target
    exit_ema: str = "either"  # either | slow | fast | none
    stop: str = "none"  # none | extreme | ema9
    entry: str = "next_open"  # next_open | break
    trend: str = "none"  # none | h1 | ema50
    vol: tuple[float, float] | None = None  # hammer range / ATR14 band
    drop_sessions: tuple[str, ...] = ()
    sides: tuple[int, ...] = (1, -1)
    tie: str = "target"  # target | ema  (target and EMA exit in the same candle)
    max_hold: int | None = None  # candles
    min_risk_x_cost: float | None = None  # skip when risk < x * round-trip cost

    def label(self) -> str:
        d = Params(tf=self.tf)
        return ",".join(f"{k}={v}" for k, v in self.__dict__.items() if k != "tf" and getattr(d, k) != v) or "0.1"


@dataclass
class Setup:
    side: int
    c0: int
    hc: int  # hammer candle
    emin: int  # entry minute index
    entry: float
    hi: float
    lo: float
    ema9_h: float
    t_entry: int


@dataclass
class Trade:
    setup: Setup
    exit: float
    xmin: int
    reason: str
    risk: float
    gross: float
    net: float

    @property
    def r(self) -> float:
        return self.net / self.risk


class Market:
    """One market at one timeframe: candles, EMAs and helpers, built once and reused by every variant."""

    def __init__(self, mk: str, tf: int):
        self.m = load.minutes(mk)
        self.mk, self.tf = mk, tf
        self.cd = load.candles(self.m, tf)
        self.cidx = np.repeat(np.arange(len(self.cd.t)), self.cd.m1 - self.cd.m0)
        self._ema: dict[int, np.ndarray] = {}
        c = self.cd
        tr = np.maximum(c.h - c.l, np.maximum(abs(c.h - np.r_[c.c[0], c.c[:-1]]), abs(c.l - np.r_[c.c[0], c.c[:-1]])))
        self.atr = load.ema(tr, 27)  # Wilder 14 == EMA 27
        h1 = load.candles(self.m, 60)
        e20 = load.ema(h1.c, 20)
        # last 1H candle closed at or before each tf candle's close
        close_ms = c.t + tf * load.MIN
        j = np.searchsorted(h1.t + 60 * load.MIN, close_ms, side="right") - 1
        self.h1_up = np.where(j >= 0, h1.c[np.maximum(j, 0)] > e20[np.maximum(j, 0)], False)
        self.h1_dn = np.where(j >= 0, h1.c[np.maximum(j, 0)] < e20[np.maximum(j, 0)], False)

    def ema(self, n: int) -> np.ndarray:
        if n not in self._ema:
            self._ema[n] = load.ema(self.cd.c, n)
        return self._ema[n]

    # ---- setups -------------------------------------------------------------------------------------------------
    def setups(self, P: Params) -> list[Setup]:
        c, m = self.cd, self.m
        f, s = self.ema(P.fast), self.ema(P.slow)
        e50 = self.ema(50) if P.trend == "ema50" else None
        above = f > s
        out = []
        n = len(c.t)
        cross = np.flatnonzero(above[1:] != above[:-1]) + 1
        for i in cross:
            side = 1 if above[i] else -1
            if side not in P.sides:
                continue
            for j in range(i + 1, min(i + P.window + 1, n - 1)):
                if (f[j] > s[j]) != (side == 1):
                    break
                o, h, l, cl = c.o[j], c.h[j], c.l[j], c.c[j]
                body = abs(cl - o)
                if body <= 0:
                    continue
                top, bot = max(o, cl), min(o, cl)
                lw, uw = bot - l, h - top
                main, other = (lw, uw) if side == 1 else (uw, lw)
                if main < P.wick * body or other > P.opp * body:
                    continue
                lo_, hi_ = (bot, top) if P.touch == "body" else (l, h)
                if not (lo_ <= f[j] <= hi_ or lo_ <= s[j] <= hi_):
                    continue
                if P.trend == "h1" and not (self.h1_up[j] if side == 1 else self.h1_dn[j]):
                    break
                if P.trend == "ema50" and not ((cl > e50[j] and e50[j] > e50[j - 3]) if side == 1
                                              else (cl < e50[j] and e50[j] < e50[j - 3])):
                    break
                if P.vol is not None:
                    q = (h - l) / self.atr[j] if self.atr[j] > 0 else 0
                    if not (P.vol[0] <= q <= P.vol[1]):
                        break
                k = j + 1
                if P.entry == "next_open":
                    emin, entry = int(c.m0[k]), float(c.o[k])
                else:  # break of the hammer's far end, in the next candle only
                    lvl = h if side == 1 else l
                    emin = -1
                    for mm in range(c.m0[k], c.m1[k]):
                        if (m.h[mm] > lvl) if side == 1 else (m.l[mm] < lvl):
                            emin = mm
                            px = lvl + side * m.tick
                            entry = max(m.o[mm], px) if side == 1 else min(m.o[mm], px)
                            break
                    if emin < 0:
                        break
                if P.drop_sessions and load.session_of(int(m.t[emin]), self.mk) in P.drop_sessions:
                    break
                out.append(Setup(side, int(i), int(j), emin, float(entry), float(h), float(l), float(s[j]),
                                 int(m.t[emin])))
                break
        return out

    # ---- one trade -------------------------------------------------------------------------------------------------
    def walk(self, st: Setup, P: Params, side: int | None = None, same_risk: float | None = None) -> Trade | None:
        """same_risk: the symmetric control — the stop reference sits that far on the other side of the entry."""
        side = st.side if side is None else side
        m, c = self.m, self.cd
        f, s = self.ema(P.fast), self.ema(P.slow)
        e = st.entry
        ref = st.lo if side == 1 else st.hi
        stop = None
        if P.stop == "extreme":
            stop = ref
        elif P.stop == "ema9":
            stop = st.ema9_h - side * m.tick
        if same_risk is not None:
            ref = e - side * same_risk
            stop = ref if stop is not None else None
        risk = (e - (stop if stop is not None else ref)) * side
        if risk <= 0:
            return None
        if P.min_risk_x_cost and risk < P.min_risk_x_cost * (2 * m.fee_rate * e + 2 * m.slip):
            return None
        tgt = e + side * P.rr * risk if P.rr else None
        n = len(m.t)
        first_c = self.cidx[st.emin]
        for mm in range(st.emin, n):
            ci = self.cidx[mm]
            hi, lo = m.h[mm], m.l[mm]
            if stop is not None and ((lo <= stop) if side == 1 else (hi >= stop)):
                px = min(stop, m.o[mm]) if side == 1 else max(stop, m.o[mm])
                return self._trade(st, side, e, px, mm, "stop", risk)
            if tgt is not None and ((hi >= tgt) if side == 1 else (lo <= tgt)):
                if P.tie == "ema" and self._ema_out(ci, side, P, f, s):
                    return self._trade(st, side, e, c.c[ci], int(c.m1[ci] - 1), "ema", risk)
                return self._trade(st, side, e, tgt, mm, "target", risk)
            if mm == c.m1[ci] - 1:
                if self._ema_out(ci, side, P, f, s):
                    return self._trade(st, side, e, m.c[mm], mm, "ema", risk)
                if P.max_hold and ci - first_c + 1 >= P.max_hold:
                    return self._trade(st, side, e, m.c[mm], mm, "time", risk)
        return self._trade(st, side, e, m.c[n - 1], n - 1, "end", risk)

    def _ema_out(self, ci, side, P, f, s) -> bool:
        """The candle ci closes on the wrong side: below either / the slow / the fast EMA for a buy (mirror for a sell)."""
        if P.exit_ema == "none":
            return False
        cl = self.cd.c[ci]
        if P.exit_ema == "either":
            lvl = max(f[ci], s[ci]) if side == 1 else min(f[ci], s[ci])
        else:
            lvl = s[ci] if P.exit_ema == "slow" else f[ci]
        return cl < lvl if side == 1 else cl > lvl

    def _trade(self, st, side, e, x, mm, reason, risk) -> Trade:
        gross = (x - e) * side
        cost = self.m.fee_rate * (e + x) + 2 * self.m.slip
        return Trade(st, float(x), int(mm), reason, float(risk), float(gross), float(gross - cost))

    # ---- a run -------------------------------------------------------------------------------------------------
    def run(self, P: Params, window: tuple[int, int] | None = None) -> tuple[list[Trade], dict]:
        lo, hi = window or self.m.dev
        busy = -1
        trades, skipped = [], 0
        sts = [x for x in self.setups(P) if lo <= x.t_entry < hi]
        for st in sts:
            if st.emin <= busy:
                skipped += 1
                continue
            tr = self.walk(st, P)
            if tr is None:
                continue
            trades.append(tr)
            busy = tr.xmin
        return trades, {"setups": len(sts), "skipped": skipped}


