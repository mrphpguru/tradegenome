"""Read-only: record CoinDCX's public futures order book (gold, silver) every 0.5 s from 5 min before to 15 min after
each US release in the News Risk Engine calendar, to measure real spread / depth / fill cost at the release second
(PREREGISTRATION.md §6). Public endpoint, no key, no orders. Writes data/book/<event>_<market>.jsonl.
Run: python book_recorder.py [--until YYYY-MM-DD]"""
from __future__ import annotations

import json
import sys
import time
import urllib.request
from datetime import UTC, datetime
from pathlib import Path

CAL = Path.home() / "sentinel" / "tradegenome" / "storage" / "bot-sentinel" / "news" / "calendar.json"
OUT = Path(__file__).resolve().parent.parent / "data" / "book"
TYPES = ("fomc_decision", "us_cpi", "us_jobs", "us_ppi", "us_pce", "us_gdp", "us_retail", "us_ism_mfg", "us_ism_svc")
PAIRS = {"xau": "B-XAU_USDT", "xag": "B-XAG_USDT"}
URL = "https://public.coindcx.com/market_data/v3/orderbook/{}-futures/50"
BEFORE, AFTER, STEP = 300, 900, 0.5


def next_events(now_ms: int) -> list[tuple[int, str]]:
    ev = json.loads(CAL.read_text(encoding="utf-8"))["events"]
    out = []
    for key, e in ev.items():
        if e.get("type") not in TYPES:
            continue
        times = [int(v["utc_ms"]) for v in (e.get("ff") or {}).values() if v.get("utc_ms")]
        times += [int(v["utc_ms"]) for v in (e.get("official") or {}).values() if isinstance(v, dict) and v.get("utc_ms")]
        if times and min(times) + AFTER * 1000 > now_ms:
            out.append((min(times), key))
    return sorted(set(out))


def snap(pair: str) -> dict | None:
    try:
        req = urllib.request.Request(URL.format(pair), headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=3) as r:
            return json.loads(r.read())
    except Exception as e:  # noqa: BLE001 — a missed snapshot is recorded as a gap, never fatal
        return {"error": type(e).__name__}


def record(t0: int, key: str) -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    files = {m: open(OUT / f"{key.replace(':', '_')}_{m}.jsonl", "a", encoding="utf-8") for m in PAIRS}
    try:
        while time.time() * 1000 < t0 + AFTER * 1000:
            at = int(time.time() * 1000)
            for m, pair in PAIRS.items():
                files[m].write(json.dumps({"at_ms": at, "t0": t0, "book": snap(pair)}) + "\n")
            time.sleep(max(0.0, STEP - (time.time() * 1000 - at) / 1000))
    finally:
        for f in files.values():
            f.close()


def main() -> None:
    until = sys.argv[sys.argv.index("--until") + 1] if "--until" in sys.argv else "2027-01-31"
    stop_ms = int(datetime.fromisoformat(until).replace(tzinfo=UTC).timestamp() * 1000)
    done: set[str] = set()
    while time.time() * 1000 < stop_ms:
        now = int(time.time() * 1000)
        todo = [(t, k) for t, k in next_events(now) if k not in done and t < stop_ms]
        if not todo:
            time.sleep(1800)
            continue
        t0, key = todo[0]
        wait = (t0 - BEFORE * 1000 - now) / 1000
        if wait > 0:
            time.sleep(min(wait, 1800))  # re-read the calendar at least every 30 min (times can move)
            continue
        print(datetime.now(UTC).isoformat(), "recording", key, flush=True)
        record(t0, key)
        done.add(key)


if __name__ == "__main__":
    main()
