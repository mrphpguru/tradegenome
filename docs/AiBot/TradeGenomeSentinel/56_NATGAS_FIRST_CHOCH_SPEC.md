# 56 · Natural gas: first CHoCH, fair value gap, 3M entry (frozen 2026-11-04)

Owner 2026-11-04: five pictures (first CHoCH of the session, a fair value gap, pullback to its midpoint, target 1:3–4), "trade 15 mins
structure, entry on 3 mins", then "Yes to all" to the draft. Natural gas only (`B-NATGAS_USDT`). Written and committed before any backtest.
Sentinel places no orders; this is research until the owner says otherwise. A rule change means a new version.

The pictures name no market, session or trend definition. This tests our reading of them, not their author's full rule.

Times are New York clock and follow US clock changes (07:30 New York is 18:00 IST in US winter). 1 tick = 0.001. Structure is `struct-0.1`
(2-left / 2-right swings, a close beyond the latest confirmed swing; `state/structure_events.py`), unchanged, on 15M and 3M candles.

## 1 · The setup (NG-CH 0.1, both versions)

1. Monday to Friday. Session: 07:30 to 11:30.
2. First CHoCH: the first 15M CHoCH event of the day whose candle closes after 07:30 and by 11:30. The swing it breaks may be older. Later
   CHoCH events that day are ignored. An up CHoCH is a buy; a down CHoCH is a sell.
3. The move: 15M candles from the broken swing's candle to the CHoCH candle. Its origin is the candle with the lowest low (buy) or highest
   high (sell) among them; the origin's low or high is the origin level.
4. Gap: three consecutive 15M candles a, b, c, from the origin candle on, with c no later than the CHoCH candle. Buy: c's low above a's high.
   Sell: c's high below a's low. The gap must be at least 5 ticks wide. Several: the newest. None: no trade that day.
5. Midpoint: the middle of the gap, rounded to a tick away from the market (down for a buy, up for a sell).
6. Waiting starts at the CHoCH candle's close and ends at 11:30. It is cancelled by a 15M close beyond the origin level.
7. No new entry from 10:15 to 10:45 on Thursdays (the storage report).

## 2 · Entry, stop and target, by version

| | **A, as pictured** | **B, 3M confirmation** |
|---|---|---|
| Entry | Limit at the midpoint, filled when a 1M candle trades at least 1 tick through it | After a 1M candle first reaches the midpoint, the first 3M CHoCH in the trade's direction whose candle closes by 11:30; entry at that close |
| Stop before the minimum | 1 tick beyond the gap's far edge | 1 tick beyond the lowest low (buy) or highest high (sell) of the 3M candles from the one holding the touch to the entry candle |
| Minimum stop | 20 ticks from the entry; a nearer stop moves out to 20 | Same |

Both: target 3R. Exit at the stop, the target, or the close of candle 14:29. A candle that opens at or past the stop exits at its open. A candle
that reaches both stop and target is a stop. On A's fill candle only the stop can be reached. One trade a day.

## 3 · Test conventions

- Fee 0.0118 % per fill (listed; not confirmed for natural gas). Funding is not included.
- Market fills pay 1 tick: B's entry, and every stop and time exit. A's limit entry and all targets pay none.
- R = net result / the stop's distance. A trade still open at the end of the data is not scored.
- Missing 1M candles follow the natural gas profile's fill (runs of up to 2 minutes, owner decision D-NG8).

## 4 · What counts, fixed before the result

Each version is judged alone. No other stop, target, session or gap size is to be chosen from these results.

| Step | Data | To pass |
|---|---|---|
| Build check | CoinDCX, 1 Apr to 31 Jul 2026, plus the owner's look at the trades on a chart | At least 20 trades, net R above 0 after costs, and above 0 at 2 ticks per market fill |
| Second check | CoinDCX, 1 Aug to the latest data. Seen in earlier descriptions and by doc 55, so not fully clean | Net R above 0 after costs |
| Clean test, once | Dukascopy CFD, 2025, mid prices with CoinDCX costs, if that data passes its quality check | Net R above 0 after costs |
| Paper with Telegram | New CoinDCX candles | Verdict at the 30th trade |

A version that fails any step stays failed. It is not tuned on that data, and a new version needs its own clean data.

## 5 · Results

Build check, 1 Apr to 31 Jul 2026, run 2026-11-04: **both versions failed.** A: 8 trades, 50.0 % won, −0.7R, −1.1R at 2 ticks. B: 3 trades, 66.7 % won, −0.4R, −0.7R at 2 ticks.
No trade reached its target (best move 45 ticks of the 60 needed). Of 88 weekdays, 48 had a first CHoCH in the session and 15 of those had a gap as defined. A's stops before the
20-tick minimum were 3 to 10 ticks. Too few trades to say much about the idea; under section 4 they stay failed.

