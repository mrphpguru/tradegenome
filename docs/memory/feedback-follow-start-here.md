---
name: feedback-follow-start-here
description: "RULE 10 Dec 2026 (owner): every thread follows docs/START_HERE.md and keeps START_HERE, the owning docs and docs/memory updated as it works"
metadata:
  type: feedback
---

Owner, 10 Dec 2026: "Please make rule every thread must follow doc starthere.md and update memory and doc regularly."

- Start every thread with `docs/START_HERE.md` (its "Every session" steps and the map row for the topic), then the docs
  and memory that row names, then SC-1 §2 "Definition of done" before building.
- Update as you go, in the same commit as the change: START_HERE line for any capability added / changed / paused /
  retired; the owning doc (strategy doc, INDEX line for a new doc, PROGRESS when something ships); `docs/TODO.md` dated
  line; a memory file for any fact a later session would otherwise ask the owner again.
- Fix what you find; do not park your own findings in TODO (owner 10 Dec: "Do it not in to do").

**Why:** the same day a thread built and deployed the news bracket without updating START_HERE, skipped the doc 81
random control and other rules ([[feedback-check-existing-first]]); several threads and accounts work at once and redo
work when the shared docs are stale.
**How to apply:** each thread's checklist carries "START_HERE / docs / memory updated" as a step; tick it before
reporting done. Related: [[feedback-shared-state-every-session]], [[feedback-docs-organisation]].
