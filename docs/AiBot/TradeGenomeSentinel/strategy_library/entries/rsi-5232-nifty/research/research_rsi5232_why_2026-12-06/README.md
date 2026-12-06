# Why RSI 52/32 NIFTY made money in 2021–24 but loses in 2025–26 (diagnosis, 6 Dec 2026)

Owner 6 Dec 2026: "I want to find the reason why the strategy fails in 2025–26; before that it was profitable."
Descriptive only — no rule change, nothing fitted. Data: the 0.1 backtest (173 trades, NSE closing prices) with the
owner's real Kotak charges + 2 / 0.5 pts slippage; NIFTY 1H/daily from instrument_bars. Script `scripts/why.py`,
output `results/why_output.txt`. Points per lot; ₹ = × 65.

## The short answer
**It did not fail "in 2025–26" — it failed in two falling, choppy stretches: Jan–Jun 2022 and, much more, Feb–Mar 2026.**

| year | trades | points | NIFTY in the year |
|---|---|---|---|
| 2021 (Sep–Dec) | 13 | +4 | +5.5 % |
| 2022 | 32 | −245 | +2.7 % (−10.5 % in Jan–Jun) |
| 2023 | 24 | +692 | +19.4 % |
| 2024 | 31 | +397 | +9.1 % |
| 2025 | 37 | **+413** | +10.0 % |
| 2026 (to 4 Dec) | 36 | **−574** | −1.7 % (−8.5 % in Jan–Jun) |

2025 was a good year. The whole 2025–26 deficit comes from **Feb–Mar 2026: 11 trades, −832 points (₹54,000)** while
NIFTY fell from about 25,300 to 22,379 (−12 %) in sharp up-and-down swings. Without those two months 2025–26 would be
about +670.

## The three reasons (with numbers)
1. **Falling, choppy markets make the RSI flip back and forth, and every flip costs.** Trades held ≤ 5 days lose in
   every period (2021–24: 45 trades −1,825; 2025–26: 33 trades −1,750), but in 2025–26 they come faster: about 17 a
   year vs 13.5. Over half-years, more signals ↔ worse result (correlation −0.55); 2026 Jan–Jun had the most signals of
   any half-year (24). The long holds still earn about the same per year in both periods (~+800–830 a year).
2. **The bullish side lost its tailwind.** Sold puts (bets that NIFTY stays up) made +525 in 2021–24 when NIFTY rose
   ~10 % a year; in 2025–26 NIFTY rose ~4 % a year and the sold puts lost −202. Sold calls were small either way.
3. **Less cushion, and the insurance cost more.** The delta-0.30 strike sat 2.99 % from NIFTY on average in 2025–26
   vs 3.83 % before (a closer strike for the same delta = calmer option prices), so the same NIFTY move hurt more; the
   monthly insurance, which earned +133 before, lost −198 in 2025–26.

## What did NOT change
Day-to-day volatility (13.5 % vs 13.9 % a year; ~49–50 days a year with a > 1 % move), costs per trade (≈ 7 points),
"trend straightness" of NIFTY (no link to the result). Lot size is fixed at 65 in the backtest. NSE's expiry-day
changes (weeklies) do not touch this rule's quarterly / monthly options in our data; the 15:30 → 15:45 change starts
7 Dec 2026. India VIX is not collected (one week in 2026 only), so implied volatility is seen only through the strike
distance and premiums.

## How sure we are
Moderate. It rests on two losing stretches (2022 H1, 2026 Feb–Mar) — few for a firm law. It does fit how the rule
works: it is always in the market and pays on every flip, so it needs runs, not chop.

## A warning sign to test later (hypothesis only — not a rule change)
A choppy stretch might be visible early by: (a) several RSI flips in the last few weeks, (b) NIFTY below its 50-day
average and falling, (c) the delta-0.30 strike closer than ~3 % to NIFTY. These could be tested later on fresh data
(pre-registered); they are not to be fitted to 2021–26, which is already seen.

---

# Part 2 · can a short losing trade be recognised at entry? (pre-registered: `PREREGISTRATION_part2.md`)

