# TradeGenome — Database Design

## 1. Design Principles

- **BigInt auto-increment** primary keys (Laravel convention) — UUID overhead is unnecessary at current scale; migration path documented below if needed.
- **Denormalized `user_id`** on hot-path tables (`strategy_executions`, `execution_groups`) to avoid multi-join user scoping.
- **Decimal(20,8)** for all price/quantity fields — supports sub-penny crypto precision and large MCX lot values.
- **String-backed enums** stored as short VARCHAR columns (e.g., `status VARCHAR(16)`) for readability and indexability.
- **Soft deletes deferred** — not used initially to avoid query complexity; `archived_at` on `strategies` serves as a logical soft delete.
- **Laravel conventions** throughout: `created_at`, `updated_at` timestamps, `snake_case` column names, foreign key naming via `{table}_id`.

---

## 2. Core Entities

```mermaid
erDiagram
    users ||--o{ strategies : owns
    strategies ||--o{ strategy_versions : "has versions"
    strategy_versions ||--o{ strategy_executions : "executed as"
    strategy_versions ||--o{ execution_groups : "grouped by"
    users ||--o{ execution_groups : owns
    execution_groups ||--o{ strategy_executions : contains
    users ||--o{ strategy_executions : owns
    strategy_executions ||--o{ trade_legs : "filled via"
    strategy_executions ||--o| journal_entries : "journaled in"
    strategy_executions ||--o| execution_reviews : "reviewed in"
    execution_reviews ||--o{ execution_review_versions : "versioned scores"
    strategy_executions ||--o{ behavioral_signals : "signaled by"
    strategy_executions ||--o{ ai_insights : "analyzed by"
    users ||--o{ trades : "legacy trades"
    trades ||--o{ trade_screenshots : screenshots
```

---

## 3. Table Definitions

### `users`

Standard Laravel users table.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | Auto-increment |
| `name` | varchar(255) | |
| `email` | varchar(255) | Unique |
| `email_verified_at` | timestamp | Nullable |
| `password` | varchar(255) | Hashed |
| `remember_token` | varchar(100) | |
| `created_at` / `updated_at` | timestamps | |

---

### `strategies`

A named trading strategy owned by a user.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | CASCADE on delete |
| `name` | varchar(255) | |
| `description` | text | Nullable |
| `archived_at` | timestamp | Nullable — logical soft delete |
| `created_at` / `updated_at` | timestamps | |

---

### `strategy_versions`

Immutable versioned snapshots of a strategy's rules.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `strategy_id` | bigint FK → strategies | CASCADE on delete |
| `version_number` | unsigned int | Sequential per strategy |
| `entry_rules` | text | Nullable — free-text entry conditions |
| `exit_rules` | text | Nullable — free-text exit conditions |
| `risk_rules` | text | Nullable — free-text risk management rules |
| `timeframe` | varchar(8) | Nullable — e.g., 5m, 1h, 1d, 1w |
| `markets` | JSON | Nullable — array of markets this version targets |
| `is_active` | boolean | Only one active per strategy |
| `effective_from` | timestamp | Nullable — when this version became effective |
| `notes` | text | Nullable — changelog |
| `created_at` / `updated_at` | timestamps | |

**Indexes:** `strategy_id`, composite `(strategy_id, is_active)`

---

### `strategy_executions` ⭐ Central Table

The core entity — represents a single trade idea from plan through execution to close.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | Denormalized for fast scoping |
| `strategy_version_id` | bigint FK → strategy_versions | Which version was being followed |
| `execution_group_id` | bigint FK → execution_groups | Nullable — batch grouping |
| `symbol` | varchar(32) | e.g., NIFTY, CRUDEOIL, BTC |
| `market` | varchar(16) | Enum: mcx, nse, bse, crypto, forex, us |
| `direction` | varchar(8) | Enum: long, short |
| `session_type` | varchar(16) | Nullable enum: pre_market, regular, post_market, overnight, weekend |
| `market_regime` | varchar(16) | Nullable enum: trending, ranging, volatile, breakout, consolidating |
| `execution_environment` | varchar(16) | Enum: live, paper, backtest (default: live) |
| `backtest_run_id` | unsigned bigint | Nullable — FK added in Phase 6 |
| `planned_quantity` | decimal(20,8) | Nullable — intended size |
| `planned_entry` | decimal(20,8) | Nullable — intended entry price |
| `planned_stop` | decimal(20,8) | Nullable — stop-loss level |
| `planned_target` | decimal(20,8) | Nullable — target price |
| `realized_pnl` | decimal(20,8) | Nullable — computed at close |
| `realized_r` | decimal(8,2) | Nullable — R-multiple |
| `status` | varchar(16) | Enum: planned, open, closed, cancelled, abandoned |
| `planned_at` | timestamp | When the idea was formed |
| `opened_at` | timestamp | Nullable — when first leg filled |
| `closed_at` | timestamp | Nullable — when position closed |
| `created_at` / `updated_at` | timestamps | |

