# ema5-snapback · learning log (doc 101 §7)

Append-only, dated, never rewritten. One entry per observation: what was seen, the evidence (n), the reason codes, the decision.
- 2026-12-09 · Gold, 618 rule trades (baseline Feb–Oct + paper Oct–Dec), owner "read between the lines". Sells-only
  result follows gold's month direction: Mar −$635 → +$102, Jun −$509 → +$92, Aug +$376 → −$26, Dec +$133 → −$19
  (0.40 lots). Entries 18:00–22:00 IST ≈ +$300; other hours ≈ flat/negative (12:00–18:00 worst). Stop < 9.2 pts
  −$68, > 13.4 pts +$256. Edge ≈ +1.3 pts a trade on 12 pts risk; fees ≈ 0.8 pts. Real: 15 of 124 paper signals taken,
  −1.83 pts a trade vs rule (hand −0.21R, One-click +0.06R). Asia box breakout's profit is also gold sells → same bet
  twice. All in-sample: candidates (EMA200 side, evening window, stop size, combined gold risk cap) for a
  pre-declared test on new paper data; no rule change.
- 2026-12-09 · Bias engine (bias-0.1 default 4H/1H/30M/15M MAJORITY, regime-0.3 rows dataset 5, stored to 10 Oct) at
  each of the 494 gold baseline entries: bias SHORT 68 trades 65 % won +$124 (both halves +: $85 / $39); WAIT 341,
  53 %, +$66; LONG (against the sell) 85, 52 %, −$25. 4H trending/transition down +$146 vs up ≈ $0. Bear-vote count is
  not monotonic (2 votes −$104): noisy below the full bias. Paper trades after 10 Oct have no stored bias → proposed:
  record the bias as a condition on every EMA5 signal (tag only, no rule change).
- 2026-12-09 · Filters checked on paper (124 trades, Oct–Dec, unseen by the analysis). (1) 15M EMA200 side: paper
  above +$33 / below +$33 → not proven. (2) Evening 18–22 IST: paper 27 trades 67 % won +$61 vs rest 97 +$2 → holding,
  but 20:00–21:00 IST alone +$67 on 9; judge at ~50 evening paper trades. (3) Small stops (< 9.2 pts): backtest −$81,
  paper +$18 → FAILED as a filter; big stops (≥ 13.4) +$202 BT / +$49 paper (+3 pts a trade both); big stop + evening
  BT +$213 on 107, paper +$67 on 20 (75 % won); big stop outside the evening paper −$23. Owner guidance: grade hand
  trades (evening + bias with + wide stop = A), no rule change.
- 2026-12-09 · (4) Avoid midday 12–18 IST: backtest −$98 on 111, paper +$7 on 29 → FAILED. (5) Bigger trend (bias record
  conditions): 1D with the sell BT +$130 on 225 / paper +$60 on 93 (60 %), against BT +$25 / paper +$9; 4H with BT +$123
  on 216 / paper +$58 on 56 (62 %), against BT −$16 / paper +$16 → HOLDING; candidate EMA5 0.7 idea (daily not up +
  evening) for the owner, paper beside 0.6 first.
- 2026-12-09 · (6) Combined EMA5 + Asia box: daily R correlation 0.12; on 117 shared days 41 both lost, 21 both won;
  months often offset (Apr/May/Aug Asia +, EMA5 −); only Jul + Dec bad for both → no new cap; count same-side gold as
  one position. (7) Execution: 93 real gold trades since live; 78 discretionary (not from a signal) −$64; 15 linked
  (hand −0.21R/trade vs paper, One-click +0.06R); entries 0.74 pts better than the rule, results −1.83 pts/trade;
  paper all signals +$63. The real leak is discretionary trades + after-entry management.
- 2026-12-09 · Liquidity at entry (LIQUIDITY_2026-12-09.md): flow with the sell (last take points down) backtest 200
  +$81 / paper 54 +$33 vs against 255 +$40 / 57 +$7 → holding; last taken = buy-side swept back is the best group in
  both (164 +$81 / 46 +$28); liquidity before the TP and a level near the SL not consistent (small groups). Recorded on
  every setup from 9 Dec; candidate grade fact liq_flow for the owner at the next review.
- 2026-12-10 · Silver grade (research/silver_2026-11-17/GRADE_2026-12-10.md): no edge overall (backtest 536 +1.08 pts,
  paper 52 −$17). Held in BOTH periods: 1H volatility expansion (128 +107.9 pts / 12 +22.0), 4H with the sell
  (+48.9 vs −90.4 / +1.8 vs −8.4), below the 15M EMA200 (+95.7 vs −81.6 / +5.1 vs −18.4). Liquidity flow and last-taken
  REVERSED on paper, gold's evening window does not hold → left out. Owner "Ok": recipe ema5|xag = vol 1H expansion ·
  trend 4H · ema200 (new catalog fact), provisional. Paper by grade: A 7 +$8.5, B 30 +$9.4, C 15 27 % won −$35.1.
- 2026-12-10 · Gold grade A line: by number of facts, 3 or 4 of 4 = backtest 66 trades +$206, paper 15 ~80 % won +$64
  (¾ of paper's +$86); 1–2 ≈ break-even both; 0 = backtest −$47, paper 19 +$13. Owner "Ok": recipe ema5|xau a_min 3
  (A from 3 facts). Stars unchanged (A, B Full; C Half).
- 2026-12-14 · Grade study crude: no fact held in both backtest halves (rule near zero, 227 trades); no grade on crude cards (GRADE_STUDY_2026-12-14.md).
