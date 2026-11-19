# 85 · EMA5 on crude oil

Owner, 19 Nov 2026: "make live EMA5 on crude; I will also take trades if I like a setup". It follows doc 78 §5, in the
same way as silver.

## 1 · Values (gold's ÷ 20.2, on the 0.01 tick)

| | Gold | Crude |
|---|---|---|
| gap filter | 1 | 0.05 |
| cancel / confirm | 0.25 / 0.35 | 0.01 / 0.02 |
| stop buffer | 1 | 0.05 |
| near misses from | 0.5 | 0.02 |
| size | 0.40 lots | 8 quantity (CoinDCX step 0.01) |
| fee per fill | 0.01 % | 0.0118 % |

The rest is rule 0.6: sells only, stop = setup high + buffer, target 1 × risk, one trade at a time.

## 2 · Evidence

The development period only (1 Apr – 1 Aug). Crude's sealed period is not read, so `backtest_to` is 2026-08-01 (silver's
baseline read to its recorder start).
- Rule 0.6: −7.85R on 227 trades.
- Its near misses: +21.69R on 194 trades.

Detail: `strategy_library/entries/ema5-snapback/research/crude_2026-11-19/README.md`. No edge is claimed. The live
record decides.

## 3 · What runs

The same as silver (doc 78 §3):
- **Telegram:** CRUDE EMA5 messages (forming, ready, result, void), near misses, and the 15M EMA200 tag.
- **Chart:** the crude chart's EMA5 panel and its past setups.
- **Strategies page:** `?id=ema5-snapback&market=cl`.
- **Everywhere else:** trade decisions, Place SL, trail and close.

Crude keeps its FVG after CHoCH, so `Market.engines` = `("ema5",)` and ngfvg runs from its own engine as before.

Paper from 19 Nov. Judge at 30 closed trades, and the near misses at 30, in the weekly near-miss report.
