# 59 · FVG after CHoCH, night session 23:00 to 05:30 IST, paper record (frozen 2026-11-05)

Owner 2026-11-05: "if so then do it", to the proposal to test 23:00 to 05:30 as a new rule with a separate paper record from new candles, without changing rules A or B. Natural gas (`B-NATGAS_USDT`) and crude (`B-CL_USDT`). Paper only: no live messages, and Sentinel places no orders. A rule change means a new version.

## 1 · The rule (Rule N)

Rule A of doc 58 and its section 7, with one change: the first touch of the limit must be from 23:00 IST to before 05:30 IST, the end of the CoinDCX day. Everything else is the same: every 15M CHoCH, the first valid 3M FVG, limit at its middle, stop 1 tick beyond the start of the move, target 1R, stop under 5 ticks is no trade, one trade at a time for each market. Each market uses its own tick (0.001 and 0.01) and its own report window, and quantity is only for showing money (100 and 3).

## 2 · Why it needs a test

The session was noticed after seeing the results of every session on both markets, so those results cannot prove it.

| 1 Apr to 4 Nov 2026, seen | Closed trades | Won | Apr to Jul | Aug to 4 Nov | Total | Random runs as good, of 20 |
|---|---|---|---|---|---|---|
| Natural gas | 49 | 61.2 % | +5.9R | +2.9R | +8.8R | 0 on the run to 3 Nov (+9.2R) |
| Crude | 64 | 64.1 % | +2.9R | +12.9R | +15.8R | 0 |

Trading at this hour has its own risks not measured here: thin markets and fills while the trader may be asleep.

## 3 · The record

`strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/scripts/paper_night.py` runs from `archive/run_archive.cmd` after the 06:00 IST archive. It counts only CHoCH candles that close after 2026-11-06 00:00 UTC (05:30 IST), recomputes from there each run, and stops itself under 3 GB of free memory. It writes `results/paper_night.json` and `storage/bot-sentinel/natgas_paper/night.json`. Page: `results/paper_night.html`. `paper_night.py --check` reproduces the table above.

Each market is judged on its own after at least 30 closed trades, using net R and the win rate against the break-even rate. The two markets are then read together. If it holds, moving it to live messages is a separate owner decision.
