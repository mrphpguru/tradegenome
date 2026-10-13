"""The TradeGenome Sentinel and the Senior EMA Coach never import each other."""
import ast
import subprocess
import sys
from pathlib import Path

BOTS = Path(__file__).resolve().parents[2]
REPO = BOTS.parent


def imported_modules(package: Path) -> dict[str, set[str]]:
    out = {}
    for path in package.rglob("*.py"):
        if "__pycache__" in path.parts:
            continue
        names = set()
        for node in ast.walk(ast.parse(path.read_text(encoding="utf-8"))):
            if isinstance(node, ast.Import):
                names.update(a.name for a in node.names)
            elif isinstance(node, ast.ImportFrom) and node.module:
                names.add(node.module)
        out[str(path.relative_to(REPO))] = names
    return out


def test_tradegenome_sentinel_imports_nothing_from_the_coach():
    offenders = {f: n for f, n in imported_modules(BOTS / "tradegenome_sentinel").items()
                 if any(m.startswith("bots.xau_screenshot") or m.startswith("xau_screenshot") for m in n)}
    assert offenders == {}


def test_coach_imports_nothing_from_the_tradegenome_sentinel():
    offenders = {f: n for f, n in imported_modules(BOTS / "xau_screenshot").items()
                 if any("tradegenome_sentinel" in m for m in n)}
    assert offenders == {}


def test_loading_the_data_layer_loads_no_coach_module():
    code = ("import sys; sys.path.insert(0, r'%s');"
            "import bots.tradegenome_sentinel.data.gate, bots.tradegenome_sentinel.data.asof;"
            "print(sorted(m for m in sys.modules if m.startswith('bots.xau_screenshot')))" % REPO)
    out = subprocess.run([sys.executable, "-I", "-c", code], capture_output=True, text=True, check=True)
    assert out.stdout.strip() == "[]"
