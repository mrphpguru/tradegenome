"""One-day trade review for the owner: every 15M CHoCH or MSS of the CoinDCX day under the candidate rule, traded or not, for agree or disagree marks. Read-only, no orders.
Rule: 15M CHoCH or MSS, limit at the middle of the newest 3M gap of 5 ticks in the move, stop 1 tick beyond the start of the move, target 1R, fill between 18:00 and 23:00 IST, one trade at a time.
Usage: build_review_day.py 2026-11-04
"""
from __future__ import annotations

import json
import math
import sys
from bisect import bisect_left, bisect_right
from datetime import UTC, date, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import prepare_cache as P  # noqa: E402  (starts the memory guard)

import numpy as np  # noqa: E402

import build_days as B  # noqa: E402
import explore_combos as E  # noqa: E402
from backtest import TICK  # noqa: E402

DAY = B.DAY
SESSION = (1080, 1380)
TARGET = 1
STOP = "origin+1"


def ist(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def main():
    d = date.fromisoformat(sys.argv[1])
    a = int(datetime(d.year, d.month, d.day, tzinfo=UTC).timestamp() * 1000)
    z = a + DAY
    P.CUT = 2 ** 62
    kept = {}
    load = B.load

    def capture():
        kept["all"] = load()
        return kept["all"]

    B.load = capture
    data = P.prepare()
    minutes, marks, _, b3, b15, _, _ = kept.pop("all")
    sim = E.Sim(data)
    T = sim.T
    rows, free = [], -1
    for n, ev in enumerate(sim.events):
        if ev["label"] not in ("CHoCH", "MSS") or not a < ev["at"] <= z:
            continue
        s = ev["s"]
        row = {"id": f"{ev['at']}", "label": ev["label"], "side": "buy" if s == 1 else "sell", "at": ev["at"] // 1000, "at_ist": ist(ev["at"]), "level": ev["level"], "strength": round(ev["strength"], 2), "with_trend": s == ev["trend"], "gap": None, "status": "", "reason": ""}
        gap = ev["gaps"][5]
        if gap is None:
            row.update(status="no setup", reason="No 3M gap of 5 ticks inside this move.")
            rows.append(row)
            continue
        row["gap"] = [gap[0], gap[1]]
        f = sim.fill(n, ev, "mid", 5)
        m = (gap[0] + gap[1]) / 2 / TICK
        price = round((math.floor(round(m, 6)) if s == 1 else math.ceil(round(m, 6))) * TICK, 3)
        stop_px = round(ev["level"] - s * TICK, 3)
        d_ticks = round(s * (price - stop_px) / TICK)
        row.update(entry=price, stop=stop_px, stop_ticks=d_ticks, target=round(price + s * TARGET * d_ticks * TICK, 3) if d_ticks >= 1 else None)
        if d_ticks < 1:
            row.update(status="no setup", reason="The middle of the gap is already beyond the stop.")
            rows.append(row)
            continue
        if f is None:
            row.update(status="no fill", reason="Price did not come back to the middle before the day ended or the move was cancelled.")
            rows.append(row)
            continue
        fill_ms = int(T[f[0]])
        minute = (fill_ms // 60000 + 330) % 1440
        row.update(fill=fill_ms // 1000, fill_ist=ist(fill_ms))
        res = sim.run(s, f[0], price, d_ticks, TARGET, None, False)
        ok = res is not None
        if ok:
            r, gross, x = res
            still_open = x == len(T) - 1 and not ((s == 1 and (sim.L[x] <= stop_px or sim.H[x] >= row["target"])) or (s == -1 and (sim.H[x] >= stop_px or sim.L[x] <= row["target"])))
            row.update(exit=int(T[x]) // 1000, exit_ist=ist(int(T[x])), r=round(r, 2), gross=round(gross, 2), open=still_open, usdt=round(r * d_ticks * TICK * 100, 2))
        in_session = SESSION[0] <= minute < SESSION[1]
        if not in_session:
            row.update(status="outside session", reason=f"Filled at {ist(fill_ms)} IST, outside 18:00 to 23:00. Result shown only for study.")
        elif f[0] < free:
            row.update(status="skipped", reason="An earlier trade was still open.")
        elif not ok:
            row.update(status="open", reason="Filled in the last minute of the data.")
        else:
            row.update(status="trade", reason="Taken by the rule.")
            free = x + 1
        rows.append(row)
    keys_15, keys_3 = sorted(b15), sorted(b3)
    for row in rows:
        x = next(m for m in marks if m["at"] // 1000 == row["at"] and m["label"] == row["label"])
        row.update(t=x["t"] // 1000, price=x["price"])
        s = 1 if x["dir"] == "up" else -1
        span = keys_15[bisect_left(keys_15, x["ref"]):bisect_right(keys_15, x["t"])]
        origin = min(span, key=lambda k: b15[k][2]) if s == 1 else max(span, key=lambda k: b15[k][1])
        best = 0
        for k in keys_3[bisect_left(keys_3, origin):bisect_right(keys_3, x["t"] + 900_000 - 180_000)]:
            mid_k, c = k + 180_000, k + 360_000
            if c <= x["t"] + 900_000 - 180_000 and mid_k in b3 and c in b3:
                size = b3[c][2] - b3[k][1] if s == 1 else b3[k][2] - b3[c][1]
                best = max(best, round(size / TICK))
        row["best_gap"] = best
    before = a - 2 * DAY
    keys15, keys3 = sorted(b15), sorted(b3)
    m15 = [[k // 1000, *b15[k]] for k in keys15[bisect_left(keys15, before):] if k < z + DAY]
    m3 = [[k // 1000, *b3[k]] for k in keys3[bisect_left(keys3, a - 8 * 3_600_000):] if k < z + DAY]
    all_marks = [{"t": x["t"] // 1000, "at": x["at"] // 1000, "label": x["label"], "dir": x["dir"], "price": x["price"]} for x in marks if a - 2 * DAY <= x["t"] < z]
    out = HERE.parent / "results" / f"review_{d.isoformat()}.json"
    out.write_text(json.dumps({"day": d.isoformat(), "start": a // 1000, "end": z // 1000, "data_to": int(T[-1]) // 1000, "rule": "15M CHoCH or MSS; limit at middle of newest 3M gap of 5 ticks; stop 1 tick beyond start of move; target 1R; fill 18:00 to 23:00 IST; one trade at a time", "rows": rows, "m15": m15, "m3": m3, "marks": all_marks}, separators=(",", ":")), encoding="utf-8", newline="\n")
    for x in rows:
        print({k: x.get(k) for k in ("at_ist", "label", "side", "level", "gap", "entry", "stop", "target", "stop_ticks", "fill_ist", "exit_ist", "r", "open", "usdt", "status")})
    print("data to", datetime.fromtimestamp(int(T[-1]) / 1000, UTC), "peak MB", round(P.guard.peak_mb()))


if __name__ == "__main__":
    main()
