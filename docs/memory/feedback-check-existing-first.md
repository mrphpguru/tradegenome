---
name: feedback-check-existing-first
description: "RULE (2 Dec 2026): read docs/START_HERE.md and search the repo before building anything; a session rebuilt Sentinel's strategy factory outside the repo"
metadata:
  type: feedback
---

Before building any strategy, backtest, data pipeline, dashboard or script: read `docs/START_HERE.md`, then search
`docs/` and `bots/` for the topic. Extend what exists. Never create project folders outside the repo.

**Why:** On 2 Dec 2026 a session started in `~/work`, the folder above the repo, so neither CLAUDE.md nor this memory
loaded. It built a Nifty RSI backtest in `~/work/nifty-rsi-backtest`, without a random control, pre-registration or
sealed period, and drew a "strategy factory" that Sentinel already has (docs 48, 49, 76, 81, 101). That cost a whole
session of tokens. The owner asked for a fix so that no session reinvents the wheel again.

**How to apply:**
- The machine-wide `~/.claude-quantamo/CLAUDE.md` on the T40 sends every session to START_HERE, whatever folder it
  starts in. On a new machine or Claude account, create the same short file.
- When you add, pause or retire a capability, update its line in START_HERE in the same commit.
- If you're not sure something exists, ask before building.

Related: [[feedback-research-pattern]], [[strategy-lifecycle]], [[strategy-research-lessons]].
