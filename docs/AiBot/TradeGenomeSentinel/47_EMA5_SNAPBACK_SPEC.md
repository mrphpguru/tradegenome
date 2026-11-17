# 47 · Experiment "EMA5 snap-back" — gold XAU-USDT, 3M (`ema5-snapback-0.1`)

Status: **0.5 BUILT (§10.15, 2026-11-01): agreed on nine charts (39 of 41 decisions); development tests: no edge with any setting or exit (§10.15–10.16); sells near break-even only with gap ≥ 1. Trend filter (§10.17) does not lift it either. Recommendation: stop, record as tested, no edge (owner decision). Before that: 0.4b CANDIDATE from the owner's marked charts of 28–29 Oct (§9.6, 2026-10-31), awaiting owner answers. 0.1 SPEC (owner answers 2026-10-30, all decided); backtested on development data: no edge after costs.
0.2 RULE (§7, owner confirmed 2026-10-30): built and run on development data (§7.8): no edge, even before costs.**
Research only: a backtest on its own branch. Not part of Sentinel's live logic, never an order, and it does not touch
the Senior EMA Coach (`bots/xau_screenshot/`, rulebook v1.0 frozen).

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

## 7 · Version 0.2 — draft rule (`ema5-snapback-0.2`, 2026-10-30)

**Why a new version.** The owner's review of 0.1 (strategy library, trade 1 of B1 · E1) and two chart examples
(CoinDCX XAU-USDT 3M, 30 Oct 2026, 06:00 and 14:00 IST) showed that 0.1 does not describe the pattern the owner trades:

- 0.1 **accepts tiny drifts**: an "away" candle only has to have its low above the EMA, by any amount (trade 1:
  0.04 points; 16 of 41 trades under 0.10).
- 0.1 **misses strong moves**: a big candle that starts at the EMA and closes far from it "touches", so it is not
  away; and C5 must be the very next candle after the away run, so a turning candle at the top ends the sequence.
  Neither owner example produces a signal in 0.1.
- The owner also reads **the curve of the EMA line**: it climbs steeply with the move, flattens at the top and turns
  down at the snap-back. 0.1 has no condition on the EMA itself.

0.1 stays as it is (frozen, with its runs). 0.2 is a new version with these changes.

### 7.1 · Words used

- **EMA**: EMA(5) of the 3M closes (α = 2 / 6), the value at each candle's close. Completed candles only; 3M candles
  from Sentinel's series builder (lq-0.5), as in 0.1.
- **Touches the EMA**: `low ≤ EMA ≤ high`.
- **Close vs EMA**: `close − EMA` (positive = closed above the EMA).
- Settings (owner to confirm): **X = 1.0 point** (away distance), **R = 3.0 points** (EMA rise), **T = 2** (most turn
  candles), **N = 2** (fewest away candles).

### 7.2 · Short — after a move up away from the EMA

| Step | Candle | Condition (all on completed candles) |
|---|---|---|
| 1 · Contact | **C1**, then **C2** = next | Both **touch** the EMA. Any colour. |
| 2 · Away | **A1 … An** = the candles right after C2, **N = 2 or more**, consecutive | Each **closes at least X above the EMA**: `close − EMA ≥ X`. The wick **may** touch the EMA (a big candle that starts at the EMA counts). The run ends at the first candle that does not close X above. |
| 3 · EMA curve | C2 … the candle before C5 | The **EMA rises at least R points**: highest EMA in that stretch − EMA at C2 ≥ R. |
| 4 · Turn (optional) | **0 to T = 2** candles right after the away run | Each closes **above the EMA but less than X above**: `0 < close − EMA < X` (the EMA flattens). A third such candle ends the sequence. |
| 5 · Back across | **C5** = the first candle after the away run and turn candles | **Closes at or below the EMA**: `close ≤ EMA` (the EMA turns down on this candle, automatically). |
| 6 · Confirmation | **C6** = next | **Closes below C5's low**: `close(C6) < low(C5)`. |
| 7 · Entry | **C7** | **Sell at the open of C7.** |
| 8 · Exit | — | Target `entry − 10`, stop `entry + 10` (also tested: target 11 / stop 10). |

If any step fails, that sequence ends. Any later candle can be a new C1. C2 is by definition not an away candle (the
away run starts right after it).

### 7.3 · Long — mirror

C1, C2 touch the EMA → **2 or more candles closing at least X below it** (`EMA − close ≥ X`; the wick may touch) →
the **EMA falls at least R points** from C2 to its lowest point before C5 → **0 to 2 turn candles** closing below the
EMA by less than X → **C5 closes at or above the EMA** → **C6 closes above C5's high** → **buy at the open of C7** →
target `entry + 10`, stop `entry − 10`.

### 7.4 · Unchanged from 0.1

One trade at a time (a signal during an open trade is skipped), 0.40 lots. Target and stop in the same 1M candle →
loss. Fees 0.01 % per fill; spread unknown and not included; slippage rows 0 / 0.10 / 0.25. No time exit. Entry E1 only
(the EMA limit E2 is dropped in 0.2 unless the owner wants it back: after C6 the price is already well past the EMA).

### 7.5 · Checks: the owner's examples must fire, trade 1 must not

Numbers from the gold 1M recording of 30 Oct 2026 grouped into 3M candles (IST). These dates are in the sealed period:
they are used **only** to check that the rule says what the owner means, never as a result.

**Example 1 (ref1, 06:00 IST) → SHORT signal**

| Candle | Time | Close | EMA | Close vs EMA | Test |
|---|---|---|---|---|---|
| C1 | 06:06 | 4018.77 | 4018.63 | +0.14 | touches ✓ |
| C2 | 06:09 | 4020.12 | 4019.13 | +0.99 | touches ✓ (not away: under X) |
| A1 | 06:12 | 4025.18 | 4021.15 | +4.03 | ≥ 1 ✓ (low touches: allowed) |
| A2 | 06:15 | 4027.23 | 4023.17 | +4.06 | ≥ 1 ✓ |
| Turn | 06:18 | 4023.85 | 4023.40 | +0.45 | between 0 and 1 ✓ |
| EMA curve | | | | | highest 4023.40 − 4019.13 = **+4.27** ≥ 3 ✓ |
| C5 | 06:21 | 4019.46 | 4022.09 | −2.63 | closes below the EMA ✓ |
| C6 | 06:24 | 4016.61 | | | below C5's low 4019.46 ✓ |
| C7 | 06:27 | open **4016.60** | | | sell; target 4006.60 reached 06:37 |

**Example 2 (ref2, 14:00 IST) → SHORT signal**

