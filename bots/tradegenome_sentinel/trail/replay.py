"""Replay the trail styles (64_TRAILING_SL.md) on every past rule trade since 2026-01-09: the same entries, first SLs
and costs as each rule's own record, then the stop managed by each style in trail/styles.py, minute by minute.

Read-only on every strategy. Fills: the stop fills at the SL, or at the open when a minute opens past it; when the SL and
the target are inside the same minute, the SL is taken (the worse case). Written to storage/bot-sentinel/trail/replay.json.

    python -m bots.tradegenome_sentinel.trail replay
"""
from __future__ import annotations

import bisect
import json
import time
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import ema5, emabuy, ngfvg, store, trend200
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import candles, rule_stops
from bots.tradegenome_sentinel.trail import styles

OUT = native.STORAGE / "trail" / "replay.json"
MIN = 60_000
Q = 15 * MIN
SPLIT = datetime(2026, 6, 1, tzinfo=UTC)  # first half / second half, to see if a result holds in both
PLAN = {"xau": ("ema5", "emabuy", "trend200"), "xag": ("ema5",), "natgas": ("ngfvg",), "cl": ("ngfvg", "ema5")}
RULE_NAMES = {"ema5": "EMA5", "emabuy": "EMA buy 15M", "ngfvg": "FVG after CHoCH", "trend200": "EMA200 trendline F1"}


def _minutes(market: str, now_ms: int) -> dict:
    m = candles.minutes(market, int(rule_stops.SINCE.timestamp() * 1000), now_ms)
    return {t: tuple(float(x) for x in v[:4]) for t, v in m.items()}


def rule_rows(market: str, engine: str, now_ms: int) -> list[dict]:
    m = rule_stops._minutes(market, now_ms)
    saved = rule_stops._settings(market)
    days = (now_ms - int(rule_stops.SINCE.timestamp() * 1000)) // 86_400_000 + 1
    if engine == "ema5":
        rows = ema5.past(m, ema5.settings_of(saved.get("ema5"), market), days, market)["setups"]
    elif engine == "emabuy":
        rows = emabuy.past(m, emabuy.settings_of(saved.get("emabuy")), days)["setups"]
    elif engine == "trend200":
        rows = trend200.past(m)["setups"]
    else:
        rows = ngfvg.for_market(market).past(m)["setups"]
    return [r for r in rows if not r.get("skipped") and r.get("status") in ("win", "loss") and r.get("entry_ms")]


