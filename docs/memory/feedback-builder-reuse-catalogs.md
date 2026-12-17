---
name: feedback-builder-reuse-catalogs
description: RULE 17 Dec 2026 (owner): the builder must pull the project's global catalogs (sessions, markets, calendars, charges), never its own clock times or lists
metadata:
  type: feedback
---
Owner 17 Dec 2026: "Why builder missed means we are not following doc and rule. Thumb rule of project: follow doc and
update when new things build. Reusability is very important." The strategy builder (SB-3 §4e) shipped with raw clock
windows in one zone per rule although `config/sessions.json` (doc 75) already was the one session catalog for
Sentinel, the chart and Laravel. Every session a video names (Globex range, pre-Tokyo, Tokyo open, initial balance …)
must exist in the global catalog; add it there if missing, then the builder pulls it.

**Why:** two definitions drift (the summer-time hour shift between Tokyo and New York came from this).
**How to apply:** before building any builder piece, walk START_HERE's map for an existing owner (sessions → doc 75,
markets → config/markets.json, calendars → trading_calendar / nse_calendar, charges → option_charges.json, news →
News Risk Engine) and extend it; the builder only reads. Related: [[feedback-check-existing-first]],
[[strategy-builder-direction]].
