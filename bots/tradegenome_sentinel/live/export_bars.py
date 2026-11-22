"""The recorded CoinDCX minutes as standard bar records (docs/api-work/14 P3), for Laravel to write into instrument_bars
through its one writer (php artisan marketdata:import-coindcx-history --recordings=FILE).

Each minute is the recording's canonical observation, chosen by Sentinel's own rule (LiveCache.load: the first fetched
after the settle window; a later different copy is a revision). Where Sentinel's archive holds a different copy of a
recorded minute, Sentinel shows the recording's (A-4), so these are written first and the archive pass after them
leaves those minutes alone (the writer reports them as conflicts and never overwrites).

    python -m bots.tradegenome_sentinel.live.export_bars OUT.jsonl
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

from bots.tradegenome_sentinel.instrument import profile as profiles
from bots.tradegenome_sentinel.live import bus
from bots.tradegenome_sentinel.live.feed import LiveCache
from bots.tradegenome_sentinel.live.feed_worker import CONTRACT, instrument_ids
from bots.tradegenome_sentinel.store import db


def export(out: Path) -> dict[str, int]:
    keys = [m["key"] for m in json.loads(CONTRACT.read_text(encoding="utf-8"))["markets"]]
    ids = instrument_ids()
    counts = {}
    with open(out, "w", encoding="utf-8") as f:
        for k in keys:
            p = profiles.get(k)
            cache = LiveCache(db.REPO / p.storage.live_1m, p.feed_pair)
            candles, _ = cache.load()
            for t in sorted(candles):
                f.write(json.dumps(bus.bar(candles[t], ids[k], "final", cache.available[t])) + "\n")
            counts[k] = len(candles)
    return counts


if __name__ == "__main__":
    print(export(Path(sys.argv[1])))
