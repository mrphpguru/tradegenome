---
name: rule-drafts-list
description: Ideas and rule drafts page as a list first (mockup 123), live on the T40 since 26 Dec 2026
metadata:
  type: project
---
Owner, 26 Dec 2026: the Ideas and rule drafts page "is not professional" and he is not sure how the listing should look.
Mockup 123, "Build it as shown" 06:29 UTC, built the same day: list first (status tabs with counts, search, market, sort, stage, backtest, one next step per row);
a tap opens the draft on its own screen with today's contents; video requests are a second tab.
**Why:** today's page opens on one draft, the list is a narrow side box of names, and only the newest 30 drafts load.
**How to apply:** rows come from `PublicLab\Support\RuleDraftList`; add a state or column there, never a second list. Money, dollars and R are never
compared: "Best result first" sorts each unit by itself, winners first. Browser check: `TG_E2E_JOURNEY=rule_drafts_list`. See [[feedback-design-system]].

**Archive / delete (26 Dec):** owner wants both for any strategy; mockup 124 waits for his yes. Never delete a `strategy_versions` row that has executions: it cascades to real journal trades.
