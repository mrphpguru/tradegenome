"""The live compute worker (doc 96 W1): one process per market runs the chart's own live build — the same LiveSource,
the same code, following the same feed bus — outside the page server.

Shadow first: while a market is listed under "shadow" in live/compute_markets.json, the worker and that market's
viewer both publish a digest of every build (the page's day view for the build's day, the full facts, the regime rows,
the entry zones) to Redis, and `compare` matches them minute by minute. Nothing reads the worker's results yet (W2).

    python -m bots.tradegenome_sentinel.live.compute_worker run btc        the worker (job sentinel@compute-btc)
    python -m bots.tradegenome_sentinel.live.compute_worker compare btc    worker vs viewer, every common minute
"""
from __future__ import annotations

import hashlib
import json
import sys
import threading
import time
from datetime import UTC, datetime, timedelta
from pathlib import Path

SWITCH = Path(__file__).resolve().parent / "compute_markets.json"
STREAM = "md:shadow:compute:{market}:{who}"
MAXLEN = 5000  # ~3 days of builds
PARTS = ("facts", "regime", "day", "entryzones")


def listed(kind: str) -> set[str]:
    try:
        return set(json.loads(SWITCH.read_text(encoding="utf-8")).get(kind, []))
    except (OSError, ValueError):
        return set()


def _sha(obj) -> str:
    return hashlib.sha256(json.dumps(obj, sort_keys=True, default=str, separators=(",", ":")).encode()).hexdigest()


def result(live, snap: dict) -> dict:
    """What a build answers, as plain JSON: what the page shows for the build's UTC day, plus the whole facts and
    regime rows (history included) and the entry zones."""
    end = snap["asof"]
    start = datetime.combine(end.date() if end.time() else (end - timedelta(days=1)).date(), datetime.min.time(), UTC)
    day = live.day(start, start + timedelta(days=1), snap)
    ez = live.entryzones_view(snap, start, start + timedelta(days=1))
    if isinstance(day, dict) and isinstance(day.get("mtf"), dict):  # bookkeeping, not the answer: when the layer last
        day = {**day, "mtf": {k: v for k, v in day["mtf"].items() if k not in ("verification", "verification_x")}}  # checked itself
    ez = {k: v for k, v in ez.items() if k != "seconds"}  # how long it took
    return {"asof_ms": snap["asof_ms"], "facts": snap["source"]["facts"], "regime": snap["source"]["regime"],
            "day": day, "entryzones": ez}


def digest(live, snap: dict, who: str) -> dict:
    res = result(live, snap)
    parts = {k: _sha(res[k]) for k in PARTS}
    return {"who": who, "asof_ms": res["asof_ms"], "built_at": snap["built_at"], "all": _sha(parts), **parts,
            "minutes": len(snap["bars"].get(next(iter(snap["bars"])), [])) if snap.get("bars") else 0}


class Publisher:
    """Each build's digest into its Redis stream (md:shadow:compute:<market>:<who>)."""

    def __init__(self, market: str, who: str, live, redis_=None) -> None:
        self.market, self.who, self.live, self.r = market, who, live, redis_

    def __call__(self, snap: dict) -> None:
        if self.r is None:
            from bots.tradegenome_sentinel.live import bus
            self.r = bus.RedisBus().r
        d = digest(self.live, snap, self.who)
        self.r.xadd(STREAM.format(market=self.market, who=self.who), {"d": json.dumps(d)}, maxlen=MAXLEN, approximate=True)


def read(r, market: str, who: str) -> dict[int, dict]:
    out = {}
    for _, f in r.xrange(STREAM.format(market=market, who=who)):
        d = json.loads(f["d"])
        out[d["asof_ms"]] = d  # a minute built twice: its last build
    return out


def compare(market: str, r=None) -> dict:
    if r is None:
        from bots.tradegenome_sentinel.live import bus
        r = bus.RedisBus().r
    w, v = read(r, market, "worker"), read(r, market, "viewer")
    common = sorted(set(w) & set(v))
    diff = [{"asof": datetime.fromtimestamp(a / 1000, UTC).isoformat(), "parts": [k for k in PARTS if w[a][k] != v[a][k]]}
            for a in common if w[a]["all"] != v[a]["all"]]
    return {"market": market, "worker_builds": len(w), "viewer_builds": len(v), "common": len(common),
            "identical": len(common) - len(diff), "different": diff[-20:], "different_count": len(diff),
            "first": datetime.fromtimestamp(common[0] / 1000, UTC).isoformat() if common else None,
            "last": datetime.fromtimestamp(common[-1] / 1000, UTC).isoformat() if common else None}


def run(market: str) -> None:
    from bots.tradegenome_sentinel.instrument import profile as ip
    from bots.tradegenome_sentinel.live import bus
    from bots.tradegenome_sentinel.viewer.state import MarketState
    if market == "xau":
        raise SystemExit("gold's viewer state is built differently; it comes last (doc 96 W1)")
    if market not in bus.worker_markets():
        raise SystemExit(f"{market}: its feed is not on the bus (live/feed_worker_markets.json)")
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.viewer import gc_watch
    definition.use(definition.LQ05)  # the rules the market's viewer runs (ops/linux/sentinel_job.viewer_argv)
    p = ip.get(market)
    st = MarketState(True, p, poll=False)
    live = st.live
    if live is None:
        raise SystemExit(f"{market}: no live source ({st.live_reason})")
    stop = threading.Event()
    gc_watch.freeze("start-up: gated minutes, facts")  # as the viewer does (doc 92): same memory behaviour
    gc_watch.freeze_after(lambda: live.snap is not None, "first live build", stop)
    live.on_built = Publisher(market, "worker", live)
    live.request_rebuild()
    threading.Thread(target=live.feed.follow, args=(live.request_rebuild, stop), daemon=True).start()
    print(f"compute worker {market}: following the bus, publishing build digests", flush=True)
    while True:
        time.sleep(60)
        if live.publish_error or live.build_error:
            print(f"compute worker {market}: build {live.build_error} publish {live.publish_error}", flush=True)


def main(argv: list[str]) -> None:
    if len(argv) != 2 or argv[0] not in ("run", "compare"):
        raise SystemExit(__doc__)
    if argv[0] == "run":
        run(argv[1])
    else:
        print(json.dumps(compare(argv[1]), indent=1))


if __name__ == "__main__":
    main(sys.argv[1:])
