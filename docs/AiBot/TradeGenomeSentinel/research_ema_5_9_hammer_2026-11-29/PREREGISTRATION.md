# EMA 5/9 Cross Hammer — pre-registration (2026-11-29)

Written and committed **before any backtest result was read** (doc 81 §2.2). Research only: nothing here touches
Sentinel (doc 81 §2.3). Branch `exp/ema-5-9-hammer`, worktree `~/sentinel/tg-ema-5-9-hammer` (T40).

Owner, 29 Nov 2026: "It is a scalping. 9 EMA and 5 EMA. On crossing below to top we take buy, opposite sell. After
crossing, within 7 candles, if a hammer candle forms and its body touches any EMA — hammer in direction — entry next
candle, exit any candle close below EMA, RRR 1:2." Answers: exit EMA "any"; the EMA exit may cut a trade short of 2R;
wick ratios yes; colour does not matter; stop = the candle close below the EMA (option a). Timeframes 1M, 3M, 5M.
"Everything is flexible … start with the above, then optimise to make it profitable."

## 1 · Rule 0.1 (frozen)

All decisions on **closed** candles of the timeframe (1M / 3M / 5M; 3M and 5M are built from the 1M feed on UTC
epoch boundaries). EMA(n) of closes, standard `k = 2/(n+1)`, seeded with the first close of the data.

1. **Cross (C0).** Buy: EMA5 > EMA9 on this close and EMA5 ≤ EMA9 on the previous close. Sell: the mirror.
2. **Hammer window.** The 7 candles after C0 (C1…C7). The setup is cancelled if the EMAs cross back first (on the
   hammer candle EMA5 must still be above EMA9 for a buy, below for a sell). Only the first valid hammer counts.
3. **Hammer (any colour).** body = |close − open| > 0. Buy: lower wick ≥ 2 × body and upper wick ≤ body. Sell: upper
   wick ≥ 2 × body and lower wick ≤ body.
4. **Body touches an EMA.** EMA5 or EMA9 (of that candle) lies within [min(open, close), max(open, close)].
5. **Entry** at the open of the next candle. Risk R = entry − hammer low (buy) / hammer high − entry (sell); no trade
   if R ≤ 0.
6. **Target** entry ± 2R (touched intrabar, walked on 1M; filled at the target price).
7. **Exit / stop** (option a: no price stop): the first candle that **closes below either EMA** (buy; close <
   max(EMA5, EMA9)) or above either EMA (sell) exits at that close. Can fire on the entry candle itself.
8. Target and EMA exit in the same candle: the target counts only if a 1M candle reached it before that candle's
   close (it always does if touched — the close is the last minute), so the target wins. *Conservative check:* the
   run also reports the result when that case counts as the EMA exit.
9. **One trade at a time** per market × timeframe; a setup while a trade is open is skipped (counted).

## 2 · Data and periods

CoinDCX 1M futures caches (read-only): gold `storage/bot-backtest/xau_usdt_1m.json`, others
`storage/bot-sentinel/instruments/<m>/cache/<m>_usdt_1m.json`. Each run records the SHA-256 of the file.

Periods = the instrument profiles' existing owner-set periods (`instrument/profile.py`); a trade belongs to the
period of its **entry**:

| Market | Development (read now) | Not read in this phase |
|---|---|---|
| gold (xau) | 19 Feb → 24 Jun 2026 IST | validation 24 Jun → 17 Aug, holdout 17 Aug → (sealed) |
| silver (xag) | 19 Feb → 1 Aug 2026 IST | from 1 Aug (sealed) |
| crude (cl) | 1 Apr → 1 Aug 2026 | from 1 Aug (sealed) |
| natural gas | 1 Apr → 1 Aug 2026 | from 1 Aug (sealed) |
| bitcoin, ether | 9 Jan → 1 Aug 2026 | from 1 Aug (sealed) |

Candles before the development start only warm the EMAs. **All screening and optimising use development only.**
Validation / sealed data is opened only with the owner's yes, for named finalists, once.

## 3 · Costs (from the profiles)

Per fill: fee = fee_rate × price, plus the profile's primary slippage. Round trip = 2 fills.

| Market | Fee per fill | Slippage per fill |
|---|---|---|
| gold | 0.01 % (confirmed) | 0.10 |
| silver, crude | 0.0118 % | 0.01 |
| natural gas | 0.0118 % (confirmed) | 0.001 |
| bitcoin, ether | 0.059 % (unconfirmed) | 2.8 / 0.11 |

## 4 · Measures

Per market × timeframe: setups, trades, skipped, win % (net > 0), **profit factor on net points (primary)**, average
net R, average net points, total net points, worst drawdown (points), worst losing streak, exits by reason
(target / EMA), gross vs net (how much the fee eats), splits by side, month (IST) and session (doc 75 UTC hours).

## 5 · Random-direction control (every test)

Same entry candles as the real trades, side chosen by coin flip, the rule mirrored for that side (risk to the
hammer's other extreme, 2R target, EMA exit on the wrong side), 200 seeds. The real result must beat the **95th
percentile** of the control's profit factor; otherwise the direction carries no information.

## 6 · Pass line (rule 0.1 and every later variant, per market × timeframe, development)

**All of:** ≥ 100 trades · profit factor (net points) ≥ 1.20 · average net R > 0 · beats the random control (§5) ·
net positive in at least 2 of 3 equal development thirds. A pass = "candidate for validation", not "proven".

## 7 · Optimisation plan (development only, every attempt logged in `results/attempts.csv`)

One factor at a time from 0.1, then combinations of the factors that helped:

| Factor | Values (0.1 in bold) |
|---|---|
| Hammer window | 3 / 5 / **7** / 10 |
| Main wick ≥ × body | 1.5 / **2** / 3 |
| Reward : risk | 1 / 1.5 / **2** / 3 / none (EMA exit only) |
| Exit EMA | **either** / EMA9 only / none (needs a price stop) |
| Price stop | **none** / hammer extreme (−1R hard) / EMA9 − buffer |
| Touch | **body** / wick |
| Entry | **next open** / break of the hammer extreme |
| Trend filter | **none** / 1H close vs 1H EMA20 / 15M EMA 50 slope |
| Session | **all** / drop sessions flagged weak (doc 76) |
| Volatility | **none** / hammer range vs ATR(14) band |

Then exploratory diagnostics on 0.1's trades (session, hour, cross-to-hammer distance, hammer size vs ATR, EMA
spread, higher-timeframe trend, volatility regime) — labelled **exploratory**, every idea from it re-tested as its own
variant. The number of configurations tried is reported next to every result (multiple-testing honesty).
