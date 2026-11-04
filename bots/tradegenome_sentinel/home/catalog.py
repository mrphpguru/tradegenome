"""What the home page lists: experiments found in every git worktree, and the docs. New research folders appear by
themselves, so nobody has to edit a list. Read-only."""
from __future__ import annotations

import html as html_mod
import re
import subprocess
from dataclasses import dataclass
from pathlib import Path

REPO = Path(__file__).resolve().parents[3]
SENTINEL_DOCS = Path("docs/AiBot/TradeGenomeSentinel")
AIBOT_DOCS = REPO / "docs" / "AiBot"
SKIP_PARTS = {"scripts", "generator", "evidence", "__pycache__", "data", "node_modules"}
KEY_DOCS = {
    "HANDOVER.md": "What changed lately and how home and office stay in step",
    "11_LIVE_VIEWER.md": "The live chart, what it shows, and restarts",
    "34_ALERTS.md": "Every alert, its settings, Telegram",
    "37_PAGE_LAYOUT.md": "How the chart page is arranged",
    "47_EMA5_SNAPBACK_SPEC.md": "EMA5 rule, versions, validation",
    "50_EMA_BUY_15M.md": "EMA buy 15M rule and results",
    "49_STRATEGY_TRACKING.md": "How the Strategies page measures a strategy",
    "48_STRATEGY_LIBRARY.md": "How the Strategy library is organised",
    "46_ENGINE_MAP.md": "Which engine does what",
    "00_MASTER_PLAN.md": "The Sentinel plan",
}


@dataclass(frozen=True)
class Tree:
    path: Path
    branch: str


def worktrees(repo: Path = REPO) -> list[Tree]:
    try:
        out = subprocess.run(["git", "-C", str(repo), "worktree", "list", "--porcelain"], capture_output=True,
                             text=True, timeout=15, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0)).stdout
    except (OSError, subprocess.SubprocessError):
        return [Tree(repo, "main")]
    trees, path = [], None
    for line in out.splitlines():
        if line.startswith("worktree "):
            path = Path(line[9:])
        elif line.startswith("branch ") and path:
            trees.append(Tree(path, line[7:].removeprefix("refs/heads/")))
    return trees or [Tree(repo, "main")]


def _is_experiment(name: str) -> bool:
    return name.startswith(("research_", "independent_review")) or name.endswith("_reviews")


def _folders(base: Path) -> list[Path]:
    found = []
    if base.is_dir():
        for d in sorted(p for p in base.iterdir() if p.is_dir()):
            if _is_experiment(d.name):
                found.append(d)
                found += [x for x in sorted(d.iterdir()) if x.is_dir() and _is_experiment(x.name)]
    return found


def page_title(p: Path) -> str:
    try:
        with open(p, encoding="utf-8", errors="replace") as f:
            m = re.search(r"<title>([^<]*)", f.read(8192))
    except OSError:
        m = None
    return html_mod.unescape(m.group(1)).strip() if m and m.group(1).strip() else p.stem.replace("_", " ")


def md_title(p: Path) -> str:
    try:
        with open(p, encoding="utf-8", errors="replace") as f:
            for line in f:
                if line.startswith("# "):
                    return line[2:].strip().replace("**", "").replace("`", "")
    except OSError:
        pass
    return p.stem.replace("_", " ")


def md_blurb(p: Path, limit: int = 190) -> str:
    """The first plain paragraph of a README, as the one line under an experiment's name."""
    try:
        lines = p.read_text(encoding="utf-8", errors="replace").splitlines()
    except OSError:
        return ""
    para: list[str] = []
    for line in lines:
        s = line.strip()
        if not s:
            if para:
                break
            continue
        if s.startswith(("#", "|", "```", "- ", "* ", ">", "<", "---")):
            if para:
                break
            continue
        para.append(s)
    text = re.sub(r"\[([^\]]*)\]\([^)]*\)", r"\1", " ".join(para)).replace("*", "").replace("`", "")
    return text if len(text) <= limit else text[:limit].rsplit(" ", 1)[0] + "…"


def _pretty(name: str) -> str:
    name = re.sub(r"^research_", "", name)
    name = re.sub(r"_(\d{4}-\d{2}-\d{2})$", "", name)
    return name.replace("_", " ").strip().capitalize()


def _files(folder: Path) -> tuple[list[Path], list[Path]]:
    pages, docs = [], []
    stack = [folder]
    while stack:
        d = stack.pop()
        for p in sorted(d.iterdir()):
            if p.is_dir():
                if p.name not in SKIP_PARTS and not _is_experiment(p.name):
                    stack.append(p)
            elif p.suffix == ".html" and "template" not in p.name:
                pages.append(p)
            elif p.suffix == ".md" and d == folder:
                docs.append(p)
    return pages, docs


def experiments(trees: list[Tree] | None = None) -> dict[str, dict]:
    """Every experiment folder by id. One that exists in several worktrees is listed once, from the newest copy."""
    out: dict[str, dict] = {}
    for tree in trees if trees is not None else worktrees():
        for folder in _folders(tree.path / SENTINEL_DOCS):
            pages, docs = _files(folder)
            if not pages and not docs:
                continue
            newest = max(p.stat().st_mtime for p in pages + docs)
            if folder.name in out and out[folder.name]["updated"] >= newest:
                continue
            readme = folder / "README.md"
            out[folder.name] = {
                "id": folder.name, "folder": folder, "branch": tree.branch, "updated": newest,
                "name": md_title(readme if readme.exists() else folder / "REPORT.md") if readme.exists() or (folder / "REPORT.md").exists() else _pretty(folder.name),
                "blurb": md_blurb(readme) if readme.exists() else "",
                "pages": [{"title": page_title(p), "path": p.relative_to(folder).as_posix(), "paper": "forward" in p.name} for p in pages],
                "docs": [{"title": "Read me" if p.name == "README.md" else md_title(p), "path": p.relative_to(folder).as_posix()}
                         for p in sorted(docs, key=lambda x: x.name != "README.md")],
            }
    return out


def docs(root: Path = AIBOT_DOCS) -> list[dict]:
    rows = []
    for p in sorted(root.rglob("*.md")):
        if any(part.startswith("research_") or part.endswith("_reviews") or part == "strategy_library" for part in p.parts):
            continue
        note = KEY_DOCS.get(p.name) if p.parent.name == "TradeGenomeSentinel" else None
        rows.append({"title": md_title(p), "path": p.relative_to(root).as_posix(), "note": note, "key": note is not None,
                     "order": list(KEY_DOCS).index(p.name) if note else 999})
    return sorted(rows, key=lambda r: (r["order"], r["path"]))
