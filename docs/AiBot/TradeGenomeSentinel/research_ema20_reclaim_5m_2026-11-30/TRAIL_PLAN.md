# Crude v0.2 on all data to 29 Nov + trailing exits — plan (30 Nov 2026, EXPLORATORY)

Owner, 30 Nov 2026: "Can you check in full data till yesterday, and check if we trail how it performs."
Written before the run. **Exploratory:** development (1 Apr – 1 Aug) and sealed (1 Aug – 3 Nov) are both used, so
nothing found here is evidence on its own. Only **3 – 29 Nov** (the live recorder's settled 1M candles, never read by
any test) is fresh; it is reported separately as **forward**.

## Data

Crude 1M: the cache to 3 Nov 10:38 UTC, then `instruments/cl/live/1m/*.jsonl` (settled minutes; the live copy wins
the one overlapping minute). Market hours only, as before. Entries up to **30 Nov 00:00 IST** (end of yesterday).

## Entries (fixed)

v0.2 exactly (`Params(trend="ema50")`): EMA20 reclaim + pullback + break, EMA50 trend filter, stop C0 low − tick /
high + tick, one trade at a time, same costs. Only the exit changes.

## Exits compared (styles from doc 64, `trail/styles.py`, adapted to 5M)

| Id | Exit |
|---|---|
| **T0** | v0.2 as is: stop, target 2R |
| **B2** | R-steps (doc 64 B) + target 2R kept: at +1R the stop goes to entry |
| **B** | R-steps, no target: +1R → entry, +2R → lock +1R, +3R → lock +2R, … |
| **C5** | from +1R the stop sits 1 tick beyond each closed 5M candle's low (buy) / high (sell), never behind entry; no target |
| **C15** | doc 64 C as built: from +1R, 0.05 beyond each closed 15M candle, never behind entry; no target |
| **D** | doc 64 D: stop 1R behind the best price reached; no target |
| **E** | from +1R the stop goes to entry; exit on a 5M close beyond EMA20; no target |
| **T3** | fixed target 3R (no trail), for comparison |

Every style: moves only on closed candles (B, D on closed 1M minutes; C5, E on closed 5M; C15 on closed 15M),
the stop only tightens, it fills at the stop or at the minute's open if it gapped past, and a stop and target in the
same minute count as the stop. Each style is walked independently over the same entries; one trade at a time is
kept per style (a longer trade can skip later entries).

## Report

Per style and per period (development, sealed, **forward 3–29 Nov**, all): trades, win %, PF net / gross, net
points, worst drawdown, average hold. The same-risk random control for T0 and the best style on all data.
