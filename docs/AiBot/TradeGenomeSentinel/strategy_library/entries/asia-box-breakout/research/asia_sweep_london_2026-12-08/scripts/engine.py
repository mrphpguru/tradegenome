"""Asia sweep -> London reversal, the rule family of PREREGISTRATION.md §1, on 1M bars. Pure Python, no Sentinel code.
Times on the London clock. Sell is written out; buy is the mirror (dir = -1 for sell, +1 for buy)."""
from __future__ import annotations

import bisect
from datetime import date, datetime, time, timedelta
from zoneinfo import ZoneInfo

LON = ZoneInfo("Europe/London")
M1, M5, M15 = 60_000, 300_000, 900_000
BOX_ENDS = {"06:00": 6 * 60, "06:30": 6 * 60 + 30, "07:00": 7 * 60}
ENTRIES = ("E1", "E2", "E3")
EXITS = ("X1", "X2", "X3")
TIME_EXITS = {"13:00": 13 * 60, "16:00": 16 * 60}
FILTERS = ("F0", "F1", "F2")
PRIMARY = ("07:00", "E2", "X1", "13:00", "F0")


def lon_ms(d: date, minutes: int) -> int:
    return int(datetime.combine(d, time(0), LON).timestamp() * 1000) + minutes * M1 if minutes < 24 * 60 else \
        int(datetime.combine(d + timedelta(days=1), time(0), LON).timestamp() * 1000)


def lon_wall(d: date, hhmm_min: int) -> int:
    """UTC ms of the London wall-clock time (DST-correct)."""
    h, m = divmod(hhmm_min, 60)
    return int(datetime.combine(d, time(h, m), LON).timestamp() * 1000)


class Market:
    def __init__(self, bars, fee, slip, tick):
        self.t = [b[0] for b in bars]
        self.o = [b[1] for b in bars]
        self.h = [b[2] for b in bars]
        self.l = [b[3] for b in bars]
        self.c = [b[4] for b in bars]
        self.fee, self.slip, self.tick = fee, slip, tick
        self._candles()

    def idx(self, ms_: int) -> int:
        """First bar index with time >= ms_."""
        return bisect.bisect_left(self.t, ms_)

    def _agg(self, size):
        out = {}
        for i, t in enumerate(self.t):
            k = t - t % size
            if k not in out:
                out[k] = [self.o[i], self.h[i], self.l[i], self.c[i]]
            else:
                r = out[k]
                r[1] = max(r[1], self.h[i]); r[2] = min(r[2], self.l[i]); r[3] = self.c[i]
        keys = sorted(out)
        return keys, [out[k] for k in keys]

    def _candles(self):
        # 15M: Wilder ATR(14) and EMA(200) of closes, keyed by close time
        k15, c15 = self._agg(M15)
        self.c15_close_t, self.atr15, self.ema15 = [], [], []
        atr = ema = None
        prev_c = None
        trs = []
        for k, (o, h, l, c) in zip(k15, c15):
            tr = h - l if prev_c is None else max(h - l, abs(h - prev_c), abs(l - prev_c))
            if atr is None:
                trs.append(tr)
                if len(trs) == 14:
                    atr = sum(trs) / 14
            else:
                atr = (atr * 13 + tr) / 14
            ema = c if ema is None else ema + (c - ema) * 2 / 201
            prev_c = c
            self.c15_close_t.append(k + M15)
            self.atr15.append(atr)
            self.ema15.append(ema)
        self.c15_n = 0
        # 5M candles and confirmed swings (2 each side)
        self.k5, c5 = self._agg(M5)
        self.c5 = {k: v for k, v in zip(self.k5, c5)}
        self.swing_lo, self.swing_hi = [], []  # (candle start, confirm time, price), by candle start
        for j in range(2, len(self.k5) - 2):
            lo, hi = c5[j][2], c5[j][1]
            if all(lo < c5[j + d][2] for d in (-2, -1, 1, 2)):
                self.swing_lo.append((self.k5[j], self.k5[j + 2] + M5, lo))
            if all(hi > c5[j + d][1] for d in (-2, -1, 1, 2)):
                self.swing_hi.append((self.k5[j], self.k5[j + 2] + M5, hi))
        self.swing_lo_k = [s[0] for s in self.swing_lo]
        self.swing_hi_k = [s[0] for s in self.swing_hi]

    def at15(self, ms_: int):
        """(ATR, EMA200) of the last 15M candle closed at or before ms_ (EMA needs 200 candles)."""
        j = bisect.bisect_right(self.c15_close_t, ms_) - 1
        if j < 0:
            return None, None
        return self.atr15[j], (self.ema15[j] if j >= 200 else None)

    def ref_swing(self, side: int, before_k: int, now: int):
        """Most recent confirmed opposite swing before candle start before_k: sell (side -1) -> a swing low."""
        lst, keys = (self.swing_lo, self.swing_lo_k) if side < 0 else (self.swing_hi, self.swing_hi_k)
        j = bisect.bisect_left(keys, before_k) - 1
        while j >= 0:
            k, conf, p = lst[j]
            if conf <= now:
                return p
            j -= 1
        return None


