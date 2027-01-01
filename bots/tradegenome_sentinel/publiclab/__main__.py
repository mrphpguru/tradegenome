"""Public lab publisher (doc 111).

    python -m bots.tradegenome_sentinel.publiclab build   write the files once (storage/bot-sentinel/public)
    python -m bots.tradegenome_sentinel.publiclab run     the job: rebuild when a strategy's numbers or the registry change,
                                                          and once an hour (the lag window moves on by itself)
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab gallery [--force] [--only <id>]   rule pictures (doc 111 §8.7), then a build
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab covers [--force]   one cover per strategy (doc 111 §8.8), then a build
    python -m bots.tradegenome_sentinel.publiclab faceoff | sessions   face-offs; past sessions to watch (nightly)
    python -m bots.tradegenome_sentinel.publiclab channel [tick|test|preview]   the public Telegram channel (channel.py)
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab concepts [--force]   concept lessons + their pictures
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab variants   'Still fails if…' + 'Try it yourself' (same entries, other exits)
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab weekly   this week's post: weekly/<yyyy>-W<ww>.json (+ .jpg)
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab bench [<id> <market> [--second <mk>] [--write]]   the test bench (doc 113)
    python -m bots.tradegenome_sentinel.publiclab draft <youtube url>   the owner's own video now: rule draft + card (doc 113 §1c)
    python -m bots.tradegenome_sentinel.publiclab queue [--dry]   the request queue check: a Telegram note to the owner (doc 113)
"""
from __future__ import annotations

import json
import sys
import time

from bots.tradegenome_sentinel.publiclab import publish
from bots.tradegenome_sentinel.strategies import tracker

EVERY_S = 300
TICK_S = 60  # test runs are looked for at once when a note comes (wake.py), and every minute anyway; the publisher still rebuilds every EVERY_S at most
FULL_S = 3600


def fingerprint() -> tuple:
    files = sorted(tracker.STATS_DIR.glob("*.pickle")) + [tracker.REGISTRY, publish.CONFIG]
    files += sorted((publish.REPO / "storage" / "bot-sentinel" / "public-variants").glob("*.json"))  # nightly variants
    files += sorted((publish.OUT / "sessions").glob("*.json"))
    files += sorted((publish.REPO / "storage" / "bot-sentinel" / "public-bench").glob("*.json"))  # the test bench (doc 113)
    files += sorted((publish.REPO / "storage" / "bot-sentinel" / "strategy-ir").glob("*.json"))  # approved rule versions (SB-3)
    files += sorted((publish.OUT / "concepts").glob("*.json")) + sorted((publish.OUT / "cover").glob("*.json")) + sorted((publish.OUT / "gallery").glob("*/gallery.json"))
    return tuple((p.name, p.stat().st_mtime_ns) for p in files if p.exists())


