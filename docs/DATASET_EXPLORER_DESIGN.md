# Dataset Explorer — Bounded Context Design (domain-first)

> Source: `docs/archive/backfronttest.md` (owner reply). Scope: **the Dataset Explorer context only**,
> **domain architecture first — no screens.** Reconciles with and *subsumes* the
> `MarketDataProviderInterface` seam from `docs/marketdataarchitecture.md`.
> Status: **design only, no code.**

## 0. The mandate

TradeGenome already collects six heterogeneous market-data assets, each in its own storage with
its own shape:

| Asset | Today's storage | Provenance |
|---|---|---|
| SmartAPI historical candles | `market_candles` (MFE-2, on-demand) | `smartapi_historical` |
| Kotak Neo live data | sidecar → quotes/positions (ephemeral) | `kotak_live` |
| Option-chain snapshots | `option_chain_captures` + `_strikes` (MD-2) | `kotak_live` / `bhavcopy` |
| OI analytics | `option_chain_daily_baselines`, `_commentary_snapshots`, `_pattern_occurrences` (MD-3) | `derived` |
| Futures data | `future_ref` / `future_oi` on captures (MD-2) | `kotak_live` / `bhavcopy` |
| MCX commodities | same as above, `mcx_fo` segment | `kotak_live` |

**The problem:** every future feature (Validation, Replay, Backtest, AI Analysis, Research
Notebook) would otherwise reach into these tables directly, each re-deriving coverage, freshness,
provenance, and time-alignment its own way — divergent, unsafe, unrepeatable.

**The mandate:** one bounded context that presents *all* market data as a uniform, described,
coverage-aware, provenance-stamped catalog + read API. Every consumer reads market data
**exclusively** through it.

> ### Load-bearing invariant (the whole point)
> **`DatasetGateway` is the only legitimate read path to market data.** Validation, Replay,
> Backtest, AI, and the Notebook MUST NOT query `option_chain_captures`, `market_candles`,
> etc. directly — they go through the gateway, exactly as Insights consume `AnalyticsService`
> only. A test guard enforces it (grep for forbidden model references in consumer contexts).

---

## 1. Dataset domain model

The unifying abstraction is the **Dataset**: a *named, time-indexed series of one kind of market
data, for one instrument, at one granularity, from one source, over a known coverage range.*

Two halves, deliberately separated:

```
            DESCRIBE                          READ
   ┌────────────────────────┐      ┌──────────────────────────┐
   │   Catalog (metadata)   │      │   Readers (the data)     │
   │  "what exists & how    │      │  "give me the points     │
   │   complete is it?"     │      │   for this window"       │
   └────────────────────────┘      └──────────────────────────┘
              ▲                                 ▲
              └───────────  DatasetGateway  ─────┘   ← the single public facade (SSOT)
```

### Core identity

```
DatasetId = (kind, instrument, source, granularity)        — the composite key of a dataset
```

### Enums (the controlled vocabulary)

```
DatasetKind   : candle | option_chain | oi_derived | future | quote | tick(future, KN-3)
DataSource    : smartapi_historical | kotak_live | bhavcopy | derived | seed
Granularity   : m1 | m3 | m5 | m15 | h1 | d1 | per_capture | tick
Segment       : nse_fo | bse_fo | mcx_fo
Health        : fresh | stale | partial | empty
```

### Value objects / DTOs (canonical read shapes)

```
DatasetDescriptor   id(DatasetId), segment, coverage(DatasetCoverage), pointCount,
                    lastRefreshedAt, health, provenance, schemaVersion
DatasetCoverage     start, end, expectedPoints, actualPoints, completeness%, gaps[TimeWindow],
                    backtestableFrom, backtestableTo, regimeSessions{by RegimeClassifier}
TimeWindow          from, to, granularity
DatasetQuery        kind, instrument, source?, window, granularity
DatasetSeries       id, points[]  (typed: Bar[] | ChainSnapshot[] | OiFrame[] | Quote[])

Bar                 ts, open, high, low, close, volume, oi?            (candle/future)
ChainSnapshot       ts, expiry, atm, strikes[{strike, ceOi, peOi, …}] (option_chain)
OiFrame             ts, pcr, maxPain, walls, atmShift, classification  (oi_derived)
Quote               ts, ltp, bid, ask, dayOhlc                         (quote — live)
```

The **Dataset** is therefore not a table row of data — it is a *descriptor* over real storage
plus a *typed reader*. The data stays where it lives; the context unifies access and meaning.

