# 55 · Natural gas: storage report follow and overnight level bounce (frozen 2026-11-04)

Owner 2026-11-04: approved both rules as written ("Ok"). Natural gas only (`B-NATGAS_USDT`). Written and committed before any
backtest of them. Sentinel places no orders; this is research until the owner says otherwise. A rule change means a new version.

**Both ideas were chosen after a description of April to July 2026**, so that period cannot prove them. From 1 Aug is sealed (D-NG2).

Times are New York clock and follow US clock changes. 1 tick = 0.001. "Candle hh:mm" is the 1M candle that opens then.

## 1 · Rule 1, storage report follow (NG-R1 0.1)

1. Thursday only. Candles 10:30 to 10:39 must all exist.
2. Report check: the volume of those 10 candles must be at least 3 times (mean volume per candle of 10:15 to 10:29) × 10. Otherwise no
   trade. There is no calendar: this is what skips a week when the report moves.
3. Move = close of 10:39 minus open of 10:30. Under 10 ticks in size: no trade. Up = buy, down = sell.
4. Entry at the close of 10:39.
5. Stop 30 ticks from the entry. No target.
6. Exit at the stop, or at the close of candle 11:39. A candle that opens at or past the stop exits at its open.

## 2 · Rule 2, overnight level bounce (NG-R2 0.1)

1. Monday to Friday. Levels: the highest high and lowest low of the candles from 18:00 the evening before up to 07:29. At least half
   of those 810 minutes must exist, otherwise no trade.
2. Entry window: candles 07:30 to 11:29. On Thursdays, to 10:14.
3. Touch: high at or above the overnight high, or low at or below the overnight low. Only the first level touched counts. A candle that
   touches both as the first touch: no trade that day.
4. Sell at the high, buy at the low, by a limit order at the level, filled when a candle in the window trades at least 1 tick through it.
5. Stop 20 ticks from the entry. Target 40 ticks from the entry.
6. Exit at the stop, the target, or the close of candle 14:29. A candle that opens at or past the stop exits at its open.
7. Same candle: a candle that reaches both stop and target is a stop. On the candle of the fill only the stop can be reached.
8. One trade a day.

## 3 · Test conventions

- Fee 0.0118 % per fill (listed; not confirmed for natural gas). Funding is not included.
- Market fills pay 1 tick: Rule 1's entry and all its exits; Rule 2's stop and time exits. Rule 2's limit entry and target pay none.
- R = net result / the stop's distance (30 ticks in Rule 1, 20 ticks in Rule 2).
- A trade still open at the end of the data is not scored.

## 4 · What counts, fixed before the result

| Step | Data | To pass |
|---|---|---|
| Development | 1 Apr to 31 Jul 2026 | Net R above 0 after costs, and still above 0 at 2 ticks per market fill. At least 10 trades for Rule 1, 30 for Rule 2 |
| Protected, once, unchanged | 1 Aug 2026 to the latest data, with costs updated from the live spread record | Net R above 0 after costs |
| Paper with Telegram | New candles | Verdict at each rule's 30th trade |

A rule that fails any step stays failed. It is not tuned on that data, and a new version needs its own clean data.

## 5 · Results

- **NG-R1 0.1 failed development:** 12 trades, 58.3 % won, −0.2R, −1.0R at 2 ticks. Not run on the sealed data.
- **NG-R2 0.1 passed development** (80 trades, 45.0 %, +19.6R, +17.2R at 2 ticks) **and failed the sealed test, run 2026-11-04:** 1 Aug to 3 Nov, 64 trades,
  34.4 % won, −5.1R, −7.4R at 2 ticks. Both rules stay failed. The sealed test ran before the spread record finished, on the assumed costs: the owner asked
  for the test first, and a loss before any cost update cannot become a pass by this rule at realistic spreads.

