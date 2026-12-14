# ng-fvg-choch · learning log (doc 101 §7)

Append-only, dated, never rewritten. One entry per observation: what was seen, the evidence (n), the reason codes, the decision.

## 2026-11-30 · crude · INR · One-click (first live automated trade)
Observation: setup 17:59 IST (London session, outside the tested 18:00–23:00 IST window — automation was not yet
limited to the window). First ▶ Place refused by a code bug (`refused:checks at the live price: chasing` — a resting
limit was checked like a market entry; fixed). Second ▶ Place: SELL 1.72 LIMIT @ 83.65 filled at 83.65; SL 84.30 and
target 83.00 on CoinDCX. SL hit 19:27 IST, bought back at 84.32: −1.03 R before fees (paper: SL, −1 R).
Evidence: 1 trade (too early to judge anything).
Reason codes: exit_diff (0.02 slippage on the stop market fill).
Decision: owner rule "as tested" — from 30 Nov FVG is offered only inside 18:00–23:00 IST; keep collecting (≥ 20
One-click trades before any judgement).
- 2026-12-14 · Grade study: natgas 1H expansion and crude 4H-with held in both halves but with 9 / 7 trades in half 1 (need 10): no grade yet; crude 4H is the first to recheck (GRADE_STUDY_2026-12-14.md).
