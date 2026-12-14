# Grade study — every live strategy × market, 14 December 2026

Owner, 10 Dec 2026: "we must implement it for all, and it is a thumb rule for every strategy we have and every new one
we deploy." Method (the same as gold 9 Dec and silver 10 Dec, doc 106 §6):

- Each candidate fact as known at the entry (bias record, chart liquidity): bias with · 4H with · 1D with · 1D + 4H
  with · 1H expansion · 1H not compressed · liquidity flow with · liquidity not in the way of the TP.
- A fact qualifies only if trades **with** it beat trades **without** it per trade in **both halves of the backtest**,
  with **≥ 10 trades on each side in each half**, and on paper too when paper has ≥ 10 a side (otherwise the recipe is
  *provisional*). Facts that flip are left out; nothing is borrowed from another market.
- Money: the Strategies page's own units (dollars at the strategy's size; EMA buy and EMA5 crude in points).

## Recipes added

| Cell | Facts | Evidence (per trade, with vs without: half 1 · half 2 · paper) | Grades in the backtest |
|---|---|---|---|
| **Asia box breakout · gold** (provisional: no paper yet) | 4H with · bias with · 1H not compressed | 4H +3.62 vs −0.26 · +4.07 vs +0.16; bias +10.54 vs −0.59 · +5.40 vs +0.35; vol +3.60 vs −1.20 · +2.45 vs +0.53 | A 17 · 41 % · +$159 · B 83 · 30 % · +$87 · C 24 · 25 % · −$30 |
| **EMA200 trendline · gold** (provisional: paper 13) | 1H not compressed | +6.36 vs −0.06 · +5.28 vs −0.24 · paper +4.16 vs +1.96 | A 70 · 49 % · +$406 · C 32 · 38 % · −$5 (paper A 8 +$33, C 5 +$10) |

A trendline grade has one fact, so it is A (present) or C (absent).

## Studied, no fact held (recorded in `config/setup_grades.json` → `studied`; the card shows no grade)

| Cell | Why |
|---|---|
| EMA5 · crude | No fact held in both halves; the rule is near zero in the backtest (227 trades, −5.6 pts) |
| EMA buy 15M · gold | Every split flipped between halves or on paper (83 + 19 trades) |
| FVG after CHoCH · natgas | 1H expansion held in both halves (+1.57 vs +0.48 · +0.70 vs +0.46) but only 9 trades in half 1; paper has none |
| FVG after CHoCH · crude | 4H with the trade held in both halves and on paper (+1.24 vs −0.11 · +1.07 vs +0.32 · +1.05 vs −1.24) but only 7 in half 1 — the nearest to a recipe; recheck first |
| News bracket · gold / silver | 29 / 28 backtest trades: too few to split |
| Asia sweep FVG · gold | 48 trades: no fact with ≥ 10 a side in both halves |
| RSI 52/32 · NIFTY | Positional options, no setup conditions recorded (doc 104): not graded |

## What follows by itself

Every cell's Grade A / B / C card on the Strategies page, the drift check against its backtest grade, the daily Lens
alert, the ⭐ Full / Half on the card. Each studied cell is rechecked after every ~30 new paper trades or a new version.
