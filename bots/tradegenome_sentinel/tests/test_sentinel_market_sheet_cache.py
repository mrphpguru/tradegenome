"""The market sheet's cache (owner 10 Dec 2026 "every page is slow"): /api/markets no longer waits for a viewer busy
with its once-a-minute build; it answers the last reading and refreshes it in the background."""
from __future__ import annotations

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.status import bias


def make(views):
    calls, spawned, now = [], [], [1000.0]
    port_key = {m.port: k for k, m in store.MARKETS.items()}

    def fetch(port):
        calls.append(port_key[port])
        return views[port_key[port]]
    c = bias.ViewsCache(fetch, now=lambda: now[0], spawn=spawned.append)
    return c, calls, spawned, now


def test_first_read_fetches_then_answers_from_the_cache_and_refreshes_in_the_background():
    v = {"xau": {"status": "ready", "price": 1}, "cl": {"status": "ready", "price": 2}}
    c, calls, spawned, now = make(v)
    assert c.get(["xau", "cl"]) == v and sorted(calls) == ["cl", "xau"]
    calls.clear()
    now[0] += 2
    assert c.get(["xau", "cl"]) == v and calls == [] and spawned == [], "fresh: no viewer is asked"
    now[0] += 4  # older than FRESH_S
    v["xau"] = {"status": "ready", "price": 9}
    out = c.get(["xau", "cl"])
    assert out["xau"]["price"] == 1 and calls == [], "the page never waits for the refresh"
    assert len(spawned) == 1
    assert c.get(["xau", "cl"])["xau"]["price"] == 1 and len(spawned) == 1, "one refresh at a time"
    spawned[0]()
    assert c.get(["xau"])["xau"]["price"] == 9


def test_a_busy_viewer_keeps_its_last_good_row_until_it_is_too_old():
    v = {"xau": {"status": "ready", "price": 1}}
    c, calls, spawned, now = make(v)
    c.get(["xau"])
    v["xau"] = {"status": "error", "error": "TimeoutError"}
    now[0] += 10
    c.get(["xau"])
    spawned.pop()()
    assert c.get(["xau"])["xau"]["price"] == 1
    now[0] += bias.ViewsCache.KEEP_S
    assert c.get(["xau"])["xau"]["status"] == "error", "a reading older than KEEP_S is fetched again while waiting"
