# Crude rule C1 — frozen 30 Nov 2026 (owner: "only crude, a concrete backtested rule to trade")

Market: CoinDCX crude (B-CL_USDT), 5M candles, market hours. Backtest 1 Apr → 27 Nov 2026 on the 1M data
(cache + live recorder), fee 0.0118 % a fill + 0.01 slippage a fill, one trade at a time.
Every trade: `results/crude_rule_c1_trades.csv`. Script: `scripts/crude_rule_c1.py`.

## The rule (BUY; SELL is the mirror)

1. **Trend:** 5M close above the 5M EMA50, and EMA50 higher than 3 candles ago.
2. **Move in:** C0's close is at least 0.75 × ATR(14) above the close 24 candles (2 h) earlier.
3. **Reclaim C0:** previous 5M close at or below EMA20; C0 green and closes above EMA20.
4. **Pullback:** in the next 2 candles at least one red; none closes below EMA20. Level = that red candle's high
   (the later one if both red). R = level + 0.01 − (C0 low − 0.01).
5. **Entry:** buy-stop at **level + 0.01 + 0.75 R**, valid until the end of C3. Not filled = no trade.
6. **Stop:** C0 low − 0.01. Never moved.
7. **Target:** **level + 0.01 + 4 R** (from the level, not from the fill).

## Backtest

| Trades | Won | PF | Net | Avg win / loss | Worst DD | Worst losing run | Avg risk |
|---:|---:|---:|---:|---|---:|---:|---:|
| 111 | 58 (52 %) | 2.02 | +34.3 pts | +1.17 / −0.64 | −3.7 pts | 5 | 0.64 pts |

Months (pts): Apr +14.7 · May +3.8 · Jun +3.2 · Jul +1.6 · Aug +3.4 · Sep −1.5 · Oct +5.3 · Nov +4.0.

**Limit (stated once):** built on data already studied; the same filter did not hold on other markets. Its proof is
the next weeks of crude.
