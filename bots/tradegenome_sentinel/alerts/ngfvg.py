"""Natural gas FVG after CHoCH, live signals of rule A (58_NATGAS_FVG_AFTER_CHOCH_PAPER_SPEC.md). Read-only, no orders: the trader places the orders.

Rule A: every 15M CHoCH (struct-0.1), the first valid 3M FVG after it, a limit at its middle, first touch from 18:00 to before 23:00 IST,
stop 1 tick beyond the start of the move, target 1R, one trade at a time. Rule B's test is only noted on the message.

Pure functions; the alert loop (alerts/__main__.py pass_ngfvg) owns state and messages. Each pass recomputes from the recorded minutes, so it
restarts cleanly. Parity with research_natgas_choch_2026-11-04/scripts/paper_daily.py is proved by tests/test_sentinel_ngfvg.py.
"""
from __future__ import annotations

import math
from bisect import bisect_left, bisect_right
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

DAY = 86_400_000
M3, M15 = 180_000, 900_000
TICK, FEE = 0.001, 0.000118
HORIZON, MIN_STOP = 14_400, 5
OPEN_AFTER, CLOSE_AFTER = 45_000_000, 63_000_000  # 18:00 and 23:00 IST, from the CoinDCX day's start at 05:30 IST
NAME = "FVG after CHoCH"
VERSION = "A"
WINDOW_DAYS = 21  # recorded days read: the structure settles well inside this
QTY = 100


def structure(minutes: dict[int, tuple[Decimal, ...]]):
    """The recorded minutes through the same pipeline as the viewer and the research: (minutes, CHoCH marks, 3M bars, 15M bars)."""
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    from bots.tradegenome_sentinel.state.structure_events import CHOCH, classify

    m1 = {}
    for t, (o, h, lo, c) in minutes.items():
        at = datetime.fromtimestamp(t / 1000, UTC)
        m1[at] = Bar(Timeframe.M1, at, o, h, lo, c, Decimal(1))
    filled, _ = pipeline.fill_no_trade(profile.get("natgas"), m1)
    keys = sorted(filled)
    start, end = keys[0], keys[-1] + timedelta(minutes=1)
    stamp = lambda z: int(z.timestamp() * 1000)
    with definition.active(definition.LQ05):
        ag = {tf: aggregate(filled, tf) for tf in (Timeframe.M3, Timeframe.M15)}
        s3, s15 = build(Timeframe.M3, filled, ag, end, start=start), build(Timeframe.M15, filled, ag, end, start=start)
        events = [e for e in classify(s15) if e.label == CHOCH and e.status == "confirmed" and e.ref_opened_at is not None]
    marks = [{"t": stamp(e.formed_at), "at": stamp(e.confirmed_at), "dir": e.direction, "price": float(e.ref_price), "ref": stamp(e.ref_opened_at)} for e in events]

    def bars(series):
        return {stamp(e.opened_at): (float(e.bar.open), float(e.bar.high), float(e.bar.low), float(e.bar.close)) for e in series.entries if e.bar is not None and e.valid}

    rows = [(stamp(k), float(filled[k].open), float(filled[k].high), float(filled[k].low), float(filled[k].close)) for k in keys]
    return rows, marks, bars(s3), bars(s15)


def blackout(t: int) -> bool:
    from zoneinfo import ZoneInfo

    d = datetime.fromtimestamp(t / 1000, UTC).date()
    if d.weekday() != 3:
        return False
    a = datetime(d.year, d.month, d.day, 10, 15, tzinfo=ZoneInfo("America/New_York")).timestamp() * 1000
    return a <= t < a + 1_800_000


def body_inside(x, b) -> bool:
    return min(x[0], x[3]) >= b[2] and max(x[0], x[3]) <= b[1]


