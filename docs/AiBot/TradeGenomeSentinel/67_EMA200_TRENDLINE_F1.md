# 67 · EMA200 trendline F1 — gold live strategy

Status: **live on paper from 9 Nov 2026** (Telegram signals, paper record, real trades by hand). Sentinel places no entry order.
Engine: `bots/tradegenome_sentinel/alerts/trend200.py` · alert pass `alerts/__main__.py pass_trend200` · strategy id
`ema200-trendline` (strategies/registry.json) · tests `tests/test_sentinel_trend200.py`.
Research: branch `exp/gold-trendline`, `docs/AiBot/TradeGenomeSentinel/research_gold_trendline_2026-11-09/` (RULE.md §10a,
results/strong_break_test.txt). Data: CoinDCX B-XAU_USDT 1M candles only.

## 1. The rule (version F1, frozen)

| Step | Rule |
|---|---|
| Chart | 15M candles with EMA 200, EMA 20, ATR 14. Every 1M candle counts in the 15M candle (as the research). Entry and stop on 1M. |
| Weekend | No new trade on a 15M candle opening Friday 17:00 → Sunday 18:00 New York. |
| 1 · Trend | Above the EMA 200 only buys, below only sells. **Every** 15M close from the line's first swing to the break is on that side. |
| 2 · Swings | Swing high: a 15M high above the 2 candles before it and the highest of the 5 around it (swing low mirrored); known 2 candles later. |
| 3 · Line | Newest swing + one of the 3 swings before it, 3–192 candles earlier, within 0.25 ATR. Buy level = higher high; sell level = lower low. No 15M close beyond it since the first swing. Lives 192 candles after the second swing; traded once. |
| 4 · Break | A 15M close beyond the level. |
| 5 · Strong break | The break close ≥ 1 ATR from the 15M EMA 20. Else **no trade (weak break)**. |
| 6 · Entry | Next 1M open after the break close. 0.40 lots on paper. |
| Stop | Lowest 1M low (sell: highest high) from the second swing to the entry ∓ 0.1 ATR. No trade if < 2 pts or > 3 ATR. |
| Manage | No target. +1R → SL entry + 1 pt; +2R → lock +1R; +3R → lock +2R; from +1R the SL follows each new confirmed 15M swing ∓ 0.1 ATR, tighter only. Longest hold 3 days. |
| One | One trade at a time; a no-trade break does not block the next. Cost counted 1 pt a trade. |

## 2. Evidence (before live)

- Backtest (the live engine on the archived minutes, 9 Jan – 8 Nov 2026): **102 trades, 45 % won, +48.8R, +1,004 pts,
  PF 2.17 (in R), drawdown 7.6R, longest losing run 7, ≈ 10 trades a month, average stop 20.7 pts.**
  Identical to the research engine trade by trade (tests/test_sentinel_trend200.py, and the full-period check: 0 differences).
- The 20 weak breaks it drops won 5 % (−14.7R); 20 random trades are never that bad (0 / 10,000).
- Walk-forward of the 1 ATR threshold: better on unseen months each way (+8.4R, +1.6R, +7.5R).
- Random entries with the same stops and management reach it in 0.2 % of 1000 runs; +41.3R at 2 pts cost.
- In-sample: the filter was found on this data after about 20 tries. Fails on sloped lines and is not general across
  other CoinDCX markets → **gold, flat lines only**.

## 3. What runs where

| Part | Where | What it does |
|---|---|---|
| Live signals | alerts job, `pass_trend200`, once a minute | Recomputes the book from 21 days of minutes (live recorder + database), sends each message once: **ready** (break closed: entry ≈, SL ≈, 1R) with Left / Took it buttons, **filled** (paper entry), **1R / 2R / 3R** steps, **result**, and **no trade** for a weak break or an out-of-range stop. Messages older than 10 minutes are recorded, not pushed. Breaks before the job started are never sent. |
| Backtest | `python -m bots.tradegenome_sentinel.strategies.tracker build ema200-trendline xau` | Writes `strategies/baselines/ema200-trendline_F1_xau.json` (the live engine's own code). |
| Paper / forward | Strategies page `/strategies` (viewer) | The same code on the recorded candles after 8 Nov 2026; compared with the backtest (health), every setup with its chart link. |
| Real | by hand on CoinDCX | Tap **Took it** on the ready message; the lot is matched to the setup (Place SL proposes the rule SL); **🛡 SL → 📈 Trail → A · Rule trail** makes the CoinDCX SL follow F1's own stop (lock steps + swing trail). `/trades` shows the rule trade; `/setups f1` your real results. |
| Settings | alerts.json of gold, `trend200: {on, version}` | `on` false stops the messages; the rule numbers are frozen in the code (a change is a new version). |

## 4. Judging

Paper is judged after **30 closed trades** (about 3 months): compare win %, R a trade and drawdown with the backtest on
the Strategies page. Real trades are compared with paper there too (execution gap). The research paper record T1 keeps
running separately and is not changed.
