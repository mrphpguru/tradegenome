"""What a market did around a release (62_NEWS_RISK.md §10, §14), and the shocks scan. Measurement only: timing and
size are recorded, cause is never claimed. Every number comes from the exact minutes hashed in `candles_sha256`."""
from __future__ import annotations

import hashlib
import json
import statistics

from bots.tradegenome_sentinel.news import candles

METHOD_VERSION = "react-1.0"
SHOCK_VERSION = "shock-1.0"
MINUTE = candles.MINUTE
WAIT_AFTER_MS = 31 * MINUTE  # measured once T+30 has closed


def _sha(m: dict) -> str:
    return hashlib.sha256(json.dumps(sorted(m.items()), separators=(",", ":")).encode()).hexdigest()


def measure(market: str, release_ms: int, m: dict | None = None) -> dict | None:
    """None when the minutes around the release are not all recorded (a gap is never filled in)."""
    if m is None:
        m = candles.minutes(market, release_ms - 61 * MINUTE, release_ms + 31 * MINUTE)
    need = [release_ms + i * MINUTE for i in (-6, -1, 0, 1, 2, 3, 4, 30)]
    if any(t not in m for t in need):
        return None
    base = [m[t] for t in range(release_ms - 60 * MINUTE, release_ms, MINUTE) if t in m]
    if len(base) < 30:
        return None
    med_rng = statistics.median(b[1] - b[2] for b in base) or 1e-9
    med_vol = statistics.median(b[4] for b in base)
    first = m[release_ms]
    win = [(t, m[t]) for t in range(release_ms, release_ms + 5 * MINUTE, MINUTE) if t in m]
    tmax, bmax = max(win, key=lambda x: x[1][1] - x[1][2])
    rng = bmax[1] - bmax[2]
    direction = 1 if bmax[3] > bmax[0] else -1 if bmax[3] < bmax[0] else 0
    prev = m[release_ms - MINUTE]
    back = next((t for t in range(release_ms + MINUTE, release_ms + 31 * MINUTE, MINUTE)
                 if t in m and prev[2] <= m[t][3] <= prev[1]), None)
    used = {t: v for t, v in m.items() if release_ms - 60 * MINUTE <= t <= release_ms + 30 * MINUTE}
    return {"market": market, "release_ms": release_ms,
            "pre5_pts": round(m[release_ms - MINUTE][3] - m[release_ms - 6 * MINUTE][3], 6),
            "first_open": first[0], "first_high": first[1], "first_low": first[2], "first_close": first[3],
            "max_1m_range_pts": round(rng, 6), "max_1m_at_ms": tmax, "direction": direction,
            "range_x": round(rng / med_rng, 2), "volume_x": round(bmax[4] / med_vol, 2) if med_vol > 0 else None,
            "move_30m_pts": round(m[release_ms + 30 * MINUTE][3] - first[0], 6), "back_inside_ms": back,
            "candles_sha256": _sha(used), "method_version": METHOD_VERSION}


def shocks(market: str, start_ms: int, end_ms: int, min_pct: float = 0.004, min_x: float = 6.0) -> list[dict]:
    """The research rule (62 §5): a minute whose range is >= 0.4 % of price and >= 6x the prior 60-minute median."""
    m = candles.minutes(market, start_ms - 61 * MINUTE, end_ms)
    ts = sorted(m)
    out = []
    for i, t in enumerate(ts):
        if t < start_ms or i < 60:
            continue
        o, h, lo, c, v = m[t]
        prior = [m[x] for x in ts[i - 60:i]]
        med = statistics.median(p[1] - p[2] for p in prior) or 1e-9
        rng = h - lo
        if o and rng / o >= min_pct and rng >= min_x * med:
            mv = statistics.median(p[4] for p in prior)
            out.append({"market": market, "shock_ms": t, "range_pts": round(rng, 6), "range_x": round(rng / med, 2),
                        "volume_x": round(v / mv, 2) if mv > 0 else None, "net_pts": round(c - o, 6)})
    return out


def attribute(shock_ms: int, releases: list[tuple[str, int]]) -> tuple[str | None, int | None, str]:
    """(event_key, offset seconds, at_release | near | none). at_release: 0..+3 min after a scheduled release."""
    best = min(releases, key=lambda r: abs(shock_ms - r[1]), default=None)
    if best is None:
        return None, None, "none"
    off = (shock_ms - best[1]) // 1000
    if 0 <= off <= 180:
        return best[0], off, "at_release"
    if abs(off) <= 1800:
        return best[0], off, "near"
    return None, None, "none"


def stats(rows: list[dict]) -> dict:
    """n, median and max of the biggest 1-minute range: what the warning messages quote."""
    xs = [float(r["max_1m_range_pts"]) for r in rows]
    if not xs:
        return {"n": 0}
    top = max(rows, key=lambda r: float(r["max_1m_range_pts"]))
    return {"n": len(xs), "median": statistics.median(xs), "max": max(xs), "max_ms": int(top["release_ms"])}


EXC_VERSION = "exc-1.0"


def excursion(market: str, release_ms: int, m: dict | None = None) -> dict | None:
    """From the close of the minute before the release (ref): the largest move down and up within 1 and 5 minutes,
    and the 31-minute path (low, high, close) from the release minute, so any stop distance can be checked later.
    None when a minute of the 31 is missing."""
    if m is None:
        m = candles.minutes(market, release_ms - MINUTE, release_ms + 31 * MINUTE)
    ts = [release_ms + i * MINUTE for i in range(31)]
    if release_ms - MINUTE not in m or any(t not in m for t in ts):
        return None
    ref = m[release_ms - MINUTE][3]
    path = [[m[t][2], m[t][1], m[t][3]] for t in ts]
    lo1, hi1 = path[0][0], path[0][1]
    lo5, hi5 = min(p[0] for p in path[:5]), max(p[1] for p in path[:5])
    return {"market": market, "release_ms": release_ms, "ref_close": ref,
            "down_1m": round(max(0.0, ref - lo1), 6), "up_1m": round(max(0.0, hi1 - ref), 6),
            "down_5m": round(max(0.0, ref - lo5), 6), "up_5m": round(max(0.0, hi5 - ref), 6),
            "path": path, "method_version": EXC_VERSION}


def stop_hit(exc: dict, side: str, stop: float, minutes: int = 5) -> tuple[int | None, int | None]:
    """For a stop `stop` points from the release price: (minute the stop was reached within `minutes`, minute price
    closed back past it afterwards within 30), or (None, None). Minute 0 is the release minute."""
    ref, path = float(exc["ref_close"]), exc["path"]
    level = ref - stop if side == "long" else ref + stop
    hit = next((i for i, (lo, hi, _) in enumerate(path[:minutes]) if (lo <= level if side == "long" else hi >= level)), None)
    if hit is None:
        return None, None
    back = next((i for i in range(hit + 1, len(path)) if (path[i][2] > level if side == "long" else path[i][2] < level)), None)
    return hit, back


def level_hit(exc: dict, side: str, level: float) -> tuple[int | None, int | None]:
    """The same, for an absolute SL price (the review of a real trade)."""
    ref = float(exc["ref_close"])
    dist = (ref - level) if side == "long" else (level - ref)
    if dist <= 0:
        return 0, None
    return stop_hit(exc, side, dist, minutes=31)
