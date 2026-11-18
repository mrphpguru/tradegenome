# EMA5 snap-back backtest · gold · 2026-10-30 (`ema5-snapback-0.1`)

**RESEARCH ONLY — development data only; validation and holdout stay sealed. Never an order.**
Spec: `docs/AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md` (on main).

## Data and method
- **Data:** gold B-XAU_USDT, the gated 1M cache (operational repo, read only). 3M and 1M series built by Sentinel's
  builder (lq-0.5 calendar): 89,474 3M and 268,424 1M valid candles. EMA(5) of the 3M closes, from the history start.
- **Window:** signals with entry in the **development period, 19 Feb – 24 Jun 2026** (IST).
- **Rule:** doc 47 §2–§4, both sides.
  - Two candles touching the EMA (any colour), then 2 or more candles fully away.
  - Then C5 with ≥ 50 % across the EMA: **B1** = body, **B2** = whole candle.
  - Then C6 closing beyond C5's low / high.
  - Entry **E1** = open of C7, **E2** = limit at the EMA during C7.
- **Trades:** one trade at a time, 0.40 lots (0.40 XAU; 1 point = USD 0.40).
- **Exits:** walked on 1M; target and stop in the same minute → loss.
- **Fees:** 0.01 % per fill; spread unknown and not included; slippage rows 0 / 0.10 / 0.25 per market fill.

## Results (slippage 0; full grid in `results/results.json`)

| Run | Trades | Win % | Avg net / trade | Total at 0.40 lots | Worst losing streak |
|---|---:|---:|---:|---:|---:|
| B1 · E1 · TP = SL = **0.10** | 42 | 9.5 %* | −1.02 pts | **−$17.22** | 19 |
| B1 · E1 · TP = SL = 1 | 42 | 42.9 % | −1.09 pts | −$18.26 | 4 |
| B1 · E1 · TP = SL = 2 | 42 | 42.9 % | −1.23 pts | −$20.66 | 5 |
| B1 · E1 · TP = SL = 4 | 42 | 50.0 % | −0.94 pts | −$15.86 | 4 |
| B1 · E2 · TP = SL = 4 | 10 (32 not filled) | 50.0 % | −0.95 pts | −$3.80 | 3 |
| B2 · E1 · TP = SL = 4 | 60 | 48.3 % | −1.07 pts | −$25.75 | 5 |
| B2 · E2 · TP = SL = 4 | 16 | 56.3 % | −0.42 pts | −$2.68 | 2 |

\* Not a real win rate (see finding 1).

## The owner's real sizes: stop 10 points, target 10 or 11 (owner 2026-10-30: buy 3966, stop 3956, target 3977)

| Run | Trades | Wins | Win % | Break-even win % | Avg net / trade | Total at 0.40 lots | Median time in trade |
|---|---:|---:|---:|---:|---:|---:|---:|
| B1 · E1 · TP 10 / SL 10 | 41 | 18 | 43.9 % | 54.8 % | −2.17 pts | **−$35.52** | 33 min |
| B1 · E1 · TP 11 / SL 10 | 41 | 17 | 41.5 % | 52.1 % | −2.24 pts | **−$36.72** | 33 min |
| B1 · E2 · TP 11 / SL 10 | 10 | 5 | 50.0 % | 52.1 % | −0.45 pts | −$1.79 | — |
| B2 · E1 · TP 10 / SL 10 | 59 | 23 | 39.0 % | 54.8 % | −3.14 pts | −$74.19 | — |

- Break-even = (stop + fees) / (target + stop), with fees ≈ 0.95 points a trade. Slippage 0.25 adds about −$2.30.
- By session (B1 · E1 · 10 / 10): Asia 12 trades, 25 % wins, −$28.58 · London 12, 42 %, −$12.50 · New York 15, 53 %,
  −$1.67 · the 21–23 UTC hours 2 trades, both won, +$7.23. Each slice is far too small to act on.

## Findings
1. **TP = SL = 0.10 cannot work on gold.**
   - A gold 1M candle moves a median **1.30 points**, and 79 % of minutes move more than 0.20, so both levels are
     touched inside the first minute: the order is unknowable (counted as a loss here).
   - Whatever the order, the **fees alone are 0.94 points per trade (about 9× the target)**, so every trade loses about
     USD 0.38 at 0.40 lots, win or lose.
2. **The pattern is rare: 42 signals (B1) / 61 (B2) in about 4 months, about 2–3 a week.** These are small samples:
   the win rates are ±8–15 points of noise.
3. **No edge before costs in this sample.**
   - With a wider TP = SL, the win rate stays near a coin flip (43–50 %; B2 · E2 56 % on only 16 trades).
   - So the average result is about minus the fees.
4. **The EMA limit entry (E2) fills only 1 trade in 4.** Its slightly better numbers rest on 10–16 trades.

## What could be tested next (owner's choice)
- **Target larger than the stop** (for example TP 2 × SL), since a coin-flip direction only pays with a positive
  reward-to-risk.
- **A trend filter**, e.g. trade only with the 1H / 4H direction.
- **Stop at the structure** (beyond C5's extreme) instead of a fixed size.
- **A review chart** of all 42 trades, to check the rule matches what you see.

## Files
- `scripts/ema5_snapback.py`: the backtest.
- `results/results.json`: every run of the grid.
- `results/trades_B1_E1_tp*.csv`: every trade of B1 · E1, in IST.

Run: `python -I scripts/ema5_snapback.py` from this folder, with the operational repo's venv.

## Follow-up reports
- `REPORT_FLIP_2026-11-01.md`: rule 0.5 "flip to the other side when an opposite setup forms" (owner ref.png). Flip is worse than skip in all 4 tested combinations; an opposite setup is a warning sign for the open trade, but exit-only is mixed. §7 sells-only flip: better than skip at gap 0 by $11–41 (best −$441 vs −$482), worse at gap 1; within noise, still a loss.
  §8 deep study of every way to handle an opposite setup: never flip into a buy; closing a sell on a buy setup saves nothing; other rules help only at gap 0 and turn negative at gap 1; the loss is in the entries (buys).
  §9 pre-registered validation run, sells only at gap 1, 10/10: **FAIL** (108 trades, 52.8 % won, −$11.58, PF 0.95; development −$22.41, PF 0.96). About break-even before costs; the fee takes it. Validation now used once for EMA5; holdout still sealed.
  §10 candle stop vs fixed 10: the setup-high + 1 stop beats fixed 10 in every setting (wrong trades cost less, few winners knocked out); sells only at gap 1 turned positive on development (+$66 target 10, +$140 1R).
  §11 pre-registered holdout run, sells only · gap 1 · setup-high stop · target 10: **FAIL** (106 trades, 52.8 % won, −$33.24, PF 0.86; 1R secondary +$10.84, PF 1.05). Stop still beats fixed 10 (−$45.84). No confirmed edge; all gold data now used for EMA5.
  §12 month by month over all data (19 Feb – 10 Oct): live settings (both sides, gap 0, 10/10) −$572, 2 of 9 months positive, drawdown $634; option B sells-only gap-1 setup-high stop: target 10 +$37 (5/9 months), 1R +$172 (positive in all three periods, but mostly March + June), drawdown ~$70.
