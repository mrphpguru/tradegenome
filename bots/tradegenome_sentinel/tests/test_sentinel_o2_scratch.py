"""O-2 pre-P7 scratch measurement (18_O2_SCRATCH_MEASUREMENT.md): the alternative-rule wrapper's semantics, the
classification of the authoritative run's 46 absorptions, and the published report against the ledgers it came from.
Real-data tests skip when the gitignored ledgers are not built on this machine.
"""
from __future__ import annotations

import hashlib
import json
from datetime import datetime, timezone
from types import SimpleNamespace as NS

import pytest

from bots.tradegenome_sentinel.modules.sweep_reclaim.module import MANIFEST_02, SweepReclaim02
from bots.tradegenome_sentinel.research import o2_scratch as o2

T = datetime(2026, 5, 5, 14, 27, tzinfo=timezone.utc)
EARLIER = datetime(2026, 5, 5, 14, 24, tzinfo=timezone.utc)


def _engine(*cands):
    return NS(_candidates={c.id: c for c in cands})


def _cand(cid, anchor, state, ended_at=None, module="sweep_reclaim"):
    history = (NS(at=ended_at),) if ended_at else (NS(at=EARLIER),)
    return NS(id=cid, module_id=module, anchors=(anchor,), state=state, history=history)


def test_wrapper_keeps_the_sr_02_manifest_so_candidate_ids_match():
    for rule in o2.RULES:
        m = o2.SweepReclaim02O2Alt(rule)
        assert isinstance(m, SweepReclaim02) and m.manifest is MANIFEST_02
    with pytest.raises(ValueError):
        o2.SweepReclaim02O2Alt("absorb_anything")


@pytest.mark.parametrize("rule, same_instant_open", [("open_at_step", False), ("open_at_instant_start", True)])
def test_open_survivor_semantics(rule, same_instant_open):
    m = o2.SweepReclaim02O2Alt(rule)
    m.engine = _engine(_cand("a", "f-open", "DEVELOPING"), _cand("b", "f-earlier", "INVALIDATED", EARLIER),
                       _cand("c", "f-same", "INVALIDATED", T), _cand("d", "f-bo", "DEVELOPING", module="breakout_retest"))
    assert m._open("f-open", T) is True
    assert m._open("f-earlier", T) is False
    assert m._open("f-same", T) is same_instant_open
    assert m._open("f-bo", T) is False  # another module's candidate is never an sr survivor
    assert m._open("f-none", T) is False  # no candidate holds the anchor


LEDGER = o2.FROZEN_LEDGER
real = pytest.mark.skipif(not LEDGER.exists(), reason="the authoritative P4 ledger is not built here")


@pytest.fixture(scope="module")
def frozen():
    assert hashlib.sha256(LEDGER.read_bytes()).hexdigest() == o2.FROZEN_SHA256
    return o2.load(LEDGER)


@real
def test_the_46_absorptions_split_26_15_5_as_recorded(frozen):
    cases = o2.classify(frozen)
    assert len(cases) == 46
    assert {k: sum(c["class"] == k for c in cases) for k in ("open", "ended_earlier_instant", "ended_same_instant",
                                                             "no_survivor")} == \
        {"open": 26, "ended_earlier_instant": 15, "ended_same_instant": 5, "no_survivor": 0}
    affected = [c for c in cases if c["class"] != "open"]
    assert sum(c["path"] == "sweep" for c in affected) == 14 and sum(c["path"] == "poi" for c in affected) == 6
    ends = lambda k: sorted(c["survivor_end"]["reason"] for c in affected if c["class"] == k)
    assert ends("ended_earlier_instant") == ["sr.CONFLUENCE_ABSORBED"] * 2 + ["sr.CONTEXT_INVALIDATED"] * 13
    assert ends("ended_same_instant") == ["sr.CONTEXT_INVALIDATED"] * 4 + ["sr.ZONE_INVALIDATED"]
    zone = next(c for c in affected if c["survivor_end"]["reason"] == "sr.ZONE_INVALIDATED")
    assert zone["survivor"] == "77b7bf87dd0797ea" and zone["anchor"] == "3fad05a13b8f243c"


REPORT = o2.OUT / "report.json"


@pytest.mark.skipif(not REPORT.exists() or not all((o2.OUT / r / "ledger.jsonl").exists() for r in o2.RULES),
                    reason="the O-2 scratch runs are not built here")
def test_report_matches_its_ledgers(frozen):
    rep = json.loads(REPORT.read_text(encoding="utf-8"))
    assert rep["frozen_ledger_sha256"] == o2.FROZEN_SHA256
    control = o2.OUT / "approved" / "ledger.jsonl"
    assert hashlib.sha256(control.read_bytes()).hexdigest() == o2.FROZEN_SHA256 and rep["control"]["reproduces_frozen"]
    for rule in o2.ALTERNATIVES:
        path = o2.OUT / rule / "ledger.jsonl"
        assert hashlib.sha256(path.read_bytes()).hexdigest() == rep["rules"][rule]["ledger_sha256"]
    assert json.loads(json.dumps(o2.report(), sort_keys=True)) == rep
    assert rep["rules"]["open_at_instant_start"]["affected"]["by_class"]["ended_same_instant"]["changed"] == 0
