# 57 · Natural gas: first 15M CHoCH, 3M gap entry, trailing with 15M structure (frozen 2026-11-04)

Owner 2026-11-04: "when enter till the structure continue I will stay with trailing", then "Yes" to the draft. A new version, NG-CH 0.2, after
doc 56 failed its build check. Natural gas only (`B-NATGAS_USDT`). Written and committed before any backtest of it. Sentinel places no orders; this is
research until the owner says otherwise. A rule change means a new version.

April to July 2026 has already shaped this idea (doc 56), so that period cannot prove it. Doc 56's trades and a count of 3M gaps were seen. No result of this
rule has been seen.

Times are New York clock and follow US clock changes (07:30 New York is 18:00 IST in US winter). 1 tick = 0.001. Structure is `struct-0.1`
(2-left / 2-right swings, a close beyond the latest confirmed swing), unchanged. Sell is the mirror of buy throughout.

## 1 · The rule (NG-CH 0.2)

1. Monday to Friday. First CHoCH: the first 15M CHoCH event of the day whose candle closes after 07:30 and by 11:30. Later ones that day are ignored. Up is a buy.
2. The move: 15M candles from the broken swing's candle to the CHoCH candle. Its origin is the candle with the lowest low; its low is the origin level.
3. Gap, on 3M candles: three consecutive candles a, b, c, from the origin candle's open on, with c closing by the CHoCH candle's close. c's low above a's high, by at least 5 ticks.
   Several: the newest. None: no trade that day.
4. Midpoint: the middle of the gap, rounded down to a tick.
5. Entry: a limit at the midpoint from the CHoCH candle's close to 11:30, filled when a 1M candle trades at least 1 tick through it. No fill from 10:15 to 10:45 on Thursdays.
6. Cancel: a 15M close below the origin level, before the fill.
7. First stop: 1 tick below candle b's low. If that is under 20 ticks from the entry, the stop is 20 ticks from the entry.
8. Trailing: each 15M swing low confirmed after the entry, if above the current stop, moves the stop to 1 tick below it, from the minute after its confirmation. The stop never moves back.
9. Exit: only at the stop, by a stop order. A candle that opens at or past the stop exits at its open. On the fill candle the stop can be reached. There is no target and no time limit; a trade may stay open overnight and over a weekend.
10. One trade at a time: a day's setup is skipped if a trade is still open when it would fill.

## 2 · Test conventions

- Fee 0.0118 % per fill (listed; not confirmed for natural gas). Funding, charged every 4 hours, is not included; hold times are reported beside the result so its possible size can be judged.
- The limit entry pays no slippage. A stop exit pays 1 tick.
- R = net result / the first stop's distance.
- A trade still open at the end of the data is not scored, and is reported.
- Missing 1M candles follow the natural gas profile's fill (runs of up to 2 minutes, owner decision D-NG8).

## 3 · What counts, fixed before the result

No other gap, stop, session or trailing method is to be chosen from these results.

| Step | Data | To pass |
|---|---|---|
| Build check | CoinDCX, 1 Apr to 31 Jul 2026, plus the owner's look at the trades on a chart | At least 20 trades, net R above 0 after costs, and above 0 at 2 ticks per stop |
| Second check | CoinDCX, 1 Aug to the latest data. Seen in earlier descriptions and by doc 55, so not fully clean | Net R above 0 after costs |
| Clean test, once | Dukascopy CFD, 2025, mid prices with CoinDCX costs, if that data passes its quality check | Net R above 0 after costs |
| Paper with Telegram | New CoinDCX candles | Verdict at the 30th trade |

A failure at any step stays a failure. It is not tuned on that data, and a new version needs its own clean data.

## 4 · Results

Build check, 1 Apr to 31 Jul 2026, run 2026-11-04: **failed.** 31 trades, 22.6 % won, −4.0R after costs, −5.5R at 2 ticks, −1.3R before costs. Average win +2.24R, average loss −0.82R, worst run 10.
Apr–May +1.4R (11), Jun–Jul −5.3R (20). Without the best 3 trades −15.0R. Every first stop was at the 20-tick minimum, so candle b's low never set the stop. 9 of the 24 losers first reached +1R or more.
The average of −0.127R is about the cost of a 20-tick stop, the same as random entries. The owner's chart look was not reached. Under section 3 it stays failed.

