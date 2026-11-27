---
name: ema5-silver
description: "EMA5 0.6 on silver (17 Nov 2026, doc 78): backtest FAIL (536, −17.4R, random 30%), live on paper anyway at owner's request; per-market UNITS + Market.engines"
metadata:
  node_type: memory
  type: project
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-17T13:21:20.444Z
---

17 Nov 2026: owner asked for EMA5 on silver end to end (backtest, paper, live, as gold). Done on the T40.

- Research: now at docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/research/silver_2026-11-17 on main (doc 81; exp/ema5-silver deleted 18 Nov 2026). Pre-registered (commit 954802b5) before any result. Silver values = gold ÷ 32.4 (gap 0.03, cancel 0.01, confirm 0.01, stop buffer 0.03), size 13 qty, fee 0.0118 %, 4 dp. Result FAIL: 536 trades, 50.9 % won, −17.4R, random direction as good in 30 %. Only the LDN/NY overlap was positive (+2.7R over 130 trades).
- Live on main 7435de03 + fd9c6e39: `ema5.UNITS`, `for_market`; `store.Market.engines` (gold: ema5/emabuy/trend200, silver: ema5 only); tracker `settings_for` and `engine_for`; registry markets.xag (since 2026-11-17, backtest_to 2026-11-03); baseline parity with the research (536 trades). Alerts and viewer-xag/xau restarted 18:48 IST.
- The DB is reachable only with the live copy's .env. Baselines needing the DB: patch db.SENTINEL_ENV/LARAVEL_ENV to ~/sentinel/tradegenome, or run from the live copy.
- Strategies page rule card overflows at phone width. This was there before; not fixed.

**Why:** the owner wants forward evidence on silver despite the backtest FAIL, as with gold.
**How to apply:** judge silver paper after 30 closed trades; never present it as an edge. Adding EMA5 to another market follows doc 78 §5. Related: [[ema5-status]], [[four-markets-same]], [[strategy-lifecycle]].
