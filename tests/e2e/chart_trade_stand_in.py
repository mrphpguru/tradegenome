"""Three trades of a chart rule for tests/e2e/chart_trade_story.mjs, told by Sentinel's own story job on made-up gold days
(nothing licensed): a sell stopped out whose target came later, a sell that took hours to its target, a buy stopped out
for good. Prints [{conf_ms, result}]."""
import json
import math
import sys
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT))
from bots.tradegenome_sentinel.publiclab import builder  # noqa: E402
from bots.tradegenome_sentinel.strategies import bench  # noqa: E402

MIN, NY = 60_000, ZoneInfo("America/New_York")
IR = {"tf": "5m", "tz": "America/New_York", "key": "stand-in", "days": ["mon", "tue", "wed", "thu", "fri"], "exit": [], "name": "London Asia High/Low Sweep Reversal Strategy", "side": "both",
      "stop": {"block": "stop", "params": {"at": "signal_candle", "offset_pts": 0}}, "entry": {"block": "order", "params": {"at": "signal_candle", "type": "close", "offset_pts": 0, "valid_bars": 1}},
      "setup": [{"id": "l", "block": "level", "params": {"tf": "5m", "what": "sweep", "items": ["session:asia"], "confirm": "first"}, "window": {"session": "london"}}], "manage": [], "market": "xau",
      "target": {"block": "target", "params": {"r": 3, "kind": "r"}}, "ir_version": 1, "direction_from": "l", "max_trades_per_day": 1, "vocabulary_version": 1}
WORDS = {"l": "Start the trade when price goes past a level and a 5-minute candle closes back"}


def ms(day: int, h: int, m: int = 0) -> int:
    return int(datetime(2026, 11, day, h, m, tzinfo=NY).timestamp() * 1000)


def day_of(day: int, side: int, after: list) -> tuple[dict, int]:
    """Quiet Asia (3990-4010 around 4000), London quiet to 08:00, a push 3 points past Asia's edge, a close back inside at
    08:10, then the path `after`: [(minutes, points from the entry in the trade's favour)]."""
    t0, sig = ms(day - 1, 18), ms(day, 8, 10)
    edge = 4000 - side * 10
    pts = [(t0, 4000.0), (ms(day, 8, 5), edge + side * 1.5), (ms(day, 8, 7), edge - side * 3.0), (sig - MIN, edge + side * 2.0)] + [(sig + m * MIN, edge + side * (2.0 + p)) for m, p in after]
    out, last = {}, 4000.0
    for t in range(t0, pts[-1][0], MIN):
        k = (t - t0) // MIN
        if t < ms(day, 4):
            c = 4000 + 9.8 * math.sin(k / 45)
        else:
            c = next(a[1] + (b[1] - a[1]) * (t - a[0]) / (b[0] - a[0]) for a, b in zip(pts, pts[1:]) if a[0] <= t < b[0]) + 0.25 * math.sin(k * 1.3)
        out[t] = (last, max(last, c) + 0.1, min(last, c) - 0.1, c)
        last = c
    return out, sig


def make(day: int, side: int, after: list) -> dict:
    mins, sig = day_of(day, side, after)
    mins = {**day_of(day - 1, side, [(600, 0)])[0], **mins}
    bench.front_future = lambda _mk: None
    r = builder.story(1, sig, "xau", now_ms=max(mins), minutes_of=lambda _m, lo, hi: {k: v for k, v in mins.items() if lo <= k <= hi}, load=lambda _v: {"ir": IR}, words=WORDS)
    assert r["ok"], r
    return {"conf_ms": sig, "result": r}


if __name__ == "__main__":
    print(json.dumps([make(10, -1, [(10, 6), (22, -7.5), (70, 20), (600, 22)]),
                      make(12, -1, [(60, 5), (200, 3), (420, 10), (500, 25), (700, 24)]),
                      make(17, 1, [(6, 4), (15, -9), (400, -15), (900, -20)])], default=str))
