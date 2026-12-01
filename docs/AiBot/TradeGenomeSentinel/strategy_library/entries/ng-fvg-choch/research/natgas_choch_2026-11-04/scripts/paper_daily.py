"""Daily paper record of natural gas rules A and B (doc 58), run after the 06:00 archive. Reads the database only, places no orders, and needs no numpy.
Recomputes from the start date each time, so a missed day fills itself in next run. Usage: paper_daily.py | paper_daily.py --check (proves the code against the known 1 Apr to 3 Nov results, writes nothing).
"""
from __future__ import annotations

import json
import math
import sys
from bisect import bisect_left, bisect_right
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import build_days as B  # noqa: E402
from backtest import FEE, M3, M15, TICK, blackout  # noqa: E402

DAY = 86_400_000
START = int(datetime(2026, 11, 6, tzinfo=UTC).timestamp() * 1000)
CHECK_CUT = int(datetime(2026, 11, 4, tzinfo=UTC).timestamp() * 1000)
HORIZON = 14_400
MAIN_SESSION = "18:00-23:00"
SESSIONS = {"05:30-13:30": (330, 810), "13:30-18:00": (810, 1080), "18:00-23:00": (1080, 1380), "23:00-05:30": (1380, 330), "All day": (0, 1440)}
MIN_STOP = 5
TARGET_R = 1
VOID_FROM_MS = 1_796_063_400_000  # 2026-12-01 00:00 IST: rule A2 starts (same as alerts/ngfvg.py)
RESULTS = HERE.parent / "results" / "paper_forward.json"
REPO = next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir())
BACKUP = REPO / "storage" / "bot-sentinel" / "natgas_paper" / "record.json"


def body_inside(x, b):
    return min(x[0], x[3]) >= b[2] and max(x[0], x[3]) <= b[1]


def rule_a(c):
    return True


def rule_b(c):
    return c["age"] <= 30 and (c["gap"] >= 5 or c["clear"])


RULES = {"A": rule_a, "B": rule_b}


def ist(ms):
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def signals(minutes, marks, b3, b15, since):
    times = [m[0] for m in minutes]
    keys3, keys15 = sorted(b3), sorted(b15)
    out = []
    for m in sorted(marks, key=lambda x: x["at"]):
        if m["label"] != "CHoCH" or m["at"] <= since:
            continue
        s = 1 if m["dir"] == "up" else -1
        span = keys15[bisect_left(keys15, m["ref"]):bisect_right(keys15, m["t"])]
        if not span or m["t"] not in b15:
            continue
        origin = min(span, key=lambda k: b15[k][2]) if s == 1 else max(span, key=lambda k: b15[k][1])
        level = b15[origin][2] if s == 1 else b15[origin][1]
        at_i = bisect_left(times, m["at"])
        if at_i >= len(times):
            continue
        day = (m["at"] - 1) // DAY * DAY
        end_i = bisect_left(times, day + DAY)
        for k in keys15[bisect_right(keys15, m["t"]):bisect_left(keys15, day + DAY)]:
            if (s == 1 and b15[k][3] < level) or (s == -1 and b15[k][3] > level):
                end_i = min(end_i, bisect_left(times, k + M15))
                break
        end = times[min(end_i, len(times) - 1)]
        cands = []
        i = bisect_left(keys3, m["at"] - 2 * M3)
        while i < len(keys3):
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
            cands.append({"gap": gap, "low": low, "high": high, "candle": k + M3, "ready": k + 3 * M3, "age": (k + 3 * M3 - m["at"]) / 60000, "clear": not body_inside(a, b) and not body_inside(c, b)})
        out.append({"s": s, "at": m["at"], "t": m["t"], "price": m["price"], "level": level, "end_i": end_i, "cands": cands})
    return out, times


def in_session(minute, session):
    a, z = SESSIONS[session]
    return a <= minute < z if a < z else minute >= a or minute < z


def net(s, entry, px, risk, slip):
    x = px - s * slip
    return (s * (x - entry) - (entry + x) * FEE) / risk


