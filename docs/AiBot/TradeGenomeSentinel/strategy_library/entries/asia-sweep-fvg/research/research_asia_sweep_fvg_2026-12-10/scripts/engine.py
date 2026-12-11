"""Rule 0.1 of PREREGISTRATION.md as pure functions: sessions -> candidate setups -> one trade a day -> managed result."""
from __future__ import annotations

from bisect import bisect_left
from dataclasses import dataclass
from datetime import date, datetime, time, timedelta

from load import NY

MIN = 60_000


@dataclass(frozen=True)
class Cfg:
    entry: str = "edge"  # edge | middle
    wait: int = 5  # minutes the limit lives
    be: bool = True  # break-even at +1R
    rr: float = 3.0
    min_cost_x: float = 3.0


def ny_ms(d: date, hh: int, mm: int = 0, days: int = 0) -> int:
    return int(datetime.combine(d + timedelta(days=days), time(hh, mm), NY).timestamp() * 1000)


class Session:
    """One Asia session: market-hours 1M candles from 16:00 NY on day d to 04:00 NY the next day."""

    def __init__(self, bars, d: date):
        self.d = d
        self.t0, self.t_win, self.t_end, self.t_exit = ny_ms(d, 16), ny_ms(d, 20), ny_ms(d, 0, days=1), ny_ms(d, 4, days=1)
        ts = [b[0] for b in bars]
        a, z = bisect_left(ts, self.t0), bisect_left(ts, self.t_exit + MIN)
        self.b = bars[a:z]
        self.t = [x[0] for x in self.b]
        box = [x for x in self.b if x[0] < self.t_win]
        self.ok = len(box) >= 150
        self.hi = max(x[2] for x in box) if box else None
        self.lo = min(x[3] for x in box) if box else None
        self.w0 = bisect_left(self.t, self.t_win)
        self.w1 = bisect_left(self.t, self.t_end)


def _swing(b, j: int, side: str) -> bool:
    """Sell side looks for swing lows (the level a shift closes below); buy side for swing highs."""
    if j < 2 or j + 2 >= len(b):
        return False
    if side == "sell":
        v = b[j][3]
        return v < b[j - 1][3] and v < b[j - 2][3] and v <= b[j + 1][3] and v <= b[j + 2][3]
    v = b[j][2]
    return v > b[j - 1][2] and v > b[j - 2][2] and v >= b[j + 1][2] and v >= b[j + 2][2]


def setups(s: Session, side: str, cfg: Cfg) -> list[dict]:
    """Every armed limit of one side in the window: sweep -> shift -> FVG -> limit (not yet filled)."""
    b, out = s.b, []
    swept, ext, ext_i = False, 0.0, 0
    i = s.w0
    while i < s.w1:
        h, lo, c = b[i][2], b[i][3], b[i][4]
        if not swept:
            if (side == "sell" and h > s.hi) or (side == "buy" and lo < s.lo):
                swept, ext, ext_i = True, (h if side == "sell" else lo), i
            i += 1
            continue
        if (side == "sell" and h > ext) or (side == "buy" and lo < ext):
            ext, ext_i = (h if side == "sell" else lo), i
        j = next((k for k in range(min(ext_i, i - 2), 1, -1) if _swing(b, k, side)), None)
        shifted = j is not None and ((side == "sell" and c < b[j][3]) or (side == "buy" and c > b[j][2]))
        if not shifted:
            i += 1
            continue
        fvg = None
        for a in range(min(i + 1, len(b) - 1) - 2, ext_i - 1, -1):
            if side == "sell" and b[a][3] > b[a + 2][2]:
                fvg = (b[a + 2][2], b[a][3], a + 2)
                break
            if side == "buy" and b[a][2] < b[a + 2][3]:
                fvg = (b[a][2], b[a + 2][3], a + 2)
                break
        nxt = i + 1
        if fvg:
            lo_g, hi_g, known = fvg
            near = lo_g if side == "sell" else hi_g
            limit = near if cfg.entry == "edge" else (lo_g + hi_g) / 2
            start = max(known, i) + 1
            if start < len(b):
                t_stop = b[start][0] + cfg.wait * MIN
                k = start
                while k < len(b) and b[k][0] < t_stop and b[k][0] < s.t_end:
                    if (side == "sell" and b[k][2] >= limit) or (side == "buy" and b[k][3] <= limit):
                        out.append({"side": side, "fill_i": k, "entry": limit, "ext": ext, "shift_i": i,
                                    "fvg": (lo_g, hi_g), "sweep_i": ext_i})
                        break
                    k += 1
                nxt = max(nxt, k)
        swept = False
        i = nxt
    return out


def manage(s: Session, side: str, entry: float, risk: float, k: int, cfg: Cfg, slip: float, fee: float) -> dict:
    b = s.b
    sgn = 1 if side == "buy" else -1
    sl, tp = entry - sgn * risk, entry + sgn * cfg.rr * risk
    be_on, be_hit = False, False
    exit_px, why, ei = None, None, None
    h, lo = b[k][2], b[k][3]
    if (side == "buy" and lo <= sl) or (side == "sell" and h >= sl):
        exit_px, why, ei = sl - sgn * slip, "sl", k
    m = k + 1
    while exit_px is None and m < len(b):
        o, h, lo = b[m][1], b[m][2], b[m][3]
        if b[m][0] >= s.t_exit:
            exit_px, why, ei = o - sgn * slip, "time", m
            break
        stop = entry if be_on else sl
        if (side == "buy" and lo <= stop) or (side == "sell" and h >= stop):
            px = min(o, stop) if side == "buy" else max(o, stop)
            exit_px, why, ei = px - sgn * slip, ("be" if be_on else "sl"), m
            break
        if (side == "buy" and h >= tp) or (side == "sell" and lo <= tp):
            exit_px, why, ei = tp, "tp", m
            break
        if cfg.be and not be_on and ((side == "buy" and h >= entry + risk) or (side == "sell" and lo <= entry - risk)):
            be_on = be_hit = True
        m += 1
    if exit_px is None:
        exit_px, why, ei = b[-1][4] - sgn * slip, "time", len(b) - 1
    gross = sgn * (exit_px - entry)
    fees = fee * (entry + exit_px)
    return {"exit": exit_px, "why": why, "exit_i": ei, "gross": gross, "fees": fees, "r": (gross - fees) / risk,
            "gross_r": (sgn * (exit_px - entry)) / risk, "be_armed": be_hit, "hold_min": (b[ei][0] - b[k][0]) / MIN}


def trade(s: Session, cfg: Cfg, fee: float, slip: float, buf: float) -> dict | None:
    """The day's one trade: the earliest filled setup of either side that passes the minimum stop."""
    if not s.ok or s.w0 >= s.w1:
        return None
    cands = []
    for side in ("sell", "buy"):
        for st in setups(s, side, cfg):
            sl = st["ext"] + buf if side == "sell" else st["ext"] - buf
            risk = abs(sl - st["entry"])
            cost = 2 * fee * st["entry"] + slip
            if risk <= 0 or risk < cfg.min_cost_x * cost:
                continue
            cands.append(st | {"risk": risk})
            break
    if not cands:
        return None
    st = min(cands, key=lambda x: (x["fill_i"], x["side"] != "sell"))
    res = manage(s, st["side"], st["entry"], st["risk"], st["fill_i"], cfg, slip, fee)
    return st | res | {"day": s.d.isoformat(), "fill_ms": s.b[st["fill_i"]][0]}