def day_close_dirs(mk: Market, days: list[date]) -> dict[date, int]:
    """+1 / -1 / 0: the London day's close vs its open (00:00-24:00 London)."""
    out = {}
    for d in days:
        a, b = mk.idx(lon_wall(d, 0)), mk.idx(lon_ms(d, 24 * 60))
        if b - a < 600:
            continue
        out[d] = (mk.c[b - 1] > mk.o[a]) - (mk.c[b - 1] < mk.o[a])
    return out


def scan(mk: Market, d: date, box_end: str, entry: str, allow) -> dict:
    """One day: the box, the first sweep, the first entry. Returns {'trade': {...}} or {'skip': reason}."""
    L0, B = lon_wall(d, 0), lon_wall(d, BOX_ENDS[box_end])
    sig_end, e3_end = lon_wall(d, 10 * 60), lon_wall(d, 11 * 60)
    a, b = mk.idx(L0), mk.idx(B)
    need = (B - L0) // M1
    if b - a < 0.8 * need:
        return {"skip": "box data hole"}
    hi, lo = max(mk.h[a:b]), min(mk.l[a:b])
    atr, _ = mk.at15(B)
    if not atr or hi <= lo:
        return {"skip": "no ATR"}
    poke = max(mk.tick, 0.05 * atr)
    box = {"hi": hi, "lo": lo, "atr": atr}
    st = {s: {"swept": False, "X": None, "Xk": None, "dead": False, "done": False, "choch": False, "ext": None,
              "limit": None} for s in (-1, 1)}
    edge = {-1: hi, 1: lo}
    pending = None
    i = b
    while i < len(mk.t):
        t, o, h, l, c = mk.t[i], mk.o[i], mk.h[i], mk.l[i], mk.c[i]
        if pending is not None:
            if t > pending[1] + 5 * M1:  # a data hole right after the signal: no fill
                return {"skip": "data hole at entry"}
            s = pending[0]
            return {"trade": dict(box, side=s, i=i, entry=o, X=st[s]["X"], limit=False, edge=edge[s])}
        if t >= e3_end or (t >= sig_end and not any(st[s]["limit"] is not None for s in st)):
            break
        # E3 resting limits
        for s in (-1, 1):
            q = st[s]
            if q["limit"] is None:
                continue
            if (s < 0 and o > q["X"]) or (s > 0 and o < q["X"]):
                q["limit"] = None; q["done"] = True; continue
            if (s < 0 and h >= q["limit"]) or (s > 0 and l <= q["limit"]):
                px = max(q["limit"], o) if s < 0 else min(q["limit"], o)
                return {"trade": dict(box, side=s, i=i, entry=px, X=q["X"], limit=True, edge=edge[s])}
            if (s < 0 and h > q["X"]) or (s > 0 and l < q["X"]):
                q["limit"] = None; q["done"] = True
        if t < sig_end:
            # sweeps and the running extreme
            for s in (-1, 1):
                q = st[s]
                beyond = h if s < 0 else l
                if not q["swept"]:
                    if (s < 0 and h >= hi + poke) or (s > 0 and l <= lo - poke):
                        q["swept"], q["X"], q["Xk"] = True, beyond, t - t % M5
                elif not q["choch"] and not q["done"]:
                    if (s < 0 and h > q["X"]) or (s > 0 and l < q["X"]):
                        q["X"], q["Xk"] = beyond, t - t % M5
            if st[-1]["swept"] and st[1]["swept"]:
                return {"skip": "both swept"}
            # 5M close
            if (t + M1) % M5 == 0:
                k = t + M1 - M5
                c5 = mk.c5.get(k)
                for s in (-1, 1):
                    q = st[s]
                    if not q["swept"] or q["dead"] or q["done"]:
                        continue
                    cl = c5[3]
                    if (s < 0 and cl > hi + atr) or (s > 0 and cl < lo - atr):
                        q["dead"] = True; continue
                    if q["choch"]:  # E3 waiting: move the limit with the leg
                        q["ext"] = min(q["ext"], c5[2]) if s < 0 else max(q["ext"], c5[1])
                        q["limit"] = q["X"] + 0.5 * (q["ext"] - q["X"])
                        continue
                    if entry == "E1":
                        sig = cl < hi if s < 0 else cl > lo
                    else:
                        ref = mk.ref_swing(s, q["Xk"], t + M1)
                        sig = ref is not None and (cl < ref if s < 0 else cl > ref)
                    if not sig:
                        continue
                    if not allow(s, t + M1, cl):
                        q["done"] = True; continue
                    if entry == "E3":
                        q["choch"] = True
                        q["ext"] = c5[2] if s < 0 else c5[1]
                        # lowest low since the CHoCH: start with the CHoCH candle itself
                        q["limit"] = q["X"] + 0.5 * (q["ext"] - q["X"])
                    else:
                        pending = (s, t)
                        break
        i += 1
    if not (st[-1]["swept"] or st[1]["swept"]):
        return {"skip": "no sweep"}
    return {"skip": "swept, no entry"}


