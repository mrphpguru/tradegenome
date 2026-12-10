"""Random-direction control (doc 81 §2, lessons 2): the finalist's own trades, same entry minute, same stop distance,
same exit time and costs, the side by coin flip. 2,000 runs per market; p = share of runs at or above the rule."""
from __future__ import annotations

import json
import random
import sys
from pathlib import Path

import engine as E
import load as L
import run as R

OUT = Path(__file__).resolve().parent.parent / "results"


def flip_run(b, trades, rng, slip_of):
    tot = 0.0
    for t in trades:
        side = rng.choice((1, -1))
        o = b[t.entry_ms][0]
        cost = E.Cost(slip_of(t.event_ms, o))
        fill = o + side * cost.slip
        S = abs(t.fill - t.stop)
        tr = E.manage(b, t.event_ms, "rand", side, fill, fill - side * S, t.entry_ms, t.event_ms + 15 * E.MIN, cost, True)
        tot += tr.r if tr else 0.0
    return tot


def main():
    rng = random.Random(20261210)
    out = {}
    for m, slip_of in (("xau", R.gold_slip(3.0)), ("xag", R.scaled_slip(3.0))):
        b = L.bars(m)
        evs = [e for e in L.events(m) if e[1] in L.TRADE_SET]
        trades = R.run_set(b, evs, "A", (0.25, 1.5, 15), slip_of)
        real = sum(t.r for t in trades)
        runs = sorted(flip_run(b, trades, rng, slip_of) for _ in range(2000))
        p = sum(1 for x in runs if x >= real) / len(runs)
        out[m] = {"trades": len(trades), "rule_total_r": round(real, 2), "random_median_r": round(runs[1000], 2),
                  "random_p95_r": round(runs[1900], 2), "p_random_at_or_above": round(p, 4)}
        print(m, out[m])
    (OUT / "random_control.json").write_text(json.dumps(out, indent=1))


if __name__ == "__main__":
    main()