**Indexes:**
- `(user_id, status)` — dashboard queries
- `(user_id, opened_at)` — chronological listing
- `(user_id, execution_environment, status)` — filtered views
- `strategy_version_id` — strategy performance aggregation
- `symbol` — per-instrument analytics
- `backtest_run_id` — future backtest grouping

---

### `execution_groups`

Groups related executions into a single decision batch.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | CASCADE on delete |
| `strategy_version_id` | bigint FK → strategy_versions | CASCADE on delete |
| `label` | varchar(120) | Nullable — e.g., "Morning breakout batch" |
| `notes` | text | Nullable |
| `decided_at` | timestamp | When the group decision was made |
| `created_at` / `updated_at` | timestamps | |

**Indexes:** `(user_id, decided_at)`, `strategy_version_id`

---

### `trade_legs`

Individual fills/orders within an execution.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `strategy_execution_id` | bigint FK → strategy_executions | CASCADE on delete |
| `kind` | varchar(16) | Enum: entry, add, partial_exit, exit, stop_hit, target_hit |
| `side` | varchar(4) | Enum: buy, sell |
| `quantity` | decimal(20,8) | Lots/units filled |
| `price` | decimal(20,8) | Execution price |
| `fees` | decimal(20,8) | Nullable — commissions + taxes |
| `executed_at` | timestamp | |
| `broker_order_id` | varchar(64) | Nullable — for future broker API linking |
| `notes` | text | Nullable |
| `created_at` / `updated_at` | timestamps | |

**Indexes:** `strategy_execution_id` (ordered by `executed_at`)

---

### `journal_entries`

Free-text reflections linked to strategy executions (or execution groups).

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `strategy_execution_id` | bigint FK → strategy_executions | Unique — one journal per execution; repointed from trades via migration 2026_05_10_120002 |
| `execution_group_id` | bigint FK → execution_groups | Nullable — group-level journal entry (added via migration 2026_05_10_111934) |
| `setup_type` | varchar(32) | Nullable — enum: breakout, retest, reversal, etc. |
| `confidence_rating` | tinyint | Nullable — 1–5 |
| `emotion_before` | varchar(16) | Nullable — enum from EmotionState |
| `emotion_after` | varchar(16) | Nullable — enum from EmotionState |
| `execution_notes` | text | Nullable — free text |
| `mistakes` | text | Nullable — what went wrong |
| `lessons` | text | Nullable — lessons learned |
| `created_at` / `updated_at` | timestamps | |

---

### `ai_insights`

AI-generated analysis results attached to executions.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `strategy_execution_id` | bigint FK → strategy_executions | CASCADE on delete |
| `analysis_type` | varchar(32) | e.g., mistake_detection, behavioral_score |
| `model` | varchar(64) | LLM model identifier |
| `prompt_version` | varchar(16) | Versioned prompt tracking |
| `response` | JSON | Structured AI output |
| `confidence` | decimal(4,2) | 0.00–1.00 |
| `cost_usd` | decimal(8,4) | API cost tracking |
| `generated_at` | timestamp | |
| `created_at` / `updated_at` | timestamps | |

---

### `execution_reviews`

Post-close self-assessment header linked to a strategy execution.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | CASCADE on delete |
| `strategy_execution_id` | bigint FK → strategy_executions | Unique — one review per execution |
| `strategy_version_id` | bigint FK → strategy_versions | Which strategy version was active |
| `journal_entry_id` | bigint FK → journal_entries | Nullable — linked reflection |
| `current_version_id` | bigint FK → execution_review_versions | Nullable — points to latest score version |
| `status` | varchar(16) | Enum: draft, submitted, revised |
| `first_submitted_at` | timestamp | Nullable |
| `last_submitted_at` | timestamp | Nullable |
| `created_at` / `updated_at` | timestamps | |

**Indexes:** `(user_id, status)`, `strategy_execution_id` (unique)

---

### `execution_review_versions`

Immutable versioned snapshots of review scores.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `execution_review_id` | bigint FK → execution_reviews | CASCADE on delete |
| `version_number` | unsigned int | Sequential per review |
| `followed_plan` | varchar(8) | Enum: yes, partial, no |
| `would_repeat_setup` | varchar(8) | Enum: yes, no, maybe |
| `confidence_before` | tinyint | 1–10 |
| `confidence_after` | tinyint | 1–10 |
| `execution_quality_score` | tinyint | 1–10 |
| `discipline_score` | tinyint | 1–10 |
| `dominant_emotion` | varchar(32) | Enum from ReviewEmotion |
| `emotion_intensity` | tinyint | 1–10 |
| `biggest_mistake_type` | varchar(32) | Nullable enum |
| `biggest_strength_type` | varchar(32) | Nullable enum |
| `signal_responses` | JSON | Nullable — responses to detected signals |
| `biggest_mistake` | text | Nullable — free text |
| `biggest_strength` | text | Nullable — free text |
| `lesson_learned` | text | Nullable |
| `improvement_intent` | text | Nullable — what to do differently |
| `freeform_reflection` | text | Nullable — open-ended |
| `created_at` / `updated_at` | timestamps | |

