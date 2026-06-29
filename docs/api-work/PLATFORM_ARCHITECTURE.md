# Market Data Platform — Architecture (first-principles redesign)

> **Status:** design only, no code. The definitive answer to `todo.md`.
> **Principle:** TradeGenome is building a **permanent, provider-independent Market
> Data Platform**, not a SmartAPI/Neo integration. Brokers and vendors are
> *interchangeable adapters at the edge*; the canonical data and all business logic
> live behind them and never change when a provider is added or dropped.
>
> This document **supersedes the broker-flavoured framing** in `01_DATA_SYNC_ARCHITECTURE.md`
> (kept for history). Where they differ, this wins.

---

## 0. The five principles (everything below derives from these)

1. **Market-data-centric, not broker-centric.** The schema would be identical if every
   current broker disappeared tomorrow. Providers are plugins.
2. **Internal identity is the only join key.** Everything references `instruments.id`.
   Broker tokens exist in exactly one place — a provider-mapping table — and nowhere else.
3. **The store is canonical, append-only, and provider-stamped.** Raw facts only.
   Indicators, continuous series, and rollups are **derived** and reproducible.
4. **Acquisition is stateful and idempotent.** Every series has a durable *checkpoint*
   and a *gap registry*. Re-running anything is safe; nothing silently advances past
   data it didn't actually fetch.
5. **Truth is verifiable against a calendar.** "Missing" is only meaningful relative to
   a trading calendar. No calendar → no real gap detection.

---

## 1. Honest critique of the current design

You asked for this first. These are real, grounded in the code as it stands today.

| # | Problem | Evidence | Consequence |
|---|---|---|---|
| C1 | **Candles key on a symbol *string*, not an instrument id.** | `market_candles.instrument = 'NIFTY'`; `CoverageScanner` filters `where('instrument', 'NIFTY')`. No FK to `instrument_master`. | Violates principle #2. Renames/ambiguity break joins; can't model two instruments with the same display name; no referential integrity. |
| C2 | **`contract_expiry` is overloaded into the primary key** and there is **no model of continuous-vs-per-expiry-vs-underlying.** | The mislabel bug: a 2023→2026 continuous crude series stored under `contract_expiry='2026-07-20'`. | Data-model lie; futures are unrepresentable correctly. |
| C3 | **No trading calendar.** | `CoverageScanner` comment: "sidesteps the absence of an exchange-holiday calendar"; completeness is "density within *observed* sessions." | Gap detection can only see *partial* existing days, **never a fully-missing day**. The `capture-completeness` false-low is a direct symptom. |
| C4 | **No durable sync state.** | `--resume` recomputes from `MIN/MAX(ts)` each run; can't represent interior holes; my own resume only extends ends. | "Resume after downtime" and "recover missing candles" are not actually solved — they're re-derived guesses. |
| C5 | **No provider registry / capability model.** | Providers are config-switched singletons (`config('brokerfeed.default')`, `DomainServiceProvider`). | Can't route by capability, can't fall back SmartAPI→vendor, can't run multi-provider. |
| C6 | **`source` is in the candle key → the same bar can exist twice** (once per provider). | Upsert key = `(instrument, granularity, source, contract_expiry, ts)`. | No single canonical bar; consumers must dedupe; "no duplicates/overlaps" not guaranteed. |
| C7 | **Instrument-specific logic is hardcoded in code.** | `const MCX_FUTURES = ['CRUDEOIL','NATURALGAS']` in `ForwardRefreshFeedCommand`; `const INSTRUMENTS=[…]` in `BackfillHistoryCommand`. | "Add an instrument by config only" is impossible today — every new symbol needs code edits. |
| C8 | **Two overlapping bounded contexts.** | `Domain/MarketData` (`DTOs/Candle`, live capture, coverage `CaptureHealth`) **and** `Domain/Dataset` (`DTOs/Bar`, `CoverageScanner`, candle store). | Two candle DTOs, two coverage notions, unclear ownership. |
| C9 | **Coverage was computed by loading every row (OOM).** | Fixed 2026-06-28 (SQL aggregate), but it was symptomatic of "derive everything on read" not scaling to millions of bars. | Coverage must be incremental/checkpointed, not a full re-scan. |
| C10 | **Mislabeled data already persisted.** | ~11k CRUDEOIL m1 rows stamped `2026-07-20` spanning years. | Existing store is partially untrustworthy until relabeled. |

