---
name: auto-trading-development-rule
description: RULE doc 101 (owner 30 Nov 2026) — every automated strategy follows the stages paper → manual → DRY → One-click → Auto, keeps one record chain per setup key, compares every track, gives every deviation a reason code, keeps a LEARNINGS.md, optimises execution only (strategy changes = new version)
metadata:
  type: feedback
---

Owner, 30 Nov 2026: "proper documentation of auto trading rule development, so every strategy's auto trading follows
the rules while development; what we record today (backtest, paper, live) must continue; live is now manual,
One-click and Auto; compare them all: what deviates, why, what we learn, change and optimise — reporting, learning
and optimisation."

Written as **docs/AiBot/TradeGenomeSentinel/101_AUTO_TRADING_DEVELOPMENT_RULE.md**. Read it before automating any
strategy or changing one that is automated.

**Why:** automation must not break the record that proves a strategy works; every gap between tracks (backtest,
paper, DRY, manual, One-click, Auto) must be measured and explained.

**How to apply:** walk the stages of §2 (readiness checklist before DRY); keep the tracks of §3 linked by the setup
key; give every deviation a §5 reason code; write `strategy_library/entries/<id>/LEARNINGS.md` entries (§7); change
only execution without a new version (§8); promote only with the owner's yes, demote automatically (§9). Related:
[[feedback-auto-trade-as-tested]], [[strategy-lifecycle]], [[session-analysis-rule]], [[feedback-experiment-isolation-deletion]].