**Index:** `execution_review_id` (ordered by version_number)

---

### `behavioral_signals`

Detected trading behavioral patterns.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | Denormalized for fast scoping |
| `strategy_execution_id` | bigint FK → strategy_executions | Nullable |
| `execution_group_id` | bigint FK → execution_groups | Nullable |
| `strategy_version_id` | bigint FK → strategy_versions | Nullable |
| `journal_entry_id` | bigint FK → journal_entries | Nullable |
| `type` | varchar(64) | Signal type identifier |
| `tier` | varchar(32) | Enum: critical, major, minor, info |
| `category` | varchar(32) | Enum: position_sizing, risk_management, etc. |
| `source` | varchar(32) | Enum: rule_engine, llm, hybrid, manual |
| `detection_mode` | varchar(32) | Enum: reactive, proactive |
| `status` | varchar(32) | Enum: active, confirmed, rejected, superseded, dismissed |
| `confidence` | decimal(5,2) | 0.00–1.00 |
| `severity` | varchar(16) | Nullable — critical, high, medium, low, info |
| `evidence` | JSON | Structured data supporting the signal |
| `artifact_hash` | varchar(64) | Nullable — deduplication hash |
| `rule_key` | varchar(96) | Nullable — which rule detected this |
| `rule_version` | varchar(16) | Nullable |
| `detected_at` | timestamp | |
| `confirmed_at` | timestamp | Nullable |
| `rejected_at` | timestamp | Nullable |
| `superseded_at` | timestamp | Nullable |
| `created_at` / `updated_at` | timestamps | |

**Indexes:** `(user_id, type, detected_at)`, `(strategy_execution_id, type)`, `(strategy_version_id, type)`, `(status, detected_at)`, `(strategy_execution_id, rule_key, rule_version)`

---

### `trade_screenshots`

Chart screenshot uploads.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `trade_id` | bigint FK → trades | Legacy attachment |
| `path` | varchar(255) | Disk storage path |
| `caption` | varchar(255) | Nullable |
| `created_at` / `updated_at` | timestamps | |

---

### `trades` (Legacy — Deprecated)

Flat trade log from Phase 1. Being replaced by the `strategy_executions` + `trade_legs` model.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | bigint FK → users | |
| `symbol` | varchar(32) | |
| `market` | varchar(16) | |
| `side` | varchar(4) | buy/sell |
| `quantity` | decimal(20,8) | |
| `entry_price` | decimal(20,8) | |
| `exit_price` | decimal(20,8) | Nullable |
| `stop_loss` | decimal(20,8) | Nullable |
| `take_profit` | decimal(20,8) | Nullable |
| `pnl` | decimal(20,8) | Nullable |
| `status` | varchar(16) | open/closed/cancelled |
| `opened_at` / `closed_at` | timestamps | |
| `notes` | text | Nullable |
| `created_at` / `updated_at` | timestamps | |

---

## 4. UUID vs BigInt Decision

**Decision: BigInt auto-increment (current)**

| Factor | BigInt | UUID |
|---|---|---|
| Index size | Smaller, faster | 4× larger |
| Join performance | Better | Slower |
| URL exposure | Sequential (predictable) | Non-guessable |
| Multi-database merge | Collision risk | Safe |
| Current need | ✅ Sufficient | Overkill |

**Migration path if needed:** Add a `uuid` column with unique index alongside `id`; expose `uuid` in URLs while keeping `id` for internal joins.

---

## 5. Performance Optimization Strategy

### Current Indexes
- All foreign keys are indexed
- Composite indexes on hot-path queries: `(user_id, status)`, `(user_id, opened_at)`, `(user_id, execution_environment, status)`
- Single-column indexes on `symbol`, `backtest_run_id`

### Future Recommendations
- **Covering indexes** for dashboard aggregation queries once query patterns stabilize
- **MySQL partitioning** on `strategy_executions` by `RANGE(YEAR(planned_at))` when table exceeds 1M rows
- **Read replicas** for analytics/AI queries to isolate from write path
- **Redis caching** for dashboard aggregate stats (invalidated on execution close)
- **Materialized summary tables** for per-strategy, per-month aggregate metrics

---

## 6. Future Schema Extensions

| Feature | Schema Addition |
|---|---|
| **Backtesting** | `backtest_runs` table; FK from `strategy_executions.backtest_run_id` |
| **Multi-broker** | `broker_accounts` table; FK on `trade_legs.broker_account_id` |
| **Audit logging** | `audit_logs` table with polymorphic `auditable_type/id`, `action`, `old_values`, `new_values` |
| **Subscriptions** | `subscriptions`, `plans`, `invoices` tables (via Laravel Cashier) |
| **Analytics warehouse** | ETL pipeline to BigQuery/ClickHouse for heavy analytics; source tables remain in MySQL |