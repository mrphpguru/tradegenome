---
name: session-analysis-rule
description: "Standing owner rule (13 Nov 2026, doc 76) — every strategy, existing or new, gets a by-session table backtest vs paper vs live vs real trades"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 7644c9bc-a25e-52b0-9e59-426418090049
  modified: 2026-11-13T16:25:45.524Z
---

Every strategy × market must have the session table (backtest, paper, since live, your trades) on the catalog's
session set (doc 75): world for CoinDCX, NSE/MCX fixed sessions. Flags: weak = ≥20 backtest trades, negative R;
confirmed = also negative in paper/live (≥5). Flags only describe; dropping a session = owner decision, new version.

**Why:** owner wants to find and avoid the sessions where a strategy is weak on each instrument.

**How to apply:** when adding any strategy, follow doc 76 §"What a new strategy must provide" (baseline `entry_ms`,
engine `past()`, registry `since`, journal link; a windowed rule also needs `HAS_WINDOW`, `past_all()`, and
`tracker build-sessions <id> <market>` run from the live copy ~/sentinel/tradegenome, since it needs the DB). Code:
`strategies/sessions.py`. FVG after CHoCH was first (commits 3b89b8c9, 58570a6b): alerts in every session from
13 Nov 21:43 IST. Related: [[strategy-lifecycle]], [[four-markets-same]], [[trade-setup-tag]].
