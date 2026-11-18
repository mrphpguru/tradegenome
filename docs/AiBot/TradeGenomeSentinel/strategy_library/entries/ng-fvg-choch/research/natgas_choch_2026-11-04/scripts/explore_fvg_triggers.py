"""Natural gas: the best lead rule with CHoCH, MSS and BOS compared, alone and together. Owner request of 5 Nov 2026. Exploration on seen data, read-only, no orders.
Valid FVG: gap in the break's direction of at least 1 tick, second candle closes in that direction, third candle not inside the second. Limit at the middle, stop 1 tick beyond the start of the move, one trade at a time.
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

TRIGGERS = {"CHoCH": ("CHoCH",), "MSS": ("MSS",), "BOS": ("BOS",), "CHoCH + MSS": ("CHoCH", "MSS"), "CHoCH + BOS": ("CHoCH", "BOS"), "MSS + BOS": ("MSS", "BOS"), "All three": ("CHoCH", "MSS", "BOS")}
SESSIONS = ("18:00-23:00", "all day")
TARGETS = (1, 1.5, 2, 3)


def main():
    guard.start()
    lab = F.Lab()
    events = list(enumerate(lab.sim.events))
    lab.events = events
    for n, e in events:
        if n not in lab.cands:
            lab.cands[n] = lab.candidates(e)
    for n, e in events:
        kept = []
        for c in lab.cands[n]:
            b = lab.bars[c["ready"] - 2 * M3]
            if e["s"] * (b[3] - b[0]) > 0:
                kept.append(c)
        lab.cands[n] = kept
    labels = np.array([e["label"] for _, e in events])
    print("events", {k: int((labels == k).sum()) for k in ("CHoCH", "MSS", "BOS")}, flush=True)
    for name, parts in TRIGGERS.items():
        lab.trig[name] = np.isin(labels, parts)
    seeds = [np.random.default_rng(2000 + i).choice([-1, 1], size=lab.size) for i in range(F.SEEDS)]
    rows = []
    for session in SESSIONS:
        for target in TARGETS:
            for name in TRIGGERS:
                spec = {"fset": (1, True, 0, 0, None), "entry": "mid", "wait": None, "stop": "origin", "target": target, "trigger": name, "session": session}
                real = F.one(lab, spec, lab.real_sides)
                others = [F.one(lab, spec, x)["total"] for x in seeds]
                rows.append({"session": session, "target": target, "trigger": name, **real, "random_median": round(float(np.median(others)), 1), "random_at_or_above": sum(v >= real["total"] for v in others)})
                x = rows[-1]
                print(session, target, name, "| n", x["n"], "won", x["won"], "stop", x["avg_stop"], "dev", x.get("dev_n"), x["dev_r"], "hold", x.get("hold_n"), x["hold_r"], "tot", x["total"], "usdt", x.get("usdt_100"), "streak", x["streak"], "rand", x["random_median"], x["random_at_or_above"], flush=True)
    (HERE.parent / "results" / "explore_fvg_triggers.json").write_text(json.dumps({"built_utc": datetime.now(UTC).isoformat(), "note": "Exploration on seen data, 1 Apr to 3 Nov 2026.", "rows": rows}, indent=1), encoding="utf-8", newline="\n")
    print("peak MB", round(guard.peak_mb()))


if __name__ == "__main__":
    main()
