# 78 · EMA5 snap-back on silver

Status: **live on paper from 17 Nov 2026**. Owner, 17 Nov: "This strategy is only running on gold, I want to test it
in silver. Do complete end to end work for silver: backtest, paper test, live as gold, according to our rule."

It follows the strategy lifecycle and doc 76: backtest in a research branch → baseline → paper → live → session
table. Read-only, as on gold. Sentinel never places an EMA5 order.

## 1 · The rule

EMA5 0.6 exactly as on gold (47 §10.19): 3M candles, EMA(5), sells only, gap, return candle with ≥ 45 % of its body past
the EMA, cancel, confirm, entry at the next candle's open, stop = setup high + buffer, target 1 × risk, one trade at a
time. Only the point values change, to silver's size:

| Setting | Gold | Silver |
|---|---:|---:|
| gap (more than) | 1 | **0.03** |
| cancel | 0.25 | **0.01** |
| confirm | 0.35 | **0.01** |
| stop buffer | 1 | **0.03** |
| near-miss floor (messages only) | 0.5 | 0.02 |
| size | 0.40 | **13** quantity |
| fee per fill | 0.01 % | **0.0118 %** (CoinDCX's listed XAG fee) |
| points kept to | 2 dp | **4 dp** |

Silver = gold ÷ **32.4**, the silver profile's volatility ratio (median ATR(5M) gold / silver,
`instrument/profile.py`), on the 0.01 tick, one tick minimum. The size is 0.40 × 32.4, the same money on a normal
candle. Silver's points are small, so they keep 4 decimals; 2 decimals would move a trade's R by about 1 %.

## 2 · Backtest: FAIL (pre-registered, one run)

Research (moved under the live strategy on 18 Nov 2026, doc 81 §4; the `exp/ema5-silver` branch was then deleted):
`docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ema5-snapback/research/silver_2026-11-17` (README with the pre-registration, `scripts/run.py`, `results/index.html`); the
Strategies page links to it.
CoinDCX XAG-USDT 1M, 19 Feb – 3 Nov 2026. Silver never shaped this rule, so all of it is clean data.

| | Trades | Won | Net R | R a trade |
|---|---:|---:|---:|---:|
| Silver, all | 536 | 50.9 % | −17.4 | −0.032 |
| 19 Feb – 1 Aug | 401 | 52.1 % | −2.8 | −0.007 |
| 1 Aug – 3 Nov | 135 | 47.4 % | −14.7 | −0.109 |

Random direction (the same entries and stops) did as well in **30 %** of 1,000 runs. The pass line was 5 %. Only the
LDN/NY overlap session was positive (+2.7R over 130 trades). The price-scaled values lose too. In money the backtest is
+$14 at 13 quantity, because the winners had wider stops than the losers. R is the fair measure.

**The owner asked for paper and live anyway, as gold.** The registry records the FAIL as its evidence. The silver paper
record is judged after 30 closed trades, the same as gold's.

## 3 · What runs

- **Alerts** (`alerts/__main__.py`, `sentinel@alerts`): SILVER EMA5 messages on Telegram, as gold's:
  - forming, ready, result and void;
  - near misses;
  - the 15M EMA200 tag;
  - the live score in silver's points and $ at 13 quantity.
  
  Silver runs **EMA5 only**. `Market.engines` names each market's engines: gold has EMA5, EMA buy 15M and the EMA200
  trendline; silver has EMA5.
- **Chart** (silver viewer, 8772): the EMA5 settings panel with silver's values, a "Use rule 0.6" button that sets
  silver's values, and past setups on the chart. They are read from silver's recorder
  (`storage/bot-sentinel/instruments/xag/live/1m`).
- **Strategies page** (`/strategies?id=ema5-snapback&market=xag`):
  - backtest: baseline `ema5-snapback_0.6_xag.json`, 536 trades, the same numbers as the research run;
  - paper: silver's recordings from 3 Nov;
  - since live: from 17 Nov;
  - your silver trades;
  - the session table (doc 76);
  - health checks against silver's own settings (registry `markets.xag.settings`).
- **Trade decisions, protect, trail, close, news stops** read every market's alert state, so silver EMA5 trades appear
  there as gold's do. The news-stop and trail-replay studies list `xag: ema5`.

## 4 · Code

| File | What |
|---|---|
| `alerts/ema5.py` | `UNITS` (size, fee, decimals, values per market), `rule_06(market)`, `defaults(market)`, `for_market(key)` → `Market` (what the tracker reads); `open_trade` stores `market` on a non-gold trade, so `step_trade` uses its fee and decimals |
| `alerts/store.py` | `Market.engines`, `on_market(m)`; silver gets its `live_dir` and `("ema5",)`; settings and views per engine and market |
| `alerts/__main__.py` | each engine runs only where its market lists it; score and EMA200 split in the market's units |
| `strategies/tracker.py` | `engine_for`, `settings_for` (per-market settings), `_build_ema5_market_baseline` (database minutes to `backtest_to`) |
| `strategies/registry.json` | `ema5-snapback.markets.xag`: live since 2026-11-17, `backtest_to` 2026-11-03, silver settings, evidence |
| `viewer/static/app.js` | the EMA5 panel reads the rule, market and size from the view |
| `tests/test_sentinel_ema5_silver.py` | values, fee and decimals, silver runs EMA5 only, the loop in silver's units, tracker and baseline |

Rebuild the baseline (it needs the database): from the live copy,
`bots/.venv/bin/python -m bots.tradegenome_sentinel.strategies.tracker build ema5-snapback xag`.

## 5 · Adding EMA5 to another market

1. Add the market to `ema5.UNITS`. Use gold's values divided by the market's volatility ratio from its profile, on
   its tick. Use its size and fee.
2. Give its `store.Market` a `live_dir` and `"ema5"` in `engines`.
3. Add it to the registry: `settings`, `backtest_to` (its recorder's first day), `baseline` and `since`.
4. Run a pre-registered backtest in a research branch first.
5. Build the baseline from the live copy.
