# SMC sweep → CHoCH → order block + fib zone (15M) — pre-registration (2026-12-05)

Written and committed **before any backtest result was read** (doc 81 §2.2). Research only: nothing here touches
Sentinel (doc 81 §2.3). Branch `exp/smc-ob-ote`, worktree `~/sentinel/tg-smc-ob-ote` (T40).

Owner, 5 Dec 2026, from an "SMC chart analysis" picture (NIFTY Midcap 15M: liquidity sweep under a swing low, CHoCH,
BOS, pullback to the 50–61.8 % fib inside the order block, stop under the swing low, target 1 = swing high, target 2 =
the opposite order block): "Can we make rule from above" → "Go with your [recommendations]": NIFTY + crude, 15M
structure, all three liquidity types, limit at 50 %, with and without the order block, half at T1 and the rest to T2
with the stop unchanged.

**What is already known (why the question is narrow).** Sweep · Break · Retest (doc 74) and Sweep + shift (doc 80) had
no edge and were removed; FVG after CHoCH (doc 58) is live. The plain "sweep then structure shift" idea is therefore
not the question. **The question: do the order-block + fib-zone entry and the two-target exit add an edge that the
plain sweep-and-shift did not have?**

Lessons applied (memory `strategy-research-lessons` 1–8): costs first, same-risk random control, islands (neighbour
timeframes, net without the best 3), walk-forward thirds, replication on markets that did not shape the rule, sealed
data untouched.

## 1 · Rule 0.1 (frozen) — buy; sell is the exact mirror

15M candles built from the 1M data on UTC epoch boundaries (NSE 09:15 IST is on a 15M boundary); decisions on
**closed** candles; fills and exits walked on 1M.

1. **Swings:** a swing low is a candle whose low is strictly below the lows of the 2 candles on each side (swing high:
   mirror). It is known when the 2nd candle after it closes.
2. **Liquidity below price** (all three types): every known swing low not yet traded through, and the previous
   trading day's low. A level is used once: the first candle whose low goes below it uses it up.
3. **Sweep:** a 15M candle whose low goes below one or more unused levels and which **closes back above** the highest
   of them. Sweep low L = that candle's low. (A candle that closes below the level only uses the level up.)
4. **CHoCH:** the reference is the most recent known swing high at the sweep candle (none → no setup). Within the
   **12 candles** after the sweep: a 15M close below L kills the setup; a new lower low (without a close below L)
   lowers L; the first close **above the reference** is the CHoCH (candle j).
5. **Leg:** from L to HH = the highest high since the sweep. Until the order fills, HH is updated at every 15M close
   (the leg may keep running after the CHoCH; the standard "wait for the pullback").
6. **Order block (OB):** the last red candle (close < open) from 3 candles before the sweep up to the CHoCH candle
   whose high is below the CHoCH close. Zone = its full range (high to low; zone-0.1 Z-12).
7. **Entry (two variants, both reported):**
   - **FIB:** buy limit at the 50 % level, L + 0.5 × (HH − L).
   - **OB:** buy limit at the top of the overlap of the OB zone with the fib zone [78.6 %, 50 %] retrace
     (L + 0.214 × (HH − L) … L + 0.5 × (HH − L)). No overlap → no order at that moment (it may appear as HH grows).
   The limit is set at each 15M close and works during the next candle; it fills at the first 1M minute whose low
   reaches it, at the limit (or the minute's open if that is lower).
8. **Stop:** L − 1 tick. R = entry − stop. No trade if R < 5 ticks or R < 0.2 × ATR14 (15M, Wilder) at the CHoCH.
9. **Targets:** T1 = HH at the fill. T2 = the nearest known swing high above T1 at the fill (last 400 candles); none →
   T1 + (T1 − entry).
10. **Exit (three variants, all reported):** **HALF** = half at T1, the rest at T2, stop unchanged (primary);
    **T1** = all at T1; **T2** = all at T2. Stop and a target in the same minute → stop. In the fill minute the stop
    counts if the minute's low reaches it; a target only if the minute closes beyond it. A gap through the stop exits
    at the minute's open. **Day end:** NIFTY closes at the day's last minute (intraday); the CME-hours markets close
    at the last minute of the CME session day (22:00 UTC boundary).
11. **Cancel before the fill:** a 15M close below L; the day ends; 24 candles (6 h) after the CHoCH.
12. **One trade at a time per market.** One pending setup per side: a newer setup replaces an unfilled older one.
    Setups while a trade is open are skipped (counted).

## 2 · Data, periods, costs

- **NIFTY 50 index**, 1M from `instrument_bars` (doc 18 canonical series, read-only), NSE hours. Development
  **20 Aug 2021 → 1 Aug 2026** (profile `nifty`). Cost per trade: profile slippage 0.60 pt × 2 + index-futures
  charges taken as 0.006 % of price per fill (STT, exchange, brokerage; an estimate, stated as such).
- **Crude** (CoinDCX `B-CL_USDT`, CME hours), development 1 Apr → 1 Aug 2026, profile fee and slippage.
- **Replication** (did not shape the rule): gold, silver, natgas development periods, profile costs.
- **Only development data is read.** NIFTY and crude data after 1 Aug 2026 are sealed: opened once, for a named
  finalist, only with the owner's yes.

## 3 · Measures

Per variant (2 entries × 3 exits) and market: trades, win % (net > 0), **profit factor on net R** (primary), average
net R, total net R, worst drawdown (R), worst losing streak, costs as % of gross, hold time, setups / filled /
cancelled / skipped funnel, net R in three equal development thirds, net without the 3 best trades, by side, by year
(NIFTY).

## 4 · Random control

Same fill minute and price, side by coin flip, **same risk** (stop R away, T1 and T2 at the same distances, mirrored),
same exit variant, 200 seeds. The real result must beat the control's 95th-percentile profit factor.

## 5 · Pass line

**Per market (development), the primary OB + HALF variant, all of:**
1. ≥ 100 trades (fewer → "too few to judge", never a pass);
2. profit factor (net R) ≥ 1.20 and average net R > 0;
3. beats the random control's 95th percentile;
4. net positive in at least 2 of 3 development thirds;
5. net > 0 after removing the 3 best trades;
6. gross profit factor > 1.0 with the same rule on **10M and 30M** structure.

**The order-block question:** OB beats FIB (profit factor, same exit) in **both halves** of NIFTY development.

**The strategy passes only if** it passes on NIFTY **and** shows profit factor > 1.0 with average net R > 0 on at
least 2 of the 4 other markets that have ≥ 60 trades. Anything less = no edge, reported as such (doc 81: archive or
delete, the owner decides). A pass leads only to the one-shot sealed test (owner's yes), never straight to live.

## 6 · What is not done

No parameter search beyond the 6 pre-registered variants and the 10M / 30M robustness check. Any later idea is a new,
separately registered step with its own entry in REPORT.md.