def simulate(keys: list[int], mins: dict, market: str, row: dict, style: str | None, keep_target: bool) -> dict:
    """One trade under one style (None = fixed SL and target, the check that the replay matches the rule)."""
    side, entry, sl = row["side"], float(row["entry"]), float(row["stop"])
    s = 1 if side == "long" else -1
    risk = abs(entry - sl)
    target = float(row["target"]) if keep_target and row.get("target") not in (None, "") else None
    best = entry
    i = bisect.bisect_left(keys, int(row["entry_ms"]) // MIN * MIN)
    exit_px = exit_ms = kind = None
    moves = 0
    for t in keys[i:]:
        o, h, lo, c = mins[t]
        if (s == 1 and lo <= sl) or (s == -1 and h >= sl):
            exit_px, exit_ms, kind = (min(o, sl) if s == 1 else max(o, sl)), t, "stop"
            break
        if target is not None and ((s == 1 and h >= target) or (s == -1 and lo <= target)):
            exit_px, exit_ms, kind = target, t, "target"
            break
        best = max(best, h) if s == 1 else min(best, lo)
        if style:
            bar15 = None
            if (t + MIN) % Q == 0:
                part = [mins[k] for k in keys[bisect.bisect_left(keys, t + MIN - Q):bisect.bisect_right(keys, t)]]
                if part:
                    bar15 = (part[0][0], max(p[1] for p in part), min(p[2] for p in part), part[-1][3])
            new = styles.next_stop(style, market, side, entry, risk, sl, best, c, bar15)
            if new is not None:
                sl, moves = new, moves + 1
    if exit_px is None:
        t = keys[-1]
        exit_px, exit_ms, kind = mins[t][3], t, "open"
    gross_rule = s * (float(row["exit"]) - entry)
    cost = gross_rule - float(row["net_pts"])
    net = s * (exit_px - entry) - cost
    return {"net": net, "r": net / risk if risk else 0.0, "exit_ms": exit_ms, "kind": kind, "moves": moves,
            "hold_min": (exit_ms - int(row["entry_ms"])) // MIN}


def simulate_book(keys: list[int], mins: dict, market: str, row: dict, style: str, book_r: float = 1.0, frac: float = 0.5) -> dict:
    """Book `frac` of the position at +book_r R (filled at that level), then the SL of the rest goes to entry and `style`
    trails it with no target. Before the booking, the rule's first SL stands. Costs: the rule's own cost per unit."""
    side, entry, sl = row["side"], float(row["entry"]), float(row["stop"])
    s = 1 if side == "long" else -1
    risk = abs(entry - sl)
    level = entry + s * book_r * risk
    booked = None
    best = entry
    i = bisect.bisect_left(keys, int(row["entry_ms"]) // MIN * MIN)
    exit_px = exit_ms = kind = None
    moves = 0
    for t in keys[i:]:
        o, h, lo, c = mins[t]
        if (s == 1 and lo <= sl) or (s == -1 and h >= sl):
            exit_px, exit_ms, kind = (min(o, sl) if s == 1 else max(o, sl)), t, "stop"
            break
        if booked is None and ((s == 1 and h >= level) or (s == -1 and lo <= level)):
            booked, sl = level, entry  # half off at the level; the rest can no longer lose (before costs)
        best = max(best, h) if s == 1 else min(best, lo)
        if booked is not None:
            bar15 = None
            if (t + MIN) % Q == 0:
                part = [mins[k] for k in keys[bisect.bisect_left(keys, t + MIN - Q):bisect.bisect_right(keys, t)]]
                if part:
                    bar15 = (part[0][0], max(p[1] for p in part), min(p[2] for p in part), part[-1][3])
            new = styles.next_stop(style, market, side, entry, risk, sl, best, c, bar15, None, book_r)
            if new is not None:
                sl, moves = new, moves + 1
    if exit_px is None:
        t = keys[-1]
        exit_px, exit_ms, kind = mins[t][3], t, "open"
    cost = s * (float(row["exit"]) - entry) - float(row["net_pts"])
    rest = s * (exit_px - entry)
    gross = frac * s * (booked - entry) + (1 - frac) * rest if booked is not None else rest
    net = gross - cost
    return {"net": net, "r": net / risk if risk else 0.0, "exit_ms": exit_ms, "kind": kind, "moves": moves,
            "booked": booked is not None, "hold_min": (exit_ms - int(row["entry_ms"])) // MIN}


def stats(nets: list[float], rs: list[float], qty: float) -> dict:
    if not nets:
        return {"n": 0}
    eq = peak = dd = 0.0
    for x in nets:
        eq += x
        peak = max(peak, eq)
        dd = min(dd, eq - peak)
    wins = [x for x in nets if x > 0]
    losses = [-x for x in nets if x <= 0]
    return {"n": len(nets), "win_pct": round(100 * len(wins) / len(nets), 1), "net_pts": round(sum(nets), 4),
            "avg_r": round(sum(rs) / len(rs), 3), "usd": round(sum(nets) * qty, 2), "max_dd_usd": round(dd * qty, 2),
            "pf": round(sum(wins) / sum(losses), 2) if losses and sum(losses) else None}


def run(now_ms: int | None = None, log=print) -> dict:
    now_ms = now_ms or int(time.time() * 1000)
    out = {"computed_ms": now_ms, "since": rule_stops.SINCE.date().isoformat(), "split": SPLIT.date().isoformat(), "rules": {}}
    split_ms = int(SPLIT.timestamp() * 1000)
    for market, engines in PLAN.items():
        mins = _minutes(market, now_ms)
        if not mins:
            continue
        keys = sorted(mins)
        for engine in engines:
            rows = rule_rows(market, engine, now_ms)
            if not rows:
                continue
            qty = next((abs(float(r["net_usd"]) / float(r["net_pts"])) for r in rows if float(r.get("net_pts") or 0)), 1.0)
            risk = {id(r): abs(float(r["entry"]) - float(r["stop"])) for r in rows}
            variants = {"rule": [(float(r["net_pts"]), float(r["net_pts"]) / risk[id(r)], r) for r in rows]}
            for style in (None, "rsteps", "candle", "distance"):
                for keep in (True, False):
                    if style is None and not keep:
                        continue
                    name = ("fixed" if style is None else style) + ("" if keep else "_notarget")
                    variants[name] = []
                    for r in rows:
                        sim = simulate(keys, mins, market, r, style, keep)
                        variants[name].append((sim["net"], sim["r"], r))
            for style in ("candle", "rsteps"):
                name = f"book50_{style}"
                variants[name] = []
                for r in rows:
                    sim = simulate_book(keys, mins, market, r, style)
                    variants[name].append((sim["net"], sim["r"], r))
            res = {}
            for name, v in variants.items():
                res[name] = {"all": stats([x[0] for x in v], [x[1] for x in v], qty),
                             "h1": stats([x[0] for x in v if int(x[2]["entry_ms"]) < split_ms], [x[1] for x in v if int(x[2]["entry_ms"]) < split_ms], qty),
                             "h2": stats([x[0] for x in v if int(x[2]["entry_ms"]) >= split_ms], [x[1] for x in v if int(x[2]["entry_ms"]) >= split_ms], qty)}
            out["rules"][f"{market}:{engine}"] = {"market": market, "engine": engine, "label": RULE_NAMES[engine], "qty": qty, "results": res}
            log(f"{market}:{engine} n={len(rows)} done")
    return out


def save(data: dict) -> None:
    store._write(OUT, data)


def load() -> dict:
    try:
        return json.loads(OUT.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}
