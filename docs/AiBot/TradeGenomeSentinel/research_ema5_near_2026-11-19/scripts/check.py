"""Check: the study's forward replay finds the same near misses, with the same results, as the live loop recorded
(Part A). Same keys, same entry, same result; prints any difference. Run after study.py.

A near miss the loop saw late (its message marked "skipped: late", e.g. the loop was down) is messaged but by design
never tracked, since nobody could have acted on it: those are expected in the replay only, and listed."""
from __future__ import annotations

import json
import sys
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import load  # noqa: E402

data = json.loads((load.STUDY / "results/data.json").read_text())
bad = 0
for mk in ("xau", "xag"):
    live = {t["key"]: t for t in load.live_record(mk)["near"]}
    fwd = {t["key"]: t for t in data["markets"][mk]["windows"]["forward"]["near_trades"]}
    first = min(t["entry_ms"] for t in live.values())
    end = data["markets"][mk]["windows"]["forward"]["to_ms"]
    replay = {k: t for k, t in fwd.items() if t["entry_ms"] >= first}
    live_in = {k: t for k, t in live.items() if t["entry_ms"] < end}
    late = set()
    for line in (load.LIVE_TREE / "storage/bot-sentinel/alerts" / mk / "fired.jsonl").read_text().splitlines():
        r = json.loads(line)
        if r.get("event") == "near_ready" and (r.get("notified") or {}).get("skipped") == "late":
            late.add(int(r["at_ms"]))  # the confirm candle
    only_live = sorted(set(live_in) - set(replay))
    expected = sorted(k for k in set(replay) - set(live_in) if replay[k]["conf_ms"] in late)
    only_replay = sorted(k for k in set(replay) - set(live_in) if replay[k]["conf_ms"] not in late)
    same = 0
    for k in set(live_in) & set(replay):
        a, b = live_in[k], replay[k]
        if a["status"] == b["status"] and Decimal(a["entry"]) == Decimal(b["entry"]) and (
                a["status"] not in ("win", "loss") or abs(Decimal(a["net_pts"]) - Decimal(b["net_pts"])) < Decimal("0.01")):
            same += 1
        else:
            bad += 1
            print(mk, "differs", k, {x: a.get(x) for x in ("status", "entry", "net_pts")}, {x: b.get(x) for x in ("status", "entry", "net_pts")})
    print(f"{mk}: live {len(live_in)} · replay {len(replay)} · identical {same} · seen late, not tracked (expected) {[load.ist(replay[k]['entry_ms']) for k in expected]} · only in live {only_live} · only in replay {only_replay}")
    bad += len(only_live) + len(only_replay)
sys.exit(1 if bad else 0)
