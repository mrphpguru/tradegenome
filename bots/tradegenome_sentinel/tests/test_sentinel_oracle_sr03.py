"""The sr-0.3 oracle (`research/oracle_st3_sr03`, 21_SR_0_3_FIX_PLAN.md §5 step 3): independence, the §19 changes
against the sr-0.2 oracle, and the pre-registered acceptance assertions O-1 … O-5 on its published report. The
assertions are fixed before the run and are never relaxed after it.
"""
from __future__ import annotations

import ast
import hashlib
import json
import re
import sys
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.research.oracle_st3 import engine as en_old
from bots.tradegenome_sentinel.research.oracle_st3 import run as run_old
from bots.tradegenome_sentinel.research.oracle_st3_sr03 import engine as en
from bots.tradegenome_sentinel.research.oracle_st3_sr03 import inputs as io
from bots.tradegenome_sentinel.research.oracle_st3_sr03 import run as rn

PKG = Path(rn.__file__).resolve().parent
OLD_REPORT = run_old.OUT / "report.json"
# the 24 documents-only decision differences of the sr-0.2 oracle (19_… §6), unchanged by sr-0.3 (zone far-side reading)
KNOWN_DOCS_ONLY = json.loads(OLD_REPORT.read_text(encoding="utf-8"))["documents_only_decisions"]["instants"] \
    if OLD_REPORT.exists() else None


# One named reading: a READINGS name or `hold_order` (identifiers), or the structured risk-order reading ('risk', k).
READING = re.compile(r"\('risk', ([1-9][0-9]*)\)|([A-Za-z_][A-Za-z0-9_]*)")


def named_readings(why: str) -> list[str]:
    """Parse an AMBIGUOUS reason ("readings: a,b,…") into exact named readings, never by splitting on commas: each
    token is matched whole, tokens are separated by single commas, and the whole text must be consumed. A token that
    is not a known reading, or any leftover text, raises ValueError (test-change note 2026-10-16, O-5)."""
    text = why.removeprefix("readings: ")
    out, i = [], 0
    while True:
        m = READING.match(text, i)
        if m is None:
            raise ValueError(f"not a named reading at {i}: {text!r}")
        name = m.group(0)
        if m.group(2) is not None and name not in en.READINGS and name != "hold_order":
            raise ValueError(f"unknown reading {name!r}")
        out.append(name)
        i = m.end()
        if i == len(text):
            return out
        if text[i] != ",":
            raise ValueError(f"unexpected text at {i}: {text!r}")
        i += 1


@pytest.mark.parametrize("why, expected", [
    ("readings: ('risk', 1)", ["('risk', 1)"]),
    ("readings: ('risk', 2)", ["('risk', 2)"]),
    ("readings: absorb_after_progress", ["absorb_after_progress"]),
    ("readings: hold_order", ["hold_order"]),
    ("readings: ('risk', 1),zone_set_no_target", ["('risk', 1)", "zone_set_no_target"]),
    ("readings: stage4_from_passing_bar,window_pass_only_at_exact_close",
     ["stage4_from_passing_bar", "window_pass_only_at_exact_close"]),
])
def test_named_readings_are_parsed_whole(why, expected):
    assert named_readings(why) == expected


@pytest.mark.parametrize("why", [
    "readings: ('risk'", "readings:  1)", "readings: no_such_reading", "readings: ('risk', 0)",
    "readings: ('risk', 1),", "readings: absorb_after_progress;hold_order", "readings: D1_window_pass_after_last_entry",
])
def test_anything_else_is_refused(why):
    with pytest.raises(ValueError):
        named_readings(why)


def test_every_reading_the_oracle_can_name_parses():
    for name in en.READINGS:
        assert named_readings(f"readings: {name}") == [name]


