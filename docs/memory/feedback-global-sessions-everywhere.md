---
name: feedback-global-sessions-everywhere
description: THUMB RULE 17 Dec 2026 (owner): every session / market hours / time window everywhere comes from config/sessions.json; add missing ones there first
metadata:
  type: feedback
---
Owner 17 Dec 2026: "Not only from builder, it's project rule: everywhere from now will use global session. Update doc
and memory, not for you only, for every agent. Make thumb rule." Every session, market open / close, range (Globex /
pre-Tokyo, initial balance …) or time window used by a strategy, engine, page, chart, report, the strategy builder or an
AI draft comes from `config/sessions.json` (doc 75) through its readers (`session_catalog.py`, `SessionCatalog.php`,
`session-catalog.js` / `sessions.js`). A missing one is added to the catalog first (in its own city's time zone, cross-
language test extended), then read. Holidays / special sessions from the market's calendar owner. Live engines' frozen
windows move to catalog names only with trade-for-trade parity + the owner's yes.

**Why:** the strategy builder shipped with its own clock times though the catalog existed; two definitions drift (the
Tokyo / New York daylight-saving hour shift). "Reusability is very important."
**How to apply:** SC-1 R17 and the Definition of done; START_HERE thumb rule + map row; doc 81 §2. Related:
[[feedback-builder-reuse-catalogs]], [[feedback-check-existing-first]].
