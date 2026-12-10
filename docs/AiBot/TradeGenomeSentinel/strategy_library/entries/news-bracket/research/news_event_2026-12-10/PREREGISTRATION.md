# News-event strategy — pre-registration (10 Dec 2026)

Owner, 10 Dec 2026 09:01 IST: "Last night event gold move huge — can you analyse the event and plan if we can create a
strategy" → 09:12 IST "Please do in details as we will paper testing and live automate".

Written and committed BEFORE the study scripts run. Anything not listed here is reported as exploratory, never selected.

## 0. What was already seen (honest disclosure)

A first look on 10 Dec (scratchpad, gold, all 2026 events) already saw: first-5-min direction holds to +60 min 38/41;
a $5 bracket / $20 stop / 30-min exit made +$308 on 30 FOMC/CPI/jobs events at $3 slippage, −$5.7/trade on non-news
days; Jan–May lost, Jun–Dec won. **Gold has no unseen data for this family.** Gold results below are therefore a
structured re-test, not a clean out-of-sample test. The clean tests are silver (sealed 1 Aug →) and MCX gold.

## 1. Data

- Gold: CoinDCX `B-XAU_USDT` 1M from `instrument_bars` (canonical series only, no vendor mixing), 19 Jan → 10 Dec 2026.
- Silver: CoinDCX `B-XAG_USDT`. Development 19 Feb → 1 Aug (open), **sealed 1 Aug → now: one look, finalist only.**
- MCX gold futures (front month by most bars per day), 31 Jul → now: CPI + jobs only (FOMC is after MCX close in winter).
- Event times: `release_ms` of `news/reactions.json` (News Risk Engine, official calendars), types `fomc_decision`,
  `us_cpi`, `us_jobs` = the **trade set**. Others (PPI, PCE, GDP, retail, ISM, claims) = **report only**. When two
  types share a minute it is one event, named by the trade-set type.
- Bias at entry: `market_bias_runs` (doc 106), row with `known_ms ≤ entry` per TF — recorded on every trade, never a
  filter in this study.

## 2. Units and costs

- A = ATR(14) of 15M bars closed before the release (Wilder). All distances in A, results in R (R = entry→stop + costs).
- Fee 0.01 % a fill (profile). Slippage a fill: **main $3 gold / scaled by price for silver**; also $1 and $6 reported.
- 1M-bar fill rules (**conservative = main**): a stop entry fills at max(trigger, bar open) + slippage. If one bar
  hits both bracket sides, we take the side AGAINST that bar's close (the losing one). On the entry bar, if the bar's far
  extreme passes the stop, the stop is hit. Neutral rules (bar-close side, stop checked from the next bar) reported.

## 3. Families and the fixed grid (34 variants)

**A — release bracket.** At t0−1 min close P: buy stop P + X, sell stop P − X, live t0 → t0+10 min, one side (OCO).
X ∈ {0.25, 0.5, 1.0}·A · stop S ∈ {1.5, 3.0}·A from fill · exit H ∈ {15, 30, 60} min after t0. FOMC always out at
t0+29 min (before the press conference). 18 variants.

**B — first-minutes range breakout.** Range of minutes [t0, t0+N), N ∈ {5, 15}. Stop orders at range high + 0.1A /
low − 0.1A, live until t0+60 min, OCO. Stop: other side of the range, or 1.5A from fill. Exit 60 or 240 min after t0.
FOMC: same, measured from the press conference (t0+30). 8 variants.

**C — next-morning move.** D = close(t0+240) − P. If |D| ≥ k·A (k ∈ {3, 6}), at T ∈ {06:30 IST, 12:30 IST} of the
next calendar day enter at market AGAINST D (fade) or WITH D; stop 2A, exit 6 h later. 8 variants.

## 4. Controls (every variant)

1. **No-news control:** the same rule at the same IST clock on weekdays ±1, ±2, ±3 days with no listed event within 6 h.
2. **Halves:** events before / from 1 Jul 2026.
3. **Without the best 3 trades.**
4. **Neighbours:** one step in one parameter.
5. **Slippage $1 / $3 / $6**, neutral vs conservative fills.

## 5. Pass bar (decided now)

A gold variant passes if ALL: n ≥ 20 · mean ≥ +0.20R (main costs, conservative fills) · beats its no-news control by
≥ 0.20R · both halves > 0 · total without best 3 > 0 · ≥ 1 neighbour with mean > 0 · still > 0 at $6 slippage.

**Finalist:** the passing variant with the highest total R; tie → fewer moving parts (A before B before C).
Then, once each, in this order: silver development (report), **silver sealed one-shot**, MCX gold (CPI + jobs).
Finalist is recommended for paper only if silver sealed mean > 0 OR MCX gold mean > 0, and neither is below −0.20R.
No pass → report what the data shows, no paper recommendation; the owner decides next steps.

## 6. Also measured (no selection)

- Real fills: CoinDCX public order book recorded around the next releases (spread, depth, fill-price estimate for a
  0.4-lot market order) — the slippage assumption must be checked before any automation.
- Auto-trade fit: what the existing auto (market / limit entries, chase limit 0.3R, 15 s reconciler) would need.
