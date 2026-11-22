"""The CoinDCX feed worker (docs/api-work/14 P2, to-do 6e F1): one process for the venue, one thread per market. It only
receives, checks and publishes — the same LiveFeed code the viewers ran (poll every POLL_SECONDS, settle rule, revisions,
hole refill) writes the same recording files, and every poll goes on the bus (live/bus.py) for the viewers to apply.

It serves only the markets in live/feed_worker_markets.json; their viewers then follow the bus instead of polling, so
each recording has one writer. A viewer restart no longer stops a market's feed.

    python -m bots.tradegenome_sentinel.live.feed_worker            (systemd: sentinel@feed-coindcx)
    python -m bots.tradegenome_sentinel.live.feed_worker --shadow DIR --markets btc
        the proof before a switch: serve the markets into DIR/<key>/ and the md:shadow: streams, beside the viewers'
        own polling, then compare (nothing the viewers read is touched)
"""
from __future__ import annotations

import argparse
import json
import sys
import threading
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.instrument import profile as profiles
from bots.tradegenome_sentinel.live import bus
from bots.tradegenome_sentinel.live.feed import LiveCache, LiveFeed, http_get
from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
START_BACK = timedelta(days=1)  # the worker's own window; the recording holds everything, viewers keep their own start
CONTRACT = db.REPO / "contracts" / "venues" / "coindcx.json"


def instrument_ids() -> dict[str, int]:
    """profile key → instruments.id (the platform's identity, marketdata:onboard-coindcx), read-only."""
    venue = json.loads(CONTRACT.read_text(encoding="utf-8"))
    keys = {f"{venue['venue']['code']}:{m['symbol']}:PERP": m["key"] for m in venue["markets"]}
    conn = db.connect()
    try:
        with conn.cursor() as c:
            c.execute("SELECT id, canonical_key FROM instruments WHERE canonical_key IN %s", (tuple(keys),))
            return {keys[k]: int(i) for i, k in c.fetchall()}
    finally:
        conn.close()


def feed_for(key: str, now: datetime, shadow=None) -> LiveFeed:
    p = profiles.get(key)
    pair = p.feed_pair
    start = (now - START_BACK).replace(second=0, microsecond=0)
    root = db.REPO / p.storage.live_1m if shadow is None else shadow / key
    return LiveFeed(int(start.timestamp() * 1000), get=lambda a, b: http_get(a, b, pair),
                    cache=LiveCache(root, pair), pair=pair, always_open=p.always_open)


def serve(key: str, feed: LiveFeed, instrument_id: int, out, stop: threading.Event) -> None:
    """Refill the recording's holes once, then poll when due and publish every poll (also a failed one: its health)."""
    def publish() -> None:
        try:
            out.publish(feed.pair, bus.message(feed, instrument_id, feed.last_added, feed.last_revised))
        except Exception as e:  # the recording is written either way; viewers catch up from it on restart
            print(f"feed {key}: publish failed: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)

    feed.refill_holes()
    publish()
    while not stop.is_set():
        if feed.next_due is None or feed.clock() >= feed.next_due:
            feed.last_added, feed.last_revised = [], []
            try:
                feed.poll()
            except Exception as e:  # never let a market's thread die silently
                feed._fail(feed.clock(), f"{type(e).__name__}: {e}"[:300])
            publish()
        stop.wait(1)


def main(argv: list[str] | None = None) -> None:
    ap = argparse.ArgumentParser(prog="feed_worker")
    ap.add_argument("--shadow", help="proof run: record into this folder and publish on the md:shadow: streams")
    ap.add_argument("--markets", help="comma-separated profile keys (shadow only; the live set is the switch file)")
    a = ap.parse_args(argv)
    shadow = None if a.shadow is None else (db.REPO / a.shadow).resolve()
    if shadow is not None:
        bus.PREFIX = "md:shadow"
        for k in (a.markets or "").split(","):  # a shadow copy starts from the live recording, as a switched worker would
            src, dst = db.REPO / profiles.get(k).storage.live_1m, shadow / k
            if k and not dst.exists():
                dst.mkdir(parents=True)
                for f in src.glob("*.jsonl"):
                    (dst / f.name).write_bytes(f.read_bytes())
    markets = sorted(a.markets.split(",") if shadow is not None and a.markets else bus.worker_markets())
    if not markets:
        print("feed worker: no market in live/feed_worker_markets.json; every viewer polls for itself", flush=True)
    ids = instrument_ids() if markets else {}
    missing = [k for k in markets if k not in ids]
    if missing:
        raise SystemExit(f"feed worker: no platform instrument for {missing}: run php artisan marketdata:onboard-coindcx")
    out, stop, now = bus.RedisBus(), threading.Event(), datetime.now(UTC)
    threads = [threading.Thread(target=serve, args=(k, feed_for(k, now, shadow), ids[k], out, stop), name=f"feed-{k}", daemon=True)
               for k in markets]
    for t in threads:
        t.start()
    print(f"feed worker: serving {', '.join(markets) or 'nothing'}", flush=True)
    try:
        while True:
            stop.wait(3600)
    except KeyboardInterrupt:
        stop.set()


if __name__ == "__main__":
    main()
