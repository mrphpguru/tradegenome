#!/usr/bin/env python3
"""Docs are compulsory with every development (owner, 27 Dec 2026; SC-1 R20).

  python3 docs/docs_check.py                 the repo as it stands (links, index, memory, mockups)
  python3 docs/docs_check.py --range A..B    the same, plus: did these commits bring their docs?

Run by .githooks/pre-push on each machine and by the "docs" job in .github/workflows/ci.yml. Standard library only.
"""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MOCKUPS = "docs/AiBot/TradeGenomeSentinel/mockups"
CODE = ("app/", "bots/", "resources/", "routes/", "config/", "database/", "contracts/", "sidecar/", "sidecar-fyers/",
        "deploy/", "design/", "public/")
NOT_CODE = re.compile(r"(^|/)tests/|\.md$|^public/build/")
FRONT = ("README.md", "docs/START_HERE.md", "docs/INDEX.md", "docs/PROGRESS.md", "docs/task.md", f"{MOCKUPS}/README.md",
         "docs/AiBot/TradeGenomeSentinel/114_SENTINEL_LIVE_TRADING.md", "docs/strategy-builder/SB-5_BUILDER_TODAY.md")
HANDOVER = ("docs/TODO.md", "docs/task.md")
SKIP = re.compile(r"^Docs-not-needed:\s*(\S.{9,})$", re.M)
NEW_PLACE = re.compile(r"^(config/[^/]+\.(json|php)|app/Livewire/.+\.php|bots/tradegenome_sentinel/(?!tests/).+\.py|database/migrations/.+_create_.+\.php)$")
LOOKED = re.compile(r"^\+.*Looked first:\s*\S.{19,}", re.M)
LINK = re.compile(r"\]\(([^)\s]+)\)")


def git(*args: str, root: Path) -> str:
    return subprocess.run(["git", *args], cwd=root, check=True, capture_output=True, text=True).stdout


def read(root: Path, rel: str) -> str:
    p = root / rel
    return p.read_text(encoding="utf-8") if p.exists() else ""


def dead_links(root: Path) -> list[str]:
    out = []
    for rel in FRONT:
        for target in LINK.findall(read(root, rel)):
            path = target.split("#")[0]
            if path and "://" not in path and not path.startswith(("mailto:", "/")) \
                    and not ((root / rel).parent / path).exists():
                out.append(f"{rel}: the link {target} opens nothing")
    return out


def memory_index(root: Path) -> list[str]:
    index = read(root, "docs/memory/MEMORY.md")
    return [f"docs/memory/{p.name}: no line in docs/memory/MEMORY.md" for p in sorted((root / "docs/memory").glob("*.md"))
            if p.name != "MEMORY.md" and f"]({p.name})" not in index]


def mockups(root: Path) -> list[str]:
    """Every mockup has a row in the list, and the doc it belongs to links back."""
    folder, out = root / MOCKUPS, []
    if not folder.exists():
        return out
    rows = {}
    for line in read(root, f"{MOCKUPS}/README.md").splitlines():
        if not line.startswith("| "):
            continue
        links = [x.split("#")[0] for x in LINK.findall(line) if "://" not in x]
        if len(links) >= 2:
            rows[links[0].split("/")[0]] = links[1]
    for p in sorted(folder.iterdir()):
        if p.name == "README.md" or p.name.startswith("."):
            continue
        if p.name not in rows:
            out.append(f"{MOCKUPS}/{p.name}: no row with its owning doc in {MOCKUPS}/README.md")
            continue
        owner = folder / rows[p.name]
        if not owner.exists():
            out.append(f"{MOCKUPS}/{p.name}: its owning doc {rows[p.name]} does not exist")
        elif f"mockups/{p.name}" not in owner.read_text(encoding="utf-8"):
            out.append(f"{owner.resolve().relative_to(root)}: does not link back to mockups/{p.name}")
    return out


def next_number(root: Path) -> list[str]:
    """CLAUDE.md, AGENTS.md and INDEX.md name the same next Sentinel doc number, and it is free."""
    nums = [int(m.group(1)) for p in (root / "docs/AiBot/TradeGenomeSentinel").glob("*.md")
            if (m := re.match(r"(\d{2,3})_", p.name))]
    if not nums:
        return []
    want, out = max(nums) + 1, []
    for rel, pat in (("CLAUDE.md", r"next is (\d+)"), ("AGENTS.md", r"next is (\d+)"),
                     ("docs/INDEX.md", r"next new one is \*\*(\d+)\*\*")):
        m = re.search(pat, read(root, rel))
        if not m or int(m.group(1)) != want:
            out.append(f"{rel}: the next Sentinel doc number should be {want}, it says {m.group(1) if m else 'nothing'}")
    return out


def commits(root: Path, rng: str) -> list[str]:
    """Code came with a TODO line and its owning doc or memory; a new place says what was looked at first; a new doc has its INDEX line."""
    out = []
    changed = [f for f in git("diff", "--name-only", rng, root=root).splitlines() if f]
    added = [f for f in git("diff", "--name-only", "--diff-filter=A", rng, root=root).splitlines() if f]
    code = [f for f in changed if f.startswith(CODE) and not NOT_CODE.search(f)]
    if code:
        shown = ", ".join(code[:3]) + (f" and {len(code) - 3} more" if len(code) > 3 else "")
        if "docs/TODO.md" not in changed:
            out.append(f"code changed ({shown}) without a dated line in docs/TODO.md")
        docs = [f for f in changed if f.startswith("docs/") and f.endswith(".md") and f not in HANDOVER]
        if not docs and not SKIP.search(git("log", "--format=%B", rng, root=root)):
            out.append(f"code changed ({shown}) without its owning doc or a docs/memory file. A change that truly needs "
                       "neither: a commit line 'Docs-not-needed: <why>'")
    places = [f for f in added if NEW_PLACE.match(f)]
    if places and not LOOKED.search(git("diff", "--unified=0", rng, "--", "docs/TODO.md", root=root)):
        out.append(f"new config, page, table or Sentinel file ({', '.join(places[:3])}) without a 'Looked first:' line in docs/TODO.md: "
                   "which existing page, config or module you opened, and why it could not simply be extended (SC-1 R21)")
    index = read(root, "docs/INDEX.md")
    for f in added:
        if f.startswith("docs/") and f.endswith(".md") and not f.startswith(("docs/memory/", "docs/archive/", MOCKUPS)) \
                and "/strategy_library/" not in f and Path(f).name not in index:
            out.append(f"{f}: new doc without a line in docs/INDEX.md")
    return out


def check(root: Path = ROOT, rng: str | None = None) -> list[str]:
    found = dead_links(root) + memory_index(root) + mockups(root) + next_number(root)
    return found + (commits(root, rng) if rng else [])


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--range", dest="rng")
    found = check(rng=ap.parse_args().rng)
    if not found:
        print("docs check: ok")
        return 0
    print("docs check: STOPPED. Docs are part of the work (docs/SYSTEM_CODING.md R20).")
    for line in found:
        print(f"  - {line}")
    return 1


if __name__ == "__main__":
    sys.exit(main())
