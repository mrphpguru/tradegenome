# news-bracket · learning log (doc 101 §7)

Append-only, dated, never rewritten. One entry per observation: what was seen, the evidence (n), the reason codes, the decision.

- 2026-12-10 · Research. 41 US releases in 2026: the first 5 minutes' direction holds to +60 min in 38/41, after 15 min
  follow-through is a coin flip (18/41); the 2 h before does not predict (21/41). Pre-registered 34 variants: the
  release bracket passes (8/18), first-minutes range breakout and next-morning fade/follow fail. Finalist ±0.25A OCO,
  SL 1.5A, out +15 min: gold +15.6R / 29 (control −0.62R a trade), silver sealed +7.6R / 11, MCX gold +9.3R / 7.
  Unknowns: 12/29 release minutes reached both levels (losing side assumed), real fill cost. The research event list
  missed the 6 Nov 2026 jobs report (not in reactions.json); the live engine also reads the calendar and includes it
  (−1R): gold 30 trades +14.6R. Decision: live on paper gold + silver, order-book recorder on, judge after 30 trades.
- 2026-12-10 · Owner: count the 10 Dec 00:30 Fed decision as the first paper trade (paper from 10 Dec 00:00 IST; gold +3.28R, silver +3.56R). It was in the research data, so it is in-sample: judge paper with and without it. Baselines now end 10 Dec 00:00 (gold 29 tr +11.29R, silver 28 tr +17.75R). The owner traded that night too, outside this strategy (not tagged news bracket).
- 2026-12-10 · Owner's rule check: the random-direction control (doc 81 §2) had been skipped. Run now (2,000 coin-flip
  runs, same entries / stop / exit / costs): gold rule +15.6R vs random median +5.3R, p 10.8 % (NOT significant);
  silver +21.1R vs +5.9R, p 1.9 %. A coin flip itself profits (long-volatility payoff: big release moves vs a 1.5 ATR
  stop, no target). Decision: keep on paper; judge the direction part on paper vs the same random control. Silver fee
  now from the instrument profile (0.0118 %): silver baseline 28 trades +17.51R.
- 2026-12-14 · Grade study: 29 / 28 backtest trades on gold / silver, too few to split; no grade yet (GRADE_STUDY_2026-12-14.md).