**Verdict:** the *seams* (provider interface idea, idempotent upsert, source stamping)
are right; the *foundations* (identity, calendar, sync state, futures model, provider
routing) are missing or wrong. The redesign below keeps the good seams and rebuilds the
foundations.

---

## 2. The platform in four planes

```
┌──────────────────────────────────────────────────────────────────────┐
│ IDENTITY PLANE        instruments · provider_instrument_map ·          │
│ (provider-independent) trading_calendar · corporate_actions            │
├──────────────────────────────────────────────────────────────────────┤
│ STORAGE PLANE         market_candles · option_chain_snapshots ·        │
│ (canonical facts)      market_snapshots · (tick_stream optional)       │
├──────────────────────────────────────────────────────────────────────┤
│ ACQUISITION PLANE     providers · provider_sessions · watch_set ·      │
│ (stateful control)     sync_checkpoints · sync_runs · data_gaps        │
├──────────────────────────────────────────────────────────────────────┤
│ QUALITY PLANE         coverage · data_quality_events                   │
└──────────────────────────────────────────────────────────────────────┘
        ▲                         ▲                         ▲
   Provider adapters        Sync/roll engines         Consumers
   (SmartAPI, Neo,          (backfill, daily,         (Lab, backtest,
    Bhavcopy, vendor…)       gap-repair, rollup)        MSC, charts, AI)
```

Consumers **only** read the Storage + Identity planes. They never see a provider.

---

## 3. (Q1) The canonical database

### 3.1 Identity plane — *never* depends on a broker

**`instruments`** — one row per logical tradeable/quotable thing. The universal key.
```
id (PK)                       kind: underlying|index|equity|future|continuous_future|option|currency|crypto
symbol            (canonical, e.g. "NIFTY", "CRUDEOIL", "CRUDEOIL!1")
display_name
asset_class       equity|index|commodity|currency|crypto
exchange / segment            (NSE_CM, NSE_FO, BSE, MCX, ...)
currency
underlying_id (FK→instruments, nullable)   -- future/option/continuous point to underlying
expiry_date (nullable)        -- per-expiry contracts/options only
strike / option_type (nullable)
lot_size / tick_size
roll_rule / adjustment (nullable)          -- continuous_future only (see §7 futures)
is_active / first_seen / last_seen
metadata_json
```
*No broker token here.* A continuous future (e.g. `CRUDEOIL!1`) is a first-class
instrument row whose candles are derived.

**`provider_instrument_map`** — the **only** place broker tokens live.
```
id · instrument_id (FK) · provider (smartapi|kotak|bhavcopy|vendor…)
provider_token · provider_symbol · provider_segment · raw_meta_json
is_active · last_verified_at
UNIQUE(provider, provider_token)   UNIQUE(provider, instrument_id)
```
Adapters translate `instrument_id ⇄ provider_token` here and nowhere else.

**`trading_calendar`** — provider-independent sessions/holidays. **The keystone for gap
detection.**
```
exchange_segment · date · is_trading_day · session_open · session_close
special_session (muhurat/half-day) · source
UNIQUE(exchange_segment, date)
```

**`corporate_actions`** (equity expansion) — splits/bonus/dividends for back-adjustment.
```
instrument_id · ex_date · type (split|bonus|dividend) · ratio/amount · adjustment_factor
```

### 3.2 Storage plane — canonical facts, append-only, provider-stamped

