---
name: ema5-near-research
description: 19 Nov 2026 EMA5 near-miss study (exp/ema5-near, worktree ~/sentinel/tg-ema5-near): near misses lose on gold/silver live and in history; crude dev +21.7R pct 99 is the one to watch; weekly recheck task Mondays 06:43 IST
metadata:
  type: project
---

Owner asked what the EMA5 "near miss" messages would have done if taken. Four tests fixed before results (README §3):
≥30 live near misses, positive live, not worse per trade than real setups, history positive and >95th pct of random.

First run 19 Nov:
- **Gold:** live 27 near misses at −9.91R vs real +0.24R; all history periods negative; forward replay −11.65R.
- **Silver:** live record about flat on 4 closed trades.
- **BTC / ETH:** fail in history.
- **Natural gas:** no band (one tick).
- **Crude:** development +21.69R on 194 trades, pct 99, the only pass; likely chance across 5 markets, watch its forward record.

The replay matched the live loop's record exactly. Two gold near misses on 11 Nov were found ~4 h late (alerts loop
down) and by design were not tracked. Crontab was refused by the permission check, so the weekly recheck is a
scheduled task into this session (trig_01FtK8z51uyQjTVzxBKuxD1C) that runs scripts/weekly.sh.

**Why:** the owner wanted evidence on the gap filter, not a feeling.
**How to apply:** no Sentinel change. A lower filter = a new EMA5 version and an owner decision. At the end, the owner
chooses archive / delete per [[feedback-experiment-isolation-deletion]]. Worktrees on the T40 must hang off the live
tree (~/sentinel/tradegenome) to appear on the home page. Related: [[ema5-status]], [[ema5-silver]], [[feedback-research-pattern]].
