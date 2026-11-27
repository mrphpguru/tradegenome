---
name: feedback-shared-state-every-session
description: "RULE 27 Nov 2026 — many bots/Claude accounts share this repo; start with git pull + docs/task.md, end by updating task.md + TODO line (+ CLAUDE.md current state) and pushing"
metadata:
  node_type: memory
  type: feedback
  originSessionId: fa5fddde-1a15-5473-839e-d912ac7af940
  modified: 2026-11-27T07:17:08.296Z
---

Every session starts with `git pull`, then reads `docs/task.md` and the newest dated lines of `docs/TODO.md`. Before it ends, it rewrites `docs/task.md` so the page is true, adds a dated TODO line, updates the "Current state" section of CLAUDE.md if the big picture changed, then commits and pushes to main.

**Why:** the owner works with several bots and several Claude accounts on several machines. They said: "everyone must be on the same page, never do the work their own way". On 27 Nov, CLAUDE.md was 5 months stale and task.md 4 months stale.

**How to apply:** never leave work unpushed at the end of a turn. Don't start work that isn't in task.md or TODO.md without the owner's yes. The T40 work copy has no git identity: commit with `-c user.name=dev1 -c user.email=dev1@quantamo.net`, the author on every earlier commit. Memory itself is shared too: `docs/memory/` in the repo, loaded via CLAUDE.md. Write memories there, never only in the per-machine folder (now just a pointer). Related: [[feedback-one-todo-list]], [[commit-directly-to-main]].
