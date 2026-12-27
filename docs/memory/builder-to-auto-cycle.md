---
name: builder-to-auto-cycle
description: Read before work on the gate, dry run, One-click or Auto for builder strategies (option legs too): the 27 Dec 2026 plan and what is missing
metadata:
  type: project
---
Owner asked 27 Dec 2026 how a builder strategy goes from optimised to paper (30 trades) to One-click or Auto. Plan, waiting
for his answers, no code: https://claude.ai/artifact/617CVdxXDQa47adgvAHdq6. Phone version of doc 114:
https://claude.ai/artifact/5BJJ5s3NY8oWsbVAZybKb6.

- Proposed: 30 paper trades AND 20 new trading days (the search's paper exam), checks computed on the page, dry run in the
  last 5 paper days, One-click 1 lot, 20 One-click trades, Auto 1 lot. Any rule change = new version from zero.
- Missing on 27 Dec: the gate is only text, stages stop at paper, `ir:` rules never reach `auto/`, no NSE / MCX order call.
- Kotak and Fyers need a registered fixed IP for API orders and permit no market orders for algos.

**Why:** 30 trades can't prove an edge (no-edge copy of straddle v5 is in profit 49 % of the time after 30).
**How to apply:** extend doc 101 and `auto/`; never a second gate or order path. Related: [[auto-trading-development-rule]],
[[strategy-builder-direction]], [[margin-library]], [[sentinel-live-trading-all-markets]] (doc 114, the rule since 27 Dec).
