---
name: feedback-docs-organisation
description: RULE 6 Dec 2026 — README/PROGRESS/INDEX are the map; new doc → INDEX line; shipped/paused/retired → PROGRESS; to-dos only in TODO.md; stale briefs → docs/archive/
metadata:
  type: feedback
---

The owner asked (6 Dec 2026) for documentation "so every agent and myself can understand what we are doing,
what this project is and how it is progressing". The map is now: `README.md` (what it is) → `docs/task.md` (now)
→ `docs/PROGRESS.md` (timeline + status board) → `docs/START_HERE.md` (what exists) → `docs/INDEX.md` (every doc
by status) → `docs/TODO.md` (the one list).

**Why:** by Dec there were 517 docs, 20 to-do / task / hand-over files and scratch briefs in `docs/` root; new
sessions read stale files (e.g. a May roadmap, an Oct checklist) and the owner could not see progress at a glance.

**How to apply:**
- A new doc gets its line in `docs/INDEX.md` in the same commit (Sentinel docs keep numbering; next is 114 as of 16 Dec 2026).
- Something shipped, went live, paused or retired → its row in `docs/PROGRESS.md` §1 + one timeline line.
- Never create an area `todo.md`, `task.md` or `HANDOVER.md`: open items go in `docs/TODO.md` ([[feedback-one-todo-list]]).
- Owner briefs, pasted prompts and scratch go to `docs/archive/` (git mv, links fixed, line in `docs/archive/README.md`), never deleted.
- `AGENTS.md` mirrors `CLAUDE.md`: change both together.