| Candle | Time | Close | EMA | Close vs EMA | Test |
|---|---|---|---|---|---|
| C1 | 14:09 | 3997.13 | 3997.07 | +0.06 | touches ✓ |
| C2 | 14:12 | 3998.16 | 3997.43 | +0.73 | touches ✓ |
| A1 … A5 | 14:15 … 14:27 | | | +4.14, +3.78, +3.65, +1.31, +1.72 | ≥ 1 ✓ (5 candles) |
| Turn | 14:30 | 4005.57 | 4005.02 | +0.55 | between 0 and 1 ✓ |
| EMA curve | | | | | highest 4005.02 − 3997.43 = **+7.58** (unrounded) ≥ 3 ✓ |
| C5 | 14:33 | 4004.05 | 4004.69 | −0.64 | closes below the EMA ✓ (only 42 % of its body is below: 0.1's B1 would reject it) |
| C6 | 14:36 | 4000.74 | | | below C5's low 4004.04 ✓ |
| C7 | 14:39 | open **4000.69** | | | sell; target 3990.69 reached 15:59 |

**Backtest 0.1 trade 1 (20 Feb 2026, 08:42 IST) → NO signal in 0.2**

Away: 08:48 closes +1.99 ✓, 08:51 closes +0.05 ✗ → only 1 away candle (needs 2). EMA curve: 4998.90 − 4997.88 =
+1.02 (needs 3). Rejected twice.

### 7.6 · Test plan for 0.2

- Development period only (19 Feb – 24 Jun 2026), gold 3M, same data, costs and code path as 0.1 (branch
  `exp/ema5-snapback`). Validation and holdout stay sealed.
- Before the run: unit checks that examples 1 and 2 fire exactly as in §7.5 and trade 1 does not.
- Runs: R = 2 / **3** / 4 × target / stop 10 / 10 and 11 / 10. Second C5 test beside it for comparison: **≥ 50 % of the
  body** back across (0.1's B1) instead of the close.
- Results into the strategy library (doc 48) as version 0.2 (parent 0.1), with the review chart and the step-by-step
  rule check per trade; then compared with 0.1.

### 7.7 · For the owner to confirm

| # | Question | Draft |
|---|---|---|
| 1 | "Curve or band" of the EMA = the EMA line climbing and bending over (R points of rise)? Or something else (e.g. how far price stretches from the EMA)? | EMA rise ≥ R |
| 2 | Away distance X | 1.0 point |
| 3 | EMA rise R | 3.0 points (2 and 4 tested beside it) |
| 4 | Most turn candles T | 2 |
| 5 | C5 = closes back across the EMA (replaces "≥ 50 % of the body") | yes; body test run beside it |
| 6 | Entry E2 (limit at the EMA) | dropped |

All six confirmed by the owner, 2026-10-30.

### 7.8 · Result (development data, 19 Feb – 24 Jun 2026)

Checks first: examples 1 and 2 fire exactly as in §7.5 (EMA move +4.27 and +7.58); 0.1 trade 1 gives no 0.2 signal (all
settings). Code: `research_ema5_2026-10-30/scripts/ema5_snapback_02.py` on `exp/ema5-snapback`; every run and trade in
the strategy library (doc 48), version 0.2.

| C5 test | EMA move | Target / stop | Trades | Win % | Break-even % | Avg net / trade | Total (0.40 lots) | Worst drawdown |
|---|---|---|---:|---:|---:|---:|---:|---:|
| close | 2 | 10 / 10 | 692 | 49.4 ± 3.7 | 54.7 | −1.06 pts | −$292.23 | −$346.52 |
| **close** | **3** | **10 / 10** | **578** | **48.1 ± 4.1** | **54.7** | **−1.32 pts** | **−$305.28** | **−$340.80** |
| close | 3 | 11 / 10 | 573 | 46.6 ± 4.1 | 52.1 | −1.15 pts | −$264.55 | −$300.07 |
| close | 4 | 10 / 10 | 476 | 49.0 ± 4.5 | 54.7 | −1.15 pts | −$218.99 | −$258.52 |
| close | 4 | 11 / 10 | 473 | 47.6 ± 4.5 | 52.1 | −0.95 pts | −$179.81 | −$220.29 |
| body | 2 / 3 / 4 | 10 / 10 | 157 / 129 / 102 | 39.5 / 34.9 / 37.3 | 54.7 | −3.0 to −4.0 pts | −$191 / −$205 / −$143 | |

- **About 5 trades a trading day** (0.1: 2–3 a week). Win rate near a coin flip at every setting; target = stop and
  about 0.95 points of fees a trade make that a steady loss.
- **No edge even before fees:** the 578 trades of the main run lose 220 points gross (−0.38 a trade).
- The 50 %-of-body C5 test is clearly worse (35–40 % wins).
- Main run by side: shorts 259 trades, 52.9 % wins, −$37.81; longs 319, 44.2 %, −$267.47. By session: Asia −$118.65,
  London −$80.24, New York −$125.73. Every month lost. Slices are descriptive and small; nothing here is a finding yet.
- Owner examples 1 and 2 both reached the target; on development data the same rule wins 48 % of the time. Two
  hand-picked examples cannot show a rate.


## 8 · Version 0.3 (`ema5-snapback-0.3`, owner 2026-10-30)

**Why.** The owner reviewed 0.2's trades: they did not match the traded pattern. 0.2 accepted long trend runs (median 4
away candles; 125 of the 578 main-run trades had 7 or more, up to 15+); the owner's examples had 2 and 5.

**Rule.** 0.2 (§7) with one change: **the away run is 2 to 5 candles.** A run of 6 or more ends the sequence (it is
rejected, not cut short). Everything else unchanged. Code: `ema5_snapback_02.py --version 0.3`.

**Checks:** examples 1 and 2 still fire (2 and 5 away candles); 0.1 trade 1 gives no signal.

**Result (development data, 19 Feb – 24 Jun 2026, 89 trading days):**

| C5 test | EMA move | Target / stop | Trades | Win % | Break-even % | Total (0.40 lots) |
|---|---|---|---:|---:|---:|---:|
| close | 2 | 10 / 10 | 526 | 49.0 | 54.7 | −$237.73 |
| **close** | **3** | **10 / 10** | **407** | **47.7** | **54.7** | **−$228.88** |
| close | 3 | 11 / 10 | 405 | 45.2 | 52.1 | −$234.92 |
| close | 4 | 10 / 10 | 302 | 48.7 | 54.7 | −$145.50 |
| body | 2 / 3 / 4 | 10 / 10 | 127 / 98 / 71 | 39.4 / 32.7 / 35.2 | 54.7 | −$156 / −$173 / −$111 |

- Main run: about 4.6 trades a trading day (0.2: 6.5). Win rate unchanged near a coin flip; still a loss.
- The away limit alone does not make the trades the owner's pattern. Next: the owner marks 0.3's trades ✓ / ✗ on the
  review chart; what separates the ✓ from the ✗ becomes the next rule change (0.4).

## 9 · Audit of the owner's marked charts (2026-10-31) → candidate 0.4

**Source.** Owner screenshots `1.png` + `1_1.png` (corrected version, with time axis) and `2.png`, CoinDCX XAU-USDT 3M with
EMA(5), all **29 Oct 2026, 03:50 – 18:00 IST**. Copies: `research_ema5_2026-10-30/owner_charts_2026-10-31/` (branch
`exp/ema5-snapback`). Located in our live 1M recordings: 2.png's hovered candle (O 4039.69 H 4040.21 L 4038.46 C 4039.32)
is exactly our 29 Oct 17:00 IST 3M candle, and both images' blue EMA lines match our EMA(5) by shape almost exactly
(residual < 0.1 %), so every arrow maps to a candle within ± 1. 29 Oct is in the **sealed** period: used only to pin down
what the rule means, never as a result. The owner's two 30 Oct examples (§7.5) were re-checked with every candidate below.

### 9.1 · The owner's 13 decisions (29 Oct, IST; "away" = closes ≥ 1 pt beyond the EMA)

| # | C5 (IST) | Side | Owner says | Away run | Turns | C5 close vs EMA | C5 colour | C6 vs C5 close / low | Fixed 10/10 | Stop beyond setup, target 10 |
|---|---|---|---|---:|---:|---:|---|---|---|---|
| 1 | 05:27 | short | trade, success | 2 | 0 | −0.73 | red | below / below | win | win |
| 2 | 07:00 → 07:03 | short | trade, success | 10 | 1 | −0.06 → −3.31 | red | below | **loss** (07:03 C5) | win |
| 3 | 07:33 → 07:36 | short | trade, success | 5 | 1 | −0.43 → −0.83 | red | below | win | win |
| 4 | 08:30 | short | *first image: success; corrected image: not marked* | 3 | 1 | −2.65 | red | below close, **not below low (by 0.10)** | win | win |
| 5 | 09:21 | short | *first image: fail; corrected image: success* | 2 | 2 | −0.71 | red | below / below | win | **loss** (best 4.1) |
| 6 | 10:48 → 10:57 | short | trade, success | 6 | 3 (−0.04, +0.38, −0.16) | −0.78 | red | below / below | win | win |
| 7 | 12:42 | short | trade, success | 6 | 2 | −1.33 | red | below / below | win | win |
| 8 | 14:45 | short | trade, **fail** | 2 | 1 | −1.16 | red | below / below | loss | loss |
| 9 | 05:54 | long | **no trade**: "2nd candle not close above" | 8 | 0 | +2.39 | green | not above | — | — |
| 10 | 13:42 | short | **no trade**: "not close below" | 4 | 0 | −1.59 | red | not below | — | — |
| 11 | 15:45 | short | **no trade**: "not close below" | 2 | 0 | −0.51 | red | not below | — | — |
| 12 | 16:45 | short | **no trade**: "not close below" | 7 | 0 | −0.82 | red | not below | — | — |
| 13 | 17:48 | short | not marked | 4 | 0 | −0.63 | red | below | loss | loss |

Also not marked, but fire under the candidate below: longs 08:18, 13:30, 17:36 (all three lose).

### 9.2 · What 0.3 did with this day

0.3 traded **one** setup, 14:45, which is the owner's only **fail**. It missed all seven successes:

| Owner trade | Why 0.3 rejected it |
|---|---|
| 05:27 | EMA rise 1.6 < 3 (R) |
| 07:00 | run of 10 away candles > 5 (the 0.3 limit) |
| 07:33 | C1 does not touch the EMA |
| 09:21 | C2 does not touch the EMA; EMA rise 2.1 < 3 |
| 10:57 | run of 6 > 5; and 10:48 (−0.04) was taken as C5, its C6 failed, sequence dead |
| 12:42 | run of 6 > 5; C1 does not touch |
| 08:30 (first image) | C6 does not close below C5's **low** (by 0.10) |

**Findings.**
1. **The C1 / C2 touch is not part of the owner's pattern.** The run often starts straight from below the EMA (07:18, 12:18).
2. **No maximum run length.** 07:00 (10 away candles) and 10:30–10:45 (6) are good trades. The 0.3 limit came from 0.2's
   wrong trades, but run length was not what made them wrong.
3. **The EMA rise needed is small.** The smallest the owner traded was 1.6 points (05:27). R = 3 is too strict; 1.5 fits.
4. **C5 = the first *clear* close back across the EMA.** Closes within about half a point are "still on the line" for the
   owner: 07:00 (−0.06), 07:33 (−0.43), 10:48 (−0.04) and 10:54 (−0.16) behave as turn candles. Closes 0.51 or more
   beyond count: 15:45 (−0.51), example 2 (−0.64), 09:21 (−0.71), 05:27 (−0.73), 10:57 (−0.78). Threshold **M = 0.5**
   sits in that gap. (0.75 fits 29 Oct alone but loses example 2; 1.0 also loses 10:57.)
5. **C5 is always a red candle (short) / green (long):** all eight trades. A green candle below the EMA after a failed
   confirmation is not a new C5.
6. **C6 must close beyond C5's close; C5's low is too strict.** All five "no trade" cases fail the close test. 08:30 passes
   it but fails the low test by 0.10.
7. **A failed C6 ends the setup. There is no second chance.** Second chances would have added 13:45, 16:48, 16:57 and 10:24, none
   taken by the owner.
8. **Turn candles: up to 3** (10:48–10:54 had 3). A turn candle closes less than 1 pt beyond and less than 0.5 back across.
9. **The stop is still open.** The owner's success / fail labels match a stop beyond the setup's extreme on 7 of 8 short
   trades (disagrees on 09:21 in the corrected image), and a fixed 10-point stop also on 7 of 8 (disagrees on 07:03). This
   day alone can't decide it.
10. **Longs.** The owner does look at longs (05:54 note) but marked none. The three longs the candidate takes that day all lost.

### 9.3 · Candidate rule 0.4 (not yet confirmed by the owner)

Short (long mirrored):
1. **Run:** 2 or more consecutive 3M candles closing at least **1 point above** the EMA(5). No maximum, no C1 / C2 touch.
2. **Turns:** then 0 to **3** candles that close less than 1 point above and less than **0.5** below the EMA.
3. **C5:** the next candle closes at least **0.5 point below** the EMA and is **red**. Otherwise (a new away close, a 4th
   turn, a green C5) the setup ends.
4. **EMA rise:** the EMA rose at least **1.5 points** from the candle before the run to its top before C5.
5. **C6** closes **below C5's close**; if not, the setup ends.
6. **Sell at the open of C7.** Stop and target: still open (§9.2 finding 9).

**Checks:** reproduces all eight owner trades on 29 Oct (C5 05:27, 07:03, 07:36, 08:30, 09:21, 10:57, 12:42, 14:45) and
rejects all five "no trade" cases. Examples 1 and 2 (30 Oct) still fire at the same entries, 4016.60 and 4000.69. Extra on
29 Oct: short 17:48, and longs 08:18, 13:30 and 17:36 (owner to say).

### 9.4 · Preview on development data (19 Feb – 24 Jun 2026; not a version, not frozen)

One trade at a time, entry at C7's open, fees as before, 0.40 lots. "Setup stop" = 0.10 beyond the highest high (short)
from the run start to C6, average risk 11–13 points. "1R / 2R" = target 1× / 2× that risk.

| Sides | Stop / target | Trades | Win % | Net pts | Total |
|---|---|---:|---:|---:|---:|
| both | fixed 10 / 10 | 1,215 | 50.2 | −1,092 | −$436.80 |
| both | setup / 2R | 674 | 34.3 | −20 | −$8.04 |
| shorts | fixed 10 / 10 | 730 | 54.0 | −106 | −$42.60 |
| shorts | setup / 1R | 707 | 54.3 | +177 | +$70.70 |
| shorts | setup / 1.5R | 651 | 43.8 | +285 | +$114.00 |
| **shorts** | **setup / 2R** | **591** | **38.1** | **+485** | **+$194.10** |
| longs | fixed 10 / 10 | 743 | 45.5 | −1,367 | −$546.60 |
| longs | setup / 2R | 534 | 30.0 | −829 | −$331.55 |

Shorts, setup stop / 2R, by month: Feb 52 trades −$77 · Mar 168 +$144 · Apr 136 +$24 · May 139 +$26 · Jun 96 +$77.
A slow-trend filter (3M EMA 100 falling for shorts, rising for longs) did not help either side.

**Caution.**
- **The short advantage may just be the market.** Gold fell from 4,985 to 4,124 over the development period (high 5,420).
  Shorts after a failed bounce traded with that fall, and longs traded against it.
- **Selection bias.** About 30 variants were looked at, so the best one looks better than it is. Win-% noise at ~600 trades
  is about ±4 points.
- **Frequency now matches the owner's own:** about 13 signals per trading day on both sides; on 29 Oct the owner took 8
  in 13 hours.

### 9.5 · Questions for the owner

1. **08:30 and 09:21 on 29 Oct.** The first and corrected images disagree. Was 08:30 a trade? Was 09:21 a success?
2. **17:48 short, and longs 08:18, 13:30 and 17:36.** Would you take them? If not, what's different about them?
3. **Stop and target.** Fixed 10 / 10, or above the setup's high with a target of 1R / 2R?
4. **Longs.** Keep both sides, or shorts only for now? Only the development data's falling market favours shorts.
5. **Confirm the five numbers:** away close ≥ 1, C5 ≥ 0.5 back across and the right colour, up to 3 turns, EMA rise ≥ 1.5,
   C6 beyond C5's close.

Audit code: `research_ema5_2026-10-30/scripts/audit_2026-10-31/` (branch `exp/ema5-snapback`).

### 9.6 · Second day: owner charts 3–8 (28 Oct 04:30 → 29 Oct 07:10 IST) → candidate 0.4b

Owner screenshots `3.png` … `8.png` (copies in `owner_charts_2026-10-31/`), with time axes, mapped to candles the same
way. Together with §9.1 they cover about 26 hours in a row. Owner decisions:

| Time (IST) | Side | Owner says | 0.4 (§9.3) | **0.4b** (below) |
|---|---|---|---|---|
| 28 05:45 | short | trade, success | trade, win | trade, win |
| 28 08:45 | short | trade, **lose** | no (run of 1) | no: only 1 clear candle above (08:42 +0.91); C6 08:48 does not close below C5 |
| 28 ~09:15 | — | no trade | no | no |
| 28 ~12:00 | short | no trade | no | no (EMA rise 1.1) |
| 28 ~12:12 | long | no trade | no | no (C6) |
| 28 ~12:42 | short | no trade | no | no (run resumes) |
| 28 14:27 / 14:30 | short | no trade | **trade** | no: C6 only 0.32 below C5's close (≈ 1 pixel on the owner's chart) |
| 28 ~16:40 | long | no trade | no | no (C6) |
| 28 17:33 / 17:39 | long | trade, success | **no** (run of 1: closes −1.43, −0.67, −0.92, −0.81, −0.56) | trade, win |
| 28 18:00 / 18:06 | short | trade, success | trade, win | trade, win |
| 28 ~21:39 | — | no trade | no | no |
| 28 ~22:57 | long | no trade | no | no (C6) |
| 28 23:54 | long | no trade | trade | **trade** (loses), right after the FOMC spike candle (23:30, 15-point wick) |
| 29 00:21 / 00:24 | short | trade, success | **no** (the up-run has one +0.96 close in the middle) | trade; target missed by 0.5 (best 9.5) |
| 29 01:39–01:45 | short | trade, success | trade, win | trade, win |
| 29 ~04:12 | — | no trade | no | no |

