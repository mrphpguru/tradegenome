"""Observer snapshot loader: verification refuses unsafe snapshots before anything is written; row building is exact."""
import copy
import hashlib
import json
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.store import observer_load as ol


def snap(facts, regime=None):
    s = {"facts": facts, "regime": regime or {"15M": []}, "definition": "lq-0.2", "regime_version": "regime-0.1"}
    s["facts_sha256"] = hashlib.sha256(json.dumps(facts, sort_keys=True).encode()).hexdigest()
    return s


def fact(fid, events=(), **kw):
    f = {"id": fid, "kind": "liq.level", "tf": "1H", "side": "buy_side", "price": "4100.5",
         "formed_at": "2026-03-02 10:00:00+00:00", "confirmed_at": "2026-03-02 12:00:00+00:00", "derived_from": [],
         "attributes": {}, "events": list(events)}
    f.update(kw)
    return f


def test_a_valid_snapshot_verifies():
    ol.verify(snap([fact("a"), fact("b", [{"kind": "pooled", "at": "2026-03-02 13:00:00+00:00",
                                            "attributes": {"pool": "a"}}])]))


@pytest.mark.parametrize("mutate, message", [
    (lambda s: s["facts"].append(copy.deepcopy(s["facts"][0])), "facts_sha256"),
])
def test_tampered_facts_fail_the_hash(mutate, message):
    s = snap([fact("a")])
    mutate(s)
    with pytest.raises(ol.SnapshotInvalid, match=message):
        ol.verify(s)


def test_duplicate_ids_events_and_dangling_references_are_refused():
    with pytest.raises(ol.SnapshotInvalid, match="duplicate fact ids"):
        ol.verify(snap([fact("a"), fact("a", price="4200")]))
    ev = {"kind": "taken", "at": "2026-03-02 13:00:00+00:00", "attributes": {}}
    with pytest.raises(ol.SnapshotInvalid, match="duplicate"):
        ol.verify(snap([fact("a", [ev, ev])]))
    with pytest.raises(ol.SnapshotInvalid, match="does not resolve"):
        ol.verify(snap([fact("a", [{"kind": "pooled", "at": "2026-03-02 13:00:00+00:00", "attributes": {"pool": "zz"}}])]))


def test_atr_beyond_decimal_40_28_is_refused_and_exact_values_pass():
    ok = {"15M": [{"opened_at": "2026-03-02 10:00:00+00:00", "at": "2026-03-02 10:15:00+00:00", "label": "ranging",
                   "structure": "BULLISH", "volatility": "normal", "atr": "172.1247458217322098427579754"}]}
    ol.verify(snap([fact("a")], ok))
    bad = copy.deepcopy(ok)
    bad["15M"][0]["atr"] = "1." + "1" * 29
    with pytest.raises(ol.SnapshotInvalid, match="DECIMAL"):
        ol.verify(snap([fact("a")], bad))


def test_rows_are_built_exactly_without_recalculation():
    r = ol.fact_row(fact("a", attributes={"tolerance": "2.4223901022521204113217220"}))
    assert r["price"] == Decimal("4100.5") and r["formed_at_ms"] == 1772445600000
    assert r["attributes"] == {"tolerance": "2.4223901022521204113217220"}
    g = ol.regime_row("1H", {"opened_at": "2026-03-02 10:00:00+00:00", "at": "2026-03-02 11:00:00+00:00",
                              "label": "trending_up", "structure": "BULLISH", "volatility": "normal", "atr": None})
    assert g["atr"] is None and g["at_ms"] - g["opened_at_ms"] == 3_600_000


def test_snapshot_key_is_deterministic_and_version_bound():
    s = snap([fact("a")])
    assert ol.snapshot_key(s) == ol.snapshot_key(copy.deepcopy(s))
    s2 = dict(s, regime_version="regime-0.2")
    assert ol.snapshot_key(s2) != ol.snapshot_key(s)


def test_a_price_that_would_round_in_decimal_18_6_is_refused():
    with pytest.raises(ol.SnapshotInvalid, match=r"DECIMAL\(18,6\)"):
        ol.verify(snap([fact("a", price="4100.1234567")]))