### Contracts (the seams)

```
interface DatasetReader      read(DatasetQuery): DatasetSeries        // one impl per kind
interface DatasetProvider    fetch(window): iterable; refresh(): void // ingest/refresh a source
interface DatasetCatalog     all(): DatasetDescriptor[]; describe(id); coverage(id, window)
```

`DatasetProvider` *is* the generalized `MarketDataProviderInterface` from
`marketdataarchitecture.md` — that seam becomes the **ingest** side of this context; the
**read** side (`DatasetReader` + `DatasetCatalog`) is new and is what consumers actually use.

---

## 2. Navigation hierarchy (domain addressing, not screens)

How datasets are *addressed and organized* in the domain (this later projects onto a UI tree,
but it is first an addressing scheme):

```
Datasets
└── Instrument            NIFTY · BANKNIFTY · FINNIFTY · SENSEX · CRUDEOIL · NATURALGAS
    └── Kind              candle · option_chain · oi_derived · future · quote
        └── Granularity   m1 · m5 · m15 · d1 · per_capture
            └── Source    smartapi_historical · kotak_live · bhavcopy · derived
                └── Coverage(range, completeness, health)   ← the leaf = a DatasetDescriptor
```

Any dataset is reachable by the path `instrument / kind / granularity / source`, which is
exactly `DatasetId` (+ granularity). The catalog is browsable along any axis (all candles, all
NIFTY, all bhavcopy-sourced, all stale).

---

## 3. Laravel modules

New bounded context **`app/Domain/Dataset/`** (deliberately its own context, *above* `MarketData`
storage, to make the SSOT role architecturally explicit). It **reads from** existing MarketData
models via adapters; it does not duplicate them.

```
app/Domain/Dataset/
├── DatasetGateway.php              ← THE public facade (single entry point for all consumers)
├── Contracts/
│   ├── DatasetReader.php
│   ├── DatasetProvider.php         (= generalized MarketDataProviderInterface)
│   └── DatasetCatalog.php
├── Enums/
│   ├── DatasetKind.php  DataSource.php  Granularity.php  Segment.php  Health.php
├── DTOs/
│   ├── DatasetId.php  DatasetDescriptor.php  DatasetCoverage.php  TimeWindow.php
│   ├── DatasetQuery.php  DatasetSeries.php
│   └── Bar.php  ChainSnapshot.php  OiFrame.php  Quote.php
├── Catalog/
│   ├── DatabaseDatasetCatalog.php  (reads `datasets` registry)
│   ├── DatasetRegistrar.php        (upserts catalog rows after each ingest)
│   └── CoverageScanner.php         (recomputes coverage from real storage)
├── Readers/                        (adapters over existing storage — one per kind)
│   ├── CandleReader.php            → market_candles
│   ├── OptionChainReader.php       → option_chain_captures + _strikes (MD-2)
│   ├── OiDerivedReader.php         → OptionChainMigration / baselines (MD-3)
│   ├── FutureReader.php            → future_ref/_oi on captures
│   └── QuoteReader.php             → Kotak sidecar (live, not stored)
├── Providers/                      (ingest/refresh side)
│   ├── SmartApiHistoricalProvider.php   (stores fetched candles → market_candles)
│   ├── KotakLiveProvider.php
│   ├── BhavcopyProvider.php             (wraps existing BhavcopyBackfillService)
│   └── DerivedProvider.php
├── Services/
│   ├── CoverageMetrics.php         (completeness, gaps, freshness, regime sessions)
│   ├── ReplayFrameStream.php       (time-merged multi-kind iterator — §7)
│   └── DatasetPrecondition.php     (has(kind,instrument,window) gate — §8)
└── Http/                           (thin read API — §5)
    └── DatasetApiController.php
```

Service-provider bindings register one `DatasetReader` per `DatasetKind` (a keyed map) and the
active `DatasetProvider` per source. Adding a new data type = add an enum case + a reader +
(optionally) a provider; **nothing in any consumer changes.**

---

## 4. Database schema

The catalog is a **thin registry/index** — it never duplicates the underlying data. Plus the
one canonical store the architecture mandates (candles), so fetched history becomes a reusable
asset rather than a throwaway.

