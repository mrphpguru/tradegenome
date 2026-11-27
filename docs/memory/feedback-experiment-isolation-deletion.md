---
name: feedback-experiment-isolation-deletion
description: "MUST FOLLOW (owner 18 Nov 2026, doc 81): experiment isolated from Sentinel; end = live (research moves under the strategy) / archive / delete; live may retire; one-line record of deletions"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-18T05:58:27.104Z
---

The owner's standing rule (18 Nov 2026) is written in **doc 81** (`docs/AiBot/TradeGenomeSentinel/81_STRATEGY_CREATION_AND_DELETION_RULE.md`). Read it before creating, promoting, retiring or deleting any strategy.

- **States:** plan → experiment → live / archived / deleted; a live strategy may be retired. Each state is per strategy × market.
- **Experiment:** only in its research folder on exp/<name> + worktree (on the T40, a sparse worktree of ~/sentinel/tradegenome). It may read Sentinel; Sentinel never imports, runs, shows, alerts, tags or registers it.
- **Neutral names** for shared building blocks, never named after the strategy.
- **Go live:**
  1. Write the engine fresh with parity to the research.
  2. Add the registry entry, baseline and session table.
  3. **Copy the research to `strategy_library/entries/<id>/research/<name>` on main**, set `markets.<key>.research` in the registry (the Strategies page links it), and update the strategy doc.
  4. **Delete the exp branch and worktree.**
- **Archive:** nothing moves; it stays under Experiments.
- **Delete:**
  1. Check the worktree is clean and pushed.
  2. `git worktree remove` and `git branch -D` in both T40 clones.
  3. `git push origin --delete`.
  4. Add a **one-line record in doc 81 §7 "Deleted"** (the owner confirmed this).
- **Retire a live strategy:** owner decision with a reason; a planned code removal (file list, owner OK); the registry status becomes `retired` and the record stays in the library entry.
- Keep the **doc 81 §7 register** (live / archived / retired / deleted) current with every change.

**Applied 18 Nov 2026:**
- SBR was deleted, and has a line in §7.
- Sweep + shift was archived.
- EMA5 silver research was moved to entries/ema5-snapback/research/silver_2026-11-17, and exp/ema5-silver was deleted.

**Done 18 Nov 2026:** live research moved to entries/ema5-snapback/research/{gold_2026-10-30,silver_2026-11-17}, entries/ema-buy-15m/research/ema_buy_reverse_2026-11-01 and entries/ng-fvg-choch/research/natgas_choch_2026-11-04. The natgas daily paper jobs (run_archive.sh and .cmd) run from there; their scripts find the repo by searching upward. exp/ema5-snapback and exp/ema5-silver were deleted. Experiments now lists only Sweep + shift.
**Still open:**
- The trendline research (exp/gold-trendline, home PC only, needs a push).
- FCR (exp/fcr-break): the owner chose to keep it as an experiment; its hooks were removed 18 Nov (aa5ce572: archive jobs, the 8770 page server, the home tile; a guard test was added). It is listed via the T40 worktree ~/sentinel/tg-fcr. Its paper record has stopped (it never ran on the T40).
- Deleted 18 Nov (owner): exp/four-green-break (record in doc 81 §7), feat/silver, feat/crude. ARCHIVED (owner, 18 Nov): exp/structure-15m is the trader-structure engine research (not main's struct-0.2), the owner's 15M labels, validation 0.1–0.2b and specs 41–45. It is in the doc 81 register, with a sparse T40 worktree ~/sentinel/tg-structure-15m (structure_reviews/) so it is listed under Experiments.
- The natgas backtest.html data (results/backtest/, gitignored) was never built on the T40.

**Why:** removing SBR needed a refactor of about 35 files. The owner wants deletion to be folder + branch, and live research to live under the strategy, not under Experiments.
**How to apply:** follow doc 81 step by step and say which step you are at. Related: [[strategy-lifecycle]], [[feedback-research-pattern]], [[sbr-removed]], [[ema5-silver]].