**Finding: one threshold, 0.5 point, explains the misses.** The owner's eye treats a close as clearly away from or across the
EMA at about half a point, for the run as well as for C5 and C6. Candidate 0.4b uses 0.5 everywhere:

1. **Run:** 2 or more consecutive candles closing ≥ **0.5** above the EMA (short).
2. **Turns:** then 0–3 candles closing within 0.5 of the EMA (either side).
3. **C5:** the first close ≥ **0.5** below the EMA, red. Otherwise the setup ends.
4. **EMA rise** ≥ 1.5 points from the candle before the run to its top.
5. **C6** closes ≥ **0.5** below C5's close; otherwise the setup ends.
6. Sell at C7's open. Long mirrored.

**Agreement with the owner's explicit decisions, both days: 25 of 27.** All 12 trades marked success (29 Oct 05:27, 07:03, 07:36,
09:21, 10:57, 12:42, 14:45 fail-marked; 28 Oct 05:45, 17:39, 18:06, 29 Oct 00:21, 01:45) are taken, and 13 of 14 "no trade" marks
are rejected. 29 Oct 08:30 (unmarked in the corrected image) is now rejected (C6 0.43). The 2 disagreements are 28 Oct 08:45 (the
owner traded it and it lost; 0.4b skips it) and 28 Oct 23:54 (the owner skipped it; 0.4b takes it and it loses). Examples 1 and 2
(30 Oct) still fire at the same entries. Candidate 0.4 (§9.3) agrees on 22 of 27.

