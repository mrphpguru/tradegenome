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

**10 Dec 2026 (owner: "you do not follow our rule, you do what you want … always see what docs say, START_HERE, keep
updating so every agent follows and no one redoes and wastes tokens"):** a session started in `~/work` again (no
CLAUDE.md loaded at first), built and deployed the news bracket and missed: START_HERE line, the doc 81 random-direction
control, R6 (fees / lots in code, "if gold"), R10/R16 (a research script running as a service), the existing
`news actual` table (claimed it did not exist), the session-start feed check and the after-deploy checks (story
journeys on live, design/check.py, R11 measure). Before any build, walk START_HERE → the map row's docs → SC-1 §2
"Definition of done" → doc 81 §2/§4 → memory `deploy-procedure`, and tick each item in the thread's checklist.

**27 Dec 2026 (owner: "how these things are getting s missed Why everytime we try to reinvent the wheel"):** the live trading
thread had written in doc 114 that settings live on `/admin/auto-trade`, then put the NSE / MCX limits in a new config file and
asked for them in chat. Reading was not enough, so SC-1 R21: a new config, page, table or Sentinel file needs a `Looked first:`
line in `docs/TODO.md`; `docs_check.py` stops the push without it.
