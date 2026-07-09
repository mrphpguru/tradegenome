# 10 · Data Model & Persistence

> The concrete persistence contract. An engineer should be able to write every migration and JSON
> validator for V1 from this doc alone. Aligns with `docs/DATABASE_DESIGN.md` conventions
> (snake_case, `bigIncrements` PK, FK indexes, nullable-by-default for additive columns).
>
> **Scope of new persistence in V1:** exactly **one additive column** on an existing table plus
> **one new table**. Everything else rides existing tables and JSON. This is deliberate (ADR-006,
> ADR-007).

## 1 · Persistence inventory

| Store | Kind | Owner | New in V1? |
|---|---|---|---|
| `strategy_definitions` | existing table | Validation | **+1 column** (`cloned_from_id`) |
| `strategy_definitions.metadata_json.library` | existing JSON column, new key | Validation/Library | JSON contract (no schema change) |
| `strategy_theses` | existing table | Validation | unchanged (clone writes a new row) |
| `reference_backtests` | **new table** | Validation/Library | **yes** (Phase B) |
| `workflow_events` | existing table | Workflow | +1 allowlisted event type (optional) |

No table stores `tier` (ADR-003) or authored performance (ADR-005).

## 2 · `strategy_definitions` — the additive column

The only V1 schema change to an existing table. Provenance for Clone (ADR-002, 03 §3).

```
// migration: add_cloned_from_id_to_strategy_definitions
$table->foreignId('cloned_from_id')
      ->nullable()
      ->after('created_by')
      ->constrained('strategy_definitions')
      ->nullOnDelete();          // retiring a house entry never orphans user clones
$table->index('cloned_from_id'); // "N traders started from this" (derive-on-read, V2)
```

| Column | Type | Null | Notes |
|---|---|---|---|
| `cloned_from_id` | `bigint unsigned` FK → `strategy_definitions.id` | yes | set on clones; `null` for house entries and hand-authored strategies |

**No other columns are added.** `family`, tier inputs, and all content live in `metadata_json`
(§4). The existing columns used by the Library are unchanged: `created_by` (null = house),
`influencer_id`, `name`, `instrument_scope` (json array), `timeframe`, `style` (enum),
`ruleset` (json), `process_json` (json), `position_plan` (json), `status` (enum), `metadata_json`
(json).

### 2.1 House vs user rows (the catalog scope)

- **House catalog entry:** `created_by IS NULL`, `metadata_json.library` present.
- **User strategy (incl. clones):** `created_by = user.id`; clones additionally have
  `cloned_from_id` set.

The catalog query (§5) reads `created_by IS NULL AND metadata_json.library IS NOT NULL`.

## 3 · `reference_backtests` — new table (Phase B)

Computed evidence for Verified entries (ADR-004, 08). House-shared (not per-user), so it is a real
table, not a derive-on-read user surface — the per-user derive-on-read invariant governs a different
context and is not violated here.

```
// migration: create_reference_backtests_table
$table->bigIncrements('id');
$table->foreignId('strategy_definition_id')->constrained()->cascadeOnDelete();
$table->string('instrument');            // e.g. NIFTY
$table->string('granularity', 8);        // e.g. m5  (matches Dataset\Enums\Granularity->value)
$table->date('window_from');
$table->date('window_to');
$table->unsignedInteger('candles_count');
$table->unsignedInteger('trades');
$table->json('metrics');                 // see §3.1 — the computed figures
$table->string('engine_version');        // provenance: which engine produced this
$table->string('band_config_version')->nullable(); // if the run consumed calibrated bands
$table->timestamp('computed_at');
$table->timestamps();

$table->unique(['strategy_definition_id', 'instrument', 'granularity'], 'ref_bt_strategy_scope_unique');
$table->index('strategy_definition_id');
```

| Column | Type | Notes |
|---|---|---|
| `strategy_definition_id` | FK, cascade delete | one strategy → its reference runs |
| `instrument`, `granularity` | string | the scope the run was computed on |
| `window_from` / `window_to` | date | the historical window used (provenance) |
| `candles_count` | uint | provenance for the label |
| `trades` | uint | the ≥N-trade gate reads this (08) |
| `metrics` | json | computed figures (§3.1) |
| `engine_version` / `band_config_version` | string | reproducibility + recompute triggers |
| `computed_at` | timestamp | staleness checks |

**Uniqueness:** one current reference run per `(strategy, instrument, granularity)`. Recompute
**replaces** the row (updateOrCreate on that key) — history of reference runs is not retained in V1
(a `reference_backtest_runs` history table is a V2 concern if ever needed).

### 3.1 `metrics` JSON contract

Descriptive, computed figures only (no derived "grade"):

```
{
  "win_rate": 0.62,            // fraction [0,1]; render as %, truncated per bcmath rule
  "profit_factor": 1.41,
  "max_drawdown_pct": 8.1,
  "avg_rr": 1.78,
  "net_return_pct": 14.2
}
```

Values are produced by the existing backtest/capital engine; the Library does not compute them
itself. Truncation (not rounding) follows the house bcmath invariant when displayed.

## 4 · The `metadata_json.library` JSON contract

`LibraryProfile` (01) serialized under one key on `StrategyDefinition.metadata_json`. Validated at
**seed time** (the single writer, ADR-007) and rendered read-only. This is a *contract*, not a
migration — `metadata_json` already exists and is cast to `array`.

### 4.1 Shape (authoritative)

