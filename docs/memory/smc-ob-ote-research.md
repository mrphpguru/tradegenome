---
name: smc-ob-ote-research
description: "5 Dec 2026: SMC sweep → CHoCH → order block + 50–78.6% fib zone (15M) FAILED on NIFTY 5y (PF 0.60, below random) and 4 CoinDCX markets; OB filter worse than plain fib"
metadata:
  type: project
---

Owner 5 Dec 2026 sent an "SMC chart analysis" picture (NIFTY Midcap 15M) and asked "can we make rule from above" →
"go with your recommendations". Rule 0.1 pre-registered (branch `exp/smc-ob-ote`, worktree `~/sentinel/tg-smc-ob-ote`,
folder `research_smc_ob_ote_2026-12-05`): sweep of swing low / prev-day low with close back, CHoCH within 12 candles,
limit at the OB ∩ fib zone (or plain 50 %), stop under the sweep low, half at the leg high, rest at the next swing high.

Result (development only): NIFTY 2021-08 → 2026-07, 229 trades, PF 0.60, −52.5R, lost every year, below the same-risk
random median (0.84); crude/gold/silver/natgas PF 0.73–0.81. OB filter worse than plain 50 % fib in both NIFTY halves.
Deep limit fills = adverse selection (38 % won vs 42–50 %).

**Why:** confirms SBR (doc 74) and Sweep + shift (doc 80): sweep-and-shift has no edge here, and textbook SMC
refinements do not rescue it. **How to apply:** do not re-propose SMC OB/OTE variants without a genuinely new
ingredient; owner still to choose archive or delete. NIFTY 1M export recipe: live venv + instrument_bars.minutes_sourced
→ CSV → /tmp/hammer-venv numpy (the live venv has no numpy). Related: [[strategy-research-lessons]], [[fvg-a2-void]].
