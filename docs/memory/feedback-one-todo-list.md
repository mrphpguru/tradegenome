---
name: feedback-one-todo-list
description: RULE: one to-do list only (todo-agreed-2026-11-20.md); every finding is appended as a dated line under its item; never overwrite or delete earlier lines
metadata:
  type: feedback
---

Owner, 21 Nov 2026: "do not overwrite previous to do, keep one to do so that we always add finding to do; update your memory too."

There is ONE to-do list: `docs/TODO.md` in the repo (from 21 Nov; it holds everything from [[todo-agreed-2026-11-20]]). Every finding, measurement, decision or open question is added
there as a new dated line under the item it belongs to (or a new item). Earlier lines are never rewritten or removed;
they are only ticked ([x]) or marked in progress ([~]).

**Why:** I had replaced item 6b's text three times on 20–21 Nov, losing its earlier history (step 0 / step 1 results);
the owner wants the list to be the full record so nothing agreed or found is lost.
**How to apply:** follow docs/SYSTEM_CODING.md (SC-1) for all code; use append-style edits on docs/TODO.md (insert a dated sub-bullet), never replace a whole item line;
the same for docs' trackers (docs/DESIGN_SYSTEM.md §14). Related: [[feedback-fix-every-error]].
