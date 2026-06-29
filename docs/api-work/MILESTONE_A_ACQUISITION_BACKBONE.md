# Milestone A — Acquisition Control Plane (the synchronization backbone)

> The permanent synchronization backbone for TradeGenome's market data. Provider-, exchange- and
> instrument-agnostic by construction. **Shipped 2026-06-29.** This document is the deliverable
> set: architecture, schema, workflow, sequence, and operational scenarios.

## 1 · Architecture

```
                         ┌──────────────────────────────────────────────┐
   CONFIG (data, not code)│  watch_set                                    │
                          │   (instrument × timeframe × provider,         │
                          │    depth · frequency · priority · active)     │
                          └───────────────────┬──────────────────────────┘
                                              │ reads
                          ┌───────────────────▼──────────────────────────┐
   ENGINE (orchestrates    │  CandleSyncService                            │
   only — no provider or   │   • window = f(checkpoint)  (never MAX(ts))   │
   instrument specifics)   │   • chunk + bound per run                     │
                          │   • advance checkpoint per chunk              │
                          │   • record sync_run                           │
                          └──────┬───────────────────────────┬───────────┘
                                 │ resolve by provider key    │ persists progress / audit
                ┌────────────────▼─────────────┐   ┌──────────▼───────────┐
   PROVIDERS    │ CandleAcquisitionRegistry     │   │ sync_checkpoints      │  (SSOT of progress)
   (provide     │   smartapi → SmartApiCandle…  │   │ sync_runs             │  (audit history)
   only)        │   csv → … (future)            │   └───────────────────────┘
                │   bhavcopy → … (future)       │
                └────────────────┬──────────────┘
                                 │ acquire(instrument, granularity, window)
                ┌────────────────▼──────────────┐
   IDENTITY     │ Instrument (canonical id)      │  provider_instrument_map → broker token
   STORAGE      │ CandleIngestor → market_candles│  (idempotent upsert + instrument_id stamp)
                └────────────────────────────────┘
```

**Single responsibility per layer:** the engine orchestrates; providers fetch+normalize; identity
resolves instruments; storage persists canonical rows. Adding a provider/exchange/instrument never
touches the engine.

## 2 · Database schema

```
watch_set
  id · instrument_id→instruments · provider · timeframe · history_years
  sync_frequency · overlap_days · priority · is_active · metadata_json
  UNIQUE(instrument_id, timeframe, provider)        -- exchange/segment derive via instrument

sync_checkpoints                                    -- the progress SSOT
  id · instrument_id · timeframe · provider
  last_synced_ts · backfilled_from · last_run_at · status · last_error
  UNIQUE(instrument_id, timeframe, provider)

sync_runs                                           -- the audit history (append-only)
  id · instrument_id · timeframe · provider · kind(backfill|daily|…)
  window_from · window_to
  rows_fetched · rows_inserted · rows_updated · duplicates
  status(ok|empty|error) · error · started_at · finished_at · duration_ms
```

## 3 · Synchronization workflow (per watch-set unit, per run)

```
1. load checkpoint (firstOrNew by instrument+timeframe+provider)
2. resolve provider adapter by watch_set.provider   → no adapter ⇒ record error run, stop
3. window:
     checkpoint.last_synced_ts ?  → from = last_synced_ts − overlap_days   (incremental)
                                 :  → from = now − history_years            (first backfill)
     to = now ; kind = (span > 7d ? backfill : daily)
4. chunk [from,to] by the timeframe's per-request cap; take first `max-chunks`
5. for each chunk:
     counts += adapter.acquire(instrument, granularity, chunk)   (fetch+upsert, idempotent)
     checkpoint.last_synced_ts = chunk.to ; persist  ← resume point, per chunk
6. record sync_run (counts, status, window, duration)
```

Memory stays flat: each run does a bounded number of chunks, so a multi-year first backfill
completes over repeated runs, each resuming from the checkpoint.

## 4 · Sequence diagram

