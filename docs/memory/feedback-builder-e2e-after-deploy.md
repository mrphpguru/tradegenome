---
name: feedback-builder-e2e-after-deploy
description: "Owner 21 Dec 2026: basic testing must catch broken flows; after every builder deploy, click the real journey (save, backtest, paper) on the live T40, not just render the page"
metadata:
  type: feedback
---
Owner, 21 Dec 2026, after Save and backtest looked broken on his first try: "These are the basic testing why not these things are taken care".

What went wrong: builder deploys were checked by rendering each step on a scratch SQLite copy (no builder job, no Sentinel) plus a direct builder-job call. Nobody clicked Save → Backtest → Paper end to end, so duplicate drafts (MySQL JSON reorders keys, so the "already saved" check never matched) and the silent / invisible "testing" state shipped.

**Why:** the owner tests the real flow on the live page; a page that renders is not a feature that works.

**How to apply:** after every strategy-builder deploy, run the user journey on the live T40 (log in, NSE → Options → steps → Save and backtest → wait for the result → Send to paper → Pause) with a real browser, phone + laptop, and only then report "done". A scratch copy is for layout only. If no live test login exists, ask the owner for one rather than skipping the journey. Related: [[deploy-procedure]], [[feedback-follow-start-here]], [[strategy-builder-direction]].