Owner 6 Dec 2026: "short trades are the real reason — how to avoid them." Script `scripts/chop.py`, log
`results/chop_run.log`, numbers `results/chop_summary.json`. Real Kotak charges; 0.1 = +685.2. A filter only stops a NEW
entry (the opposite signal still closes the open trade); then flat until the next signal. Picked on 2021–24 only; the
control skips the same number of signals at random (100 runs).

| filter (main **bold**) | signals skipped | 0.1's short losers / long winners among them | all | 2021–24 | random-skip p90 (2021–24) | 2025–26 | 2026 | worst fall | passes? |
|---|---|---|---|---|---|---|---|---|---|
| 0.1 | — | — | +685.2 | +846.8 | — | −161.6 | −574.2 | −1,240 | — |
| **a1 skip if previous trade ≤ 5 days** | 76 | 28 / 22 | **+1,534.5** | +1,073.2 | 1,047.0 | **+461.3** | −143.7 | **−461** | **yes** |
| a1 ≤ 3 days | 39 | 10 / 9 | +1,403.2 | +1,290.9 | 1,036.0 | +112.3 | −470.1 | −920 | yes |
| a1 ≤ 8 days | 104 | 35 / 38 | +649.3 | +120.3 | 846.7 | +529.0 | +90.1 | −329 | no |
| **a2 ≥ 2 signals in 10 days** | 74 | 28 / 24 | +816.8 | +597.4 | 973.3 | +219.4 | −48.1 | −524 | no |
| a2 ≥ 3 in 10 days | 36 | 11 / 15 | +382.0 | +428.7 | 1,138.2 | −46.7 | −505.4 | −891 | no |
| a2 ≥ 2 in 5 days | 34 | 11 / 9 | +988.2 | +1,099.6 | 1,078.5 | −111.4 | −645.4 | −977 | yes, but its main fails (island) |
| **b trend EMA 50** | 107 | 38 / 42 | −43.0 | +9.6 | 855.4 | −52.6 | −114.5 | −505 | no |
| b EMA 20 | 118 | 41 / 46 | +67.6 | +270.2 | 789.7 | −202.6 | −280.2 | −557 | no |
| b EMA 100 | 105 | 39 / 41 | −69.7 | +60.5 | 845.9 | −130.1 | −194.0 | −609 | no |
| **c ADX ≥ 20** | 65 | 21 / 24 | +688.2 | +502.4 | 1,082.0 | +185.9 | −426.1 | −784 | no |
| c ADX ≥ 15 | 20 | 2 / 10 | +299.9 | +512.3 | 1,142.3 | −212.4 | −782.1 | −1,154 | no |
| c ADX ≥ 25 | 109 | 41 / 42 | +217.4 | +497.6 | 762.3 | −280.2 | −434.2 | −600 | no |
| d India VIX | — | — | — | — | — | — | — | — | not testable (VIX not collected) |

## What part 2 says
- **One filter passes: a1 — "after a short trade (≤ 5 days), sit out the next signal".** In 0.1 the 76 trades it skips
  lost −849 points together; skipping them takes the whole period from +685 to +1,535 (₹99,700 a lot), 2025–26 from
  −162 to +461, 2026 from −574 to −144 and the worst fall from −1,240 to −461. Its 3-day neighbour also passes.
- **But be careful:** the 8-day neighbour fails badly (+120 in 2021–24), and a1 beats random skipping only just
  (1,073 vs 1,047 in 2021–24). It catches about as many long winners (22) as short losers (28) — it works because the
  trades right after a quick flip are, on average, losers, not because it can tell them apart. 2025–26 was already seen.
- Daily trend (b) and ADX (c) throw away as many long winners as short losers and lose money — the losing flips do not
  happen only in weak or counter-trend markets.

## Recommendation
a1 (≤ 5 days) is the best candidate so far for a version 0.2 — **on paper beside 0.1, not instead of it**, and only with
the owner's yes. Forward paper is the only clean test; 2021–26 has been seen.
