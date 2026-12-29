---
name: volume-library
description: 29 Dec 2026 volume-1 in the Mark Library; where volume comes from per market, how index volume uses futures, VWAP state
metadata:
  type: project
---
Volume is a Mark Library mark (`marks/volume.py`, `config/marks.json › volume`), built 29 Dec 2026 in the work copy (owner: "but we have volume so why not", "NIFTY, BANKNIFTY will have volume of future").

- Source: `instrument_bars` m1 volume. CoinDCX perps (gold from 9 Jan 2026, silver 19 Jan, crude / natgas 1 Apr, BTC 2021, ETH Jul 2022) = CoinDCX's own traded volume; MCX = front future's; NIFTY / BANKNIFTY = the front-month future's of the same minute (`config/option_underlyings.json` volume_from_future, volume_roll_days 7), futures stored since 31 Jul 2026.
- `bench.load_minutes` (backtest, factory, paper) calls `volume.remember`; the minute dicts stay OHLC, so saved rules give the same trades.
- Checks: `volume_level`, `price_vs_vwap` (day VWAP). Before 29 Dec VWAP was a calculator only, never a builder check.

**Why:** the owner corrected a wrong "no volume" claim; volume must serve the whole project from the library.

**How to apply:** any volume or VWAP need reads `marks/volume.py`; never add volume to the minute tuples (every reader unpacks four). Related [[feedback-mark-library-everywhere]], [[strategy-builder-direction]].

Same commit (29 Dec 2026): `day_limits.max_wins` (stop the day after N wins) and the only-if `rsi_band` (RSI between two levels, turned over for sells); SB-4 §7h has the details. All of it is in the work copy only until the owner says deploy.
