# EMA5 snap-back 0.6 on silver — backtest (2026-11-17)

Owner, 17 Nov 2026: "This strategy is only running on gold, I want to test it in silver. Do complete end to end work
for silver: backtest, paper test, live as gold, according to our rule" (strategy lifecycle, doc 76 sessions).

Researched on branch `exp/ema5-silver`; moved here, under the live strategy, on 18 Nov 2026 when silver went live (doc 81 §4), and the branch was deleted. Nothing in this folder changes Sentinel.

## 1 · Pre-registration (written and committed before any silver result was read)

**Rule:** EMA5 snap-back **0.6 exactly as live on gold** (47 §10.19): 3M candles, EMA(5), sells only, gap, return
candle ≥ 45 % body past the EMA, cancel, confirm, entry at the next candle's open, stop = setup high + buffer,
target 1 × risk, one trade at a time, stop and target in one minute = stop. Run through **the live engine's own code**
(`bots/tradegenome_sentinel/alerts/ema5.py` `past`), so backtest and live differ only by the market.

**Silver values** = gold's point values / **32.4** (the silver profile's volatility ratio, median ATR(5M) XAU / XAG,
CoinDCX 1 Apr – 20 Oct 2026, `instrument/profile.py`), on silver's 0.01 tick, one tick minimum:

| Setting | Gold | Silver |
|---|---:|---:|
| gap (min_gap) | 1 | **0.03** |
| cancel | 0.25 | **0.01** |
| confirm | 0.35 | **0.01** |
| stop buffer | 1 | **0.03** |
| body % | 45 | 45 |
| target | 1 × risk | 1 × risk |
| near-miss floor (messages only) | 0.5 | 0.02 |
| size | 0.40 | **13** (0.40 × 32.4: the same money risk on a normal candle) |
| fee per fill | 0.01 % (gold's backtest) | **0.0118 %** (CoinDCX's listed XAG fee) |

**Data:** CoinDCX B-XAG_USDT 1M from the database (`sentinel_raw_candles`), from 19 Feb 2026 (after silver's
warm-up month) to **3 Nov 2026 00:00 UTC**, the day silver's live recorder starts. Everything after that is the paper
record (strategy page), as gold's baseline ends where gold's recordings begin.

**Silver never shaped this rule** (EMA5 was built and tuned on gold only), so all of it is clean data for EMA5. (The
EMA buy research read silver for a different rule, which does not bias this one.)

**Primary test (one run, no reruns with changes):**
- **PASS** = average net R per trade **> 0** with **≥ 30 trades**, **and** the random-direction control (below) does as
  well in **≤ 5 %** of runs.
- Anything else = **FAIL** (no edge shown on silver).

**Random-direction control:** the same entry minutes and the same stop distances, the side chosen at random (buy or
sell), 1 × risk target, followed on the same 1M candles with the same fee; 1,000 runs; the share of runs whose total net
R is ≥ the rule's.

**Reported, not deciding:** the two halves (19 Feb – 1 Aug, 1 Aug – 3 Nov), month by month, the session table (doc 75
sessions), win %, profit factor, worst drawdown, longest losing run, and gold's numbers from the same code for
comparison. A price-scaled variant (gold's values × silver median price / 4200, as the EMA buy research used) as a
sensitivity check only.

**Whatever the result,** the owner asked for silver to run live on paper like gold. A FAIL is recorded in the
registry's evidence and verdict; it does not stop the paper alerts. Going to real money stays a separate owner
decision.

## 2 · Result: **FAIL** (one run, as registered; `results/result.json`, page `results/index.html`)

| | Trades | Won | Net R | R a trade | PF (points) | Money (13 oz) |
|---|---:|---:|---:|---:|---:|---:|
| **Silver, 19 Feb – 3 Nov** | **536** | **50.9 %** | **−17.41** | **−0.032** | 1.01 | +$14.08 |
| 19 Feb – 1 Aug | 401 | 52.1 % | −2.76 | −0.007 | 1.04 | +$41.48 |
| 1 Aug – 3 Nov | 135 | 47.4 % | −14.65 | −0.109 | 0.90 | −$27.40 |
| Random direction, same entries / stops (median of 1,000) | 536 | | −29.41 | | | |
| Gold, same code and period (comparison) | 534 | 55.2 % | +8.95 | +0.017 | 1.15 | +$184.32 (0.40) |
| Silver, price-scaled values (sensitivity) | 733 | 51.8 % | −14.70 | −0.020 | 1.01 | +$8.78 |

- **Average R is negative**, and **30.4 %** of random-direction runs did as well as the rule (the pass line was ≤ 5 %).
  Sells beat a coin flip's median (−17 vs −29R) because silver fell over the period, but not by more than chance.
- Worst drawdown 37.3R, longest losing run 7.
- Money is slightly positive while R is negative: the winners had wider stops than the losers (the same pattern as
  gold's live record). R is the fair measure, so this is a FAIL, not a small win.
- Months (R): Feb +0.3 · Mar +5.9 · Apr −4.6 · May −10.6 · Jun +7.7 · Jul −1.4 · Aug −2.2 · Sep −11.3 · Oct −2.1.
- Sessions (R, trades): LDN/NY overlap **+2.7** (130) · London −3.0 (86) · Asia −6.4 (202) · NY −6.1 (89) ·
  After-hours −4.6 (29). Only the overlap is positive. Per doc 76 that is a fact, not a filter: dropping sessions would
  be a new version, chosen by the owner, and it would be chosen on this same data.
- The price-scaled values (gap 0.02) lose too, so the result does not hinge on the 32.4 scaling.
- Measurement fix after the first run (that run gave the same verdict: −18.25R, random 33.5 %, FAIL): the engine
  stores net points rounded to 2 dp, which moves silver's R by about 1 %, so R is now computed from the exact entry /
  exit prices (the random control then matches the rule on all 536 sell trades). No rule value changed. The live
  engine now keeps 4 dp for silver.

**Decision (owner's instruction):** silver runs live on paper like gold from 17 Nov 2026. The registry records this
FAIL as its evidence. The paper record is the next evidence, judged after 30 closed trades, as gold's.
