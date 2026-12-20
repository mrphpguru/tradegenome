---
name: feedback-update-memory-every-work
description: RULE 20 Dec 2026 — every agent updates the shared memory after every piece of work, in the same commit
metadata:
  type: feedback
---
Owner, 20 Dec 2026 (multi-leg builder thread): "update memory on every work for every agent".

**Why:** many Claude accounts, threads and bots work on TradeGenome and Sentinel; a fact or decision that lives only in
one thread is lost to the next one, and work gets redone or done a different way.

**How to apply:** after EVERY piece of work (not only at the end of a session): update `docs/memory/` (the file for that
subject, or a new one + its line in `docs/memory/MEMORY.md`) in the same commit as the work, plus the project memory of
the chat app when the session has one. Write what changed, what was decided and by whom, and what is still open; never
secret values. Together with [[feedback-shared-state-every-session]] (task.md / TODO / PROGRESS) and
[[feedback-follow-start-here]].
