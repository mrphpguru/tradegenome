"""viewer/answers.py (doc 92, A1): recorded answers compare content, never bookkeeping."""
from datetime import datetime, timezone

from bots.tradegenome_sentinel.viewer import answers as A


def test_canonical_drops_only_bookkeeping():
    x = {"status": {"state": "LIVE", "now": "x"}, "built_at": "t", "timing": {"a": 1},
         "mtf": {"status": "ready", "verification": {"at": "t"}, "regime": {"1H": [{"at": "2026-11-20", "label": "up"}]}},
         "seconds": 1.2, "zones": [{"price": 1}], "at": datetime(2026, 11, 20, tzinfo=timezone.utc)}
    assert A.canonical(x) == {"mtf": {"status": "ready", "regime": {"1H": [{"at": "2026-11-20", "label": "up"}]}},
                              "zones": [{"price": 1}], "at": "2026-11-20T00:00:00+00:00"}


def test_compare_finds_where():
    a = {"market": "cl", "asof": "x", "answers": {"k": {"bars": [{"c": "1.0"}, {"c": "2.0"}]}, "same": [1]}}
    b = {"market": "cl", "asof": "x", "answers": {"k": {"bars": [{"c": "1.0"}, {"c": "2.1"}]}, "same": [1]}}
    for r in (a, b):
        r["sha"] = {k: A.sha(v) for k, v in r["answers"].items()}
    assert A.compare(a, a) == []
    assert A.compare(a, b) == ["k: /bars[1]/c: '2.0' vs '2.1'"]
    assert A.compare(a, {**b, "asof": "y"})[0].startswith("different recordings")


def test_first_difference_shapes():
    assert A.first_difference([1, 2], [1]) == ": 2 vs 1 items"
    assert A.first_difference({"a": 1}, {"b": 1}) == "/a: only in A"
    assert A.first_difference({"a": 1}, {"a": "1"}) == "/a: int vs str"


def test_sample_days_spread_and_last():
    days = [f"2026-01-{i:02d}" for i in range(1, 31)]
    s = A.sample_days(days, 5)
    assert s[-3:] == days[-3:] and days[0] in s and len(s) <= 8
    assert A.sample_days(days[:6], 5) == days[:6]
