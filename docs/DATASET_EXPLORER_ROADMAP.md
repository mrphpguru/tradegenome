# Dataset Explorer — Execution Roadmap (implementation planning)

> Source: `docs/archive/backfronttest.md` (owner reply). Companion to `docs/DATASET_EXPLORER_DESIGN.md`.
> Scope: **implementation planning only.** Seam-first, **domain-first, no UI / Livewire / Blade.**
> Everything below is PHP domain code + artisan commands + tests. Status: **plan, no code yet.**

## Guiding constraints (carried from the design)

- **Seam-first:** contracts + `DatasetGateway` land *before* any reader; readers are adapters over
  *existing* MD-2/MD-3 storage; candle storage is last and slots in behind the same seam.
- **Load-bearing invariant:** `DatasetGateway` becomes the **only** read path to market data.
  Phase 4 ships a guard test that *locks this in* (no consumer may import `OptionChainCapture` etc.).
- **No writes to source data.** The context is read + catalog only (the one new *store* is
  `market_candles`, Phase 5, an ingest cache — append-only, never purged).
- **Reuse, don't duplicate:** `RegimeClassifier` (4D), `MarketSession`, `OptionChainMigration`
  (MD-3), `BhavcopyBackfillService` (MD-2) are consumed, not re-implemented.

Effort is for one dev fluent in this codebase. Sizes: **S** ≈ ½–1 day, **M** ≈ 2–3 days.

---

## Phase 1 — Foundation: enums, DTOs, contracts, gateway  ·  size **S–M (~1.5 days)**

The pure-domain seam. No DB, no storage — only types and the facade skeleton.

**Deliverables**
- Enums (`app/Domain/Dataset/Enums/`): `DatasetKind` (candle | option_chain | oi_derived | future
  | quote | tick), `DataSource` (smartapi_historical | kotak_live | bhavcopy | derived | seed),
  `Granularity` (m1…d1 | per_capture | tick), `Segment` (nse_fo | bse_fo | mcx_fo), `Health`.
  Include `DataSource::fromCaptureSource('kotak'|'bhavcopy')` mapping helper.
- DTOs (`app/Domain/Dataset/DTOs/`, all `readonly`): `DatasetId` (kind, instrument, source,
  granularity + `key()` string + equality), `TimeWindow` (from, to, granularity + `expectedPoints()`),
  `DatasetQuery`, `DatasetDescriptor`, `DatasetCoverage`, `DatasetSeries` (id + typed points + meta),
  and point DTOs `Bar`, `ChainSnapshot`, `OiFrame`, `Quote` — **fields chosen to match what
  existing storage actually holds** (e.g. `ChainSnapshot.strikes[].ceOi/peOi`, `Bar.oi?`).
- Contracts (`app/Domain/Dataset/Contracts/`): `DatasetReader`, `DatasetCatalog`, `DatasetProvider`.
- `DatasetGateway` facade: `read()` routes by `DatasetKind` to a keyed `DatasetReader` map;
  `catalog/describe/coverage` delegate to `DatasetCatalog`; `has()` derives from coverage. Unknown
  kind → typed `UnknownDatasetException`. A `DatasetServiceProvider` binds the (initially empty)
  reader map + catalog.

**Risks**
- *Premature DTO modeling* — inventing fields no reader can supply. → Derive every DTO field from a
  real column in `option_chain_captures`/`strikes`; mark anything not stored as nullable.
- *`DatasetId` identity bugs* — it is both the registry unique key and the reader-map key; broken
  equality/serialization corrupts both. → Unit-test `key()` + equality first.
- *Enum churn* — declare candle/quote/tick now but don't wire them; only option_chain/oi_derived/
  future are "live" until Phase 3/5.

**Dependencies** — none. Start immediately (this is the seam).

**Tests required** (pure unit, no DB):
- Enum round-trips + `DataSource::fromCaptureSource`.
- `DatasetId::key()` + equality; `TimeWindow::expectedPoints()` per granularity; `from < to` guard.
- `DatasetGateway` routing with a **fake `DatasetReader`** (returns canned series); unknown kind throws.

---

## Phase 2 — Catalog: registry, coverage scanner, registrar  ·  size **M (~2.5 days)**

Make the system able to *describe what already exists* — before any reader returns data.

**Deliverables**
- Migration `datasets` (kind, instrument, source, granularity, segment, coverage_start/end,
  point_count, expected_points, completeness, gap_count, health, storage_ref, schema_version,
  metadata_json, last_refreshed_at, timestamps; `UNIQUE(kind,instrument,source,granularity)`).
  Plus `dataset_refresh_log` (audit of scans/ingests). `dataset_coverage_segments` **deferred**
  (gaps stored in `metadata_json` for now).
