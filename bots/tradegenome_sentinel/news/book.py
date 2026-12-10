"""The order book around each scheduled release (doc 107 §4): CoinDCX's public futures book every 0.5 s, from 5 minutes
before to 15 minutes after, for each live CoinDCX market the release is tier 1 or 2 for (news/catalog.py). Read-only,
public endpoint, no key, no orders. What a fill at the release second really costs (spread, depth) is read from it.

Job `news-book` (ops/linux/sentinel_job.py). Files: storage/bot-sentinel/news/book/<event key>_<market>.jsonl
(gitignored: about 3 MB a market and release)."""
from __future__ import annotations

import json
import time
import urllib.request

from bots.tradegenome_sentinel import markets as registry
from bots.tradegenome_sentinel.account.client import ORDERBOOK
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.news import catalog

STATE = native.STORAGE / "news" / "calendar.json"
OUT = native.STORAGE / "news" / "book"
BEFORE_S, AFTER_S, STEP_S, DEPTH = 300, 900, 0.5, 20
NOT_RELEASES = ("session_reopen",)


def plan(state: dict, now_ms: int) -> list[tuple[int, str, list[str]]]:
    """(release ms, event key(s), [(market, pair)]) still to record, soonest first. Releases at the same minute (CPI and
    jobless claims) are one recording: their keys joined with "+", their markets together."""
    live = [m for m in registry.every() if m.venue == "coindcx" and m.live]
    by: dict[int, tuple[set, dict]] = {}
    for key, e in (state.get("events") or {}).items():
        t0 = e.get("scheduled_ms")
        if not t0 or e.get("status") == "cancelled" or e.get("type") in NOT_RELEASES or t0 + AFTER_S * 1000 <= now_ms:
            continue
        ms = {m.key: m.pair for m in live if catalog.BY_KEY.get(e["type"]) and catalog.BY_KEY[e["type"]].tiers.get(m.key, 0) in (1, 2)}
        if ms:
            keys, mk = by.setdefault(int(t0), (set(), {}))
            keys.add(key)
            mk.update(ms)
    return [(t0, "+".join(sorted(keys)), sorted(mk.items())) for t0, (keys, mk) in sorted(by.items())]


def snap(pair: str) -> dict:
    req = urllib.request.Request(ORDERBOOK.format(pair=pair, depth=DEPTH), headers={"User-Agent": "Mozilla/5.0"})
    try:
        with urllib.request.urlopen(req, timeout=3) as r:
            return json.loads(r.read())
    except Exception as e:  # noqa: BLE001 - a missed snapshot is a recorded gap, never fatal
        return {"error": type(e).__name__}


def record(t0: int, key: str, markets: list[tuple[str, str]]) -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    files = {m: open(OUT / f"{key.replace(':', '_')}_{m}.jsonl", "a", encoding="utf-8") for m, _ in markets}
    try:
        while time.time() * 1000 < t0 + AFTER_S * 1000:
            at = int(time.time() * 1000)
            for m, pair in markets:
                files[m].write(json.dumps({"at_ms": at, "t0": t0, "book": snap(pair)}) + "\n")
            for f in files.values():
                f.flush()
            time.sleep(max(0.0, STEP_S - (time.time() * 1000 - at) / 1000))
    finally:
        for f in files.values():
            f.close()


def run() -> int:
    done: set[str] = set()
    while True:
        now = int(time.time() * 1000)
        try:
            state = json.loads(STATE.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            time.sleep(60)
            continue
        todo = [x for x in plan(state, now) if x[1] not in done]
        if not todo:
            time.sleep(600)
            continue
        t0, key, ms = todo[0]
        wait = (t0 - BEFORE_S * 1000 - now) / 1000
        if wait > 0:
            time.sleep(min(wait, 600))  # the calendar is re-read at least every 10 minutes (times can move)
            continue
        print(f"recording {key} {[m for m, _ in ms]}", flush=True)
        record(t0, key, ms)
        done.add(key)