def run() -> None:
    from bots.tradegenome_sentinel.publiclab import wake
    last, last_full, last_check = None, 0.0, 0.0
    bell = wake.Bell()
    while True:
        try:  # Test now (mockup 115): never waiting for a run (each runs in its own process)
            from bots.tradegenome_sentinel.publiclab import testruns
            for rid in testruns.tick():
                print(time.strftime("%H:%M:%S"), f"test run {rid} started", flush=True)
            for sid in testruns.tick_searches():
                print(time.strftime("%H:%M:%S"), f"search {sid} started", flush=True)
        except Exception as e:  # noqa: BLE001 - the publisher goes on
            print(f"test runs: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)
        if time.time() - last_check < EVERY_S:
            bell.wait(TICK_S)
            continue
        last_check = time.time()
        fp = fingerprint()
        if fp != last or time.time() - last_full >= FULL_S:
            try:
                r = publish.build()
                print(time.strftime("%H:%M:%S"), f"published {len(r['written'])}, refused {r['refused']}", flush=True)
                last, last_full = fp, time.time()
            except Exception as e:  # noqa: BLE001 - keep the last files; try again next round
                print(f"publish failed: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)
        bell.wait(TICK_S)


def main(argv: list[str]) -> int:
    if argv[:1] == ["build"]:
        print(json.dumps(publish.build(), ensure_ascii=False, indent=1))
        return 0
    if argv[:1] == ["gallery"]:
        from bots.tradegenome_sentinel.publiclab import gallery
        print(json.dumps(gallery.run(force="--force" in argv, only=argv[argv.index("--only") + 1] if "--only" in argv else None), ensure_ascii=False, indent=1, default=str))
        r = publish.build()
        print(json.dumps({"written": len(r["written"]), "refused": r["refused"]}, ensure_ascii=False))
        return 0
    if argv[:1] in (["covers"], ["weekly"]):
        from bots.tradegenome_sentinel.publiclab import covers
        r = covers.covers(force="--force" in argv) if argv[0] == "covers" else covers.weekly()
        print(json.dumps(r, ensure_ascii=False, indent=1, default=str))
        if argv[0] == "covers":
            b = publish.build()
            print(json.dumps({"written": len(b["written"]), "refused": b["refused"]}, ensure_ascii=False))
        return 0
    if argv[:1] == ["channel"]:
        from bots.tradegenome_sentinel.publiclab import channel
        sub = argv[1] if len(argv) > 1 else "tick"
        r = channel.test_post() if sub == "test" else channel.preview() if sub == "preview" else channel.tick()
        print(json.dumps(r, ensure_ascii=False, indent=1, default=str))
        return 0
    if argv[:1] in (["faceoff"], ["sessions"]):
        from bots.tradegenome_sentinel.publiclab import faceoff, sessions
        print(json.dumps(faceoff.run() if argv[0] == "faceoff" else sessions.run(), ensure_ascii=False, indent=1, default=str))
        return 0
    if argv[:1] == ["concepts"]:
        from bots.tradegenome_sentinel.publiclab import concepts
        print(json.dumps(concepts.run(force="--force" in argv), ensure_ascii=False, indent=1, default=str))
        return 0
    if argv[:1] == ["variants"]:
        from bots.tradegenome_sentinel.publiclab import variants
        print(json.dumps(variants.run(), ensure_ascii=False, indent=1))
        return 0
    if argv[:1] == ["bench"]:
        from bots.tradegenome_sentinel.strategies import bench
        return bench.main(argv[1:])
    if argv[:1] == ["factory"] and len(argv) > 1:  # SB-4 P3: test a draft's reading set, verdict to the draft + owner
        from bots.tradegenome_sentinel.publiclab import factory
        print(json.dumps(factory.run(int(argv[1])), ensure_ascii=False, default=str)[:4000])
        return 0
    if argv[:1] == ["draft"] and len(argv) > 1:  # the owner's own video, now: draft + import + Telegram card
        from bots.tradegenome_sentinel.publiclab import draft
        print(json.dumps(draft.own(argv[1]), ensure_ascii=False, indent=1, default=str))
        return 0
    if argv[:1] == ["testrun-backfill"] and len(argv) > 1:  # an earlier run's full result (with every trade), file only
        from bots.tradegenome_sentinel.publiclab import testruns
        one = json.loads(argv[1])  # not "run": that name is the job loop below
        print(testruns.save(one["id"], testruns.result_of(one)))
        return 0
    if argv[:1] == ["testrun"] and len(argv) > 1:  # one owner-queued test (the job starts this process)
        from bots.tradegenome_sentinel.publiclab import testruns
        print(json.dumps(testruns.child(json.loads(argv[1]), cap=testruns.cap_memory), ensure_ascii=False, default=str))
        return 0
    if argv[:1] == ["search"] and len(argv) > 1:  # one "Find a better version" (the job starts this process)
        from bots.tradegenome_sentinel.publiclab import search, testruns
        print(json.dumps(search.child(json.loads(argv[1]), cap=lambda: testruns.cap_memory(search.MAX_MEMORY_MB)), ensure_ascii=False, default=str))
        return 0
    if argv[:1] == ["luck-world"] and len(argv) > 2:  # search-luck-1: one price world with no edge, in its own process (memory)
        from pathlib import Path
        from bots.tradegenome_sentinel.publiclab import search, testruns
        testruns.cap_memory(search.MAX_MEMORY_MB)
        print(json.dumps({"best": search.luck_world(json.loads(Path(argv[1]).read_text(encoding="utf-8")), int(argv[2]))}))
        return 0
    if argv[:1] == ["search-trial"] and len(argv) > 1:  # a plan of `strategy:searches plan`: speed and memory on real prices, nothing recorded
        import resource
        from pathlib import Path
        from bots.tradegenome_sentinel.publiclab import search, testruns
        testruns.cap_memory(search.MAX_MEMORY_MB)
        r = search.result_of({**json.loads(Path(argv[1]).read_text(encoding="utf-8")), "exam": None})
        print(json.dumps({k: r[k] for k in ("base", "own", "rounds", "winner", "mixed", "flat", "seconds")} | {"tests": len(r["tests"]), "days": len(r["days"]["used"]), "first": r["days"]["from"],
              "last": r["days"]["to"], "best": r["tests"][r["best"]], "peak_mb": resource.getrusage(resource.RUSAGE_SELF).ru_maxrss // 1024}, ensure_ascii=False))
        return 0
    if argv[:1] == ["queue"]:
        from bots.tradegenome_sentinel.publiclab import queue
        print(json.dumps(queue.check(dry="--dry" in argv), ensure_ascii=False, indent=1, default=str))
        return 0
    if argv[:1] == ["run"]:
        run()
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
