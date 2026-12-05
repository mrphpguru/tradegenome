# RSI 52/32 NIFTY — backtest pre-registration (written 6 Dec 2026, before any run)

## Fixed rule (owner, 5–6 Dec 2026)
- Signal: NIFTY 1-hour candles (09:15-anchored, last candle 15:15–15:30), RSI(14) Wilder on closes. Close > 52 → hold a
  short PE; close < 32 → hold a short CE. Stop-and-reverse: the opposite signal closes both legs and opens the other side.
- Sold leg: NIFTY option, strike a multiple of 500, out of the money, expiry = the first quarterly (Mar/Jun/Sep/Dec
  monthly) whose month is AFTER the current month.
- Hedge: buy the monthly option 500 points further out of the money, same quantity. Monthly = this month's monthly
  expiry before the roll day, else next month's.
- Roll day = first trading day on or after the 18th, at 15:15. Hedge rolls to next month's monthly, same strike. If the
  sold leg's expiry is in this month, the sold leg rolls to the next quarterly (fresh strike by the rule) and the hedge
  is re-chosen 500 beyond it.
- Size: 1 lot = 65 for every year (comparable). No event filter.

## Price model (end of day)
NSE bhavcopy close of the signal day (all options); a signal is filled at that day's close. Slippage per leg per side:
2 points sold (quarterly), 0.5 hedge (monthly). NSE charges per order (brokerage Rs 20, STT on sell premium by era,
exchange 0.03503 %, SEBI, GST 18 %, stamp). A contract with no close that day → the trade/roll waits for the next day
with a price (counted). Intraday fills are NOT modelled (all trades at the close).

## Strike rules compared (the owner asked for VIX / probability, 6 Dec)
- `far200`: farthest OTM 500-strike whose close ≥ 200 (owner's slide).
- `near300`: OTM 500-strike whose close is nearest 300 (developer's list, median 296).
- `d15`, `d20`, `d25`, `d30`: OTM 500-strike whose |delta| is nearest 0.15 / 0.20 / 0.25 / 0.30. Delta from Black-76 on
  the strike's own implied volatility (from its close); forward from put-call parity at the strike nearest the money
  (same expiry, same day); r = 6.5 %. Options traded that day only (volume > 0).

## Periods
- Development: 20 Aug 2021 → 31 Dec 2024 (pick the rule here).
- Confirmation: 1 Jan 2025 → 4 Dec 2026 (read once, for the picked rule; all rules shown after, for the record).
- Caveat: the developer's trade list and our 6 Dec check already showed 2021–Aug 2026 in outline, so confirmation is
  not truly unseen. The only unseen data is the paper record from now.

## Pick and pass
- Pick: highest net points after costs in development; must have ≥ 60 trades; if two are within 10 %, the smaller
  deepest fall wins.
- Control: same signal times, side by coin flip, same strike rule, 200 runs → median and 90th percentile net.
- Pass (confirmation): net after costs > 0 AND above the random median of the same period. Fail → owner decides;
  paper may still run as the owner's choice (it was already asked for).
- Report by year, by side (PE/CE), number of rolls, worst trade, deepest fall, costs share, net without the best 3 trades.
