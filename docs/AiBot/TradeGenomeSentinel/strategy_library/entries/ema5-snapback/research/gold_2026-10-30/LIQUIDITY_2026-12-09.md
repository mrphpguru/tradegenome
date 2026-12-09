# EMA5 gold × liquidity — study of 9 December 2026

Owner, 9 Dec 2026: "we must also know from which side liquidity was taken and where the market is moving … liquidity
is important, in depth: analyse, record and display; testing — do it and put the details in our research."

## What was measured (for every trade, as known at its entry minute — never later)

From the chart's own liquidity facts (lq: 1H / 4H swing levels, equal highs / lows pools, PDH / PDL, each with its
lifecycle taken → sweep / run), via `context/liquidity_context.py`:

- **Last taken** (last 24 h): which side was taken (buy = highs, sell = lows) and what followed (sweep = closed back
  inside, run = kept going, open = not judged yet).
- **Flow**: where that take points — buy-side swept or sell-side run → down; sell-side swept or buy-side run → up —
  read against the trade: **with** / **against** / none.
- **Toward the TP**: the nearest untaken level on the target's side — **before** the TP (in the way), **beyond** it, or
  **none** (price already at fresh extremes).
- **Behind the SL**: a level within 0.5R beyond the SL (**near**, a sweep target), **clear**, or **inside** (between
  entry and SL).

Backtest = 494 trades 19 Feb – 10 Oct 2026 (stored liquidity history, observer snapshot lq-0.5, same definitions).
Paper = 124 trades 13 Oct – 9 Dec 2026 (the live chart's liquidity, never used to find anything). Money at 0.40 lots.

## Results

| Reading | Backtest | Paper (new data) | Verdict |
|---|---|---|---|
| **Flow with the sell** | 200 · 54 % · **+$81.1** | 54 · 59 % · **+$32.7** | **Holding** — about 3–5× the money per trade of "against" in both |
| Flow against the sell | 255 · 54 % · +$40.4 | 57 · 56 % · +$6.6 | |
| Flow none | 39 · 59 % · +$44.3 | 13 · 62 % · +$23.7 | small |
| Liquidity **before** the TP | 33 · 48 % · −$13.2 | 9 · 67 % · +$12.8 | not repeated on paper (tiny groups) |
| Liquidity beyond the TP | 441 · 54 % · +$99.4 | 107 · 56 % · +$34.7 | |
| **No** untaken liquidity on the TP side | 20 · **80 %** · +$79.6 | 8 · 75 % · +$15.5 | strong in both, but tiny groups |
| Level **near** the SL | 65 · 52 % · +$22.8 | 23 · 52 % · +$7.9 | per trade like "clear" in backtest, worse on paper — watch |
| SL side clear | 408 · 55 % · +$132.8 | 98 · 60 % · +$64.8 | |
| Last taken: **buy-side swept back** | 164 · 56 % · **+$81.2** | 46 · 59 % · **+$27.5** | **best group in both** |
| Last taken: buy-side ran | 54 · 56 % · +$9.4 | 11 · 45 % · −$9.0 | |
| Last taken: sell-side swept back | 201 · 53 % · +$30.9 | 46 · 59 % · +$15.6 | |
| Last taken: sell-side ran | 36 · 47 % · −$0.2 | 8 · 62 % · +$5.2 | |

**Reading.** EMA5 sells work best right after the market grabbed the highs and fell back (buy-side swept) — the
"liquidity flow" points down. That held on new data. Liquidity in the way of the TP and a level near the SL were not
consistent between the periods; the group sizes are too small to judge. All of it agrees with the other findings of
9 Dec: EMA5 is a sell-into-weakness strategy (REVIEW_2026-12-09.md).

## What was built (record and display, no rule change)

- Every setup card's 📊 Market section shows the liquidity lines with ✅ / ❌ (last taken + flow, next level toward the
  TP, a level near the SL).
- `setup_biases` stores liq_flow / liq_tp / liq_sl / liq_last for every setup of every strategy and market.
- The Strategies page splits backtest, paper and your trades by the four liquidity readings; the weekly snapshot keeps
  "Liquidity flow with / against".
- The grade catalog has `liq_flow` and `liq_tp` facts; **not** in any recipe yet (owner's decision).

## Check on the next review (~9 Jan 2027)

Flow with vs against on ≥ 40 paper trades each: still ahead → propose `liq_flow` as a fact of the `ema5|xau` grade
recipe. Near-SL and before-TP: revisit when each has ≥ 30 paper trades.