def test_the_sr03_oracle_imports_only_the_standard_library_and_itself():
    allowed = set(sys.stdlib_module_names)
    for path in PKG.glob("*.py"):
        for node in ast.walk(ast.parse(path.read_text(encoding="utf-8"))):
            if isinstance(node, ast.ImportFrom) and not node.level:
                assert node.module.split(".")[0] in allowed, (path.name, node.module)
            elif isinstance(node, ast.Import):
                assert all(a.name.split(".")[0] in allowed for a in node.names), path.name


def test_the_sr02_oracle_is_unchanged_so_its_report_stays_reproducible():
    if not OLD_REPORT.exists():
        pytest.skip("the sr-0.2 oracle report is not built here")
    assert json.loads(OLD_REPORT.read_text(encoding="utf-8"))["code_sha256"] == run_old.code_identity()


@pytest.fixture(scope="module")
def market():
    if not io.CACHE_1M.exists():
        pytest.skip("the gated cache is not on this machine")
    mk, _ = rn.prepare()
    return mk


def test_poi_identity_is_the_time_invariant_key(market):
    """13_… §19.4: every POI anchor is (4H > 1H, newer formed_at, lowest id) of its group; no admissible set remains."""
    sr, _ = en.build_anchors(market)
    pois = [a for a in sr if a.path == "poi"]
    assert pois and all(a.admissible_primaries == () for a in pois)
    by_id = {f.id: f for f in market.facts}
    for a in pois:
        members = [a.fact] + [by_id[m] for m in a.members]
        assert a.fact is min(members, key=lambda f: ({"4H": 0, "1H": 1}[f.tf], -f.formed_at, f.id))
    old_sr, _ = en_old.build_anchors(run_old.prepare()[0])
    multi = {a.vis: a for a in old_sr if a.path == "poi" and len(a.admissible_primaries) > 1 and a.vis >= io.DEV_FROM}
    assert len(multi) == 4  # the four development groups the sr-0.2 oracle reported AMBIGUOUS (one more is warm-up)


REPORT = rn.OUT / "report.json"
published = pytest.mark.skipif(not REPORT.exists(), reason="the sr-0.3 oracle run is not built here")


@published
def test_o1_to_o5_preregistered_assertions():
    rep = json.loads(REPORT.read_text(encoding="utf-8"))
    counts = rep["counts"]
    assert rep["code_sha256"] == rn.code_identity() and rep["inputs"]["ledger_sha256"] == io.LEDGER_SHA256
    # O-1: no discrepancy in any unit
    assert not any("DISCREPANCY" in v for v in counts.values()), {u: v for u, v in counts.items() if "DISCREPANCY" in v}
    # O-2: every decision passes
    assert counts["decision"] == {"PASS": 40412}
    # O-3: 45 SETUPs, the same in the compared and the documents-only runs
    s = rep["setups"]
    assert s["ledger"] == s["oracle_compared_run"] == s["oracle_documents_only"] == 45
    assert s["documents_only_vs_ledger"] == {"same": 45, "oracle_only": [], "ledger_only": []}
    # O-4: §19.3 defines the reason before the first stage-3 bar, so nothing stays unevaluable
    assert "UNEVALUABLE" not in counts["candidate_instant"]
    # O-5: every ambiguity is a named reading or the hold order; the documents-only decision differences are the
    # known 24 instants of the zone far-side reading
    for why in rep["reasons"].get("candidate_instant AMBIGUOUS", {}):
        assert named_readings(why), why  # raises unless every token is a named reading or the hold order
    assert sorted(rep["documents_only_decisions"]["instants"]) == sorted(KNOWN_DOCS_ONLY)


@published
def test_the_sr03_report_files_are_hashed_and_the_sr02_outputs_untouched():
    files = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in rn.OUT.iterdir()}
    assert set(files) == {"report.json", "findings.jsonl"}
    old = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in run_old.OUT.iterdir()}
    assert old == {"report.json": "2d3754c68b1ddd78743192d0e3587d4d66aac9b9e63d810386ad00fdc2998075",
                   "findings.jsonl": "1045b48e6c7abd900ee073b4807f980b05de46601fc674093f371d58962a0829"}
