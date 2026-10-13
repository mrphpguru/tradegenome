# Early Watch — possible turns the six rules cannot see yet

Status: **built 2026-10-13, display and log only** · definition `ew-0.1` · code `bots/xau_screenshot/coach/early_watch.py`

Early Watch never changes BUY / SELL / WAIT, the rulebook (v1.0 `4f12017437a9` unchanged) or any backtest. It shows
what is forming and logs it, so every alert can be graded against what price did next.

## Why (13 October 2026)

XAU rallied 4156.16 → 4205.61 (07:15 → 10:30 IST). The coach said WAIT on every candle. Replayed through the
unchanged engine:

- **Rule 4 (Structure) blocked the whole move.** The last two confirmed swings were a lower high (4175.84 < 4181.80)
  and a lower low (4156.16 < 4158.06), so `market_structure` returns LH/LL. It never looks at the close in that
  case: a close 24 points above the last lower high still reads bearish. A one-way rally forms no new confirmed
  higher low (2 candles each side), so the structure never flipped.
- **Rule 5 (Room)** also blocked until 09:45. It measured to the old lower highs above.
- With Structure fixed, the first BUY would have been 10:00 at ≈4200. By then 44 of the 49 points were done.

Across the development period the structure contradicts a close beyond the last swing on 7.2% of candles
(437 episodes, median 2 candles, max 16). Price had moved further in the break direction 8 candles later only 41% of
the time (median −1.38). **So the break alone is not an edge.** That is why Early Watch only alerts and logs.

## Alerts (`ew-0.1`)

Only completed 15-minute candles and the engine's own swing functions are used, with no later candle.

| Alert | Definition | 13 Oct |
|---|---|---|
| **Sweep & reclaim** | The completed candle is the first to trade below the last confirmed swing low and closes back above it (bullish), or the mirror at the swing high (bearish). | 07:15: 1.90 under 4158.06, closed 4170.68 |
| · fading push | The new extension is under half of the previous push between the last two swings on that side. | 1.90 vs 15.15 |
| · higher timeframe | The swept extreme is within 5.00 of a confirmed 1H / 4H swing (UTC buckets, derived from the same 15m candles). | 4H swing low 4160.39 |
| **Structure break** | The engine reads LH/LL but the close is above the last confirmed swing high (bullish), or HH/HL with the close below the last swing low (bearish). The alert counts the candles in a row it has lasted. | 07:45 → 10:45, 13 candles |

## Where it shows

- **Decision band:** a short amber tag, for example `EARLY WATCH · ▲ sweep & reclaim 4158.06 at 4H`. It adds no
  height.
- **Early Watch tab:** the full sentences.
- **Copy text:** the full sentences.
- **Log:** `storage/bot-coach/early_watch.jsonl`. The live loop appends one row per coached candle that has an alert:
  candle, definition, close, engine signal, failing rules and each alert's facts. History mode and the inspector never
  write to it. `attempts.jsonl` and `auto_state.json` are unchanged.

## Next (needs owner approval)

1. Let the log collect live alerts.
2. Run a pre-registered diagnostic on the development period only (the holdout stays sealed). Does sweep & reclaim
   with a fading push at a 1H / 4H swing, then a structure break, separate real turns from the 59% that fail, net of
   fees? Only a pass makes it a rulebook candidate.

## Candle Read tab (built 2026-10-13, display only)

`coach/candle_read.py`. This is the cockpit tab the owner asked for, after the 12:00 / 12:15 "why is control UNCLEAR"
questions. It explains Rule 1 and the next structure change with the candle's own numbers. It works live and in
history (candle by candle), because it reads only the shown candle and the ones before it.

1. **Who won this candle.** Rule 1's exact zones as prices: BUYERS needs the close at or above the top-third price,
   SELLERS at or below the bottom-third price. The tab shows each part (colour, zone, vs the previous close) as
   ✓ / ✗, how much it missed by, and one plain sentence ("sellers pushed to 4190.01, buyers took 1.69 back").
   A test checks that these zones match `market_control` on every candle.
2. **The last 4 candles:** close, range %, zone, control, plain words.
3. **What to watch next.** The swing that confirms at the next close(s) if price holds (2 candles each side), at
   which time, and what Rule 4 would read then. A swing on the other side that confirms at the same close or earlier
   is counted.

It never changes BUY / SELL / WAIT. Tests: `tests/test_xau_candle_read.py` (last 2 days of the 12:39 fetch).