**Trades the owner did not mark,** 28 Oct 04:30 → 29 Oct 18:00: 0.4b takes 17 shorts (11 hit +10 first, 6 hit −10 first) and 11 longs
(3 / 8). The owner marked only one long trade (28 Oct 17:39). These are sealed days, so they inform the definition, not the result.

**Development-data preview, 0.4b** (19 Feb – 24 Jun 2026; one trade at a time; 18.2 signals a trading day, both sides):

| Sides | Stop / target | Trades | Win % | Net pts | Total |
|---|---|---:|---:|---:|---:|
| both | fixed 10 / 10 | 1,200 | 49.0 | −1,369 | −$547.51 |
| both | setup / 1.5R | 805 | 41.5 | +97 | +$38.63 |
| shorts | fixed 10 / 10 | 710 | 52.4 | −328 | −$131.14 |
| shorts | setup / 1R | 672 | 53.4 | +72 | +$28.92 |
| **shorts** | **setup / 2R** | **565** | **36.5** | **+240** | **+$95.84** |
| longs | fixed 10 / 10 | 726 | 44.4 | −1,502 | −$600.75 |
| longs | setup / 2R | 498 | 30.9 | −593 | −$237.01 |

Shorts, setup stop / 2R, by month: Feb 51 −$73 · Mar 167 +$55 · Apr 129 +$10 · May 132 +$6 · Jun 86 +$97.

**What this says.** The rule now reads the chart the way the owner does (25 / 27). Applied to every day of the development data,
that pattern has **no clear edge**: both sides with fixed 10 / 10 lose $548; the best variant (shorts, setup stop, 2R) makes about
0.4 points a trade, within noise, in a market that fell 17 %. Longs lose in every variant. So the remaining work is
not the pattern's definition. It is **which of these setups to take** (direction / market context) and **how to exit**.

### 9.7 · Questions for the owner (replace §9.5)

1. **Confirm 0.4b's five numbers:** clear = 0.5 point (run, C5, C6), up to 3 turns, EMA rise ≥ 1.5, C5 coloured with the return.
2. **28 Oct 23:54 long:** why no trade? Was it because of the FOMC spike? If so, should the rule skip news times?
3. **28 Oct 08:45 short:** you traded it, but only one candle closed clearly above the EMA and C6 did not close below C5.
   Was that an exception, or do you sometimes enter at C5's close without waiting for C6?
4. **29 Oct 09:21:** success (corrected image) or fail (first image)?
5. **Exit:** fixed 10 / 10, or a stop above the setup's high with a target of 2× the risk?
6. **Longs:** the rule's longs lose on every test. Do you take longs less often, or only in some conditions?

## 10 · Owner's own rule, from the marked review charts trde1–3 (2026-10-31) → draft 0.5