```
datasets                                     -- the catalog registry (one row per DatasetId)
  id
  kind            enum
  instrument      string
  source          enum
  granularity     enum
  segment         enum
  coverage_start  datetime null
  coverage_end    datetime null
  point_count     unsigned int
  expected_points unsigned int               -- from trading calendar × granularity
  completeness    decimal(5,2)               -- actual/expected %
  gap_count       unsigned int
  health          enum(fresh|stale|partial|empty)
  storage_ref     string                     -- logical pointer to the real store/reader key
  schema_version  unsigned int
  metadata_json   json                       -- gaps[], provenance detail, source params
  last_refreshed_at datetime null
  timestamps
  UNIQUE(kind, instrument, source, granularity)

dataset_coverage_segments                    -- optional: per-period density for the coverage matrix
  id, dataset_id(fk), period_start, period_end, point_count, expected, completeness, is_gap

market_candles                               -- CANONICAL candle store (append-only, deduped)
  id, instrument, segment, source, granularity,
  ts(datetime, indexed), open, high, low, close, volume, oi null,
  UNIQUE(instrument, granularity, source, ts)    -- idempotent ingest; never purged

dataset_refresh_log                          -- provenance/audit of each ingest (reproducibility)
  id, dataset_id(fk), source, window_from, window_to, points_ingested, status, ran_at
```

