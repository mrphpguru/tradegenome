"""The CoinDCX feed worker (live/feed_worker.py, live/bus.py; docs/api-work/14 P2): a viewer that follows the worker ends
in exactly the state of a viewer that polls CoinDCX itself, and the worker writes the same recording."""
import json
import threading
from datetime import timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.live import bus, feed as lf
from bots.tradegenome_sentinel.live import feed_worker
from bots.tradegenome_sentinel.tests.test_sentinel_live import FakeAPI, Clock, M, T0, minutes, ms, row

ID = 52929


def state(f: lf.LiveFeed, now) -> dict:
    return {"candles": f.candles, "available": f.available_ms, "pending": f.pending, "forming": f.forming,
            "revisions": f.revisions, "revision_shas": f.revision_shas, "version": f.version, "status": f.status(now)}


def files(d):
    return {p.name: p.read_bytes() for p in sorted(d.glob("*.jsonl"))}


def test_a_following_viewer_equals_a_polling_viewer(tmp_path):
    rows = minutes(T0, 30)
    hole = T0 + M * 12
    recorded = {t: r for t, r in rows.items() if t < T0 + M * 20 and t != hole}  # the recording so far, one hole
    clock = Clock(T0 + M * 20 + timedelta(seconds=25))
    api = FakeAPI(clock, recorded | {hole: rows[hole]})

    def recording(d):
        cache = lf.LiveCache(d)
        cache.append([lf.parse([r], lf.PAIR, "1", 2 ** 62)[0][0] for _, r in sorted(recorded.items())], ms(T0 + M * 21))
        return cache

    start = ms(T0 + M * 5)
    polling = lf.LiveFeed(start, get=api, clock=clock, cache=recording(tmp_path / "a"))                    # today
    worker = lf.LiveFeed(start - 60 * 60_000, get=api, clock=clock, cache=recording(tmp_path / "w"))      # the worker
    following = lf.LiveFeed(start, get=None, clock=clock, cache=lf.LiveCache(tmp_path / "w"))             # its viewer
    out = bus.MemoryBus()

    def worker_poll(first=False):
        worker.last_added, worker.last_revised = [], []
        worker.refill_holes() if first else worker.poll()
        out.publish(worker.pair, bus.message(worker, ID, worker.last_added, worker.last_revised))

    seen = "0"

    def follow():
        nonlocal seen
        for seen, msg in out.read(worker.pair, seen):
            following.apply(msg)

    polling.refill_holes()
    worker_poll(first=True)
    steps = [
        lambda: None,                                                                   # minutes 20–24 arrive
        lambda: api.rows.update({T0 + M * 18: row(T0 + M * 18, c="4000.99")}),         # CoinDCX revises a stored minute
        lambda: api.script.append(lf.Fetch(None, None, "TimeoutError: timed out")),     # a failed poll
        lambda: None,
    ]
    for i, step in enumerate(steps):
        api.rows.update({t: r for t, r in rows.items() if t <= T0 + M * (24 + 2 * i)})
        step()
        if api.script:  # the failure must hit both pollers
            api.script.append(api.script[0])
        polling.next_due = worker.next_due = None
        polling.poll()
        worker_poll()
        follow()
        assert state(following, clock.t) == state(polling, clock.t), f"step {i}"
        clock.t += M * 2

    assert polling.revisions == 1 and polling.refilled == 1 and polling.failures == 0
    assert files(tmp_path / "w") == files(tmp_path / "a")  # one writer, the same recording


def test_messages_are_standard_records_and_replays_change_nothing(tmp_path):
    clock = Clock(T0 + M * 10 + timedelta(seconds=25))
    api = FakeAPI(clock, minutes(T0, 11))
    w = lf.LiveFeed(ms(T0), get=api, clock=clock, cache=lf.LiveCache(tmp_path))
    w.poll()
    msg = json.loads(json.dumps(bus.message(w, ID, w.last_added, w.last_revised)))
    schema = json.loads((feed_worker.CONTRACT.parents[1] / "market_record.schema.json").read_text())["$defs"]["bar"]
    for b in msg["final"] + msg["provisional"]:
        assert set(schema["required"]) <= set(b) <= set(schema["properties"]) and b["instrument_id"] == ID
    assert [b["state"] for b in msg["final"]] == ["final"] * 10 and msg["provisional"][0]["state"] == "provisional"

    v = lf.LiveFeed(ms(T0), get=None, clock=clock)
    assert v.apply(msg) == 10 and v.apply(msg) == 0  # a stream replayed from its start changes nothing
    assert v.candles == w.candles and v.version == 1 and v.revisions == 0


def test_the_switch_decides_who_polls(tmp_path, monkeypatch):
    monkeypatch.setattr(bus, "SWITCH", tmp_path / "switch.json")
    assert bus.worker_markets() == set()  # no file: every viewer polls (the behaviour before P2)
    (tmp_path / "switch.json").write_text(json.dumps({"worker": ["xau", "btc"]}))
    assert bus.worker_markets() == {"xau", "btc"}
    shipped = json.loads((bus.Path(bus.__file__).parent / "feed_worker_markets.json").read_text())
    assert shipped["worker"] == [] or set(shipped["worker"]) <= {"xau", "xag", "cl", "natgas", "btc", "eth"}


def test_follow_applies_until_stopped():
    out, stop = bus.MemoryBus(), threading.Event()
    clock = Clock(T0 + M * 3 + timedelta(seconds=25))
    w = lf.LiveFeed(ms(T0), get=FakeAPI(clock, minutes(T0, 4)), clock=clock)
    w.poll()
    out.publish(w.pair, bus.message(w, ID, w.last_added, w.last_revised))
    v, calls = lf.LiveFeed(ms(T0), get=None, clock=clock), []
    t = threading.Thread(target=v.follow, args=(lambda: (calls.append(1), stop.set()), stop, out))
    t.start()
    t.join(5)
    assert not t.is_alive() and calls == [1] and v.candles == w.candles and v.status(clock.t)["state"] == w.status(clock.t)["state"]
    assert Decimal(1) == Decimal("1.0")