def signals(rows, marks, b3, b15, since: int):
    times = [m[0] for m in rows]
    keys3, keys15 = sorted(b3), sorted(b15)
    out = []
    for m in sorted(marks, key=lambda x: x["at"]):
        if m["at"] <= since:
            continue
        s = 1 if m["dir"] == "up" else -1
        span = keys15[bisect_left(keys15, m["ref"]):bisect_right(keys15, m["t"])]
        if not span or m["t"] not in b15:
            continue
        origin = min(span, key=lambda k: b15[k][2]) if s == 1 else max(span, key=lambda k: b15[k][1])
        level = b15[origin][2] if s == 1 else b15[origin][1]
        if bisect_left(times, m["at"]) >= len(times):
            continue
        day = (m["at"] - 1) // DAY * DAY
        end_i = bisect_left(times, day + DAY)
        cancel = None
        for k in keys15[bisect_right(keys15, m["t"]):bisect_left(keys15, day + DAY)]:
            if (s == 1 and b15[k][3] < level) or (s == -1 and b15[k][3] > level):
                end_i = min(end_i, bisect_left(times, k + M15))
                cancel = k + M15
                break
        end = times[min(end_i, len(times) - 1)]
        fvg = None
        i = bisect_left(keys3, m["at"] - 2 * M3)
        while i < len(keys3) and fvg is None:
            k = keys3[i]
            i += 1
            if k + 3 * M3 > end:
                break
            b, c = b3.get(k + M3), b3.get(k + 2 * M3)
            if b is None or c is None or k + 2 * M3 < m["at"]:
                continue
            a = b3[k]
            low, high = (a[1], c[2]) if s == 1 else (c[1], a[2])
            gap = round((high - low) / TICK)
            if gap < 1 or s * (b[3] - b[0]) <= 0 or (c[1] <= b[1] and c[2] >= b[2]):
                continue
            age = (k + 3 * M3 - m["at"]) / 60000
            fvg = {"gap": gap, "low": low, "high": high, "candle": k + M3, "ready": k + 3 * M3, "rule_b": age <= 30 and (gap >= 5 or (not body_inside(a, b) and not body_inside(c, b)))}
        out.append({"s": s, "at": m["at"], "t": m["t"], "price": m["price"], "level": level, "day": day, "end_i": end_i, "cancel_ms": cancel, "fvg": fvg})
    return out, times


def net(s, entry, px, risk, slip):
    x = px - s * slip
    return (s * (x - entry) - (entry + x) * FEE) / risk


def run(rows, s, i, entry, d):
    risk = d * TICK
    stop, target = round(entry - s * risk, 3), round(entry + s * risk, 3)
    if (s == 1 and rows[i][3] <= stop) or (s == -1 and rows[i][2] >= stop):
        return {"x": i, "px": stop, "kind": "stop", "r": net(s, entry, stop, risk, TICK)}
    z = min(len(rows), i + 1 + HORIZON)
    for j in range(i + 1, z):
        _, o, h, lo, _ = rows[j]
        if (s == 1 and lo <= stop) or (s == -1 and h >= stop):
            px = o if (s == 1 and o <= stop) or (s == -1 and o >= stop) else stop
            return {"x": j, "px": px, "kind": "stop", "r": net(s, entry, px, risk, TICK)}
        if (s == 1 and h >= target) or (s == -1 and lo <= target):
            return {"x": j, "px": target, "kind": "target", "r": net(s, entry, target, risk, 0)}
    if z == len(rows):
        return None
    return {"x": z - 1, "px": rows[z - 1][4], "kind": "time", "r": net(s, entry, rows[z - 1][4], risk, TICK)}


def book(rows, times, sigs) -> list[dict]:
    """One dict per signal, as far as the minutes show: stage waiting (no FVG yet), none, setup, dead, cancelled, skipped, open or closed."""
    out, free = [], -1
    last = times[-1] if times else 0
    for g in sigs:
        s, f = g["s"], g["fvg"]
        open_ms, close_ms = g["day"] + OPEN_AFTER, g["day"] + CLOSE_AFTER
        row = {"key": str(g["at"]), "side": "buy" if s == 1 else "sell", "s": s, "at": g["at"], "t": g["t"], "broke": g["price"], "open_ms": open_ms, "close_ms": close_ms}
        out.append(row)
        over = g["end_i"] < len(times) or last + 60_000 >= g["day"] + DAY
        if f is None:
            row["stage"] = "none" if over else "waiting"
            continue
        m = round((f["low"] + f["high"]) / 2 / TICK, 6)
        entry = round((math.floor(m) if s == 1 else math.ceil(m)) * TICK, 3)
        d = round(s * (entry - round(g["level"] - s * TICK, 3)) / TICK)
        stop = round(entry - s * d * TICK, 3)
        row.update(low=f["low"], high=f["high"], gap=f["gap"], candle=f["candle"], ready=f["ready"], rule_b=f["rule_b"], entry=entry, stop=stop, target=round(entry + s * d * TICK, 3), ticks=d)
        through = round(entry - s * TICK, 3)
        fill = None
        for i in range(bisect_left(times, f["ready"]), g["end_i"]):
            if (rows[i][3] <= through if s == 1 else rows[i][2] >= through) and not blackout(times[i]):
                fill = i
                break
        if fill is None:
            if g["end_i"] < len(times) or last + 60_000 >= close_ms:
                row["stage"], row["cancel_ms"] = "cancelled", g["cancel_ms"] if g["end_i"] < len(times) and g["cancel_ms"] else close_ms
            else:
                row["stage"] = "setup"
            continue
        row["touch_ms"] = times[fill]
        if not open_ms <= times[fill] < close_ms:
            row["stage"] = "dead"
            continue
        if d < MIN_STOP:
            row["stage"] = "dead"
            row["small_stop"] = True
            continue
        if fill < free:
            row["stage"] = "skipped"
            continue
        row["fill_ms"] = times[fill]
        res = run(rows, s, fill, entry, d)
        if res is None:
            row["stage"] = "open"
            free = 2 ** 62
            continue
        free = res["x"] + 1
        row.update(stage="closed", exit_ms=times[res["x"]], exit_kind=res["kind"], px=res["px"], r=round(res["r"], 2), usdt=round(res["r"] * d * TICK * QTY, 2))
    return out