def run(minutes, s, i, entry, d):
    risk = d * TICK
    stop, target = round(entry - s * risk, 3), round(entry + s * TARGET_R * risk, 3)
    if (s == 1 and minutes[i][3] <= stop) or (s == -1 and minutes[i][2] >= stop):
        return {"stop": stop, "target": target, "x": i, "px": stop, "kind": "stop", "open": False, "r": net(s, entry, stop, risk, TICK)}
    z = min(len(minutes), i + 1 + HORIZON)
    for j in range(i + 1, z):
        _, o, h, lo, _ = minutes[j]
        if (s == 1 and lo <= stop) or (s == -1 and h >= stop):
            px = o if (s == 1 and o <= stop) or (s == -1 and o >= stop) else stop
            return {"stop": stop, "target": target, "x": j, "px": px, "kind": "stop", "open": False, "r": net(s, entry, px, risk, TICK)}
        if (s == 1 and h >= target) or (s == -1 and lo <= target):
            return {"stop": stop, "target": target, "x": j, "px": target, "kind": "target", "open": False, "r": net(s, entry, target, risk, 0)}
    if z <= i + 1:
        return {"stop": stop, "target": target, "x": i, "px": None, "kind": "open", "open": True, "r": 0.0}
    px = minutes[z - 1][4]
    return {"stop": stop, "target": target, "x": z - 1, "px": px, "kind": "open" if z == len(minutes) else "time", "open": z == len(minutes), "r": net(s, entry, px, risk, TICK)}