```
scheduler        SyncCandles cmd     CandleSyncService     Registry      SmartApiCandleAcq     CandleIngestor / store
   │  market:sync-candles  │               │                 │                │                       │
   │──────────────────────►│  sync()       │                 │                │                       │
   │                       │──────────────►│ read watch_set  │                │                       │
   │                       │               │ load checkpoint │                │                       │
   │                       │               │ for(provider)──►│                │                       │
   │                       │               │◄── adapter ─────│                │                       │
   │                       │               │ per chunk: acquire(instr,gran,win)│                       │
   │                       │               │────────────────────────────────►│ ingest(scrip,win)─────►│ upsert
   │                       │               │◄──────────────── SyncCounts ─────│◄── bars upserted ──────│
   │                       │               │ advance checkpoint (persist)     │                       │
   │                       │               │ record sync_run                  │                       │
   │                       │◄── runs ──────│                 │                │                       │
```

## 5 · Operational scenarios

### 5a · First-time onboarding (e.g. add Gold)
```
php artisan instruments:sync                       # ensure the provider scrip master is current
php artisan watch:onboard GOLD --exchange=MCX --segment=MCX_FUT \
     --kind=continuous_future --asset=commodity --timeframes=m1,d1 --provider=smartapi --years=5
#   → ensures identity (exchange→segment→underlying→instrument)
#   → maps the SmartAPI token (front-month) into provider_instrument_map
#   → writes watch_set rows (GOLD m1, GOLD d1)
php artisan market:sync-candles --instrument=<gold id>   # first backfill (bounded; repeat to complete)
#   → checkpoint created; sync_run recorded
```
No code changed — Gold is collected purely by configuration.

### 5b · Normal daily synchronization
```
# scheduler (routes/console.php) runs after close:
php artisan market:sync-candles
#   reads watch_set → for each unit, checkpoint exists → small incremental window
#   [last_synced_ts − overlap → now] → fetch only the new bars → advance checkpoint → record run
```
Idempotent: the overlap re-upserts a couple of days (duplicates in the audit), guaranteeing no gap
at the seam and no duplicate rows.

### 5c · Recovery after an outage (server down 3 days)
```
# restart the scheduler; nothing special to do:
php artisan market:sync-candles
#   checkpoint still holds the last successful candle ts (3 days ago)
#   window = [last_synced_ts − overlap → now] covers the 3 missing days
#   bars filled; idempotent upsert ⇒ no duplicates; checkpoint advances to now
```
Demonstrated live (NIFTY): re-running re-upserted 7124 existing m1 bars (duplicates) and **inserted
375** that were missing — gap-fill with zero duplication — then advanced the checkpoint.

### 5d · Onboard a new provider (e.g. CSV / Polygon) — no engine change
```
1. implement CandleAcquisition for the provider (provider(), supports(), acquire())
2. register it in DomainServiceProvider's CandleAcquisitionRegistry list
3. point a watch_set row at provider='csv'
#   the engine resolves the adapter by key and runs it identically — orchestration untouched
```
Proven by test: a brand-new `fake` provider drives the full engine (checkpoints, runs, resume)
with zero engine changes.

## 6 · Acceptance criteria — met

| Criterion | Evidence |
|---|---|
| Add a new instrument by configuration | `watch:onboard` (identity + token map + watch_set rows) |
| Run synchronization | `market:sync-candles` (real: NIFTY d1+m1 synced) |
| Stop midway / resume correctly | bounded `--max-chunks`; checkpoint persisted per chunk; resume test + real run |
| Synchronize incrementally | window from checkpoint − overlap; `daily` kind when caught up |
| Audit every run | `sync_runs` (window, counts, status, duration) |
| Onboard another provider without changing orchestration | registry + `fake` provider test |

## 7 · Notes / boundaries
- **Bhavcopy** currently writes option-chain strikes; a `bhavcopy→candle` adapter is item 6 of the
  data-collection roadmap (out of Milestone A).
- **Live→candle** writer (continuous live history) is the next major piece (roadmap item 7), flagged
  for the live-data design.
- The engine reuses the existing `CandleIngestor` writer (one canonical write path); a future
  refactor may split fetch/write cleanly when a second provider lands.
