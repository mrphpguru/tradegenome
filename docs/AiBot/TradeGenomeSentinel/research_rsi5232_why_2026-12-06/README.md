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
