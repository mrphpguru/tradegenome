# RSI 52/32 — check of the developer's trade list (6 Dec 2026)

Branch `exp/nifty-rsi-5232`, worktree `~/sentinel/tg-nifty-rsi-5232`. Research only (doc 81): nothing in Sentinel
or Laravel uses it.

## The rule (from the developer's slide + owner's answers, 5–6 Dec)
- NIFTY 1-hour candles, RSI(14). Candle closes above 52 → sell a PE. Below 32 → exit, sell a CE. Stop-and-reverse.
- Sold option: quarterly expiry (Mar/Jun/Sep/Dec, the next one after this month), strike multiple of 500,
  premium 200–500, the strike farthest from price that still pays ≥ 200.
- Hedge: buy the monthly option 500 points further out (the PDF uses 500 points; the slide says 2 %), same lots;
  after the 18th roll the hedge to the next month. The sold leg rolls too if a trade reaches its expiry month.
- No trade on events/news (owner: ignore in a backtest).

## Input
`data/developer_trades.pdf` — "RSI 52,32 Data", 22 Dec 2021 → 19 Aug 2026, 141 trades, 172 rows, every leg with
strike, expiry, time, price. (An earlier .xlsx from the same developer was the monthly credit-spread version; owner
said: wrong file, ignore.)

Our data (read-only, T40 MySQL, exported to `/tmp/nifty-rsi-leaps-cache/`, 100 MB, not in git):
- `nifty_m1.tsv`: `SELECT ts_utc, open, high, low, close FROM instrument_bars WHERE instrument_id=1 AND
  granularity='m1' AND provider='smartapi' ORDER BY ts_utc` (canonical NIFTY 1M, 20 Aug 2021 →).
- `bhav.tsv`: NIFTY bhavcopy chains (`option_chain_captures` source=bhavcopy ⨝ `option_chain_strikes`:
  d, e, k, ce_ltp, ce_volume, pe_ltp, pe_volume). End-of-day close only.

## Scripts (run in order, arg = the data dir)
`parse_pdf.py` → `results/dev_legs.csv` · `check_prices.py` → `prices_vs_bhavcopy.csv` ·
`check_signals.py` → `entries_vs_rsi.csv` · `estimate_skipped.py` → `eod_replica.csv`.

## Findings
1. **Arithmetic is right.** Every leg MTM and every row Net adds up. Total **+5,321 points**, 141 trades, win 57 %,
   average win +100, average loss −45, worst −135, deepest fall −399 points. By year: 2022 +474, 2023 +1,212,
   2024 +1,182, 2025 +1,520, 2026 (to Aug) +763. Top 10 trades = 2,262 points (42 %). No costs in the list.
2. **The prices look like real market prices.** All 625 prices exist in the NSE bhavcopy for the same contract.
   Median gap to the 15:30 close: sold leg 13.6 points, hedge 1.6. Of the 158 gaps ≥ 15 points, 155 go the way
   NIFTY moved between the trade hour and 15:30. The six hedge prices we also captured live (Kotak, Jul–Aug 2026)
   match within 0.1 point. The quarterly sold legs were never captured intraday by us, so they can only be checked
   against the close.
3. **One wrong price:** last trade (n 141) buys back the Sep 25000 CE at **5.38** on 19 Aug 2026 10:15; NSE closed
   it at 69.25 that day with NIFTY 13 points away from the 10:15 level. That row is about +64 points too good.
   One typo: a hedge roll dated 18-01-**2025** is 18-01-2023.
4. **Signals are the stated rule.** 120 of 141 entries are on our exact RSI(14) 52/32 signal candle; the rest are
   1 candle to a few days late (a signal on the 15:15–15:30 candle is taken next morning). Two of his entries fall
   on days our NIFTY 1M series is missing (22 Dec 2022 has 126 minutes, 8 Jan 2025 none).
5. **Losing stretches are missing.** About 12 of our 154 signals in his period were never traded: election week
   (4 Jun 2024), 5–12 Dec 2025, 17 Mar – 24 Apr 2026 (6 signals), 23–24 Jun 2026. Priced at the day's close with his
   way of choosing contracts, they are worth about **−560 points**; nearly all lose (choppy weeks). This looks like
   the event/news filter or hindsight; either way the list is better than the plain rule.
6. **Intraday prices beat the close by ~13 points a trade.** The same 119 signals priced at NSE closes make
   +3,050 points; he reports +4,577 for them. This is not proof of anything — the 1-hour price really differs from
   the close — but we cannot check it: no intraday quarterly prices exist for 2021–Jun 2026.
7. **Costs** (lot 65, NSE charges, 2 points slippage per side on the quarterly, 0.5 on the monthly): about
   **1,040 points** over the 141 trades (charges 308 + slippage 736).

## Rough honest number (not a backtest)
5,321 reported − 64 (wrong price) − 560 (skipped signals) − 1,040 (costs) ≈ **3,650 points** in 4.7 years,
if his intraday fills are real. Priced only at NSE closes (the part we can check), every signal comes to about
**2,400 points before costs, ≈ 1,300 after** (≈ 280 points a year, ≈ Rs 18,000 a year per lot of 65).
Margin for one hedged lot is not in the list and was not measured.

All of 2021–Aug 2026 was seen by the developer; the only unseen data is 20 Aug 2026 onwards.

## Open (owner)
- Proper backtest of the full rule on all signals (EOD prices, costs), and a paper-forward record from now with
  real intraday prices — needs the capture to save the next quarterly + next monthly NIFTY expiry
  (today only the nearest ~3 weeklies are captured intraday).
- Ask the developer: why the Dec 2025 / Mar–Apr 2026 / election signals were not taken; the 5.38 price.

## Backtest of the full rule (6 Dec 2026, PREREGISTRATION.md, `scripts/backtest.py`)
NSE closing prices, every signal 9 Sep 2021 → 9 Oct 2026 (173), 1 lot, costs = NSE charges + slippage 2 pts/side sold,
0.5 hedge. Six strike rules (owner: "think bigger, VIX / probability"): delta from each option's own implied volatility.

| rule | 2021–24 (pick) | 2025–26 (confirm) | all | deepest fall | random median dev / conf |
|---|---|---|---|---|---|
| far ≥ 200 | +814 | −97 | +717 | −1,129 | −899 / −315 |
| premium ≈ 300 | +508 | +46 | +555 | −1,068 | −783 / −261 |
| delta 0.15 | −321 | −379 | −700 | −789 | −448 / −311 |
| delta 0.20 | +150 | −100 | +50 | −792 | −320 / −480 |
| delta 0.25 | +419 | −173 | +246 | −981 | −589 / −544 |
| **delta 0.30 (picked)** | **+785** | **−210** | **+575** | **−1,253** | −946 / −431 |

Pick (pre-registered: best development net; far200 and d30 within 10 % → smaller fall): **delta 0.30**.
Confirmation 2025–26: 73 trades, gross +348, costs 558, **net −210 → FAIL** (net ≤ 0), though above the random median
(−431). By year: 2021 −4, 2022 −264, 2023 +674, 2024 +379, 2025 +387, 2026 −598. Costs are 70 % of gross over the
whole period; net without the best 3 trades is negative. All rules beat their coin-flip control in development, so
the RSI timing carries information, but the margin left after costs is thin and 2026 lost on every rule.
Owner decides (paper was already asked for); the live paper record will measure the real bid/ask cost, the biggest
unknown here (2 points a side on the quarterly is an assumption).
