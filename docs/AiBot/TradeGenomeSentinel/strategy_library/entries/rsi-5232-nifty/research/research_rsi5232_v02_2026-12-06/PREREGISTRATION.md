# RSI 52/32 NIFTY · version 0.2 study · PRE-REGISTRATION (written and committed before any variant result)

Owner, 6 Dec 2026 19:39 IST: "Do test using 1, 3, 4" — 1 = wait for the flip to hold (fewer false signals),
3 = take profit / no-progress exit, 4 = skip event days. NOT tested: cheaper insurance (the owner is finding the real
insurance cost), limit-order fills, hedge distance. Research only (branch exp/rsi5232-v02); version 0.1 stays on paper
unchanged; nothing live changes. A variant goes on paper only with the owner's yes (doc 81, doc 104 §5).

## What is fixed (= version 0.1, doc 104 §1)
Strike rule d30 (quarterly, |delta| nearest 0.30), hedge 500 points further out on the monthly, roll on the 18th, costs
= NSE charges + 2 points slippage a side on the sold leg, 0.5 on the hedge, 1 lot (65), NSE closing prices (bhavcopy),
signals = RSI(14) Wilder on 1H NIFTY candles from 09:15. Code: the 0.1 study's scripts/backtest.py + check_signals.py
(imported, not changed). Base check: 0.1 must reproduce +575.3 points, 173 trades, before any variant is read.

## The variants (a small fixed grid; neighbours included to spot islands)
1 · Wait for the flip to hold
- 1a  confirm-2: the side changes only when RSI is beyond its level on 2 hourly closes in a row
- 1b  confirm-3 (neighbour of 1a): 3 closes in a row
- 1c  daily: only the day's last 1H candle (15:15–15:30) counts
- 1d  levels 55 / 30 (sell PE above 55, sell CE below 30)
- 1e  levels 54 / 31 (neighbour of 1d)
3 · Take profit / no-progress exit (checked at each day's NSE close; after an exit we stay flat until the next signal)
- 3a  take profit when the sold option's close ≤ 50 % of its entry price
- 3b  40 % (neighbour)     · 3c  60 % (neighbour)
- 3d  profit lock: once the position is ≥ +40 points (before costs) at a close, exit at the first close at or below 0
4 · Skip event days (a fixed list, below, from public calendars)
- 4a  a signal whose candle falls on an event day is ignored (the position stays as it is)
- 4b  also ignore signals on the trading day before an event (neighbour)

## How a variant is judged (mechanical, decided now)
Development = trades opened 2021-09 … 2024-12-31; confirmation = 2025-01-01 … 2026-12-04.
1. PASS in development: dev net > 0.1's dev net AND dev net > the 90th percentile of 100 coin-flip runs (same signal
   days, sides by coin, same exits and costs) AND dev net without its best 3 trades > 0.
2. Per idea, the ONE variant taken to confirmation = the passing variant with the best dev net, and only if a neighbour
   also passes (else: "island, not taken").
3. Confirmation (one shot, read once): conf net > 0 AND conf net > 0.1's conf net (−210.4).
4. Reported for every variant: trades, dev, conf, all, worst trade, deepest fall, net without best 3, costs.

## Honest limits (stated before the results)
- All of 2021-09 → 2026-12 was already seen in the 0.1 study (and the 0.1 confirmation failed): this confirmation is
  NOT sealed. A pass here is a hypothesis; the real test is forward paper beside 0.1.
- BANKNIFTY replication is not possible: there is no far-quarterly BANKNIFTY bhavcopy history (other underlyings are
  stored for the nearest expiry only, from 29 Jun 2026).
- Closing prices only (no intraday option prices before Jun 2026).

## Event days (idea 4) — fixed now, public calendars
Union Budget: 2022-02-01, 2023-02-01, 2024-02-01 (interim), 2024-07-23, 2025-02-01 (Saturday session),
2026-02-01 (Sunday session). General election result: 2024-06-04.
RBI policy decision days (RBI MPC calendars / press releases):
2021-10-08, 2021-12-08, 2022-02-10, 2022-04-08, 2022-05-04 (unscheduled), 2022-06-08, 2022-08-05, 2022-09-30,
2022-12-07, 2023-02-08, 2023-04-06, 2023-06-08, 2023-08-10, 2023-10-06, 2023-12-08, 2024-02-08, 2024-04-05,
2024-06-07, 2024-08-08, 2024-10-09, 2024-12-06, 2025-02-07, 2025-04-09, 2025-06-06, 2025-08-06, 2025-10-01,
2025-12-05, 2026-02-06, 2026-04-08, 2026-06-05, 2026-08-05, 2026-10-07, 2026-12-04.
Source quality: 2025-26 dates checked on the web 6 Dec 2026 (RBI MPC schedules FY26 and FY27; sources disagree on Aug
2025 — 2025-08-06 used); 2021-24 dates from memory of the RBI announcements, not each checked — a wrong date there
affects one signal at most.
