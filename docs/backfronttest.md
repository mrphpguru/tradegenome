
Proceed with Phase 5 implementation.

Context:

* Dataset Context Phases 1-4 are complete.
* SmartAPI Historical access is available.
* DatasetGateway is the enforced SSOT.
* Consumers must remain unchanged.

Objectives:

1. Implement market_candles storage.
2. Implement CandleReader.
3. Implement SmartApiHistoricalProvider.
4. Implement dataset:ingest-candles command.
5. Integrate CoverageScanner candle branch.
6. Register candle datasets into DatasetCatalog.
7. Add tests.

Rules:

* Readers remain boring.
* No replay work.
* No backtest work.
* No UI.
* No Livewire.
* No Blade.

Deliver implementation in small reviewable commits.

Stop after:

A. market_candles migration
B. CandleReader
C. SmartApiHistoricalProvider
D. ingest command
E. test suite

Present schema, tests, risks, and coverage examples.


---

# Phase 5 — Achievement (answer) — SHIPPED & live-verified 2026-06-13

Full record: `docs/DATASET_PHASE5_CANDLE_DESIGN.md` (top) + `docs/MD-3_OI_MIGRATION.md`
(Dataset Explorer section). 11 small commits `24320ad`…`830e87c`. **51 Dataset tests green.**

## Objectives — all done
1. `market_candles` storage ✅ 2. `CandleReader` ✅ 3. `SmartApiHistoricalProvider` ✅
4. `dataset:ingest-candles` ✅ 5. CoverageScanner candle branch ✅ 6. candle datasets in
the catalog (registered on ingest) ✅ 7. tests ✅. **Rules honored:** readers stayed boring;
no replay / backtest / UI / Livewire / Blade; delivered in small commits A–E.

## Schema — `market_candles`
`instrument, segment, source, granularity, contract_expiry, ts, open, high, low, close,
volume?, oi?` · UNIQUE(instrument, granularity, source, contract_expiry, ts) ·
INDEX(instrument, granularity, ts). Append-only, never purged. `contract_expiry`: `''`=spot,
`'front'`=continuous, else `YYYY-MM-DD`.

## Tests (51 Dataset)
CandleReader (map + granularity/window + contract pin), CandleCoverage (real bar-count),
CandleIngestor (Http-faked upsert + idempotency), CandleBackfill (chunk count + backfill→
continuous), ContinuousFrontMonthBuilder (roll + idempotent), FuturesContractResolver,
Segment (exchange↔segment↔session), SmartApiCandleRetry (re-login + backoff).

## Coverage examples (live dev)
NIFTY d1 21 bars 100% fresh · RELIANCE d1 21 bars 100% fresh · CRUDEOIL 6 contracts ingested
→ 128 continuous front-month bars (`contractExpiry='front'`).

## Risks — status
SOLVED: COMDTY-has-no-candles (active-contract resolution), contract interleaving (pin +
continuous), jwt expiry (re-login), rate-limit (chunking + backoff), exchange mis-mapping
(centralized on Segment). OPEN/deferred (not blocking): option-price candles (vendor needed),
deep history depth (run backfill periodically), optional roll-offset knob, candle-driven regime.

## Commands
`dataset:ingest-candles {sym|underlying} [--front-month] --exchange --granularity` ·
`dataset:backfill-futures {underlying} --exchange --granularity --months=N` ·
`dataset:build-continuous {underlying} --granularity` · `smartapi:probe-candles` (diagnostic).

**Ready to proceed** — the candle substrate is complete behind the SSOT; the natural next
consumers are Backtest / Validation (they read via `DatasetGateway` only).