- `Dataset` Eloquent model (catalog row) + `DatabaseDatasetCatalog implements DatasetCatalog`.
- `CoverageScanner` — recomputes coverage for a `DatasetId` from real storage: completeness, gaps,
  market-aware freshness (via `MarketSession`), backtestable range, **regime sessions** (via
  `RegimeClassifier`).
- `DatasetRegistrar` — idempotent upsert of a `datasets` row from a scan (scan is the *only* writer).
- Artisan `dataset:scan {--kind=} {--instrument=}` — (re)builds the catalog over existing MD-2/3 data.

**Risks**
- *No exchange holiday calendar* → `expected_points` would overstate gaps on holidays. → Define
  expected from **observed trading sessions** (days with any capture), i.e. "density within observed
  sessions," documented as such; a true calendar is a later refinement.
- *Per-capture granularity has no fixed bar count* → completeness is fuzzy for option_chain. → Make
  the metric kind-specific: per_capture uses continuity/freshness, not bar-count.
- *Scan cost as archive grows* → support windowed/incremental scan (since `last_refreshed_at`);
  nightly full scan is fine at current scale.
- *Registry drift* → registrar derives from storage only; never hand-edited.

**Dependencies** — Phase 1. Reuses `RegimeClassifier`, `MarketSession`; reads MD-2 tables.

**Tests required** (integration, `RefreshDatabase`, sqlite):
- Registrar upsert idempotency (scan twice → one updated row).
- CoverageScanner over seeded captures: completeness, gap enumeration, freshness (fresh vs stale by
  market hours), backtestable range, regime-session counts.
- `DatabaseDatasetCatalog` `all/describe/coverage`; `DatasetGateway::has()` true/false vs threshold.

---

## Phase 3 — Readers: option_chain, oi_derived, future  ·  size **M (~3 days)**

Adapters that turn existing storage into canonical `DatasetSeries`. Bind them into the gateway.

**Deliverables**
- `OptionChainReader` → `option_chain_captures` + `strikes` ⇒ `DatasetSeries<ChainSnapshot>`.
- `OiDerivedReader` → persisted baselines/commentary + `OptionChainMigration` ⇒ `DatasetSeries<OiFrame>`
  (pcr, maxPain, walls, atmShift, classification).
- `FutureReader` → `future_ref`/`future_oi` on captures ⇒ `DatasetSeries<Bar>` (oi populated).
- Reader-map binding in `DatasetServiceProvider`; each honors `DatasetQuery` (instrument, window,
  source), returns **time-ordered, UTC-stamped** points, reports gaps in series meta.

**Risks**
- *OI recompute cost* — deriving migration per frame over a long window is expensive. → Read persisted
  snapshots where available; compute-on-read only for missing frames; cap window. (Read-only — no
  derive-on-read invariant breach.)
- *Mixed provenance per day* — a day can hold both `kotak` (5-min) and `bhavcopy` (EOD) rows ⇒ double
  points / mismatched granularity. → Reader respects `source` in the query; gateway sets explicit
  per-kind source precedence (intraday→kotak, EOD history→bhavcopy), per the env-vs-provenance rule
  (`docs/IMP-1_BROKER_IMPORT.md` §15).
- *Timezone* — storage is UTC, consumers think IST. → Emit UTC in DTOs, document; consistent with the
  4D UTC-date==IST-date-in-hours note.
- *DTO fidelity* — IV/volume aren't captured per strike. → Model only stored fields; absent = null.

**Dependencies** — Phases 1–2. Reads MD-2 (`OptionChainCapture`/`OptionChainStrike`) + MD-3
(`OptionChainMigration`, baselines).

**Tests required** (integration):
- Per reader: seed captures → `read(query)` returns correctly shaped, ordered DTOs; out-of-window
  excluded; source filter honored; gaps in meta.
- `OiDerivedReader` parity vs `OptionChainMigration` for the same capture.
- Gateway end-to-end now dispatches to **real** readers per kind.
- Provenance-precedence test on a mixed kotak+bhavcopy day.

---

## Phase 4 — Integration tests (+ minimal stream/precondition)  ·  size **M (~2 days)**

Prove the SSOT contract end-to-end and lock the invariant.

**Deliverables**
- `ReplayFrameStream` (minimal): k-way merge of option_chain + oi_derived + future by ts ⇒
  `ReplayFrame{ ts, byKind{} }` iterator. (Pulled forward from the design build-order because the
  integration suite needs it.)
