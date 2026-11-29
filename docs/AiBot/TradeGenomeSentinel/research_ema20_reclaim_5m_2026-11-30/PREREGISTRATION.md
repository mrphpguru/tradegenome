# EMA20 Reclaim, Pullback & Break (5M scalp) — pre-registration (2026-11-30)

Written and committed **before any backtest result was read** (doc 81 §2.2). Research only: nothing here touches
Sentinel (doc 81 §2.3). Branch `exp/ema20-reclaim-5m`, worktree `~/sentinel/tg-ema20-reclaim-5m` (T40).

Owner, 29–30 Nov 2026: "5 mins scalp with 20 EMA. Step 1 any candle come from down and close above EMA (colour
matters: green; opposite red). Step 2 next 2 candles any one must be red or both red and must not close below EMA.
Step 3 mark the red candle high. Step 4 on candle break mark — entry. Stop below crossed candle. RRR 1:2." Owner
accepted the proposed defaults for every open point ("Ok").

## 1 · Rule 0.1 (frozen)

5M candles built from the 1M feed on UTC epoch boundaries; decisions on **closed** candles. EMA(20) of closes,
`k = 2/21`, seeded with the first close of the data.

**Buy**
1. **Reclaim C0:** previous close ≤ EMA20 (previous candle), C0 close > EMA20 (C0), and C0 is **green** (close > open).
2. **Pullback:** C1 and C2 (the next two candles) — neither closes below EMA20 (close < EMA20 of that candle cancels
   the setup, unless the entry has already filled). At least one of them is **red** (close < open).
3. **Mark:** when a red candle closes (C1 or C2), the level = its high. If both are red, C2's high replaces C1's.
4. **Entry:** buy-stop at level + 1 tick, live from the candle after the red one, **until the end of C3**. Filled at
   the first 1M minute whose high reaches it, at max(minute open, level + tick). Not filled by the end of C3 →
   cancelled.
5. **Stop:** C0 low − 1 tick. R = entry − stop (no trade if R ≤ 0). **Target:** entry + 2R.
6. **Exit:** stop or target only, walked on 1M. Stop and target in the same minute → stop. In the entry minute, the
   stop counts if that minute's low reaches it; the target counts only if that minute closes at or beyond it.
7. **One trade at a time** per market; a setup while a trade is open is skipped (counted).

**Sell:** the mirror (previous close ≥ EMA20, C0 red and closing below; a green C1/C2 marks its low; neither closes
above EMA20; sell-stop at low − 1 tick; stop C0 high + 1 tick; target 2R).

## 2 · Data, periods, costs

As the EMA 5/9 hammer study (`exp/ema-5-9-hammer`, its PREREGISTRATION §2–3), unchanged: CoinDCX 1M caches
read-only, metals and energy on market hours only (CME calendar), crypto 24/7; the profiles' development periods
(gold 19 Feb → 24 Jun; silver 19 Feb → 1 Aug; crude, natgas 1 Apr → 1 Aug; BTC, ETH 9 Jan → 1 Aug 2026); fee per
fill = profile fee rate × price + the profile's primary slippage. **Only development is read.** Validation / sealed
data is opened only with the owner's yes, for named finalists, once.

## 3 · Measures

As the hammer study: trades, win %, profit factor on net points (primary), gross profit factor, average net R,
total net points, worst drawdown, worst losing streak, fees as a share of gross, exits, splits by side / month (IST)
/ session (doc 75), net in three equal development thirds.

## 4 · Random control

Same entry minute and price, side by coin flip, **same risk size** (stop and 2R target mirrored around the entry),
200 seeds. The real result must beat the control's 95th-percentile profit factor. (The hammer study showed that a
control which mirrors the *rule* instead of the *risk* can flatter the control; the same-risk control is used here.)

## 5 · Pass line (per market, development)

**All of:**
1. ≥ 100 trades;
2. profit factor (net) ≥ 1.20 and average net R > 0;
3. beats the random control's 95th percentile (§4);
4. net positive in at least 2 of 3 development thirds;
5. **robust to luck:** net still > 0 after removing the 3 best trades;
6. **robust to the timeframe:** gross profit factor > 1.0 at both 4M and 6M with the same rule.

A pass = "candidate for validation", not "proven".

## 6 · Variants (development only, every attempt logged in `results/attempts.csv`)

One factor at a time from 0.1:

| Factor | Values (0.1 in bold) |
|---|---|
| Reward : risk | 1 / 1.5 / **2** / 3 |
| Stop | **C0 low** / lowest low of C0–C2 |
| Entry arms | **when the red candle closes** / only after C2 closes |
| Order valid until | **end of C3** / C4 / C5 |
| Both red: level | **C2 high** / C1 high |
| Reclaim | **previous close ≤ EMA** / C0 opens ≤ EMA as well |
| Min risk | **none** / ≥ 2 / 4 / 8 × round-trip cost |
| Trend | **none** / 1H close vs 1H EMA20 / EMA50 (5M) rising with the trade |
| Side | **both** / buys only / sells only |

Then neighbours (timeframe 3 / 4 / 6 / 10 / 15M; EMA 18 / 21 / 25 at 5M), an exploratory feature study (labelled
exploratory, ideas re-tested as variants), and the luck check (best trades removed). The number of configurations
tried is reported next to every result.
