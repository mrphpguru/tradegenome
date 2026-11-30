---
name: ema20-reclaim-5m-research
description: "30 Nov: EMA20 reclaim/pullback/break 5M scalp — no pass on 6 markets; crude + EMA50 trend is the one candidate failed its sealed one-shot (30 Nov); owner to choose delete/archive"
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
**Sealed one-shot 30 Nov (owner yes):** v0.2 on crude 1 Aug → 3 Nov: 112 trades, 37.5 % won, PF 0.98 net / 1.18 gross,
−0.53 pts → FAIL. Crude's sealed data up to 3 Nov is now USED (only live recordings after it are clean).
**How to apply:** don't re-run crude v0.2; a later idea is a new version tested on new data (forward/paper). Related: [[ema-5-9-hammer-research]], [[feedback-experiment-isolation-deletion]].

**All data to 27 Nov + trails (30 Nov, exploratory):** v0.2 330 trades PF 1.15; forward 3–27 Nov PF 1.30 (30 trades). 3R target best (PF 1.37, positive dev/sealed/forward), 5M candle trail steadiest; break-even moves and 1R-behind-best worst. Live recorder data from 28 Nov on is the only clean data left for crude.

**Deep study (30 Nov):** losers are mostly wrong from the start; winners dip ~0.5R then run ~5R in ~4h, so protection devices hurt. Only filter that holds in both halves: prior 2h run ≥ 0.5–1 ATR in trade direction. Candidate v0.3 = prior run ≥ 0.75 ATR + 4R (PF 1.64, 189 trades, all data, exploratory). Needs a forward paper record from 30 Nov.

**Drill (30 Nov):** v0.3 replication on gold/silver/natgas/BTC/ETH FAILED (PF ≥ 1.10 on 0 of 5; gold 0.48) → crude v0.3 partly overfit; wide target travels, prior-run filter does not. v0.3 survives 3× slippage on crude. Only 15M EMA50 trend agrees in both crude halves. Lessons: [[strategy-research-lessons]].

**Management (30 Nov):** BE/trails/partials all hurt; no-progress 30 min → stop −0.5R (+ EMA20 early exit) lifts v0.3 4R PF 1.64 → 1.78–1.82 in both halves (report §12).

**Wait-then-enter (30 Nov):** +0.75R confirmation on v0.3: PF 2.02 (A 2.20 / B 1.77), 52 % won, stops 48 %, DD −3.7, net ≈ same with 111 trades (report §13).