- `DatasetPrecondition` (`has()` + completeness gate) used by a **stub consumer** in tests.
- Integration suite:
  - End-to-end: a stub "backtest precondition" + replay-stream read **only via `DatasetGateway`**,
    get correct time-merged data.
  - Coverage gating: insufficient coverage ⇒ stub consumer refuses to run.
  - Catalog↔storage consistency: `dataset:scan` → catalog matches seeded storage.
- **Architectural guard test** — asserts consumer namespaces do not import `OptionChainCapture` /
  `market_candles` / MD-3 services directly (grep-style, mirroring the forbidden-vocabulary guards).
  Seed it with the stub consumer so it has teeth.

**Risks**
- *Guard scope ambiguity* — "consumer" namespaces don't exist yet (Research/Backtest are future). →
  Guard asserts the Dataset context is the *only* importer of the raw models today, and ships with a
  documented list to extend as consumers land; seed with the stub so it isn't vacuously green.
- *Fixture coupling* — keep seed fixtures small, explicit, shared via a test helper.

**Dependencies** — Phases 1–3.

**Tests required** — this phase *is* the integration tests + the minimal `ReplayFrameStream` /
`DatasetPrecondition` they exercise.

---

## Phase 5 — Migration plan for future candle storage  ·  size **S now (plan) / M later (build)**

A **plan**, not the build (the SmartAPI Historical key is still the gate). Specifies how candles
slot into the existing seam with zero consumer rework.

**Deliverables (the plan document + migration spec)**
- `market_candles` migration spec: (instrument, segment, source, granularity, ts, open, high, low,
  close, volume, oi?; `UNIQUE(instrument,granularity,source,ts)`; append-only; **never purged**).
- `CandleReader implements DatasetReader` design (window read ⇒ `Bar[]`, dedup, gap meta).
- `SmartApiHistoricalProvider implements DatasetProvider` — ingest that **stores** fetched candles,
  turning MFE-2's on-demand fetch into a caching ingest (reconcile with current MFE-2 behavior).
- Backfill command `dataset:ingest-candles {instrument} {from} {to} {granularity}` (idempotent).
- Catalog/coverage integration: candle datasets register on ingest; CoverageScanner gains a candle
  branch (expected = bars/session × sessions). Until the key lands, provider = `fake`/null ⇒ candle
  datasets show `empty`; price-candle backtests blocked, **no rework** when the key arrives.
- Reconciliation note vs `docs/marketdataarchitecture.md` + the MFE-2 candle-coverage finding.

**Risks**
- *SmartAPI Historical key not provisioned* — live-blocked; Phase 5 stays a plan until then (the gate).
- *Futures roll / continuous series* — front-month vs continuous-adjusted is an **open decision**;
  affects candle identity for futures. Flag, don't silently pick.
- *Storage sizing* — 1yr × 5-min × N instruments; confirm row estimate + `ts` index before ingest.
- *Vendor licensing* for historical — open decision per marketdataarchitecture.

**Dependencies** — Phases 1–4 (so candles register identically); external: SmartAPI Historical key.

**Tests required (when built)** — `CandleReader` window/dedup; provider ingest idempotency
(Http-faked, like `KotakNeoFeedTest`); CoverageScanner candle branch; gateway candle-read parity.

---

## Sequencing, critical path & DoD

```
P1 contracts/gateway ─► P2 catalog/coverage ─► P3 readers ─► P4 integration+guard ─► P5 candle plan
   (seam)               (describe existing)    (serve data)   (lock the SSOT)        (gated unlock)
```

- **Critical path:** P1 → P2 → P3 → P4. P5 is a parallelizable plan (no key dependency to *write* it).
- **Shippable value after P3+P4:** the catalog describes everything you already collect, and every
  consumer can read option-chain / OI / future data through one gateway with coverage + provenance —
  the SSOT exists, enforced, before a single screen or the candle store.
- **Definition of Done per phase:** all listed tests green; `php artisan config:clear` run before the
  suite (cached config can point RefreshDatabase at the real MySQL — see project memory); no consumer
  bypasses the gateway (P4 guard); docs cross-referenced.

**Rough total to SSOT (P1–P4):** ~9 working days. **P5 plan:** +½ day now; +M when the key lands.

> Implementation planning only — **no code, no UI, no Livewire, no Blade.** Domain + artisan
> commands + tests. The deliverable of P1–P4 is the enforced invariant; P5 is the candle seam, gated.