**`market_candles`** — the OHLCV warehouse.
```
id · instrument_id (FK)   ← FK, not a string (fixes C1)
timeframe  (m1|d1 stored; rest resampled on read)
ts (UTC, canonical)        ← single timezone (fixes timestamp ambiguity)
open high low close volume open_interest
source (provenance attribute, NOT part of identity)   ← fixes C6
source_instrument_id (nullable)  ← for continuous: which contract this bar came from
ingested_at
UNIQUE(instrument_id, timeframe, ts)   ← ONE canonical bar; provider priority decides the writer
```
> Design choice (resolves C6): **one canonical row per `(instrument_id, timeframe, ts)`.**
> When two providers offer the same bar, a provider-priority rule decides the writer;
> `source` records who won. A `candle_revisions` audit table can keep displaced versions
> if we ever need them. This guarantees "no duplicates" structurally.

**`option_chain_snapshots`** — separate warehouse (see §8).
```
id · underlying_id (FK) · expiry · strike · option_type
captured_at · ltp · volume · oi · oi_change · iv · bid · ask
source · UNIQUE(underlying_id, expiry, strike, option_type, captured_at)
```

**`market_snapshots`** (optional) — periodic LTP/quote for instruments we don't candle.

**`tick_stream`** (optional, partitioned, default OFF) — raw ticks only if a feature
ever needs them. **Never the primary candle source.**

### 3.3 Acquisition plane — stateful control (the part that's missing today)

**`providers`** — registry + health.
```
key · name · capabilities_json (see §4) · enabled · priority · rate_limit_json · status · last_health_at
```

**`provider_sessions`** — encrypted tokens/jwt per provider (generalises today's
`broker_sessions`).
```
provider · scope (historical|trading|feed) · access_token(enc) · refresh_token(enc) · expires_at · status
```

**`watch_set`** — **the config that drives everything** (table or config file).
```
id · instrument_id (FK) · enabled
timeframes_json [m1,d1]
series_json     [spot] | [continuous, per_expiry]
provider_pref_json ["smartapi","vendor"]
history_years (retention target) · priority
```

**`sync_checkpoints`** — durable resume state (fixes C4).
```
watch_set_id · instrument_id · timeframe · provider
last_synced_ts        ← high-water mark actually fetched
backfilled_from       ← low-water mark (how far back we've gone)
last_run_at · status (idle|running|error) · note
UNIQUE(instrument_id, timeframe, provider)
```

**`sync_runs`** — execution audit (fixes "audit trail").
```
id · watch_set_id · instrument_id · timeframe · provider · kind (backfill|daily|repair)
window_from · window_to · rows_written · empties · error · started_at · finished_at
```

**`data_gaps`** — persistent gap registry (fixes "detect/recover gaps").
```
id · instrument_id · timeframe · gap_from · gap_to
reason (downtime|provider_empty|holiday_unknown) · status (open|filling|filled|unfillable)
detected_at · resolved_at
```

### 3.4 Quality plane

**`coverage`** — incremental per-series health (replaces the full-rescan).
```
instrument_id · timeframe · source · coverage_start · coverage_end
expected_points · actual_points · completeness · gap_count · health · last_refreshed_at
```
**`data_quality_events`** — anomalies (dupe, ohlc_violation, non_monotonic_ts, bad_expiry).

### 3.5 Which tables must NEVER depend on a broker

All of the **Identity**, **Storage**, and **Quality** planes. Brokers touch **only**
`provider_instrument_map`, `providers`, and `provider_sessions`. That isolation is the
whole game.

---

## 4. (Q2) Provider abstraction

Providers vary wildly in capability — model that explicitly. **Capability-segmented
interfaces**, not one god-interface:

```
InstrumentMasterProvider :  fetchInstruments(segment)            → InstrumentDTO[]
HistoricalCandleProvider :  fetchCandles(instrument, from, to, timeframe) → CandleDTO[]
LiveQuoteProvider        :  fetchQuote(instrument)               → QuoteDTO
LiveStreamProvider       :  subscribe(instruments, onTick)       (websocket)
OptionChainProvider      :  fetchChain(underlying, expiry)       → ChainRowDTO[]
CorporateActionProvider  :  fetchActions(instrument, from, to)   → ActionDTO[]   (future)
```

