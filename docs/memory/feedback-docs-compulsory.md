---
name: feedback-docs-compulsory
description: THUMB RULE 27 Dec 2026 - docs are compulsory with every development, and every approved mockup is saved, listed and linked to its doc
metadata:
  type: feedback
---
Owner, 27 Dec 2026: "many days we were developing lots of work but we are not following the rules to update docs regularly …
on every development doc works required and compulsory", and "every approved mockup must saved in doc and link with doc so
other agent can easily access it". Rule: SC-1 R20.

**Why:** START_HERE, PROGRESS, INDEX and task.md were 7 to 11 days old and said wrong things (option legs "not on the T40",
Asia box "auto not yet"); most mockups were saved but not linked from their own doc.
**How to apply:** same commit as the code: a dated `docs/TODO.md` line AND the owning doc or a memory file. Mockup: folder
`docs/AiBot/TradeGenomeSentinel/mockups/`, row in its README with his words, linked both ways; write his yes there the day he
gives it. Once per clone `git config core.hooksPath .githooks`; `docs/docs_check.py` stops the push otherwise, CI checks too.
Never `--no-verify`. Keep `task.md` short: finished items go to PROGRESS.
Related: [[feedback-docs-organisation]], [[feedback-update-memory-every-work]], [[feedback-follow-start-here]].
