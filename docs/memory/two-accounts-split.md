---
name: two-accounts-split
description: Owner 29 Dec 2026 - two Claude accounts work side by side; mrphpguru = strategy builder and ir_eval.py, dev1 = doc 116 item 1 (chart legs) in its own worktree
metadata:
  type: project
---
The owner uses two Claude accounts on TradeGenome (29 Dec 2026). They cannot see each other's chats, only git and the docs.

- **mrphpguru:** strategy builder improvements, and the only one that edits `strategies/ir_eval.py`.
- **dev1:** Sentinel doc 116, item 116-1 only (chart leg rows, drawing 137, approved 29 Dec 15:50 IST): built 2026-12-29 16:19 IST by its builder thread, waits for the owner's yes to deploy. Items 116-2 to 116-8 need his yes one by one. **116-1 live 29 Dec 18:31 IST; 116-2 (Sentinel's own Story job, `alerts/stories.py`) live 30 Dec 13:22 IST; 116-3 (switch between open trades, "Complete part 3" 31 Dec 13:44 IST) live 31 Dec 13:53 IST (`91df4481`).** 116-4 to 116-8 still need his yes one by one.

**Why:** paper, backtests and Stories share the rule engine, and both accounts use the same T40.

**How to apply:** dev1 works in its own git worktree from the latest main, not in `~/work/tradegenome`, and writes any `ir_eval.py`
change it needs in `docs/TODO.md`. Both: pull before starting and before each push; before a deploy read `RECENT_WORK.md` §1, make sure
no other deploy runs, and ask him; one heavy backtest at a time. "dev1" as a git author name is no guide to the account: the T40 commits
of both can carry it. See [[builder-workshop-sentinel-job]], [[deploy-procedure]].