A provider implements **only the interfaces it supports** and declares a **capability
matrix**:
```
SmartAPI : InstrumentMaster ✓  HistoricalCandle ✓ (NSE/MCX, m1..d1, ~5y, key-gated)  Quote ✓
Kotak Neo: InstrumentMaster ✓  HistoricalCandle ✗  Quote ✓  Stream ✓  OptionChain ✓
Bhavcopy : HistoricalCandle ✓ (d1/EOD only)
Vendor   : HistoricalCandle ✓ (deep history, per-expiry)  ...
```

**`ProviderRegistry`** answers *"who can serve candles for MCX m1, in preference order?"*
using `watch_set.provider_pref` → `providers.priority` → capability filter. Business
logic depends on **the interface + registry**, never a concrete class. Adding a provider =
implement the interfaces it supports + register + map its tokens. **Zero changes to sync
engines or consumers.**

Every adapter **normalizes at the edge** to the canonical DTOs and translates
`instrument_id ⇄ provider_token` via `provider_instrument_map`.

---

## 5. (Q3) Data lifecycle — every stage

Per **sync unit** = `(instrument_id, timeframe, series)`:

```
1 REGISTER          watch_set row added → checkpoint initialised (empty) → instrument+map ensured
        ↓
2 BACKFILL          fill [today − history_years → today], chunked, resumable, idempotent.
                    Each window → sync_run; checkpoint.backfilled_from / last_synced_ts advance
                    ONLY for windows that actually returned data.
        ↓
3 GAP DETECTION     diff stored candles vs trading_calendar expected sessions → write data_gaps
                    (this is what today's design literally cannot do — no calendar)
        ↓
4 RESUME / REPAIR   fill open data_gaps + extend from checkpoint.last_synced_ts. Idempotent.
        ↓
5 DAILY SYNC        after close: rolling re-pull [last_synced_ts − overlap → now], upsert,
                    advance checkpoint. This is the permanent "continue the table" loop.
        ↓
6 INTRADAY (opt)    during session: append most-recent bars for near-live Lab/charts.
        ↓
7 CLOSE VALIDATION  expected bar-count for today (calendar × timeframe) vs actual → pass/fail
        ↓
8 QUALITY CHECK     OHLC sanity, monotonic ts, grid alignment, dupes → data_quality_events
        ↓
9 COVERAGE          update coverage row incrementally; alert if health != fresh
        ↓
10 ANALYTICS-READY  series marked consumable for [coverage_start, coverage_end]; gaps known
```

Every stage is **idempotent** and **re-entrant**. The checkpoint + gap registry make the
whole pipeline crash-safe: a failure leaves durable state, the next run continues exactly
where data actually ended (not where a `MAX(ts)` guess says).

---

## 6. (Q4) Historical vs Live — the confusion, resolved

There is **no "live table."** Live candles are simply the newest rows in
`market_candles`. The same idempotent pipeline writes both. Concretely:

