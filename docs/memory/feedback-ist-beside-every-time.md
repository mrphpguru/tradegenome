---
name: feedback-ist-beside-every-time
description: Owner 17 Dec 2026: every time shown in another zone also shows IST in brackets, e.g. "18:00–19:00 New York (04:30–05:30 IST)"
metadata:
  type: feedback
---
Owner 17 Dec 2026 (builder, draft 11): "First time must in bracket IST also." The owner reads times in IST. Every time
or window a page shows in another city's time (London, New York, Tokyo, UTC) also shows the IST equivalent in
brackets, for today's date (so it follows daylight saving). Builder: `SessionCatalog::inIst()` (clock times) and
`describe()` (named sessions: "now 18:00–19:00 New York = 04:30–05:30 IST"); the rule picture's axis shows IST under each
time.

**Why:** the owner thinks in IST; New York / London / Tokyo times alone made him ask which box is which.
**How to apply:** use `SessionCatalog::inIst()` / `describe()` (one owner); never format IST by hand. Related:
[[feedback-global-sessions-everywhere]].
