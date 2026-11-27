---
name: ema5-crude
description: EMA5 rule 0.6 live on crude from 19 Nov 2026 (doc 85, commits 0102cb34 + ea9a2ccd): gold ÷ 20.2, size 8, fee 0.0118 %; rule loses in dev, its near misses won; owner may take real trades
metadata:
  type: project
---

Owner 19 Nov 2026 after the near-miss study: "make live EMA5 on crude, I will also take trade if I like some good setup".

- **Values:** gap 0.05, cancel 0.01, confirm 0.02, stop buffer 0.05, near 0.02, stop/target 0.50; 8 quantity; 4 dp.
- **Wiring:** `store.MARKETS["cl"]` gets `live_dir` and `("ema5",)` (ngfvg still runs from its own engine);
  `trail/replay.py` PLAN cl = ngfvg + ema5.
- **Registry:** backtest_to 2026-08-01, so the sealed period is never read (silver's read to its recorder start).
- **Baseline:** 227 trades, −7.85R, PF 0.93, matching the research.
- **Paper since 3 Nov:** 24 trades, 54 % won, +$9.73.

**Why:** crude's near-miss band was the study's only history pass (+21.69R, pct 99), while the rule as it is lost.
**How to apply:** never present it as an edge; judge at 30 closed trades plus the weekly near-miss report
([[ema5-near-research]]). A lower gap = a new version and an owner decision (doc 81). Same day: 64 tracked __pycache__
files removed from library research folders (ed609d52). Related: [[ema5-silver]], [[four-markets-same]].
