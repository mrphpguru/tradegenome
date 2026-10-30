# 47 · Experiment "EMA5 snap-back" — gold XAU-USDT, 3M (`ema5-snapback-0.1`)

Status: **SPEC (owner answers 2026-10-30, all decided); backtested on development data: no edge after costs. Research only: a backtest on its own
branch. Not part of Sentinel's live logic, never an order, and it does not touch the Senior EMA Coach
(`bots/xau_screenshot/`, rulebook v1.0 frozen).**

## 1 · Data and indicator

- Market: gold, CoinDCX **B-XAU_USDT**, tick 0.01.
- Candles: **3M**, completed candles only, built by Sentinel's own series builder (lq-0.5 session calendar).
  Same-candle exits are resolved with the 1M candles (§4).
- Indicator: **EMA(5) of the 3M closes** (standard EMA, α = 2 / 6), the value at each candle's close.

## 2 · Short — after a move up away from the EMA

| Step | Candle | Condition (all on completed candles) |
|---|---|---|
| 1 · Contact | C1 | **Any colour.** Touches or crosses the EMA: `low ≤ EMA ≤ high` |
| 2 · Contact again | C2 = next | Touches or crosses the EMA |
| 3 · Away | C3 … Cn (**2 or more**, consecutive) | Entirely **above** the EMA: `low > EMA` (no touch) |
| 4 · Back into the EMA | C5 = the first candle after the away run | **Variant B1 (first): at least 50 % of the BODY below the EMA**: `min(open, close) + 0.5 × |close − open| ≤ EMA` (the body's midpoint at or below the EMA). Variant B2 (second test): the whole candle: `(high + low) / 2 ≤ EMA` |
| 5 · Confirmation | C6 = next | **Close below C5's low**: `close(C6) < low(C5)` |
| 6 · Entry | C7 | **Variant E1:** sell at the **open of C7**. **Variant E2:** sell limit **at the EMA** (EMA at C6's close), valid during C7 only; not filled → no trade |
| 7 · Exit | — | Target `entry − TP`, stop `entry + SL` (§6 #8) |

If step 4 or 5 fails, the sequence ends (C5 or C6 can itself start nothing new except as a new C1 if it touches the
EMA).

## 3 · Long — mirror

C1, C2 touch or cross the EMA (any colour) → 2 or more candles entirely **below** it (`high < EMA`) → C5 with at
least 50 % of its body (B1) / of the whole candle (B2) **above** the EMA → C6 **closes above C5's high** → **buy**
at the open of C7 (E1) or a buy limit at the EMA (E2) → target `entry + TP`, stop `entry − SL`.

## 4 · Trade handling

- **One trade at a time**, size **0.40 lots**. A signal while a trade is open is recorded as skipped.
- Target and stop **hit in the same 3M candle**: the 1M candles decide which came first. Still unclear (both in one
  1M candle) → counted as a **loss**.
- Costs: gold's confirmed fee **0.01 % per fill** (entry and exit). The spread is unknown (reported, not guessed);
  slippage rows 0 / 0.10 / 0.25 as in Sentinel's research.
- No time exit in 0.1 (a trade stays open until target or stop). Reported: how long trades stay open.

## 5 · Test plan

- Data: gold's **development period only (19 Feb – 24 Jun 2026)**. Validation (24 Jun – 17 Aug) and holdout (from
  17 Aug) stay sealed until the rule is fixed.
- Runs: B1 × E1 first, then B2 and E2 beside it, each with the target / stop sizes of §6 #8.
- Report per run: signals, trades, skipped, win rate, average result **after fees** (points and USD at 0.40 lots),
  worst losing streak, time in trade, by session (Asia / London / NY). Every trade drawn on a review chart.
- Code: a research script on its own branch (`exp/ema5-snapback`), reading the gated cache read-only.

## 6 · Owner decisions (2026-10-30)

| # | Question | Decision |
|---|---|---|
| 1 | C1 / C2 colour | **Any colour** |
| 2 | Number of "away" candles | **2 or more** |
| 3 | "50 % below the EMA" | **Body first (B1)**, then the whole candle (B2) as a second test |
| 4 | "Closed below the previous candle" | **Below its low** (long: above its high) |
| 5 | Entry | **Open of C7 (E1)**, and test a **limit at the EMA (E2)** ("better, close to the EMA") |
| 6 | Same-candle target and stop | 1M decides; still unclear → loss |
| 7 | Position | **One trade at a time, 0.40 lots** |
| 8 | Target / stop | **Stop 10 points, target 10 points** (owner, 2026-10-30: "buy 3966.00, SL 3956.00, target 3977.00", i.e. target 11 / stop 10 is tested too). Result: `research_ema5_2026-10-30/README.md` on exp/ema5-snapback |

**#8, the open point.** At gold ≈ 4,000 and 0.40 lots (0.40 XAU per CoinDCX's 1-unit contract, to verify), the fee
at 0.01 % per fill is about **USD 0.16 per fill, USD 0.32 per round trip**:

| If "0.10" means… | Price distance | Gross win at 0.40 lots | Net win after fees | Net loss |
|---|---|---|---|---|
| 0.10 price (10 ticks) | 0.10 | USD 0.04 | **− USD 0.28** (a win still loses) | − USD 0.36 |
| 0.10 % of price | ≈ 4.0 | USD 1.60 | ≈ USD 1.28 | ≈ − USD 1.92 |
| 10 % ROE (CoinDCX's TP / SL in ROE %) | depends on leverage: at 100× ≈ 4.0, at 50× ≈ 8.0 | — | — | — |

Until confirmed, the backtest takes TP / SL as a setting and reports 0.10, 1.0, 2.0 and 4.0 points side by side.