- **How does today's candle get appended?** The **daily sync** (and optional intraday
  sync) fetches recent bars from the highest-priority `HistoricalCandleProvider` and
  upserts them. Live websockets are **not** used to build candles (principle #3); they
  feed UI + option-chain capture only.
- **How do we avoid duplicates?** `UNIQUE(instrument_id, timeframe, ts)` + upsert. One
  canonical bar, period (fixes C6). Overlapping fetches collapse onto the same key.
- **How do we resume after downtime?** `sync_checkpoints.last_synced_ts`. On restart:
  fetch `[last_synced_ts − overlap → now]`. Downtime-era gaps are caught by stage 3.
- **How do we recover missing candles?** `data_gaps` registry → repair job refetches
  exactly those windows (possibly from a *fallback* provider).
- **How do we detect gaps?** `trading_calendar` × timeframe = expected timestamps; diff
  vs stored. **This is impossible without the calendar** — the single biggest foundational
  fix.
- **Should we always overlap the last few days?** **Yes.** Overlap = `max(2 sessions,
  provider settlement lag)`. It's free insurance because upsert is idempotent.
- **Should every provider keep its own checkpoint?** **Yes** — checkpoint is keyed
  `(instrument, timeframe, provider)`. A *canonical* high-water mark per series is the max
  across providers. This lets SmartAPI and a vendor backfill the same series from both
  ends without fighting.

---

## 7. (Q5) Futures — continuous vs per-expiry, settled

**Store BOTH. Per-expiry is the source of truth; continuous is a derived product.**

- **Per-expiry contract** = its own `instruments` row (`kind=future`, `expiry_date`,
  `underlying_id`). Its candles are raw truth. Obtainable live going forward; retroactively
  only from a vendor (SmartAPI drops expired tokens — proven 2026-06-28).
- **Continuous series** = a *derived virtual instrument* (`kind=continuous_future`,
  `underlying_id`, `roll_rule`, `adjustment`). Symbol convention e.g. `CRUDEOIL!1`. Its
  candles are **built by a roll engine** by concatenating per-expiry contracts, recording
  `source_instrument_id` on every bar (full provenance).

**Roll rules** (configured per continuous instrument, so it's reproducible):
```
roll_trigger   : days_before_expiry(N) | volume_crossover | oi_crossover | first_of_month
adjustment     : none | back_adjust_ratio | back_adjust_difference
```
- `none` = raw stitch (visible jump at roll) — honest, good for execution-accurate tests.
- `back_adjust_*` = smooth series for indicator continuity — must be re-derivable on every
  new roll (so it's derived, never hand-edited).

**Database model:**
```
instruments: CRUDEOIL (underlying) ─┬─ CRUDEOIL20JUL26FUT (future, expiry)
                                     ├─ CRUDEOIL19AUG26FUT (future, expiry)
                                     └─ CRUDEOIL!1 (continuous_future, roll_rule, adjustment)
market_candles: rows for each future (raw) + rows for CRUDEOIL!1 (derived, source_instrument_id→the active contract)
```

**The SmartAPI reality:** the front-token series we get *is itself a provider-side
continuous series* with an unknown roll. Model it as a continuous instrument with
`roll_rule='provider_native'` so it's labeled honestly (fixes C2/the mislabel bug) — and
prefer building **our own** reproducible continuous from per-expiry as that data accrues.

Same model covers **NIFTY/BankNifty futures** (index futures have monthly expiry too) —
no special-casing. The current `const MCX_FUTURES` hardcode disappears (fixes C7).

---

## 8. (Q6) Option chains

- **Separate warehouse? Yes.** Different shape (strike cross-section per timestamp),
  cadence (5-min), retention (huge — needs a rollup policy), and **no historical source**
  (live-only). Forcing it into candles would be wrong.
- **Relation to candles?** By `underlying_id` + timestamp. The underlying's candle gives
  the spot/future price context for a chain snapshot; consumers join
  `(underlying_id, ts-bucket)`. They are *linked*, not *merged*.
- **Own sync engine? Yes.** Its own capture cadence, checkpoint, retention, and rollup
  (e.g. keep 5-min for N days, roll up to 15-min/EOD beyond). It shares the **provider**
  and **calendar** layers but is otherwise independent of the candle engine.

---

## 9. (Q7) Scheduler

| Job | Cadence | Mandatory | What it does |
|---|---|---|---|
| `instruments:sync` | daily pre-open | ✅ | Refresh `instruments` + `provider_instrument_map`; **register new expiries before they trade** (enables prospective per-expiry capture). |
| `feed:ensure` (sessions) | pre-open | ✅ | Warm/refresh provider sessions. |
| `market:backfill` | on-demand / queued | ✅ (per new instrument) | Stage 2 — fill history for new watch_set entries. |
| `market:sync-candles` | post-close daily | ✅ | Stage 5 — rolling re-pull over the whole watch_set. The continuation loop. |
| `market:gap-scan` | daily | ✅ | Stage 3 — calendar diff → `data_gaps`. |
| `market:gap-repair` | daily / on-demand | ✅ | Stage 4 — fill open gaps (with fallback provider). |
| `market:capture-chains` | every 5 min (session) | ✅ | Option-chain snapshots (live-only; every miss is lost forever). |
| `market:validate-close` | post-close | ✅ | Stage 7 — today-complete check, alert on fail. |
| `market:intraday-sync` | every N min (session) | optional | Stage 6 — near-live candles. |
| live websocket | session | optional | UI/alerts + tick→chain; ephemeral, never candles. |
| `market:rollup-chains` | nightly | optional | Option-chain retention/rollup. |
| `market:coverage-report` | daily | optional | Stage 9 — health dashboard + alerts. |

**Mandatory minimum** = the ✅ rows: identity stays fresh, candles continue, gaps are
found *and* repaired, chains are captured, and each close is validated.

---

## 10. (Q8) Instrument expansion by config only

Adding GOLD / SILVER / SENSEX / Forex / Crypto / Brent =
**one `watch_set` row + one backfill run.** Possible because:

1. **Adapters are token-driven and generic** — no per-symbol branches.
2. **The sync engine iterates `watch_set`** — never a hardcoded list (kills C7).
3. **The calendar resolves sessions by `exchange_segment`** — add a segment's calendar
   once, every instrument on it works.
4. **Futures use the underlying+contract+continuous model** — Gold behaves like Crude with
   no new code.
5. **Provider routing is config** (`provider_pref`) — point Crypto at a crypto provider,
   Brent at a vendor, without touching engines.

A new *asset class* (crypto/forex) may need **a new provider adapter** (one class
implementing the capability interfaces) and **a calendar** — but **zero** changes to
storage, sync, quality, or consumers.

---

## 11. (Q9) Data quality guarantees

| Guarantee | Mechanism |
|---|---|
| No duplicates | `UNIQUE(instrument_id, timeframe, ts)` + idempotent upsert; one canonical bar. |
| No overlaps | Same key — overlapping fetches collapse. |
| No missing candles | `gap-scan` (calendar diff) → `data_gaps` → `gap-repair`; `validate-close`. |
| Correct timestamps | Store one canonical TZ (**UTC**); normalize at the adapter edge; assert monotonic + grid-aligned in quality check. |
| Correct expiry | Authoritative from `instruments` (set at instrument sync), never ad-hoc parsing. |
| Correct rollover | Explicit `roll_rule`/`adjustment` on continuous instruments; `source_instrument_id` per derived bar. |
| Provider provenance | `source` (+ `source_instrument_id`) on every row; `sync_runs` log. |
| Audit trail | Append-only store + `sync_runs` + `data_quality_events` + optional `candle_revisions`. |
| Recovery after API failure | Durable `sync_checkpoints` + `data_gaps`; checkpoints advance **only** on confirmed data; idempotent retry with provider fallback. |

---

## 12. (Q10) Migration path: today → target

We already hold ~900k clean index m1 rows — don't throw them away. Phased, low-risk:

- **P0 (done 2026-06-28):** stop the bleeding — CoverageScanner OOM fixed; `--resume`
  added; mislabel + missing-foundations diagnosed and documented.
- **P1 · Identity:** ✅ **SHIPPED 2026-06-29.** `exchanges`/`exchange_segments`/`underlyings`/
  `instruments` + `provider_instrument_map` + `trading_calendar` + `providers`; candle
  `instrument_id` backfilled (additive — string column kept); `TradingCalendar` (real
  gap detection) + `MarketDataRepository` (Consumption door over `DatasetGateway`).
  `market:identity-migrate` is the idempotent bootstrap. See `P1_PLAN.md`.
- **P2 · Futures model:** add `kind`/`underlying_id`/`roll_rule`; introduce
  `continuous_future` instruments; **relabel** the mislabeled crude rows to a
  `provider_native` continuous instrument (fixes C2/C10).
- **P3 · Acquisition state:** add `watch_set`, `sync_checkpoints`, `sync_runs`,
  `data_gaps`; move the hardcoded instrument lists into `watch_set` (fixes C7); rebuild
  backfill/daily sync on top of checkpoints.
- **P4 · Provider plane:** `providers` registry + capability matrix + `ProviderRegistry`
  routing; refactor SmartAPI/Neo/Bhavcopy into capability adapters (fixes C5).
- **P5 · Quality:** `gap-scan` + `gap-repair` + `validate-close` + incremental coverage;
  consolidate the `MarketData`/`Dataset` contexts (fixes C8).
- **P6 · Roll engine + option-chain rollup:** build our own reproducible continuous series;
  chain retention policy.

Each phase is shippable and leaves the system working. Consumers (Lab/backtest) keep
reading `market_candles` throughout — only its key gains an FK.

---

## 13. What this buys us

A platform that is **provider-agnostic** (swap SmartAPI→Dhan→Polygon with an adapter),
**self-healing** (checkpoints + gaps + repair), **verifiable** (calendar + quality + audit),
**correct for futures** (per-expiry truth + reproducible continuous), and **expandable by
config** (Gold/Silver/Sensex/Crypto with no engine changes). It is designed to run for
years regardless of which broker or data vendor we use — which is the stated objective.

> Decisions are tracked in `03_OPEN_DECISIONS.md`. **Locked 2026-06-28 (CTO):**
> D1 spot-only · D7 UTC · D8 one canonical bar · D9 provider-native continuous now ·
> D10 calendar bootstrap + curated holidays. P1 approved — see `P1_PLAN.md`.

---

## 14. Layer model refinement (2026-06-28 CTO review)

The four planes became **five layers** — a **Consumption** layer was added, and Identity +
Provider were enriched. Verdicts and the evolved model live in `P1_PLAN.md §A–B`; in short:

- **Consumption layer (adopted):** every feature (Lab, Replay, Journal, Charts, AI, Scanner,
  backtest, MFE/MAE, MSC, public API) reads **only** through `MarketDataRepository` — never a
  provider. One seam, enforced.
- **Identity enriched (adopted):** `exchanges → exchange_segments → underlyings → instruments`.
  "Contract" = a dated/strike **Instrument subtype**, not a table. "Relationship" = `underlying_id`
  FK now, a graph table deferred to P6.
- **Provider as a bounded context (adopted; tables staged):** `app/Domain/MarketData/Provider/`
  with `providers` + `provider_instrument_map` now; capabilities/health/rate-limits as JSON until
  routing consumes them at P4.

---

## 15. Future evolution point — Market Data Catalog (NOT P1)

> Logged 2026-06-28 (CTO). A future capability, explicitly **not** in P1. It is a
> *Consumption-layer* read surface over the Quality + Acquisition planes — pure
> derive-on-read, no new source data.

An **operational, single-pane view of the whole platform** — "is our market data healthy?"
at a glance. Reads existing planes; stores nothing new. Surfaces, per instrument × timeframe:

| Field | Source plane |
|---|---|
| Provider availability | Provider (`providers.status`, health) |
| Coverage period (start → end) | Quality (`coverage`) |
| Data health (fresh/stale/partial) | Quality (`coverage.health`) |
| Sync policy (timeframes, providers, cadence) | Acquisition (`watch_set`) |
| Gap status (open/filling/unfillable) | Acquisition (`data_gaps`) |
| Last successful synchronization | Acquisition (`sync_checkpoints` / `sync_runs`) |
| Historical completeness (%) | Quality (`coverage.completeness`) |

**Prerequisites:** the Acquisition + Quality planes (P3–P5) must exist first — the catalog
is their natural dashboard. Build it once there is real sync state and coverage to display;
until then it has nothing to show. Sequenced **after P5**, alongside or before the roll
engine (P6).