The existing MD-2/MD-3 tables remain the stores for chains/OI/futures; `datasets` simply indexes
them. `market_candles` is the one *new* store — it turns MFE-2's on-demand SmartAPI fetch into a
caching ingest so candles, once pulled, are a permanent dataset (faithful to "historical data is
a strategic asset"). **Retention rule inherited: datasets are never purged.**

---

## 5. APIs

### 5a. Internal domain API (primary — what consumers call)

```php
DatasetGateway::catalog(?filters): Collection<DatasetDescriptor>   // discovery
DatasetGateway::describe(DatasetId): DatasetDescriptor
DatasetGateway::coverage(DatasetId, TimeWindow): DatasetCoverage
DatasetGateway::has(kind, instrument, TimeWindow): bool            // precondition gate
DatasetGateway::read(DatasetQuery): DatasetSeries                  // typed data pull
DatasetGateway::stream(instrument, TimeWindow, kinds[]): ReplayFrameStream  // §7
```

Guarantees on every read: provenance-stamped, coverage-aware (a read over a gap returns the gap
in `DatasetSeries.meta`, never silent nulls), `user_id`-agnostic (market data is global), and
returning canonical DTOs only.

### 5b. HTTP read API (for the Notebook, AI tools, sidecar — internal-auth, read-only)

```
GET /api/datasets                                   → catalog (descriptors + coverage)
GET /api/datasets/{kind}/{instrument}               → one descriptor
GET /api/datasets/{kind}/{instrument}/series        → data  (?from=&to=&granularity=&source=)
GET /api/datasets/coverage                          → the coverage matrix (instrument × kind × range)
GET /api/datasets/schema                            → machine-readable kind/DTO schemas (§9)
```

Same shared-secret auth pattern as the Kotak sidecar. This is the surface an LLM/agent calls.

---

## 6. Dataset coverage metrics

`CoverageMetrics` computes, per dataset, the questions every consumer must ask *before* trusting
data:

- **Completeness** = actual_points / expected_points, where expected = trading-calendar sessions
  × bars-per-session (granularity-aware; market-hours via the existing `MarketSession`).
- **Gaps** = enumerated missing sessions/bars (`TimeWindow[]`), surfaced not hidden.
- **Freshness** = last point vs now, *market-aware* (idle outside hours ≠ stale) — reuses the
  Capture Health logic.
- **Backtestable range** = the longest contiguous sub-window with completeness ≥ threshold; this
  is what Backtest/Replay query as a precondition.
- **Regime coverage** = sessions-per-regime via `RegimeClassifier` (the 4D muscle), so coverage
  ties directly to *validation readiness* ("0 Trending-Up sessions → can't validate trend edges").

Coverage is recomputed by `CoverageScanner` after each ingest (and on a schedule), and cached on
the `datasets` row — cheap to read, authoritative.

---

## 7. Replay compatibility

Replay needs a **single time-ordered stream merging multiple kinds** for one instrument/window
(candles + chain snapshots + OI frames + future ref), so it can scrub a session.

`DatasetGateway::stream(instrument, window, kinds[])` returns a `ReplayFrameStream`: it pulls each
kind via its reader and **k-way merges by timestamp** into a uniform `ReplayFrame{ ts, byKind{} }`
iterator. Guarantee: **any kind exposing `read(window)` is replay-ready by construction** — add a
new dataset kind and it automatically appears in replay with no Replay-side change. (This is why
Replay must consume the gateway, not raw tables.)

The MD-3 `_oi-panels` and MD-4 candle chart become *renderers* over `ReplayFrame`, not data
owners.

---

## 8. Backtest compatibility

Backtest needs three things from data, all supplied here:

1. **A uniform bar/event stream** — the `BacktestEngine` consumes `DatasetGateway::read()` /
   `stream()` via the `DatasetProvider` seam (so `fake` | `smartapi` | `oi` are interchangeable).
2. **A hard precondition** — `DatasetGateway::has(kind, instrument, window)` (and
   `coverage().completeness ≥ threshold`) gates a run; the engine **refuses to backtest over
   insufficient coverage** rather than emitting a confident-looking garbage curve.
3. **Reproducibility** — `market_candles` is append-only/immutable, reads are deterministically
   ordered, and each `backtest_run` records the `DatasetId` + `dataset_refresh_log` window it ran
   against (provenance → re-runnable, auditable). Pairs with the deterministic-clock seed.

This makes the §9 historical-candle blocker explicit and *safe*: price-candle backtests simply
report "coverage insufficient" until `market_candles` fills; OI-driven backtests run today.

---

## 9. Future AI compatibility

The SSOT is what makes an LLM/agent layer *safe and useful* later:

- **Introspectable catalog** — `/api/datasets` + `/api/datasets/schema` let an agent discover
  *what data exists, at what granularity, how complete* before reasoning. No hallucinating
  unavailable data.
- **Stable, described DTOs** — canonical `Bar`/`ChainSnapshot`/`OiFrame` schemas map cleanly to
  tool/function-calling signatures (`get_candles(instrument, window)` → `Bar[]`).
- **Coverage + provenance as confidence inputs** — the same honesty principle as 4D: the AI is
  handed completeness/sample/regime metadata, so it can decline to assert on thin data instead of
  confidently overfitting. *Trust metadata travels with the data.*
- **Forward-ready feature export** — a future `DatasetFeatureFrame` (a window flattened to a
  model-ready matrix) is a natural addition behind the same gateway; **noted as a seam, not built.**

The rule that protects all of this: the AI reads market data through the **same gateway** as every
other consumer — never raw tables — so it inherits coverage-awareness, provenance, and the
descriptive-honesty posture automatically.

---

## 10. How every consumer binds to the SSOT

```
                       ┌─────────────────────────────────────────────┐
   Validation ───────► │                                             │
   Replay ───────────► │              DatasetGateway                 │ ──► Catalog (datasets)
   Backtest ─────────► │   catalog · describe · coverage · has ·     │ ──► Readers ──► MD-2/3/4
   AI Analysis ──────► │   read · stream                             │        + market_candles
   Research Notebook ► │                                             │ ──► Providers (ingest)
                       └─────────────────────────────────────────────┘
```

- **No consumer** imports `OptionChainCapture`, `market_candles`, or an MD-3 service directly.
- **Adding a data type** (e.g. KN-3 ticks) = enum case + reader + provider; consumers gain it free.
- **Coverage/provenance/freshness** are computed once, here, and read everywhere — never re-derived.

---

## 11. Reconciliation & sequencing (binding)

- **Subsumes `marketdataarchitecture.md`:** its `MarketDataProviderInterface` becomes
  `DatasetProvider` (ingest side); this context adds the catalog + coverage + multi-kind read
  facade the consumers actually need. The seam-first principle holds — build the gateway +
  readers over *existing* storage first; `market_candles` ingest fills as the SmartAPI key lands.
- **Build order (domain-first, no screens):**
  1. Enums + DTOs + `DatasetReader`/`Catalog` contracts.
  2. `datasets` registry + `CoverageScanner` + `DatasetRegistrar` (catalog over *existing* MD-2/3
     data — instantly describes what you already have).
  3. Readers for the kinds that exist today (option_chain, oi_derived, future).
  4. `DatasetGateway` facade + `has()`/`coverage()` + the test guard forbidding direct table reads.
  5. `market_candles` store + `SmartApiHistoricalProvider` ingest (unblocks candle datasets).
  6. `ReplayFrameStream` + HTTP read API (unlocks Replay + AI).
- Screens (the Dataset Explorer UI from `RESEARCH_WORKSPACE_DESIGN.md` §"Datasets") are designed
  **after** this context exists, and render purely over `DatasetGateway` — no new data access.

> This is a domain-architecture document — **no code written.** Its single deliverable is the
> invariant: *one gateway, one catalog, coverage- and provenance-aware, that every future feature
> reads through as the single source of truth.*
