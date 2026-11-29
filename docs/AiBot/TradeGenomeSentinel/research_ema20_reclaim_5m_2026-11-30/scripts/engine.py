"""EMA20 reclaim, pullback & break — the backtest (PREREGISTRATION.md §1). Defaults of `Params` = rule 0.1."""
from __future__ import annotations

from dataclasses import dataclass

import numpy as np

import load

IST_MS = 19_800_000


@dataclass(frozen=True)
class Params:
    tf: int = 5
    ema: int = 20
    rr: float = 2.0
    stop: str = "c0"  # c0 | lowest (C0..C2 extreme)
    arm: str = "red_close"  # red_close | after_c2
    valid_to: int = 3  # order live until the end of C<valid_to>
    both_red: str = "c2"  # c2 | c1
    reclaim: str = "prev_close"  # prev_close | open_too
    min_risk_x_cost: float | None = None
    trend: str = "none"  # none | h1 | ema50
    sides: tuple[int, ...] = (1, -1)

    def label(self) -> str:
        d = Params(tf=self.tf)
        return ",".join(f"{k}={v}" for k, v in self.__dict__.items() if k != "tf" and getattr(d, k) != v) or "0.1"


@dataclass
class Setup:
    side: int
    c0: int
    emin: int
    entry: float
    stop: float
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
    def __init__(self, mk: str, tf: int):
        self.m = load.minutes(mk)
        self.mk, self.tf = mk, tf
        self.cd = load.candles(self.m, tf)
        self._ema: dict[int, np.ndarray] = {}
        c = self.cd
        pc = np.r_[c.c[0], c.c[:-1]]
        self.atr = load.ema(np.maximum(c.h - c.l, np.maximum(abs(c.h - pc), abs(c.l - pc))), 27)
        h1 = load.candles(self.m, 60)
        e20 = load.ema(h1.c, 20)
        j = np.searchsorted(h1.t + 60 * load.MIN, c.t + tf * load.MIN, side="right") - 1
        jj = np.maximum(j, 0)
        self.h1_up = (j >= 0) & (h1.c[jj] > e20[jj])
        self.h1_dn = (j >= 0) & (h1.c[jj] < e20[jj])

    def ema(self, n: int) -> np.ndarray:
        if n not in self._ema:
            self._ema[n] = load.ema(self.cd.c, n)
        return self._ema[n]

    def cost(self, price: float) -> float:
        return 2 * self.m.fee_rate * price + 2 * self.m.slip

    # ---- setups -------------------------------------------------------------------------------------------------
    def setups(self, P: Params) -> list[Setup]:
        c, m = self.cd, self.m
        e = self.ema(P.ema)
        e50 = self.ema(50) if P.trend == "ema50" else None
        tick, n = m.tick, len(c.t)
        out = []
        for i in range(1, n - 4):
            for side in P.sides:
                s = side
                above = (c.c[i] - e[i]) * s > 0
                came = (c.c[i - 1] - e[i - 1]) * s <= 0
                colour = (c.c[i] - c.o[i]) * s > 0
                if not (above and came and colour):
                    continue
                if P.reclaim == "open_too" and (c.o[i] - e[i]) * s > 0:
                    continue
                if P.trend == "h1" and not (self.h1_up[i] if s == 1 else self.h1_dn[i]):
                    continue
                if P.trend == "ema50" and not ((e50[i] - e50[i - 3]) * s > 0 and (c.c[i] - e50[i]) * s > 0):
                    continue
                st = self._follow(i, s, P, e, tick)
                if st:
                    out.append(st)
        out.sort(key=lambda x: x.emin)
        return out

    def _follow(self, i: int, s: int, P: Params, e: np.ndarray, tick: float) -> Setup | None:
        """C1, C2 pullback; entry on the break of the marked candle; live until the end of C<valid_to>."""
        c, m = self.cd, self.m
        level = None  # price of the stop order
        last = min(i + P.valid_to, len(c.t) - 1)
        for k in range(i + 1, last + 1):
            # 1. can the live order fill inside candle k?
            if level is not None and (P.arm == "red_close" or k > i + 2):
                for mm in range(c.m0[k], c.m1[k]):
                    if (m.h[mm] >= level) if s == 1 else (m.l[mm] <= level):
                        entry = max(m.o[mm], level) if s == 1 else min(m.o[mm], level)
                        if P.stop == "c0":
                            stop = c.l[i] - tick if s == 1 else c.h[i] + tick
                        else:
                            b = min(k - 1, i + 2) + 1  # closed candles C0..C2 before the fill (no peeking)
                            lo = c.l[i:b].min() if s == 1 else c.h[i:b].max()
                            stop = lo - tick if s == 1 else lo + tick
                        return Setup(s, i, mm, float(entry), float(stop), int(m.t[mm]))
            # 2. the candle closed: pullback checks (C1, C2 only) and marking
            if k <= i + 2:
                if (c.c[k] - e[k]) * s < 0:
                    return None
                against = (c.c[k] - c.o[k]) * s < 0
                if against and (level is None or P.both_red == "c2"):
                    level = c.h[k] + s * tick if s == 1 else c.l[k] - tick
            elif (c.c[k] - e[k]) * s < 0:
                return None
            if k == i + 2 and level is None:
                return None
        return None

    # ---- one trade -------------------------------------------------------------------------------------------------
    def walk(self, st: Setup, P: Params, side: int | None = None, risk: float | None = None) -> Trade | None:
        side = st.side if side is None else side
        m = self.m
        e = st.entry
        risk = (e - st.stop) * st.side if risk is None else risk
        if risk <= 0:
            return None
        if P.min_risk_x_cost and risk < P.min_risk_x_cost * self.cost(e):
            return None
        stop, tgt = e - side * risk, e + side * P.rr * risk
        for mm in range(st.emin, len(m.t)):
            hi, lo = m.h[mm], m.l[mm]
            if (lo <= stop) if side == 1 else (hi >= stop):
                px = stop if mm == st.emin else (min(stop, m.o[mm]) if side == 1 else max(stop, m.o[mm]))
                return self._trade(st, side, e, px, mm, "stop", risk)
            hit = (hi >= tgt) if side == 1 else (lo <= tgt)
            if mm == st.emin:
                hit = (m.c[mm] >= tgt) if side == 1 else (m.c[mm] <= tgt)
            if hit:
                return self._trade(st, side, e, tgt, mm, "target", risk)
        return self._trade(st, side, e, m.c[-1], len(m.t) - 1, "end", risk)

    def _trade(self, st, side, e, x, mm, reason, risk) -> Trade:
        gross = (x - e) * side
        net = gross - (self.m.fee_rate * (e + x) + 2 * self.m.slip)
        return Trade(st, float(x), int(mm), reason, float(risk), float(gross), float(net))

    def run(self, P: Params, window: tuple[int, int] | None = None) -> tuple[list[Trade], dict]:
        lo, hi = window or self.m.dev
        busy, trades, skipped = -1, [], 0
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
