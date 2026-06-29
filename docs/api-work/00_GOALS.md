# 00 · Goals — What we are trying to achieve

## The objective

Give TradeGenome a **reliable, consistent, broker-independent market-data store**
that powers backtesting, forward testing, the Strategy Lab, MFE/MAE, and the
Market Structure Coach — without ever depending on a broker API at read time.

The owner's framing (verbatim intent, 2026-06-28):

> "My plan is: pull historical data once into the database, and continue the table
> with live data pulled from Neo and SmartAPI. Right now NIFTY, BankNifty, Natural
> Gas, Crude Oil — all spot and future data. We will add more in future like Gold,
> Silver, Sensex etc."

So the goal has two halves that must join seamlessly:

1. **Backfill** — pull ~5 years of history **once** per instrument.
2. **Continuation** — keep that same table current **every day**, forever.

The hard requirement on top of both: **consistency over completeness.** A visible,
known gap is acceptable; a *silent* gap or *mislabeled* data is not. Every sync must
surface what it failed to fetch.

## In scope

| Underlying | Type | Data wanted |
|---|---|---|
| NIFTY | NSE index | spot candles (+ futures — see decision #1) |
| BANKNIFTY | NSE index | spot candles (+ futures — see decision #1) |
| CRUDEOIL | MCX commodity | futures candles (continuous + per-expiry) |
| NATURALGAS | MCX commodity | futures candles (continuous + per-expiry) |
| **Future:** GOLD, SILVER | MCX commodity | futures candles |
| **Future:** SENSEX | BSE index | spot/futures candles |
| (all of the above) | options | live option-chain snapshots |

Granularities: **1-minute (m1)** and **daily (d1)** as the baseline; all other
timeframes (m3/m5/m15/h1…) are **resampled on read from m1** — never stored
separately (the Strategy Lab already resamples from 1-min).

## Out of scope (for this program)

- Tick database / storing every websocket tick.
- Pre-computed indicators (RSI/EMA/VWAP/ATR) as stored rows — **always derive on read.**
- A licensed third-party vendor integration (Polygon / GlobalDataFeeds / TrueData /
  Dhan). Flagged as the *only* path to retroactive per-expiry commodity history, but
  it is a separate licensing decision — see `03_OPEN_DECISIONS.md`.

## Success criteria

1. For every in-scope instrument, `market_candles` holds a **contiguous, hole-checked
   5-year m1 + d1 series** (or a clearly-labeled gap report where the source can't provide it).
2. A **single daily job** keeps every series current with **no manual step** and **no
   duplication** at the historical↔live boundary.
3. Adding a new instrument (Gold/Silver/Sensex) is **a config entry + one backfill run** —
   zero per-instrument code.
4. Every stored row is **truthfully labeled** by source and contract, so a consumer can
   trust its provenance.

## Non-negotiable invariants (carried from the codebase)

- **Store raw candles; derive indicators on read.**
- **`instrument_master.id` is the universal join key — never raw broker tokens.**
- **Broker/execution data and market/research data are separate systems** (see
  `docs/marketdataarchitecture.md`).
- **Idempotent, append-only candle store** — re-running any window never duplicates.
- **Never write every tick to MySQL** — the live websocket lane is ephemeral.
