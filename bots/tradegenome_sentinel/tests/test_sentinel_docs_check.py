"""docs/docs_check.py: work without its docs is stopped (owner, 27 Dec 2026; SC-1 R20)."""
import importlib.util
import subprocess
from pathlib import Path

import pytest

REPO = Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location("docs_check", REPO / "docs" / "docs_check.py")
docs_check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(docs_check)


def put(root, rel, text="x\n"):
    p = root / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(text, encoding="utf-8")


def commit(root, msg="work"):
    subprocess.run(["git", "add", "-A"], cwd=root, check=True)
    subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.com", "commit", "-qm", msg], cwd=root, check=True)


@pytest.fixture
def repo(tmp_path):
    subprocess.run(["git", "init", "-q"], cwd=tmp_path, check=True)
    put(tmp_path, "docs/INDEX.md", "# INDEX\n")
    put(tmp_path, "docs/TODO.md", "# TODO\n")
    commit(tmp_path, "start")
    return tmp_path


def found(root):
    return docs_check.commits(root, "HEAD~1..HEAD")


def test_the_repo_itself_is_clean():
    assert docs_check.check() == []


def test_code_alone_is_stopped(repo):
    put(repo, "app/A.php")
    commit(repo)
    assert len(found(repo)) == 2


def test_code_with_todo_and_its_doc_passes(repo):
    put(repo, "app/A.php")
    put(repo, "docs/TODO.md", "# TODO\n- line\n")
    put(repo, "docs/memory/a.md")
    commit(repo)
    assert found(repo) == []


def test_a_new_place_must_say_what_was_looked_at_first(repo):
    put(repo, "config/mine.json")
    put(repo, "docs/TODO.md", "# TODO\n- line\n")
    put(repo, "docs/memory/a.md")
    commit(repo)
    assert len(found(repo)) == 1 and "Looked first" in found(repo)[0]
    put(repo, "app/Livewire/New.php")
    put(repo, "docs/TODO.md", "# TODO\n- line\n- Looked first: the Auto trade page, it has no such list\n")
    put(repo, "docs/memory/a.md", "y\n")
    commit(repo)
    assert found(repo) == []


def test_the_todo_line_is_never_waived(repo):
    put(repo, "app/A.php")
    commit(repo, "fix a typo\n\nDocs-not-needed: only a spelling fix on a label")
    assert found(repo) == ["code changed (app/A.php) without a dated line in docs/TODO.md"]


def test_tests_alone_need_no_docs(repo):
    put(repo, "bots/x/tests/test_a.py")
    commit(repo)
    assert found(repo) == []


def test_a_new_doc_needs_its_index_line(repo):
    put(repo, "docs/NEW.md")
    commit(repo)
    assert found(repo) == ["docs/NEW.md: new doc without a line in docs/INDEX.md"]


def test_a_mockup_needs_a_row_and_a_link_back(tmp_path):
    m = docs_check.MOCKUPS
    put(tmp_path, f"{m}/132_new/index.html")
    assert "no row" in docs_check.mockups(tmp_path)[0]
    put(tmp_path, f"{m}/README.md", "| 132 | [`132_new/`](132_new/index.html) | x | WAITS | - | [doc](../9_DOC.md) |\n")
    put(tmp_path, "docs/AiBot/TradeGenomeSentinel/9_DOC.md")
    assert "does not link back" in docs_check.mockups(tmp_path)[0]
    put(tmp_path, "docs/AiBot/TradeGenomeSentinel/9_DOC.md", "[132](mockups/132_new/index.html)\n")
    assert docs_check.mockups(tmp_path) == []
