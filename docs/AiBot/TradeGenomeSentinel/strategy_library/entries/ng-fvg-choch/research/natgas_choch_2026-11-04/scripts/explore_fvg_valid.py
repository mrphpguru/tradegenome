"""Natural gas: owner's stricter valid FVG of 5 Nov 2026. Gap of at least 5 ticks, or candles A, B, C with no overlap, and the FVG must form within 15 or 30 minutes of the break or the setup is cancelled. Exploration on seen data, read-only, no orders.
All versions keep: gap in the break's direction, second candle closes in that direction, third candle not inside the second, limit at the middle, stop 1 tick beyond the start of the move, one trade at a time.
No overlap, for a buy: B low above A high and C low above B high (sell is the mirror).
"""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import numpy as np  # noqa: E402

import explore_fvg as F  # noqa: E402
from backtest import M3  # noqa: E402

DEFINITIONS = {
    "Gap at least 1 tick": lambda c: True,
    "Gap at least 5 ticks": lambda c: c["gap"] >= 5,
    "No overlap A, B, C": lambda c: c["clean"],
    "Gap at least 5 ticks or no overlap": lambda c: c["gap"] >= 5 or c["clean"],
    "Gap at least 5 ticks and no overlap": lambda c: c["gap"] >= 5 and c["clean"],
}
WINDOWS = (15, 30, None)
SESSIONS = ("18:00-23:00", "all day")
TARGETS = (1, 1.5, 2, 3)
TRIGGERS = {"CHoCH": ("CHoCH",), "MSS": ("MSS",), "BOS": ("BOS",)}


def main():
    guard.start()
    lab = F.Lab()
    events = list(enumerate(lab.sim.events))
    lab.events = events
    every = {}
    counts = {k: 0 for k in DEFINITIONS}
    for n, e in events:
        s = e["s"]
        kept = []
        for c in (lab.cands[n] if n in lab.cands else lab.candidates(e)):
            k = c["ready"] - 3 * M3
            a, b, d = lab.bars[k], lab.bars[k + M3], lab.bars[k + 2 * M3]
            if s * (b[3] - b[0]) <= 0:
                continue
            c["clean"] = (b[2] > a[1] and d[2] > b[1]) if s == 1 else (b[1] < a[2] and d[1] < b[2])
            kept.append(c)
            for name, test in DEFINITIONS.items():
                counts[name] += test(c) and not c["inside"]
        every[n] = kept
    print("valid FVGs by definition", counts, flush=True)
    labels = np.array([e["label"] for _, e in events])
    for name, parts in TRIGGERS.items():
        lab.trig[name] = np.isin(labels, parts)
    seeds = [np.random.default_rng(2000 + i).choice([-1, 1], size=lab.size) for i in range(F.SEEDS)]
    rows = []
    for name, test in DEFINITIONS.items():
        lab.cands = {n: [c for c in v if test(c)] for n, v in every.items()}
        lab.picks, lab.fills = {}, {}
        for window in WINDOWS:
            for session in SESSIONS:
                for target in TARGETS:
                    for trig in TRIGGERS:
                        spec = {"fset": (1, True, 0, 0, window), "entry": "mid", "wait": None, "stop": "origin", "target": target, "trigger": trig, "session": session}
                        real = F.one(lab, spec, lab.real_sides)
                        others = [F.one(lab, spec, x)["total"] for x in seeds]
                        rows.append({"definition": name, "window": window, "session": session, "target": target, "trigger": trig, **real, "random_median": round(float(np.median(others)), 1), "random_at_or_above": sum(v >= real["total"] for v in others)})
                        x = rows[-1]
                        if target == 1 or trig == "CHoCH":
                            print(name, "|", window, session, target, trig, "| n", x["n"], "won", x["won"], "stop", x["avg_stop"], "dev", x.get("dev_n"), x["dev_r"], "hold", x.get("hold_n"), x["hold_r"], "tot", x["total"], "usdt", x.get("usdt_100"), "streak", x["streak"], "rand", x["random_median"], x["random_at_or_above"], flush=True)
    (HERE.parent / "results" / "explore_fvg_valid.json").write_text(json.dumps({"built_utc": datetime.now(UTC).isoformat(), "note": "Exploration on seen data, 1 Apr to 3 Nov 2026.", "valid_counts": {k: int(v) for k, v in counts.items()}, "rows": rows}, indent=1), encoding="utf-8", newline="\n")
    print("peak MB", round(guard.peak_mb()))


if __name__ == "__main__":
    main()