def simulate(mk: Market, tr: dict, side: int, exit_: str, t_exit_ms: int) -> dict | None:
    """Walk the trade on 1M. side may be the mirror of tr['side'] (random control: same entry, same distances)."""
    E, i = tr["entry"], tr["i"]
    real = tr["side"]
    R = (E - (tr["X"] - real * 0.1 * tr["atr"])) * real
    dist_edge = abs(E - tr["edge_other"])
    dist_mid = abs(E - tr["mid"])
    s = side
    stop = E - s * R  # sell: above
    if exit_ == "X1":
        tps = [(E + s * dist_edge, 1.0)]
    elif exit_ == "X2":
        tps = [(E + s * 2 * R, 1.0)]
    else:
        beyond_mid = (tr["mid"] - E) * real <= 0  # the real trade's entry already past the middle
        tps = [(E + s * dist_edge, 1.0)] if beyond_mid else [(E + s * dist_mid, 0.5), (E + s * dist_edge, 0.5)]
    rem, pnl, fees, slips = 1.0, 0.0, 0.0, 0.0
    slip = mk.slip
    if not tr["limit"]:
        slips += slip
    fees += mk.fee * E
    j, exit_t = i, None
    n = len(mk.t)
    while j < n and rem > 1e-9:
        t = mk.t[j]
        if t >= t_exit_ms:
            px = mk.o[j]
            pnl += rem * (px - E) * s; fees += mk.fee * px * rem; slips += slip * rem; rem = 0; exit_t = t
            break
        o, h, l, c = mk.o[j], mk.h[j], mk.l[j], mk.c[j]
        hit_stop = (h >= stop) if s < 0 else (l <= stop)
        if hit_stop:
            px = o if (j > i and ((s < 0 and o > stop) or (s > 0 and o < stop))) else stop
            pnl += rem * (px - E) * s; fees += mk.fee * px * rem; slips += slip * rem; rem = 0; exit_t = t
            break
        for k, (tp, f) in enumerate(tps):
            if f <= 0:
                continue
            reached = (l <= tp) if s < 0 else (h >= tp)
            if j == i:
                reached = (c <= tp) if s < 0 else (c >= tp)
            if reached:
                pnl += f * (tp - E) * s; fees += mk.fee * tp * f; rem -= f; tps[k] = (tp, 0); exit_t = t
        j += 1
    if rem > 1e-9:  # data ran out
        return None
    gross = pnl
    net = pnl - fees - slips
    return {"r": net / R, "gross_r": gross / R, "cost_r": (fees + slips) / R, "hold_min": (exit_t - mk.t[i]) / M1,
            "R": R}
