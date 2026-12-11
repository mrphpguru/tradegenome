"""PREREGISTRATION_3 grid: rule 0.1 (engine.py) with every part a choice. Defaults reproduce 0.1 exactly."""
from __future__ import annotations

from bisect import bisect_left, bisect_right
from dataclasses import dataclass, replace
from datetime import date

from engine import MIN, ny_ms


@dataclass(frozen=True)
class Cfg2:
    box: str = "A"  # A 16-20 · B 15-20 · C 18-20 (NY, market hours only)
    win: int = 24  # window end hour NY (24 or 26 = 02:00)
    swing: int = 2
    fvg: str = "leg"  # leg | shift
    trend: bool = False
    entry: str = "edge"  # edge | middle | far
    wait: int = 5
    min_x: float = 3.0
    rr: float = 3.0
    be: bool = True
    reclaim: bool = False  # PREREGISTRATION_5: the shift candle must close back inside the box
    tp: str = "rr"  # rr = rr x risk · box = the other side of the box (skip if under 1R)
    be_lock: float | None = None
    sl_atr: float = 0.0  # PREREGISTRATION_6: extra SL buffer in 15M ATR(14) at the fill
    tp_orig: bool = False  # target at 3 x the as-written risk (not re-measured from the wider stop)
    reentry: bool = False  # one more trade after a full stop  # None = stop exactly at entry (0.1); x = stop that nets +x R after fees + slippage


BOX_START = {"A": 16, "B": 15, "C": 18, "D": 13}  # D: 13:00-17:00 NY, the last 4H candle before the daily close


class Sess:
    def __init__(self, bars, d: date, tf: int = 1):  # tf = candle minutes (PREREGISTRATION_10); 1 = as before
        self.d = d
        self.t_win = ny_ms(d, 20)
        ts = [x[0] for x in bars]
        a, z = bisect_left(ts, ny_ms(d, 13)), bisect_left(ts, ny_ms(d, 6, days=1) + MIN)
        self.b = bars[a:z]
        self.t = [x[0] for x in self.b]
        self.w0 = bisect_left(self.t, self.t_win)
        self.box = {}
        for k, h in BOX_START.items():
            end = bisect_left(self.t, ny_ms(d, 17)) if k == "D" else self.w0
            bx = self.b[bisect_left(self.t, ny_ms(d, h)):end]
            need = {"A": 150, "B": 200, "C": 100, "D": 200}[k] // tf
            self.box[k] = (max(x[2] for x in bx), min(x[3] for x in bx)) if len(bx) >= need else None
        pa, pz = bisect_left(ts, ny_ms(d, 18, days=-1)), bisect_left(ts, ny_ms(d, 17))
        px = bars[pa:pz]
        self.box["P"] = (max(x[2] for x in px), min(x[3] for x in px)) if len(px) >= 900 // tf else None  # prior NY day
        self.w1 = {24: bisect_left(self.t, ny_ms(d, 0, days=1)), 26: bisect_left(self.t, ny_ms(d, 2, days=1))}
        self.t_exit = {24: ny_ms(d, 4, days=1), 26: ny_ms(d, 6, days=1)}


def swing(b, j: int, side: str, n: int) -> bool:
    if j < n or j + n >= len(b):
        return False
    if side == "sell":
        v = b[j][3]
        return all(v < b[j - k][3] for k in range(1, n + 1)) and all(v <= b[j + k][3] for k in range(1, n + 1))
    v = b[j][2]
    return all(v > b[j - k][2] for k in range(1, n + 1)) and all(v >= b[j + k][2] for k in range(1, n + 1))


def atr15(b, k):
    buckets, cur = [], None
    for x in b[max(0, k - 16 * 15 - 30):k]:
        q = x[0] // 900_000
        if cur is None or cur[0] != q:
            cur = [q, x[1], x[2], x[3], x[4]]
            buckets.append(cur)
        else:
            cur[2], cur[3], cur[4] = max(cur[2], x[2]), min(cur[3], x[3]), x[4]
    bs = buckets[:-1][-15:]
    trs = [max(h - l, abs(h - pc[4]), abs(l - pc[4])) for pc, (_, _, h, l, _) in zip(bs, bs[1:])]
    return sum(trs) / len(trs) if trs else 0.0


def setups(s: Sess, side: str, c: Cfg2, start: int | None = None) -> list[dict]:
    b, out = s.b, []
    hi, lo = s.box[c.box]
    w1 = s.w1[c.win]
    t_end = b[w1][0] if w1 < len(b) else 10**15
    swept, ext, ext_i = False, 0.0, 0
    i = s.w0 if start is None else max(s.w0, start)
    while i < w1:
        h, l, cl = b[i][2], b[i][3], b[i][4]
        if not swept:
            if (side == "sell" and h > hi) or (side == "buy" and l < lo):
                swept, ext, ext_i = True, (h if side == "sell" else l), i
            i += 1
            continue
        if (side == "sell" and h > ext) or (side == "buy" and l < ext):
            ext, ext_i = (h if side == "sell" else l), i
        j = next((k for k in range(min(ext_i, i - c.swing), c.swing - 1, -1) if swing(b, k, side, c.swing)), None)
        if j is None or not ((side == "sell" and cl < b[j][3]) or (side == "buy" and cl > b[j][2])) or \
                (c.reclaim and not ((side == "sell" and cl < hi) or (side == "buy" and cl > lo))):
            i += 1
            continue
        fvg = None
        rng = [i - 1] if c.fvg == "shift" else range(min(i + 1, len(b) - 1) - 2, ext_i - 1, -1)
        for a in rng:
            if a < 0 or a + 2 >= len(b):
                continue
            if side == "sell" and b[a][3] > b[a + 2][2]:
                fvg = (b[a + 2][2], b[a][3], a + 2)
                break
            if side == "buy" and b[a][2] < b[a + 2][3]:
                fvg = (b[a][2], b[a + 2][3], a + 2)
                break
        nxt = i + 1
        if fvg:
            g0, g1, known = fvg
            near, far = (g0, g1) if side == "sell" else (g1, g0)
            limit = {"edge": near, "middle": (g0 + g1) / 2, "far": far}[c.entry]
            start = max(known, i) + 1
            if start < len(b):
                t_stop = b[start][0] + c.wait * MIN
                k = start
                while k < len(b) and b[k][0] < t_stop and b[k][0] < t_end:
                    if (side == "sell" and b[k][2] >= limit) or (side == "buy" and b[k][3] <= limit):
                        out.append({"side": side, "fill_i": k, "entry": limit, "ext": ext})
                        break
                    k += 1
                nxt = max(nxt, k)
        swept = False
        i = nxt
    return out


