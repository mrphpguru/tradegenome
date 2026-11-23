"""doc 96 W1: the compute worker's builds are compared with the viewer's minute by minute; a build's digest depends only
on what it answers (two separate builds of the same minutes agree; a different answer is named by its part)."""
import json
from datetime import UTC, datetime

from bots.tradegenome_sentinel.live import compute_worker as cw
from bots.tradegenome_sentinel.tests.test_sentinel_live import live_source


class FakeRedis:
    def __init__(self):
        self.s = {}

    def xadd(self, name, fields, maxlen=None, approximate=True):
        self.s.setdefault(name, []).append((f"{len(self.s.get(name, [])) + 1}-0", fields))

    def xrange(self, name):
        return self.s.get(name, [])

    def set(self, k, v, ex=None):
        self.s[k] = v

    def get(self, k):
        return self.s.get(k)


def build(now):
    src, feed, *_ = live_source(now, end=now)
    feed.poll()
    return src, src.rebuild()


def test_two_separate_builds_of_the_same_minutes_publish_the_same_digest():
    now = datetime(2026, 4, 14, 10, 7, 30, tzinfo=UTC)
    (a, sa), (b, sb) = build(now), build(now)
    da, db_ = cw.digest(a, sa, "worker"), cw.digest(b, sb, "viewer")
    assert da["all"] == db_["all"] and set(cw.PARTS) <= set(da)
    r = FakeRedis()
    cw.Publisher("btc", "worker", a, r)(sa)
    cw.Publisher("btc", "viewer", b, r)(sb)
    out = cw.compare("btc", r)
    assert (out["common"], out["identical"], out["different_count"]) == (1, 1, 0)
    assert cw.explain("btc", sa["asof_ms"], r) == []  # the kept answers are equal too


def test_a_different_answer_is_reported_with_the_part_that_differs():
    r = FakeRedis()
    base = {"asof_ms": 1, "built_at": "x", "facts": "f", "regime": "g", "day": "d", "entryzones": "e", "all": "A"}
    r.xadd("md:shadow:compute:btc:worker", {"d": json.dumps(base)})
    r.xadd("md:shadow:compute:btc:viewer", {"d": json.dumps({**base, "day": "other", "all": "B"})})
    r.xadd("md:shadow:compute:btc:viewer", {"d": json.dumps({**base, "asof_ms": 2})})  # built by one side only: not compared
    out = cw.compare("btc", r)
    assert out["common"] == 1 and out["different_count"] == 1 and out["different"][0]["parts"] == ["day"]


def test_the_switch_is_empty_so_nothing_changes_until_a_market_is_listed():
    assert cw.listed("worker") == set()
