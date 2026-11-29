---
name: ema20-reclaim-5m-research
description: "30 Nov: EMA20 reclaim/pullback/break 5M scalp — no pass on 6 markets; crude + EMA50 trend is the one candidate, owner to decide"
metadata:
  type: project
---

Owner's rule (30 Nov 2026): 5M, EMA20. Green candle C0 closes above EMA20 after the previous close at/below it; within
C1–C2 at least one red candle and no close below the EMA; buy-stop at that red candle's high (C2's if both red), live
to the end of C3; stop C0 low − tick; target 2R; sells mirrored. Branch `exp/ema20-reclaim-5m`, worktree
`~/sentinel/tg-ema20-reclaim-5m` (T40), folder `research_ema20_reclaim_5m_2026-11-30`.

Result (development only): rule 0.1 fails on all 6 markets; 163 configurations, none passes the full pre-registered
line (incl. random control, best-3 removal, 4M/6M gross PF > 1). Fees only 8–17 % of gross on metals/energy; gross
≈ break-even. Candidate: crude + EMA50 trend (PF 1.22 net, 188 trades, holds across 4–10M and EMA 18–25) but not
beyond the random 95th percentile (1.36). EMA50 trend helps gross R on all four CME-type markets, not crypto.

**Why:** the reclaim pattern alone carries no direction; a trend filter is the only thing that helped.
**How to apply:** crude's sealed data (1 Aug → 3 Nov) is still untouched — use it only for one frozen v0.2 run with
the owner's yes. Related: [[ema-5-9-hammer-research]], [[feedback-experiment-isolation-deletion]].