def manage(s: Sess, side, entry, risk, k, c: Cfg2, slip, fee, rr=None) -> dict:
    b = s.b
    sg = 1 if side == "buy" else -1
    sl, tp = entry - sg * risk, entry + sg * (rr or c.rr) * risk
    be_px = entry if c.be_lock is None else entry + sg * (slip + 2 * fee * entry + c.be_lock * risk)
    be_on = False
    t_exit = s.t_exit[c.win]
    px = why = None
    if (side == "buy" and b[k][3] <= sl) or (side == "sell" and b[k][2] >= sl):
        px, why = sl - sg * slip, "sl"
    m = k + 1
    while px is None and m < len(b):
        o, h, l = b[m][1], b[m][2], b[m][3]
        if b[m][0] >= t_exit:
            px, why = o - sg * slip, "time"
            break
        st = be_px if be_on else sl
        if (side == "buy" and l <= st) or (side == "sell" and h >= st):
            px, why = (min(o, st) if side == "buy" else max(o, st)) - sg * slip, ("be" if be_on else "sl")
            break
        if (side == "buy" and h >= tp) or (side == "sell" and l <= tp):
            px, why = tp, "tp"
            break
        if c.be and ((side == "buy" and h >= entry + risk) or (side == "sell" and l <= entry - risk)):
            be_on = True
        m += 1
    if px is None:
        px, why = b[-1][4] - sg * slip, "time"
    return {"r": (sg * (px - entry) - fee * (entry + px)) / risk, "why": why, "exit": px, "exit_i": m}


def trade(s: Sess, c: Cfg2, fee, slip, buf, ema=None, gate=None, start=None) -> dict | None:
    if s.box[c.box] is None or s.w0 >= s.w1[c.win]:
        return None
    if c.reentry and start is None:
        first = trade(s, replace(c, reentry=False), fee, slip, buf, ema, gate)
        if first and first["why"] == "sl" and first.get("exit_i") is not None:
            second = trade(s, replace(c, reentry=False), fee, slip, buf, ema, gate, start=first["exit_i"] + 1)
            if second:
                first = first | {"r": first["r"] + second["r"], "second": second["r"]}
        return first
    cands = []
    hi_box, lo_box = s.box[c.box]
    for side in ("sell", "buy"):
        for st in setups(s, side, c, start):
            base = abs((st["ext"] + buf if side == "sell" else st["ext"] - buf) - st["entry"])
            extra = c.sl_atr * atr15(s.b, st["fill_i"]) if c.sl_atr else 0.0
            sl = st["ext"] + buf + extra if side == "sell" else st["ext"] - buf - extra
            risk = abs(sl - st["entry"])
            if risk <= 0 or risk < c.min_x * (2 * fee * st["entry"] + slip):
                continue
            if c.trend and ema is not None:
                e = ema(s.b[st["fill_i"]][0])
                if e is None or (side == "sell" and st["entry"] >= e) or (side == "buy" and st["entry"] <= e):
                    continue
            if gate is not None and not gate(side, s.b[st["fill_i"]][0]):
                continue
            rr = (3.0 * base / risk) if c.tp_orig else None
            if c.tp == "box":
                tgt = lo_box if side == "sell" else hi_box
                rr = (st["entry"] - tgt) / risk if side == "sell" else (tgt - st["entry"]) / risk
                if rr < 1.0:
                    continue
            cands.append(st | {"risk": risk, "rr": rr})
            break
    if not cands:
        return None
    st = min(cands, key=lambda x: (x["fill_i"], x["side"] != "sell"))
    return st | manage(s, st["side"], st["entry"], st["risk"], st["fill_i"], c, slip, fee, st["rr"]) | {"day": s.d.isoformat()}


def ema200_15m(bars):
    """Last closed 15M candle's EMA 200 at a time (market-hours candles, closes of 15M buckets)."""
    closes, ts = [], []
    cur = None
    for t, o, h, l, c in bars:
        k = t // 900_000
        if k != cur:
            if cur is not None:
                ts.append((cur + 1) * 900_000)
                closes.append(last)
            cur = k
        last = c
    vals, e, a = [], None, 2 / 201
    for i, c in enumerate(closes):
        e = c if e is None else e + a * (c - e)
        vals.append(e if i >= 199 else None)

    def at(t_ms: int):
        i = bisect_right(ts, t_ms) - 1
        return vals[i] if i >= 0 else None
    return at
