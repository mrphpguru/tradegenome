"""The sr-0.4 oracle (`research/oracle_st3_sr04`; 13_… §20; CTO decision 2026-10-17): independence, its exact
difference from the sr-0.2 and sr-0.3 oracles, and the published report against the sr-0.4 run: no discrepancy in any
unit, the 265 instants before the first stage-3 bar still UNEVALUABLE (the very instants the sr-0.2 oracle reported),
the four confluence-decided POI primaries AMBIGUOUS, and the same 45 SETUPs.
"""
from __future__ import annotations

import ast
import json
import sys
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.research.oracle_st3 import run as run_02
from bots.tradegenome_sentinel.research.oracle_st3_sr03 import run as run_03
from bots.tradegenome_sentinel.research.oracle_st3_sr04 import inputs as io
from bots.tradegenome_sentinel.research.oracle_st3_sr04 import run as rn

PKG = Path(rn.__file__).resolve().parent
REPORT, FINDINGS = rn.OUT / "report.json", rn.OUT / "findings.jsonl"
OLD_FINDINGS = run_02.OUT / "findings.jsonl"


def _code(p: Path) -> str:
    """Source without comments and docstrings, so only executable differences count."""
    tree = ast.parse(p.read_text(encoding="utf-8"))
    for node in ast.walk(tree):
        if isinstance(node, (ast.FunctionDef, ast.ClassDef, ast.Module, ast.AsyncFunctionDef)) and node.body and \
                isinstance(node.body[0], ast.Expr) and isinstance(getattr(node.body[0], "value", None), ast.Constant):
            node.body = node.body[1:] or [ast.Pass()]
    return ast.unparse(tree)


def test_the_sr04_oracle_imports_only_the_standard_library_and_itself():
    allowed = set(sys.stdlib_module_names)
    for path in PKG.glob("*.py"):
        for node in ast.walk(ast.parse(path.read_text(encoding="utf-8"))):
            if isinstance(node, ast.ImportFrom) and not node.level:
                assert node.module.split(".")[0] in allowed, (path.name, node.module)
            elif isinstance(node, ast.Import):
                assert all(a.name.split(".")[0] in allowed for a in node.names), path.name


def test_engine_is_the_sr02_oracle_engine_and_the_rest_is_the_sr03_oracle():
    """sr-0.4 reverts exactly sr-0.3's §19.4 identity and §19.3 reason (back to the sr-0.2 oracle's document readings)
    and keeps sr-0.3's S-2 hold order and `formed_at`; only paths, labels and the pinned ledger differ otherwise."""
    old, s3 = Path(run_02.__file__).parent, Path(run_03.__file__).parent
    assert _code(PKG / "engine.py") == _code(old / "engine.py")
    for name in ("calendar.py", "derived.py", "facts.py", "ledger.py", "series.py"):
        assert _code(PKG / name) == _code(s3 / name), name
    assert io.LEDGER_RUN == "p4_960ed0f706a1"


@pytest.fixture(scope="module")
def report():
    if not REPORT.exists():
        pytest.skip("the sr-0.4 oracle report is not built here")
    return json.loads(REPORT.read_text(encoding="utf-8"))


def test_report_is_this_code_on_the_sr04_ledger(report):
    assert report["code_sha256"] == rn.code_identity()
    assert report["inputs"]["ledger_sha256"] == io.LEDGER_SHA256
    assert report["versions"]["modules"] == ["sr-0.4", "bo-0.2"]


def test_no_discrepancy_in_any_unit_and_every_decision_passes(report):
    counts = report["counts"]
    assert not any("DISCREPANCY" in v for v in counts.values()), counts
    assert counts["decision"] == {"PASS": 40412}
    s = report["setups"]
    assert s["ledger"] == s["oracle_compared_run"] == s["oracle_documents_only"] == 45
    assert s["documents_only_vs_ledger"] == {"same": 45, "oracle_only": [], "ledger_only": []}


def test_the_265_stay_unevaluable_at_exactly_the_sr02_oracle_instants(report):
    assert report["counts"]["candidate_instant"]["UNEVALUABLE"] == 265
    if not OLD_FINDINGS.exists():
        pytest.skip("the sr-0.2 oracle findings are not built here")
    key = lambda f: (f["at"][0][1], f["at"][0][2], f["at"][1])  # noqa: E731
    load = lambda p: [json.loads(x) for x in p.read_text(encoding="utf-8").splitlines()]  # noqa: E731
    new = sorted(key(f) for f in load(FINDINGS) if f["verdict"] == "UNEVALUABLE")
    old = sorted(key(f) for f in load(OLD_FINDINGS) if f["verdict"] == "UNEVALUABLE")
    assert new == old and all("no_stage3_bar_yet" in f["why"] for f in load(FINDINGS) if f["verdict"] == "UNEVALUABLE")


def test_the_four_confluence_decided_primaries_are_ambiguous_not_assumed(report):
    assert report["counts"]["candidate"] == {"PASS": 1091, "AMBIGUOUS": 4}
    rows = [json.loads(x) for x in FINDINGS.read_text(encoding="utf-8").splitlines()]
    amb = sorted((f["at"][1][:16], f["at"][0][2]) for f in rows if f["unit"] == "candidate")
    assert amb == [("2026-04-23T14:03", "43c85e37bb35cced"), ("2026-05-04T10:06", "6de565adeee06b61"),
                   ("2026-05-11T13:03", "eff2baaa1bf5abc7"), ("2026-06-04T02:57", "ce5b7364e3d8711b")]
