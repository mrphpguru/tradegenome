---
name: feedback-viewer-restart-replay
description: "RULE: viewer page files (JS/HTML/CSS) need NO restart — just git pull in the live checkout; a viewer restart makes Replay answer 503 for ~5 min"
metadata:
  type: feedback
---

1 Dec 2026: the owner pressed "Replay from the setup" right after one of my viewer restarts and nothing happened. A restarted viewer
rebuilds the day's facts for ~5 minutes; until then /api/live/day answers 503 ("live facts are still being built").

**Why:** repeated restarts during market hours broke Replay for the owner, silently on the phone.
**How to apply:** for changes under `viewer/static/` only `git pull` in `~/sentinel/tradegenome` (served from disk). Restart a viewer only
for Python changes, and batch them; avoid restarts while the owner is reviewing. Replay itself now says "getting ready" and retries.
Related: [[feedback-never-test-in-live-checkout]], [[feedback-urls-machine-and-mobile]].