def score(rows) -> dict:
    done = [x for x in rows if x["stage"] == "closed"]
    return {"trades": len(done), "won": sum(x["r"] > 0 for x in done), "net_r": round(sum(x["r"] for x in done), 2)}


def ist(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _levels(x: dict) -> str:
    return f"Entry limit {x['entry']:.3f} · Stop {x['stop']:.3f} ({x['ticks']} ticks) · Target {x['target']:.3f} (1R) · Risk {x['ticks'] * TICK * QTY:.2f} USDT at {QTY} qty"


def _rule_b(x: dict) -> str:
    return "Also meets rule B." if x.get("rule_b") else "Does not meet rule B."


def setup_text(label: str, x: dict, now_ms: int) -> str:
    head = f"{label} {NAME} {x['side'].upper()}: 15M CHoCH at {ist(x['at'])} IST broke {x['broke']:.3f}. 3M FVG {x['low']:.3f} to {x['high']:.3f} ({x['gap']} ticks)."
    if now_ms < x["open_ms"]:
        return f"{head} {_levels(x)}. WAIT: place it at 18:00 IST only if price has not reached it before then. {_rule_b(x)} Sentinel places no orders."
    return f"{head} {_levels(x)}. PLACE NOW, cancel at 23:00 IST if not filled. {_rule_b(x)} Sentinel places no orders."


def place_text(label: str, x: dict) -> str:
    return f"{label} {NAME} {x['side'].upper()}: 18:00 IST, price has not reached the limit. PLACE NOW. {_levels(x)}. Cancel at 23:00 IST if not filled."


def filled_text(label: str, x: dict) -> str:
    return f"{label} {NAME} {x['side'].upper()}: limit reached at {ist(x['fill_ms'])} IST. In the trade at {x['entry']:.3f}. Stop {x['stop']:.3f}, target {x['target']:.3f}."


def result_text(label: str, x: dict, sc: dict) -> str:
    word = {"target": "Target hit", "stop": "Stop hit", "time": "Closed after 10 days"}[x["exit_kind"]]
    return f"{label} {NAME}: {word} at {ist(x['exit_ms'])} IST, {x['px']:.3f}. {x['r']:+.2f}R, {x['usdt']:+.2f} USDT at {QTY} qty, after fees and slippage. Live score: {sc['trades']} closed, {sc['won']} won, {sc['net_r']:+.2f}R."


def cancelled_text(label: str, x: dict) -> str:
    return f"{label} {NAME} {x['side'].upper()}: CANCEL the limit at {x['entry']:.3f}. Not filled at {ist(x['cancel_ms'])} IST."


def dead_text(label: str, x: dict) -> str:
    if x.get("small_stop"):
        return f"{label} {NAME} {x['side'].upper()}: no trade, the stop would be {x['ticks']} ticks, under {MIN_STOP}."
    return f"{label} {NAME} {x['side'].upper()}: no trade. Price reached {x['entry']:.3f} at {ist(x['touch_ms'])} IST, outside 18:00 to 23:00."


def skipped_text(label: str, x: dict) -> str:
    return f"{label} {NAME} {x['side'].upper()}: skipped at {ist(x['touch_ms'])} IST, an earlier trade is still open. Cancel the limit at {x['entry']:.3f}."


def live_dir() -> Path:
    from bots.tradegenome_sentinel.data import native

    return native.STORAGE / "instruments" / "natgas" / "live" / "1m"
