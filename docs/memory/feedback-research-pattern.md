---
name: feedback-research-pattern
description: "Fixed research pattern — every study in its own exp/ branch + ../tg-<name> worktree, research_* folder, links via the home page (machine + Tailscale), never in main/Sentinel"
metadata:
  node_type: memory
  type: feedback
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T05:13:58.758Z
---

Every research / strategy study follows one fixed pattern:
1. Before writing anything: `git worktree add -b exp/<name> ../tg-<name> HEAD` from the main checkout. On the T40 that is the live tree `~/sentinel/tradegenome` (worktrees at `~/sentinel/tg-<name>`), the only tree the home page scans.
2. All work lives in `../tg-<name>/docs/AiBot/TradeGenomeSentinel/research_<topic>_<YYYY-MM-DD>/` (README.md, scripts/, results/, data/). Self-contained scripts (own load.py). Never in main's tree, never in Sentinel code (bots/), no live rule/alert change.
3. Charts/pages go in results/*.html → the home page (8760) lists research_* folders from every worktree automatically. Give the owner both links:
   - this machine: http://127.0.0.1:8760/x/<folder>/results/<page>.html
   - mobile: https://desktop-eulmnmo.taila10275.ts.net:8760/x/<folder>/results/<page>.html
   Check both return 200 before sending. A claude.ai artifact link is not a substitute.
4. Commit only on the exp branch (never main); big rebuildable outputs (>~5 MB) stay out of git, in the scratchpad.

5. **Isolation and deletion** ([[feedback-experiment-isolation-deletion]]): nothing in Sentinel may depend on an experiment; at the end the owner chooses live, archive or delete (worktree + branches everywhere).

**Why:** owner 2026-11-09: "You are not following rules of research… need same way as other in isolated folder, link for mobile and home machine, do not work in sentinel for research, always in branch." I had put the gold trendline study in main and given an artifact link.
**How to apply:** for any research request, do step 1 first. Related: [[home-page]], [[feedback-urls-machine-and-mobile]], [[gold-trendline-research]].
