# RSI 52/32 NIFTY · stop-loss + "no trade after 3:15 PM" test · PRE-REGISTRATION (written before any result)

Owner, 6 Dec 2026 20:33 IST: "Our real strategy 52/32: test by putting SL on the sell option — if the sold option
doubles its price we cut the trade and the hedge and wait for the next trade. During 2025–26 we will not take a trade
after 3:15. Test on these, then we will compare." Research only (exp/rsi5232-v02); 0.1 stays on paper unchanged.

## Fixed (= version 0.1, doc 104)
Strike d30, hedge 500 further out on the monthly, roll on the 18th, NSE closing prices (bhavcopy), 1 lot (65).
Charges = the owner's real Kotak rates (config/option_charges.json, nse-opt-charges-2026-12-06) on every trade;
slippage 2 pts a side on the sold leg, 0.5 on the hedge. Base check: 0.1 must give +685.2 pts, 173 trades.
Signals: stop-and-reverse on the 1H RSI (sell PE when RSI > 52 and we are not already on PE; sell CE when < 32).

## The variants
- **V1 stop 2×**: at a day's NSE close, if the sold option's price ≥ 2 × its own entry price → close both legs at that
  close; flat. Re-entry: the next fresh RSI cross of either side (RSI crossing above 52 → sell PE, below 32 → sell CE),
  then stop-and-reverse as usual. Neighbours 1.5× and 2.5× shown (is the 2× result robust or lucky?).
- **V2 no trade after 3:15 PM, 2025–26**: from 2025-01-01, a signal on the day's last 1H candle (15:15–15:30) is not
  taken; the position is held, and the signal counts at the next candle (next morning's 10:15 close) if RSI is still
  beyond the level. Comparison only: the same filter in all years (V2-all).
- **V3 = V1 + V2.**

## Reported (the owner compares; no pass line)
vs 0.1: all years, 2021–24, 2025–26, 2026 alone, trades, win %, deepest fall (pts and ₹), net without the best 3, stops
hit and what those trades would have made without the stop (= 0.1's same trade), coin-flip control (100 runs) for V1/V3.

## Limits (stated now)
Closing prices only: the stop is seen once a day at 15:30 and filled at that close (an intraday spike to 2× that falls
back is missed; a real stop fills earlier, at 2× or worse in a gap). All 2021–26 was already seen; forward paper is the
clean test.
