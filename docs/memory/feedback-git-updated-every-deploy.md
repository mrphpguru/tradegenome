---
name: feedback-git-updated-every-deploy
description: Owner 28 Dec 2026 — after every deploy, git (docs/TODO.md, docs/RECENT_WORK.md / task.md, memory) is updated and pushed in the same turn; never skip it
metadata:
  type: feedback
---
Owner, 28 Dec 2026 18:10 IST, approving a T40 deploy: "Yes put it / Git must be updated never miss that".

**Why:** several agents and machines work from the repo; a deploy that is live but not written down in git leaves the
next agent guessing what runs on the T40 (see `docs/RECENT_WORK.md`, which says which commit is live).

**How to apply:** every deploy or live change ends with, in the same turn: a dated `docs/TODO.md` line (commit, time,
owner's words, what was restarted, checks), the "what is live" line in `docs/RECENT_WORK.md` §1 (and `docs/task.md`
when the plan changes), and a push that passes `docs/docs_check.py`. Links: [[deploy-procedure]], [[feedback-docs-compulsory]].