def record(minutes, times, sigs, test, session=MAIN_SESSION):
    rows, waiting = [], []
    for g in sigs:
        s = g["s"]
        row = {"day": datetime.fromtimestamp((g["at"] - 1) / 1000, UTC).date().isoformat(), "signal": ist(g["at"]), "at": g["at"] // 1000, "t_ms": g["t"], "side": "buy" if s == 1 else "sell", "broke": g["price"], "level": g["level"], "status": "no trade"}
        rows.append(row)
        c = next((x for x in g["cands"] if test(x)), None)
        if c is None:
            row["reason"] = "No valid FVG."
            continue
        row.update(gap=[c["low"], c["high"]], gap_ticks=c["gap"], fvg_candle=ist(c["candle"]), candle_ms=c["candle"], ready=ist(c["ready"]))
        m = round((c["low"] + c["high"]) / 2 / TICK, 6)
        entry = round((math.floor(m) if s == 1 else math.ceil(m)) * TICK, 3)
        row["entry"] = entry
        through = round(entry - s * TICK, 3)
        fill = void = None
        # rule A2 (owner 1 Dec 2026, alerts/ngfvg.py VOID_FROM_MS): from 1 Dec a limit is void once price touches the 1R target first
        d0 = round(s * (entry - round(g["level"] - s * TICK, 3)) / TICK)
        target0 = round(entry + s * TARGET_R * d0 * TICK, 3)
        for i in range(bisect_left(times, c["ready"]), g["end_i"]):
            hit = minutes[i][3] <= through if s == 1 else minutes[i][2] >= through
            if hit and not blackout(datetime.fromtimestamp(times[i] / 1000, UTC).date(), times[i]):
                fill = i
                break
            if c["ready"] >= VOID_FROM_MS and (minutes[i][2] >= target0 if s == 1 else minutes[i][3] <= target0):
                void = i
                break
        if void is not None:
            row["reason"] = f"Void: price reached the target {target0} at {ist(times[void])} before the limit filled (rule A2)."
            continue
        if fill is None:
            row["reason"] = "Price did not come back before the cancel."
            continue
        minute = (times[fill] // 60000 + 330) % 1440
        if not in_session(minute, session):
            row["reason"] = f"Reached the limit at {ist(times[fill])}, outside {session}."
            continue
        d = round(s * (entry - round(g["level"] - s * TICK, 3)) / TICK)
        if d < MIN_STOP:
            row["reason"] = f"Stop would be {d} ticks, under {MIN_STOP}."
            continue
        waiting.append((fill, len(waiting), row, s, entry, d))
    free = -1
    for fill, _, row, s, entry, d in sorted(waiting, key=lambda x: (x[0], x[1])):
        res = run(minutes, s, fill, entry, d)
        row.update(fill=ist(times[fill]), fill_ms=times[fill], stop=res["stop"], target=res["target"], stop_ticks=d)
        if fill < free:
            row["reason"] = "An earlier trade was still open."
            continue
        row["reason"] = "Taken."
        free = res["x"] + 1
        row["status"] = "open" if res["open"] else "closed"
        row["mark_r"] = round(res["r"], 4)
        if not res["open"]:
            row.update(exit=ist(times[res["x"]]), exit_ms=times[res["x"]], exit_day=datetime.fromtimestamp(times[res["x"]] / 1000, UTC).date().isoformat(), exit_kind=res["kind"], px=res["px"], r=round(res["r"], 2), usdt=round(res["r"] * d * TICK * 100, 2))
    return rows


def summary(rows):
    done = [x for x in rows if x["status"] == "closed"]
    return {"signals": len(rows), "trades": len(done), "open": sum(x["status"] == "open" for x in rows), "won": sum(x["r"] > 0 for x in done), "net_r": round(sum(x["r"] for x in done), 2), "usdt_100": round(sum(x["usdt"] for x in done), 2)}


def check():
    guard.start()
    minutes, marks, _, b3, b15, _, _ = B.load()
    minutes = [m for m in minutes if m[0] < CHECK_CUT]
    marks = [m for m in marks if m["at"] < CHECK_CUT]
    b3 = {k: v for k, v in b3.items() if k < CHECK_CUT}
    b15 = {k: v for k, v in b15.items() if k < CHECK_CUT}
    sigs, times = signals(minutes, marks, b3, b15, 0)
    expected = {"A": (77, 46, 11.7), "B": (24, 11, -3.0)}
    ok = True
    for name, test in RULES.items():
        rows = record(minutes, times, sigs, test)
        taken = [x for x in rows if x["status"] in ("closed", "open")]
        total = round(sum(x["mark_r"] for x in taken), 1)
        won = sum(x["mark_r"] > 0 for x in taken)
        print("rule", name, "trades", len(taken), "won", won, "total", total, "open at the end", sum(x["status"] == "open" for x in taken), "expected", expected[name], flush=True)
        ok = ok and (len(taken), won, total) == expected[name]
        for session in SESSIONS:
            done = [x for x in record(minutes, times, sigs, test, session) if x["status"] in ("closed", "open")]
            print("  ", session, "trades", len(done), "won", sum(x["mark_r"] > 0 for x in done), "total", round(sum(x["mark_r"] for x in done), 1), "avg stop", round(sum(x["stop_ticks"] for x in done) / max(1, len(done)), 1), flush=True)
    print("CHECK OK" if ok else "CHECK FAILED", "peak MB", round(guard.peak_mb()))
    sys.exit(0 if ok else 1)


def main():
    if "--check" in sys.argv:
        check()
    guard.start()
    minutes, marks, _, b3, b15, _, _ = B.load()
    sigs, times = signals(minutes, marks, b3, b15, START)
    doc = {"built_utc": datetime.now(UTC).isoformat(), "start_day": "2026-11-06", "data_to": minutes[-1][0] // 1000, "rules": {}}
    for name, test in RULES.items():
        books = {}
        for session in SESSIONS:
            rows = record(minutes, times, sigs, test, session)
            books[session] = {"summary": summary(rows), "rows": rows}
            print(datetime.now(UTC).isoformat(), "rule", name, session, books[session]["summary"], flush=True)
        doc["rules"][name] = {"main_session": MAIN_SESSION, "sessions": books}
    text = json.dumps(doc, indent=1)
    BACKUP.parent.mkdir(parents=True, exist_ok=True)
    for path in (RESULTS, BACKUP):
        tmp = path.with_suffix(".tmp")
        tmp.write_text(text, encoding="utf-8", newline="\n")
        tmp.replace(path)


if __name__ == "__main__":
    main()