The owner marked three screenshots of the chart 1 review page (29 Oct, IST): trde1 (rule sell 04:57, "why sell, no
candle above the EMA with a gap"), trde2 (rule buy 07:24, "why buy"), trde3 (owner's sell 05:36, each step labelled).
They state the rule in their own words. Draft 0.5 below replaces the 0.4b idea of "closes ≥ 0.5 beyond the EMA".

### 10.1 · Draft 0.5 (sell; buy is the mirror)

Words: "touch" = the candle's high–low range, wicks included, contains the EMA value of that candle. "Body below the
EMA" = the share of the body (open to close) that sits below that candle's EMA.

1. **Watch.** While candles touch the EMA, nothing happens: keep watching.
2. **Gap: arm.** A candle whose whole range is above the EMA (low > EMA, no touch at all) arms a sell. Gap, watch,
   gap, watch: it stays armed for any number of candles. There is no time limit (owner, 2026-10-31).
3. **Return candle.** The first candle (any colour, owner 2026-10-31) with **at least 50 % of its body below the EMA**. It can be the very
   next candle after the gap or the 2nd, 3rd or any later one. Candles with less than 50 % below are not the return
   candle (trde3 05:27): keep waiting.
   **Cancel (Screenshot_3, owner 2026-10-31):** while waiting, if a candle that touches the EMA **closes above the
   highest high of the gap candles**, the sell setup is cancelled; back to step 1. (Buy: closes below the lowest low.)
4. **Confirm.** The next candle **closes below the close of that return candle** (the 50 % one, not an earlier
   candle). If it does not, the setup ends; a later 50 % candle does not count (owner). A new gap starts a new setup.
5. **Entry.** Sell 0.40 lots at the open of the candle after the confirming candle.
6. **Exit (keep simple for now):** stop 10 pts, target 10 pts. To test later: stop 1 pt above the last high, trailing
   target.
7. **Gap size:** a setting. Test several minimum gaps (0, 0.25, 0.5, 1 pt …) and keep the one that pays.

Dropped from 0.4b: the run of ≥ 2 closes beyond the EMA, the 0–3 pause candles, the EMA rise of ≥ 1.5 pts.

### 10.2 · Check on the three marked charts and the chart 1 window (29 Oct 03:50–08:20)

| Setup | Gap | Return (body below / above) | Confirm | Draft 0.5 | Owner |
|---|---|---|---|---|---|
| 04:51 sell (trde1) | none: 04:36–04:48 all touch | – | – | no trade | no trade ("no gap") |
| 05:30 sell (O1, trde3) | 05:24 (low 4062.26 > EMA 4062.06) | 05:27 27 % → wait; 05:30 78 % | 05:33 close 4053.38 < 4056.71 | sell 05:36 open 4053.38 | traded, success |
| 05:54 buy (O2) | 05:51 | 05:54 | 05:57 close 4048.81 not above 4053.70 | no trade | no trade ("2nd candle not close above") |
| 07:03 sell (O3) | 06:57 | 07:00 1 % → wait; 07:03 68 % | 07:06 close 4060.18 < 4063.51 | sell 07:09 open 4060.19 | traded, success |
| 07:18 buy (trde2) | 07:12 (high 4063.09 < EMA 4063.15) | 07:18 38 % → wait; 07:21 100 % | 07:24 close 4068.93 not above 4069.77 | no trade | no trade ("why buy") |
| 07:36 sell (O4) | 07:27 | 07:33 18 % → wait; 07:36 100 % | 07:39 close 4062.46 < 4066.86 | sell 07:42 open 4062.47 | traded, success |
| 04:36 buy / 08:18 buy | 04:18 / 08:06 | 04:36 / 08:18 | 04:39 / 08:21 close higher | buy 04:42 / 08:24 | not marked: to check with the owner |

Draft 0.5 agrees with all 6 owner decisions in this window. With no wait limit (owner's correction) it also buys at
04:42 and 08:24, which the owner did not mark. The entry is one candle *later*
than 0.4b, not earlier: the C6-open hypothesis of the chart 1 review is withdrawn.

### 10.3 · Questions for the owner

1. **Unmarked buys 04:42 and 08:24 (29 Oct):** trades you skipped, or trades you would take?
2. ~~Confirm: close or low?~~ Answered: the close of the 50 % return candle.
3. **Return candle colour:** must it be red for a sell (green for a buy)?
4. **Tiny gaps:** 07:12 cleared the EMA by 0.06 pts. Is that a gap, or do you need a minimum distance?
5. **Failed confirm:** does the setup end, or can a later 50 % candle (before a new gap) still count?
6. **Exit:** stop and target for this rule.

### 10.4 · Owner answers and the two unmarked buys (Screenshot_1, Screenshot_2, 2026-10-31)

Answers: colour not required; gap size = a setting to test; failed confirm ends the setup; exit 10 / 10 for now
(later: stop 1 pt above the last high, trailing target).

- **29 Oct 04:42 buy:** owner: "why trade? where is setup". Gap 04:18 (0.4 pt below), then **five** candles touching
  the EMA (04:21–04:33) before the 50 % candle 04:36.
- **29 Oct 08:24 buy:** not taken; the owner instead marked the sell: gap 08:21 and 08:24, 08:27 touches ("waiting"),
  08:30 56 % below ("50 % down"), 08:33 closes below 4050.39, sell 08:36 at 4049.97. Draft 0.5 gives the same sell.
  Before the buy's 50 % candle (08:18) there were **three** touching candles (08:09–08:15).
- In every trade the owner took, at most **two** touching candles came between the last gap candle and the 50 %
  candle (05:27 · 07:00 · 07:30–07:33 · 08:27). So: open question 10.5.

### 10.5 · Cancel rule (Screenshot_3, 2026-10-31)

Owner on the 04:42 buy: "here last gap candle high is broken by EMA-touched red candle, so setup cancel" (buy side,
so the gap candles' low). 04:27 closed 4058.18, below the gap candles' lowest low 4058.39 (04:15) → cancelled.

How "broken" is measured, checked on the owner's sells:

| Owner trade | Gap extreme | Waiting candles | By wick | By close |
|---|---|---|---|---|
| 05:30 sell | high 4064.77 (05:24) | 05:27 H 4064.34 · C 4060.96 | kept | kept |
| 07:03 sell | high 4072.85 (06:57) | 07:00 H 4073.80 · C 4068.42 | **cancelled** | kept |
| 07:36 sell | high 4072.82 (07:24) | 07:30 C 4070.11 · 07:33 C 4067.67 | kept | kept |
| 08:30 sell | high 4057.00 (08:21) | 08:27 H 4057.40 · C 4055.12 | **cancelled** | kept |

Using only the *last* gap candle would cancel the 07:36 sell (07:30 closed 4070.11 above 07:27's high 4070.03).
So draft 0.5 uses **close beyond the extreme of all the setup's gap candles**. **Confirmed by the owner (2026-10-31): close.**

29 Oct 08:24 buy (gap 07:57–08:06, lowest low 4046.84, never closed below; 50 % candle 08:18, 08:21 closes higher):
**owner: a valid buy, take it.** The "at most 2 touching candles" idea of §10.4 is therefore dropped; the cancel rule
replaces it.

**Result on chart 1 (29 Oct 03:50–08:40): draft 0.5 agrees with every owner decision** — sells 05:36, 07:09, 07:42,
08:36 and buy 08:24 taken; 04:57 sell, 05:57 buy, 07:24 buy and 04:42 buy not taken. Rule agreed on chart 1; next:
check charts 2–8 against it, then build and test (gap size as a setting, exit 10 / 10).

### 10.6 · Chart 2 (owner image 1_1.png, 29 Oct 08:10–13:35 IST)

Owner marks: sells 09:21, 10:48→10:57 and 12:42, all "trade and success".

**Conflict with the cancel rule of §10.5.** For the 10:57 sell: the gap candle at 10:42 had a high of 4053.64, and the
next candle (10:45, touching) closed at 4053.82, 0.18 above it. "Close beyond the highest gap high" cancels this
owner trade. Candidate fix (to confirm with the owner): measure against the **last** gap candle and cancel only when
the close goes beyond it by **at least 0.25 pt**. That keeps every decision so far:

| Case | Last gap candle extreme | Close | Beyond by | Result |
|---|---|---|---|---|
| 04:27 (buy, Screenshot_3, owner: cancel) | low 4058.62 (04:18) | 4058.18 | 0.44 | cancelled ✓ |
| 07:30 (owner's 07:36 sell) | high 4070.03 (07:27) | 4070.11 | 0.08 | kept ✓ |
| 10:45 (owner's 10:57 sell) | high 4053.64 (10:42) | 4053.82 | 0.18 | kept ✓ |

The 0.25 break is a setting to test, like the gap size.

With that fix, draft 0.5 in the chart 2 window:

| Rule 0.5 | Steps | Exit A 10/10 | Owner |
|---|---|---|---|
| Buy 08:24 at 4056.56 | gap 07:57–08:06 · 50 % 08:18 · confirm 08:21 | loss | take (confirmed on chart 1) |
| Sell 08:36 at 4049.97 | gap 08:21–08:24 · 50 % 08:30 · confirm 08:33 | win | traded (Screenshot_2) |
| Buy 09:06 at 4048.58 | gap 08:33–08:42 · 100 % 09:00 · confirm 09:03 | loss | **not marked: ask** |
| Sell 09:27 at 4047.71 | gap 09:12 · 52 % 09:21 · confirm 09:24 | win | traded ✓ |
| Sell 10:27 at 4046.52 | gap 10:12–10:15 · 10:18 21 % wait · 10:21 100 % · confirm 10:24 | win | **not marked: ask** |
| Sell 11:03 at 4048.18 | gap 10:42 · 10:45 0.18 break kept · 10:57 77 % · confirm 11:00 | win | traded ✓ |
| Sell 12:48 at 4039.64 | gap 12:24 · 54 % 12:42 · confirm 12:45 | win | traded ✓ |
| Buy 13:39 at 4041.04 | gap 13:09 · 100 % 13:33 · confirm 13:36 | loss | after the image ends (chart 3) |

Note: the owner's 07:03 sell (chart 1) loses on exit A 10/10 (stop hit 07:24), though the owner called it a success.

Owner 2026-10-31: 0.25 break fix confirmed; buy 09:06 and sell 10:27 are trades to take.

### 10.7 · Chart 3 (owner image 2.png, 29 Oct 11:20–18:00 IST)

Owner marks: 12:42 sell "trade and success"; 13:42, 15:45, 16:45 sells "not close below" (no trade); 14:45 sell "trade
and fail". Rule as agreed (colour not required, cancel = last gap + 0.25) agrees on 12:42 and 14:45 (sell 14:51,
loss = the owner's fail) but **takes all three "not close below" setups** (sells 13:51, 15:54, 16:54).

Same pattern in all three: a red candle crosses the EMA with less than 50 % of its body below (13:42 34 %, 15:45 26 %,
16:45 36 %), then a **green** candle whose body sits fully below the EMA (13:45, 15:48, 16:48) closes above it. The
rule counts that green candle as the 50 % return candle; the owner sees "the next candle did not close below".

Candidate fix (to confirm with the owner):
- **Return candle colour = trade direction** (red for a sell, green for a buy). Fixes 13:42 and 16:45: the next red
  50 % candle (13:48, 16:51) is followed by a candle closing higher, so the setup ends.
- **Confirm margin 0.25 pt**: the confirming close must be at least 0.25 beyond the return close. Fixes 15:45: after
  15:51 (red, 69 %), 15:54 closed only 0.11 below. Smallest margin in an owner trade so far: 0.43 (08:33).

With both, rule 0.5 agrees with **every owner decision on charts 1–3**. Changes it brings elsewhere: buy 09:06 →
09:09 and sell 10:27 → 10:30 (one candle later, still trades); buy 13:39 drops (confirm only 0.10). New trades the
owner did not mark: **buy 10:15** (gap 09:27, green 61 % at 10:09, 10:12 closes 0.78 higher; A loss) and **sell 14:09**
(gap 13:57, red 60 % at 14:03, 14:06 closes 0.38 lower; A win).

Owner 2026-10-31: return candle colour = trade direction (required); confirm margin 0.25 pt; buy 10:15 and sell 14:09
are trades to take.

### 10.8 · Chart 4 (owner image 3.png, 28 Oct 04:30–09:00 IST)

Owner mark: 05:45 sell "trade success". Rule 0.5 (all fixes to §10.7) **misses it**:

| Candle | O / C | EMA | Body below EMA | Rule |
|---|---|---|---|---|
| 05:39, 05:42 | | | | gap (low above EMA) |
| 05:45 red | 4075.64 / 4072.50 | 4073.97 | **47 %** | under 50 % → wait |
| 05:48 red | 4072.50 / 4070.85 | 4072.93 | 100 % | return candle |
| 05:51 green | close 4074.50 | | | not below 4070.85 → setup ends |

The owner most likely took 05:45 as the return candle (47 % ≈ half by eye) and 05:48 as the confirm (1.65 lower):
sell 05:51 at 4070.86, A win. Candidate: the 50 % becomes a setting, 45 % to start. Effect on charts 1–3: adds only a
buy at 29 Oct 13:30–13:36 (A loss, not marked) and moves 00:24 → 00:21 (29 Oct, chart 7); drops a 28 Oct 12:30 buy.

Rule-only trades in this window (owner did not mark): **buy 05:21** (gap 05:03, 05:15 green fully above the EMA, 05:18
closes 1.70 higher; A loss) and **buy 08:45** (gap 08:30, green 84 % at 08:39, 08:42 closes 0.92 higher; A loss). The
owner sold 08:45 instead (chart 5, "trade, lose"); there was no gap above the EMA before it.

Owner 2026-10-31: body threshold 45 % (a setting); buy 05:21 and buy 08:45 are trades to take.

### 10.9 · Chart 5 (owner image 4.png, 28 Oct 07:30–11:20 IST)

Owner marks: 08:45 sell "trade lose"; ~09:18 "no trade".

- **08:45 sell:** rule 0.5 does not take it: no candle above the EMA without touching between 08:21 and 08:42 (08:39
  and 08:42 both touch), so no setup. The owner's trade lost; skipping it costs nothing. At the same time the rule
  buys 08:45 (agreed in chart 4; A loss).
- **~09:18:** no trade ✓ (buy setup from gap 08:57: 09:21 closes 0.13 below 09:18, setup ends).
- No other rule trades in the window.

### 10.10 · Chart 6 (owner image 5.png, 28 Oct 10:45–15:50 IST)

Owner marks: four "no trade" (sell ~12:00, buy ~12:12, sell ~12:42, sell ~14:27/14:30). Rule 0.5 (45 %, confirm 0.25):

| Owner "no trade" | Rule |
|---|---|
| ~12:00 sell | no ✓ (12:03 closes 0.16 *above* the 47 % candle) |
| ~12:12 buy | no ✓ (cancelled at 12:06; next setup 12:30 does not close higher) |
| ~12:42 sell | no ✓ (cancelled 12:54: close 0.43 above the last gap high) |
| ~14:27 sell | **takes it**: gap 14:15, red 65 % at 14:27, 14:30 closes **0.32** lower → sell 14:33 (A win) |

Candidate fix: confirm margin **0.35** instead of 0.25. The owner's trades so far confirmed by 0.38 (29 Oct 14:06)
or more; the skipped ones by 0.32 (here) and 0.11 (29 Oct 15:54). Tight gap between 0.32 and 0.38: keep it a
setting to test.

Rule-only trades (owner did not mark): **buy 14:51** (gap 14:30, green 51 % at 14:45, 14:48 closes 0.91 higher; A loss)
and **buy 15:12** (gap 14:57, green 76 % at 15:06, 15:09 closes 1.22 higher; A loss).

Owner 2026-10-31: confirm margin 0.35 for now, but **a setting to test on different values and compare** (like gap
size, break size and body %); buy 14:51 and buy 15:12 are trades to take.

### 10.11 · Chart 7 (owner image 6.png, 28 Oct 15:40–20:35 IST)

Owner marks: ~16:40 buy "no trade"; 17:33/17:39 buy "trade success"; 18:00/18:06 sell "trade success".
Rule 0.5 (45 %, confirm 0.35, break 0.25) agrees with all three, no change needed:

- ~16:40: no ✓ (16:45 closes below the 64 % green candle).
- Buy 17:39 at 4056.85 ✓ (gap 17:30, green 52 % at 17:33, 17:36 closes 0.56 higher; A win).
- Sell 18:06 at 4062.45 ✓ (gap 17:45, red 77 % at 18:00, 18:03 closes 1.15 lower; A win).

Rule-only trade (owner did not mark): **buy 20:21** (gap 20:03, green 81 % at 20:15, 20:18 closes 0.90 higher; A win).

Owner 2026-10-31: **buy 20:21 (28 Oct) not taken.** Gap size does not explain it: its largest gap was 0.56 (20:06;
20:03 only 0.06), but the owner took trades whose largest gap was 0.24 (28 Oct 17:39), 0.20 (29 Oct 05:36) and 0.19
(29 Oct 14:09). Reason still unknown: a disagreement for now.

### 10.12 · Chart 8 (owner image 7.png, 28 Oct 20:15 → 29 Oct 01:05 IST, includes the FOMC spike)

Owner marks: no trade ~21:39, ~22:57 (buy), 23:54 (buy); 00:21/00:24 sell "trade success".

| Owner mark | Rule 0.5 |
|---|---|
| ~21:39 no trade | no ✓ (buy setup cancelled 21:30; 21:51 closes below the 21:48 return candle) |
| ~22:57 buy no trade | no ✓ (23:21 closes 0.18 below the 46 % candle) |
| 23:54 buy no trade (after the FOMC spike) | no ✓ (00:00 closes 7.8 below the 95 % candle). The 0.4b disagreement is gone, no news filter needed |
| 00:21/00:24 sell, success | **same entry**: gap 00:06–00:12, red 47 % at 00:21, 00:24 closes 6.54 lower → sell 00:27 at 4044.60. **But A 10/10 loses**: 00:33 spikes to 4056.12 (stop 4054.60) after reaching 4035.12, 0.52 short of the target |

The 00:27 sell is an exit question, not an entry one: post-FOMC candles were 10–20 pts tall, so a fixed 10-pt stop sat
inside one candle's range. No rule-only trades in the window apart from 20:21 (above).

### 10.13 · Chart 9 (owner image 8.png, 28 Oct 23:15 → 29 Oct 07:10 IST)

Owner marks: 01:39–01:45 sell "trade success"; ~04:12 "no trade".

- Sell 01:48 at 4074.75 ✓ (gap 01:30, red 68 % at 01:42, 01:45 closes 0.55 lower; A win).
- ~04:12: no ✓ (no setup; the buy setup from 03:42 is cancelled at 04:27, Screenshot_3).
- Rule-only trades (owner did not mark): **buy 02:12** (gap 01:54, green 100 % at 02:06, 02:09 closes 4.69 higher; A
  loss) and **sell 02:33** (gap 02:12, red 60 % at 02:27, 02:30 closes 1.40 lower; A win).

### 10.14 · Rule 0.5 after all nine charts (2026-11-01) — the version to build

Sell (buy is the mirror). "Touch" = the candle's high–low range contains that candle's EMA(5) on 3M.

1. **Watch** while candles touch the EMA.
2. **Gap:** a candle with its low above the EMA arms a sell. Any number of gap candles.
3. **Return candle:** the first **red** candle with **≥ 45 %** of its body below the EMA. Less → wait.
   **Cancel** while waiting: a touching candle closes **≥ 0.25** above the **last** gap candle's high → back to 1.
4. **Confirm:** the next candle closes **≥ 0.35** below the return candle's close; otherwise the setup ends (a later
   candle does not count; a new gap starts a new setup).
5. **Entry:** sell 0.40 lots at the next candle's open.
6. **Exit:** stop 10, target 10 (both in one 1M = loss). Later: stop 1 pt above the last high, trailing target.

**Settings to test and compare** (owner): minimum gap (0 now), body % (45), cancel break (0.25), confirm margin
(0.35), exit.

**Agreement on the nine charts (28 Oct 04:30 → 29 Oct 18:00): 39 of 41 owner decisions.** The two differences:
28 Oct 08:45 sell (owner traded and lost; no gap before it, outside the rule) and 28 Oct 20:21 buy (rule takes it,
owner would not; reason unknown). Not yet confirmed by the owner: rule-only buy 29 Oct 13:36, buy 02:12, sell 02:33.

These two days are sealed-period data (§9 note): they define the rule, they are not a result. For the record only,
exit A on the 26 rule trades: sells 12 win / 3 loss, buys 2 win / 9 loss (gold was falling).

Owner 2026-11-01: rule §10.14 confirmed; one trade at a time (a new signal during an open trade is skipped). Build.

### 10.15 · 0.5 built and tested on development data (19 Feb – 24 Jun 2026), 2026-11-01

Code: `research_ema5_2026-10-30/scripts/ema5_snapback_05.py` (exp/ema5-snapback). Check first: on the nine charts the
code gives exactly the 26 agreed entries. Results: `results_0_5/grid.csv`; library version 0.5 (primary run).

**One reading fixed by the check.** "A gap on the other side ends the setup and arms the other side" (my wording,
confirmed) adds two sells the owner did not take, one of them right at the owner's 28 Oct ~09:18 "no trade" mark
(buy setup from 09:06, up-gap 09:15, sell 09:30). So while a setup waits, a gap on the other side is a waiting candle;
it only arms the other side when no setup is waiting. The other reading is run beside the primary (≈ the same result:
997 trades, −$489.58).

Exit 10 / 10, fee 0.01 % per fill, 0.40 lots. Break-even win rate ≈ 54 % (10.8 / 20 with fees).

| Settings | Trades | Win % | Net | PF | Sells | Buys |
|---|---:|---:|---:|---:|---|---|
| **Primary** gap 0 · body 45 % · cancel 0.25 · confirm 0.35 | 999 | 48.7 | **−$482.26** | 0.79 | 514 · 52.3 % · −$96.83 | 485 · 44.7 % · −$385.43 |
| Best of 108: gap 1 · body 40 % · cancel 0 · confirm 0.25 | 559 | 51.9 | −$126.01 | 0.89 | 292 · 56.2 % · **+$33.90** | 267 · 47.2 % · −$159.91 |

All 108 combinations lose overall. Averaged over the grid, by setting:

| Setting | Values → average net (all trades) | Sells only |
|---|---|---|
| Minimum gap | 0: −$463 · 0.25: −$404 · 0.5: −$295 · **1: −$181** | only gap 1 is above zero (+$4 average) |
| Body % | **40: −$302** · 45: −$361 · 50: −$344 | 40 best |
| Cancel break | **0: −$322** · 0.25: −$337 · 0.5: −$348 | small effect |
| Confirm margin | 0.25: −$337 · 0.35: −$335 · 0.5: −$335 | no effect |

Reading: a bigger gap is the only setting that clearly helps; buys lose in every combination (44–47 % win); sells
reach break-even only with gap ≥ 1. Gold fell over the development period (4,985 → 4,124), so the sell side may be
the market's direction rather than the rule. The 10 / 10 exit is the next thing to test (the owner's stop 1 pt beyond
the last gap candle's extreme, trailing target), most of all on sells.

### 10.16 · Exit test (development data, 2026-11-01)

Code: `scripts/ema5_snapback_05_exits.py`; results `results_0_5/exits.csv`. 0.5 signals (body 45 %, cancel 0.25,
confirm 0.35), minimum gap 0 / 0.25 / 0.5 / 1. Initial stop 1 pt beyond the "last high" (owner), read two ways:
**setup** = highest high from the first gap candle to the confirm candle (average risk 13.6–16.3 pts); **return** =
the return candle's high (7.7–9.1 pts). Exits: fixed 1R / 2R; **candle** trail (stop to 1 pt beyond each closed 3M
candle); **ema** trail (exit at the first 3M close back beyond the EMA); **distance** trail (stop follows the best
price at R). One trade at a time, fee 0.01 % per fill, 0.40 lots.

**All 40 combinations lose overall.** Best and typical lines:

| Gap · stop · exit | Trades | Win % | Net | Avg R | Sells | Buys |
|---|---:|---:|---:|---:|---|---|
| 1 · return · 2R (best overall) | 491 | 34.2 | −$69.98 | −0.12 | 241 · +$32.26 | 250 · −$102.24 |
| 1 · return · 1R | 550 | 51.6 | −$79.79 | −0.11 | 273 · +$29.79 | 277 · −$109.58 |
| 1 · setup · 1R (best sells) | 461 | 50.3 | −$170.90 | −0.07 | **231 · +$94.93** (avg R +0.02) | 230 · −$265.82 |
| 1 · setup · distance | 474 | 33.8 | −$224.47 | −0.10 | 234 · +$69.82 | 240 · −$294.29 |
| 0 · setup · candle trail | 1,456 | 29.7 | −$583.69 | −0.10 | 744 · −$276.86 | 712 · −$306.83 |
| 0 · setup · ema trail | 1,462 | 29.0 | −$683.40 | −0.12 | 744 · −$306.31 | 718 · −$377.09 |

Findings:
1. **Trailing makes it worse.** The candle and EMA trails exit within a few candles (≈ 29–30 % winners) and lose the
   most in every gap size. The distance trail sits between the fixed targets and the tight trails.
2. **Fixed targets do best**; on sells with gap 1, 1R with the setup stop is the only line clearly above zero (+$95
   over four months, 231 trades, avg +0.02 R: practically break-even).
3. **Buys lose with every exit** (avg R −0.10 to −0.31).
4. **Average R ≈ −0.1 everywhere, about what the fee costs** (0.8 pt round trip ≈ 0.1 R on an 8-pt stop). Before
   fees the entry is close to a coin flip: no exit can turn it into an edge. The edge, if any, has to come from which
   setups are taken (direction / context), not from the exit.

### 10.17 · Trend-filter test (development data, 2026-11-01)

Owner: run the trend filter. Defined before the run: trend = the last closed 15M or 1H candle before the entry against
that timeframe's EMA(20); below → sells only, above → buys only. Code `scripts/ema5_snapback_05_trend.py`, results
`results_0_5/trend.csv`. Agreed beforehand (Claude's recommendation): if it does not clearly lift the results, stop
work on EMA5 and record it as tested, no edge.

| Gap · filter · exit | Trades | Win % | Net | PF | Sells | Buys |
|---|---:|---:|---:|---:|---|---|
| 0 · none · 10/10 (baseline) | 999 | 48.7 | −$482.26 | 0.79 | 514 · 52.3 % · −$96.83 | 485 · 44.7 % · −$385.43 |
| 0 · 15M · setup 1R | 440 | 50.9 | −$31.09 | 0.97 | 241 · 53.5 % · +$62.88 | 199 · 47.7 % · −$93.97 |
| 1 · none · setup 1R | 461 | 50.3 | −$170.90 | 0.89 | 231 · 55.0 % · +$94.93 | 230 · 45.7 % · −$265.82 |
| **1 · 15M · setup 1R** (best) | 173 | 52.6 | **+$14.70** | 1.03 | 97 · 59.8 % · +$98.12 | 76 · 43.4 % · −$83.42 |
| 1 · 1H · setup 1R | 238 | 50.4 | −$89.98 | 0.88 | 144 · 54.9 % · +$51.95 | 94 · 43.6 % · −$141.93 |

Findings:
1. The filter roughly **halves the trades and the losses** but creates no edge: the best line is +$14.70 over four
   months on 173 trades (PF 1.03, avg −0.03 R), i.e. break-even.
2. **Buys lose even when the higher timeframe is rising** (35–48 % win). So the sell / buy gap is not explained by
   trend; it looks like this period (gold falling 4,985 → 4,124) or something else.
3. Sells with gap 1 earn about the same with or without the filter (+$98 on 97 trades vs +$95 on 231): the filter
   only removes trades.

**Verdict by the rule agreed beforehand: the filter does not clearly lift the results.** Recommendation: stop EMA5
work and record it in the library as *tested, no edge* (owner decision). The one line left, sells with gap ≥ 1 and a
1R target on the setup stop, is too thin (≈ 100–230 trades, ≈ break-even per trade) to justify opening validation.

### 10.18 · Target 5 / stop 10, final rule, no trend filter (development data, 2026-11-01)

Owner request. Rule §10.14 as finalised (gap 0, body 45 %, cancel 0.25, confirm 0.35), one trade at a time, fee
0.01 % per fill, 0.40 lots. Break-even win rate: 66.7 % before fees, ≈ 72 % after (5 × p = 10 × (1 − p) + 0.8).

| Gap · target / stop | Trades | Win % | Gross | Fees | Net | PF | Sells | Buys |
|---|---:|---:|---:|---:|---:|---:|---|---|
| **0 · 5 / 10** | 1,183 | 64.2 | −$178 | $443 | **−$621.00** | 0.67 | 596 · 68.8 % · −$147.47 | 587 · 59.5 % · −$473.54 |
| 0 · 10 / 10 | 999 | 48.7 | −$108 | $374 | −$482.26 | 0.79 | 514 · 52.3 % · −$96.83 | 485 · 44.7 % · −$385.43 |
| 1 · 5 / 10 | 584 | 65.2 | −$50 | $220 | −$269.82 | 0.70 | 293 · 69.6 % · −$58.54 | 291 · 60.8 % · −$211.28 |
| 1 · 10 / 10 | 547 | 50.3 | +$12 | $206 | −$193.72 | 0.84 | 276 · 55.4 % · +$15.84 | 271 · 45.0 % · −$209.55 |

The smaller target wins more often (64 % against 49 %) but not often enough: it needs 72 %. It loses more than
10 / 10 because more, shorter trades pay more fees ($443) and each loss costs two wins.

Target 7 / stop 10 (owner request, same rule): break-even 58.8 % before fees, ≈ 63.5 % after.

| Gap · 7 / 10 | Trades | Win % | Gross | Fees | Net | PF | Sells | Buys |
|---|---:|---:|---:|---:|---:|---:|---|---|
| 0 | 1,101 | 56.8 | −$154 | $412 | **−$566.19** | 0.73 | 563 · 60.4 % · −$151.09 | 538 · 53.0 % · −$415.09 |
| 1 | 568 | 57.8 | −$42 | $214 | −$255.22 | 0.76 | 289 · 61.9 % · −$47.85 | 279 · 53.4 % · −$207.37 |

### 10.19 · Rule 0.6 — the version running live (owner 2026-11-01)

Rule 0.5 (§10.14) for the setup, with these changes (research on branch `exp/ema5-snapback`,
`research_ema5_2026-10-30/REPORT_FLIP_2026-11-01.md` §7–12):

- **Sells only.** Buy setups are still watched (the watch runs on both sides as in 0.5), never traded.
- **Minimum gap 1:** the gap candle's low is more than 1 point above the EMA.
- **Stop = the highest high from the first gap candle to the confirm candle + 1 point.** If that is not above the
  entry price, the setup is void (no trade).
- **Target = 1 × the stop distance.** Both levels in one 1M = the stop. One trade at a time; no flip, no early exit.

Evidence (gold, one trade at a time, 0.40 lots, after fees): development +$140 (286 trades, PF 1.19; this exit was
chosen here), validation +$21 (105, PF 1.10), holdout +$11 (102, PF 1.05). The pre-registered holdout test of the
target-10 version failed (−$33, §11 of the report). Verdict: no confirmed edge; running live to see if the small
positive holds. The live engine run over the same history gives 494 trades, +$165.78 (research 493, +$171.95; the
difference is candle building at session edges) — that run is the baseline the /strategies page compares against
(49_STRATEGY_TRACKING.md). Live settings: `stop_mode` setup, `stop_buffer` 1, `target_mode` risk, `target_r` 1
(alerts/ema5.py `RULE_06`); switched on 2026-11-01.

## 11 · Live signals (2026-11-01)

Owner: run rule 0.5 as live signals on the Sentinel with all settings and an on / off switch, Telegram when a setup
is ready, to test it on the live market. Decisions: heads-up + ready messages; each signal followed to its stop /
target with a result message and a live score; gold only; built on main and started at once with the agreed
settings. Details: 34_ALERTS.md "EMA5 strategy signals". Code `bots/tradegenome_sentinel/alerts/ema5.py`, tests
`tests/test_sentinel_ema5.py` (incl. the nine charts' entries on the 28–29 Oct recordings: the backtest's 26 minus
02:33, whose confirm candle lies in the daily break, a candle the session series never builds).

## 12 · Silver (2026-11-17)

Rule 0.6 also runs on silver, on paper, from 17 Nov 2026. It uses silver's values: gold's ÷ 32.4, size 13, fee
0.0118 %. The pre-registered silver backtest FAILED (536 trades, −17.4R; random direction as good in 30 % of runs).
The owner asked for paper and live anyway. Details: 78_EMA5_SILVER.md.
