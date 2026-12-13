"""London open pullback continuation 0.1 (backtest queue request #1; doc 113).

Source: Tradesharpe, "I Use This Entry Strategy Almost Every London Session! (Live Trade)", youtu.be/ci24AdpcRaA, read
from a summary the owner supplied (13 Dec 2026); the exact numbers were fixed before any test (coordinator's rule sheet)
and the creator can correct them (a correction is a new version). All times Europe/London, summer time followed.

  Asia trend    15M bars 03:00-07:00, 3-bar swing points: up = last two swing highs rising AND last two swing lows
                rising AND the 07:00 close above the 03:00 open; down = mirror; anything else = range, no trade.
  Pullback      07:00-08:00 price moves against the trend by >= 25 % of the 03:00-07:00 range without a new trend
                extreme (down: 07-08 high - Asia low >= 0.25 x range and no low below the Asia low).
  Confirmation  08:00-09:00: the first 15M candle that closes in the trend direction together with its 30M candle
                (the 15M candle that ends the 30M one, both in the trend direction).
  Entry         stop order at the confirmation candle's high (buy) / low (sell), valid for the next two 15M candles.
  Stop          the confirmation candle's low (buy) / high (sell).
  Target        1R (the creator's stated minimum).
  Exit          10:00 London at the open of that minute if neither stop nor target was hit.
Fill: the level, or the minute's open when it opened beyond it; stop and target in one minute count as the stop (the
entry minute too). Fees and slippage are the bench's (strategies/bench.py), not this module's.

Settings for the 'still fails if' variants: target "far" (the Asia window extreme), confirm_until "10:00" (exit then
11:00), tfs (30, 60) (30M + 1H agreement).
"""
from __future__ import annotations

from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo

LDN = ZoneInfo("Europe/London")
MIN = 60_000
DEFAULTS = {"target": "1R", "confirm_until": "09:00", "exit": "10:00", "tfs": (15, 30), "pullback": 0.25}


def settings_of(s: dict | None = None) -> dict:
    out = {**DEFAULTS, **(s or {})}
    if out["confirm_until"] == "10:00" and "exit" not in (s or {}):
        out["exit"] = "11:00"
    return out


def at(d: date, hhmm: str) -> int:
    h, m = (int(x) for x in hhmm.split(":"))
    return int(datetime(d.year, d.month, d.day, h, m, tzinfo=LDN).timestamp() * 1000)


def candle(f: dict, lo: int, minutes_: int, need: float = 0.6):
    """(open, high, low, close) of the minutes in [lo, lo + minutes_), or None when under `need` of them exist."""
    rows = [f[t] for t in range(lo, lo + minutes_ * MIN, MIN) if t in f]
    if len(rows) < need * minutes_:
        return None
    return rows[0][0], max(r[1] for r in rows), min(r[2] for r in rows), rows[-1][3]


def trend(bars: list[tuple]) -> int:
    """+1 up, -1 down, 0 range, from 3-bar swing points of the Asia window's 15M bars."""
    sh = [bars[i][1] for i in range(1, len(bars) - 1) if bars[i][1] > bars[i - 1][1] and bars[i][1] > bars[i + 1][1]]
    sl = [bars[i][2] for i in range(1, len(bars) - 1) if bars[i][2] < bars[i - 1][2] and bars[i][2] < bars[i + 1][2]]
    if len(sh) < 2 or len(sl) < 2:
        return 0
    if sh[-1] > sh[-2] and sl[-1] > sl[-2] and bars[-1][3] > bars[0][0]:
        return 1
    if sh[-1] < sh[-2] and sl[-1] < sl[-2] and bars[-1][3] < bars[0][0]:
        return -1
    return 0


def day(f: dict, d: date, s: dict) -> dict | None:
    a3, a7, a8 = at(d, "03:00"), at(d, "07:00"), at(d, "08:00")
    asia = [candle(f, a3 + i * 15 * MIN, 15) for i in range(16)]
    if any(b is None for b in asia):
        return None
    sg = trend(asia)
    if sg == 0:
        return None
    hi, lo = max(b[1] for b in asia), min(b[2] for b in asia)
    rng = hi - lo
    pb = candle(f, a7, 60)
    if pb is None or rng <= 0:
        return None
    if sg == -1 and (pb[1] - lo < s["pullback"] * rng or pb[2] < lo):
        return None
    if sg == 1 and (hi - pb[2] < s["pullback"] * rng or pb[1] > hi):
        return None
    small, big = s["tfs"]
    until = at(d, s["confirm_until"])
    conf, t_conf = None, None
    t = a8
    while t + big * MIN <= until:  # the small candle that ends each big candle: they close together
        c_small, c_big = candle(f, t + (big - small) * MIN, small), candle(f, t, big)
        if c_small and c_big and (c_small[3] - c_small[0]) * sg > 0 and (c_big[3] - c_big[0]) * sg > 0:
            conf, t_conf = c_small, t + big * MIN
            break
        t += big * MIN
    if conf is None:
        return None
    entry = conf[1] if sg == 1 else conf[2]
    stop = conf[2] if sg == 1 else conf[1]
    risk = abs(entry - stop)
    if risk <= 0:
        return None
    target = entry + sg * risk if s["target"] == "1R" else (hi if sg == 1 else lo)
    if (target - entry) * sg <= 0:
        return None
    t_exit = at(d, s["exit"])
    filled, t = None, t_conf
    while t < t_conf + 30 * MIN and t < t_exit:
        b = f.get(t)
        if b and ((b[1] >= entry) if sg == 1 else (b[2] <= entry)):
            filled = (t, max(entry, b[0]) if sg == 1 else min(entry, b[0]))
            break
        t += MIN
    if filled is None:
        return None
    t_in, px = filled
    t, out = t_in, None
    while t < t_exit:
        b = f.get(t)
        if b:
            if (b[2] <= stop) if sg == 1 else (b[1] >= stop):
                gap = b[0] if t != t_in and (b[0] - stop) * sg < 0 else stop  # opened beyond the stop: out at the open
                out = (t, gap, "stop")
                break
            if (b[1] >= target) if sg == 1 else (b[2] <= target):
                out = (t, target, "target")
                break
        t += MIN
    if out is None:
        last = max((x for x in range(t_in, t_exit, MIN) if x in f), default=t_in)
        b = f.get(t_exit) or f[last]
        out = (t_exit if t_exit in f else last, b[0] if t_exit in f else b[3], "time")
    t_out, xp, kind = out
    gross = (xp - px) * sg
    return {"side": "long" if sg == 1 else "short", "entry_ms": t_in, "exit_ms": t_out + MIN, "conf_ms": t_conf,
            "entry": f"{px:.4f}", "stop": f"{stop:.4f}", "target": f"{target:.4f}", "exit": f"{xp:.4f}",
            "exit_kind": kind, "status": "win" if gross > 0 else "loss", "net_pts": f"{gross:.4f}", "skipped": False}


def past(minutes: dict, since_ms: int | None = None, market: str | None = None, s: dict | None = None) -> dict:
    """Every London day's trade on the given minutes (Monday to Friday)."""
    if not minutes:
        return {"setups": []}
    s = settings_of(s)
    f = {int(t): tuple(float(x) for x in v) for t, v in minutes.items()}
    first = datetime.fromtimestamp(max(min(f), since_ms or 0) / 1000, LDN).date()
    last = datetime.fromtimestamp(max(f) / 1000, LDN).date()
    out, d = [], first
    while d <= last:
        if d.weekday() < 5:
            x = day(f, d, s)
            if x:
                out.append(x)
        d += timedelta(days=1)
    return {"setups": out}
