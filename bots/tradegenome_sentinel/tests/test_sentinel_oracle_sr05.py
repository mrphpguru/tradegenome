"""The sr-0.5 oracle (`research/oracle_st3_sr05`; 13_… §21; 26_ §5, AC-14): independence, its exact difference from the
sr-0.4 oracle (one rule: the reason before the first stage-3 window bar is `sr.STAGE3_PENDING`, no longer UNSPECIFIED),
and its report against the sr-0.5 run: no discrepancy in any unit, no UNEVALUABLE candidate-instant, every decision
PASS and the same 45 SETUPs, also from the documents alone.
"""
from __future__ import annotations

import ast
import json
import sys
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.research.oracle_st3_sr04 import run as run_04
from bots.tradegenome_sentinel.research.oracle_st3_sr05 import inputs as io
from bots.tradegenome_sentinel.research.oracle_st3_sr05 import run as rn

PKG = Path(rn.__file__).resolve().parent
OLD = Path(run_04.__file__).resolve().parent
REPORT, FINDINGS = rn.OUT / "report.json", rn.OUT / "findings.jsonl"
RULE_04 = 'return Out("stay", reason=UNSPEC + ":no_stage3_bar_yet")'
RULE_05 = 'return Out("stay", reason="sr.STAGE3_PENDING")'


def _code(p: Path) -> str:
    """Source without comments and docstrings, so only executable differences count."""
    tree = ast.parse(p.read_text(encoding="utf-8"))
    for node in ast.walk(tree):
        if isinstance(node, (ast.FunctionDef, ast.ClassDef, ast.Module, ast.AsyncFunctionDef)) and node.body and \
                isinstance(node.body[0], ast.Expr) and isinstance(getattr(node.body[0], "value", None), ast.Constant):
            node.body = node.body[1:] or [ast.Pass()]
    return ast.unparse(tree)


def test_the_sr05_oracle_imports_only_the_standard_library_and_itself():
    allowed = set(sys.stdlib_module_names)
    for path in PKG.glob("*.py"):
        for node in ast.walk(ast.parse(path.read_text(encoding="utf-8"))):
            if isinstance(node, ast.ImportFrom) and not node.level:
                assert node.module.split(".")[0] in allowed, (path.name, node.module)
            elif isinstance(node, ast.Import):
                assert all(a.name.split(".")[0] in allowed for a in node.names), path.name


def test_only_the_pending_rule_differs_from_the_sr04_oracle():
    old, new = (OLD / "engine.py").read_text(encoding="utf-8"), (PKG / "engine.py").read_text(encoding="utf-8")
    assert old.count(RULE_04) == 1 and new.count(RULE_05) == 1 and RULE_04 not in new
    assert _code(PKG / "engine.py") == _code(OLD / "engine.py").replace(
        "return Out('stay', reason=UNSPEC + ':no_stage3_bar_yet')", "return Out('stay', reason='sr.STAGE3_PENDING')")
    for name in ("calendar.py", "derived.py", "facts.py", "ledger.py", "series.py"):
        assert (PKG / name).read_bytes() == (OLD / name).read_bytes(), name
    assert io.LEDGER_RUN != "p4_960ed0f706a1"


@pytest.fixture(scope="module")
def report():
    if not REPORT.exists():
        pytest.skip("the sr-0.5 oracle report is not built here")
    return json.loads(REPORT.read_text(encoding="utf-8"))


def test_report_is_this_code_on_the_sr05_ledger(report):
    assert report["code_sha256"] == rn.code_identity()
    assert report["inputs"]["ledger_sha256"] == io.LEDGER_SHA256
    assert report["versions"] == {"engine": "eng-0.3", "modules": ["sr-0.5", "bo-0.2"], "facts": "lq-0.5"}


def test_ac14_no_discrepancy_no_unevaluable_every_decision_passes_same_setups(report):
    counts = report["counts"]
    assert not any("DISCREPANCY" in v for v in counts.values()), counts
    assert "UNEVALUABLE" not in counts["candidate_instant"], counts["candidate_instant"]
    assert counts["decision"] == {"PASS": 40412}
    s = report["setups"]
    assert s["ledger"] == s["oracle_compared_run"] == s["oracle_documents_only"] == 45
    assert s["documents_only_vs_ledger"] == {"same": 45, "oracle_only": [], "ledger_only": []}
    assert not [f for f in map(json.loads, FINDINGS.read_text(encoding="utf-8").splitlines())
                if "no_stage3_bar_yet" in json.dumps(f)]