```
metadata_json: {
  "claim":  <existing — kept as-is>,          // string | {metric,min,max}
  "thesis": { "summary", "best", "worst" },    // existing — kept populated for the Lab Detail page
  "library": {
     "schema_version": 1,                       // required
     "family": "systematic_single",             // required — ExecutionFamily id (02); the ONLY exec link
     "category": "Trend Following",             // required (controlled vocab, 01 §3.2)
     "difficulty": "intermediate",              // required
     "overview": { "summary": "...", "market_logic": "...", "best_conditions": "...",
                   "worst_conditions": "...", "edge_type": "trend_persistence" },
     "applicability": { "markets": [...], "instruments": [...], "styles": [...],
                        "timeframes": {"primary":"m5","secondary":[],"confirmation":[]},
                        "regimes": {"works":[...],"avoid":[...]}, "sessions":[...] },
     "method": { "required_indicators":[...], "required_price_action":[...], "setup_rules":[...],
                 "entry_rules":{"long":[...],"short":[...]}, "confirmation_rules":[...],
                 "filters_avoid_if":[...], "entry_type":"stop", "exit_type":"signal" },
     "risk": { "position_sizing":"...", "stop_model":"structure", "stop_loss":"...",
               "target_model":"rr", "target":"...", "trade_management":[...], "exit_rules":[...],
               "reentry":"...", "risk_management":"..." },
     "expectation": { "what_good_looks_like":"...", "common_mistakes":[...],
                      "when_it_fails":"...", "when_it_shines":"..." },
     "examples": [ {"title":"...","kind":"winning|losing|no_trade","note":"...","image_ref":null} ],
     "relationships": { "similar":[...], "opposite":[...], "advanced_version":null,
                        "simplified_version":null },
     "tags": ["ema","trend","intraday"],
     "provenance": { "research_sources":[...], "authored_by":"house", "last_reviewed":"2026-07-03" }
  }
}
```

### 4.2 Required vs optional

- **Required:** `schema_version`, `family`, `category`, `difficulty`, `overview.summary`. An entry
  with only these renders a valid (thin) detail page (01 §6).
- **Optional:** everything else; empty sections are skipped silently on render (05 §3).

### 4.3 Controlled-vocabulary fields (validated at seed, 01 §3.2)

These must draw from fixed enums/registries or seed validation fails:

| Field | Vocabulary |
|---|---|
| `family` | `ExecutionFamily` enum (02) |
| `category` | fixed category list (constant) |
| `difficulty` | `beginner \| intermediate \| advanced` |
| `overview.edge_type` | existing `EdgeThesis` enum values |
| `applicability.regimes.works/avoid` | existing `Regime` enum values |
| `method.entry_type` | `market \| limit \| stop` |
| `method.exit_type` | `target \| stop \| trailing \| time \| signal` |
| `risk.stop_model` / `risk.target_model` | `fixed \| atr \| structure \| rr \| points \| pct` |
| `required_indicators` | indicator registry (`ema,sma,rsi,vwap,atr` + future) |

### 4.4 Validation

A `LibraryProfileValidator` (invoked by the seeder, 11) asserts: required keys present,
`schema_version` known, controlled-vocab fields in range, and the **content lint** (ADR-005) — no
forbidden vocabulary, no numeric performance claims in prose strings. A failure aborts the seed for
that entry (fail-closed) with a precise message.

## 5 · The catalog query & indexing

`CatalogQuery` (read model, 12) is the only place the catalog is read. Base query:

```
StrategyDefinition::query()
  ->whereNull('created_by')                                  // house entries
  ->whereNotNull(DB::raw("JSON_EXTRACT(metadata_json,'$.library')"))
  ->orderBy('name')
```

- Filtering by `category`, `family`, `difficulty`, `markets`, `regimes`, `tags` reads
  `metadata_json.library.*`. At ~330 entries this is a small, fully-scannable set — **no JSON
  functional index is required for V1** (NFR, 16). If the set grows large, add a generated column +
  index on the hot filters (`family`, `category`) as a later optimization; not now.
- `tier` is **not** a filter at the DB layer (it is computed, ADR-003). The "Deployable only" toggle
  filters the resolved rows in memory after `CapabilityResolver` runs. At this scale that is
  correct and cheap; revisit only if the catalog reaches thousands.

## 6 · Reads that stay derive-on-read (no new storage)

- **Tier** — computed by `CapabilityResolver` per read (ADR-003).
- **"Most cloned / trending"** analytics (06 item 3) — derived from `cloned_from_id` +
  `workflow_events`, not a stored counter.
- **Reference-backtest freshness/staleness** — computed by comparing `engine_version` /
  `band_config_version` / `computed_at` against current (08), not a stored flag.

## 7 · Workflow event (optional, 03 §7)

If adopted: add `'strategy.cloned_from_library'` to the `WorkflowEventRecorder::EVENTS` allowlist
(house invariant — unknown types are dropped). `subject_type` uses the logical alias `'strategy'`
(never the FQN). Context: `{ from: <house_id>, family: <family> }`. This is the seam for clone
analytics (06 item 3); recommended but not required for the MVP.

## 8 · Migration order & reversibility

1. `add_cloned_from_id_to_strategy_definitions` — additive, reversible (`dropConstrainedForeignId`).
2. `create_reference_backtests_table` — Phase B; can land with P4, not required for P1–P3.

Both are additive and independently deployable. No backfill is required: existing strategies simply
have `cloned_from_id = null` and no `metadata_json.library` (so they are not house catalog entries).
