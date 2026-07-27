---
name: tradegenome
description: Use when working on the TradeGenome trading intelligence platform — a Laravel 12 + Livewire 3 monolith with Domain-Driven Design. Covers DDD conventions, Execution lifecycle state machine, repository pattern, behavioral signal detection, and review system.
---

# TradeGenome — opencode Skill

## Project Overview

TradeGenome is an AI-powered trading intelligence platform for retail/semi-professional traders. It transforms raw trading activity into a personalized "trading DNA" using strategy versioning, structured execution lifecycle tracking, trade journaling, behavioral signal detection, and planned AI-driven analysis.

**Tech Stack:** Laravel 13, PHP 8.3+, Livewire 3 + Volt 1.7, AdminLTE 3, SQLite (dev) / MySQL 8 (prod), Vite + Tailwind CSS, bcmath for decimal-safe math.

**Key packages:** `livewire/livewire` ^3.6.4, `livewire/volt` ^1.7.0, `jeroennoten/laravel-adminlte` ^3.16, `laravel/breeze` ^2.4 (auth scaffolding).

---

## Directory Structure

```
app/
├── Domain/               # 8 bounded contexts (DDD)
│   ├── Strategy/         # Named strategies with versioned rule sets
│   ├── Execution/        # Core trade lifecycle (plan→open→legs→close)
│   ├── Trades/           # Legacy flat trade log (being deprecated)
│   ├── Review/           # Post-execution review with versioned scores
│   ├── Journal/          # Free-text journal entries per execution
│   ├── Media/            # Chart screenshot uploads
│   ├── Behavior/         # Behavioral signal detection engine
│   ├── AI/               # AI insight data model (engine pending)
│   └── Identity/         # User identity (scaffolded)
├── Http/Controllers/     # Minimal (auth verification only)
├── Livewire/             # 23 reactive components (Dashboard, Workspace, Strategies, Executions, Trades, Journal, Media, Auth)
├── Models/               # User (framework-level)
├── Policies/             # 4 authorization policies
├── Providers/            # App, DomainServiceProvider, Volt, AI (scaffolded)
└── View/Components/      # Blade components (GuestLayout + anonymous components)
```

Each domain context follows a hexagonal structure:
```
Domain/<Context>/
├── Actions/          # Single-responsibility invokable commands
├── DTOs/             # Immutable readonly Data Transfer Objects
├── Enums/            # PHP 8.1+ string-backed enums
├── Events/           # Domain events (scaffolded)
├── Exceptions/       # Domain-specific exception types
├── Jobs/             # Queued jobs (scaffolded)
├── Listeners/        # Event listeners (scaffolded)
├── Models/           # Eloquent ORM models
├── Repositories/     # Contracts (interfaces) + Eloquent implementations
├── Services/         # Orchestration services composing Actions + Repositories
├── StateMachines/    # State transition guards (Execution domain)
└── Support/          # Pure helper utilities (PnL calculators, metrics)
```

---

## Domain Contexts

### Strategy
- **Models:** `Strategy`, `StrategyVersion`
- **Actions:** `CreateStrategyAction`, `PublishVersionAction`
- **Service:** `StrategyService`
- **Repositories:** `StrategyRepository`, `StrategyVersionRepository`
- **Livewire:** `StrategyIndex`, `StrategyForm`, `PublishVersionForm`, `QuickTradeForm`
- Strategies have a logical soft delete via `archived_at`. Versions are immutable snapshots with sequential numbering.

### Execution (Core)
- **Models:** `StrategyExecution`, `ExecutionGroup`, `TradeLeg`
- **Actions:** `PlanExecutionAction`, `OpenExecutionAction`, `AddLegAction`, `CloseExecutionAction`, `CancelExecutionAction`, `AbandonExecutionAction`, `RecordTradeAction`, `CreateExecutionGroupAction`, `UpdateExecutionGroupNotesAction`, `CancelGroupPlannedExecutionsAction`
- **Services:** `ExecutionService`, `ExecutionGroupService`, `ExecutionLifecycleOrchestrator`
- **Support:** `PnlCalculator`, `PositionMath`, `ExecutionGroupMetrics`
- **Metrics:** `ExecutionMetricsCalculator`, `LegMatchingEngine` (FIFO-based lot matching)
- **StateMachine:** `ExecutionStateMachine`
- **Repositories:** `StrategyExecutionRepository`, `TradeLegRepository`, `ExecutionGroupRepository`
- **Livewire:** `ExecutionIndex`, `PlanExecutionForm`, `OpenExecutionForm`, `CloseExecutionForm`, `AddLinkedExecutionForm`, `CloseGroupForm`

#### Execution State Machine
```
planned ──open()──► open ──addLeg()──► open
   │                  │
   ▼                  ├──close()──► closed
cancelled             │
   ▲                  └──abandon()──► abandoned
   │
abandoned
```
Every status mutation calls `assertCanXxx()` first, throws `InvalidExecutionStateTransition` on violation.

#### Lifecycle Orchestrator
`ExecutionLifecycleOrchestrator::replay()` runs after every state mutation:
1. Recalculates metrics from legs (`ExecutionMetricsCalculator`)
2. Persists realized P&L and R-multiple at close
3. Runs behavioral signal detection (`BehavioralSignalDetector`)
4. Creates draft `ExecutionReview` when execution closes
5. Synchronizes detected signals to DB

### Trades (Legacy — Being Deprecated)
- **Model:** `Trade`
- **Actions:** `CreateTradeAction`, `ClosePositionAction`, `CancelTradeAction`
- **Service:** `TradeService`
- **Repository:** `TradeRepository`
- **Livewire:** `TradeIndex`, `TradeForm`, `CloseTradeForm`
- Being replaced by Execution lifecycle. Phase 5 will handle the cutover.

### Review
- **Models:** `ExecutionReview`, `ExecutionReviewVersion`
- **Actions:** `CreateDraftExecutionReviewAction`, `SubmitExecutionReviewAction`
- **DTO:** `ExecutionReviewData`
- Statuses: `draft → submitted → revised` (immutable versioned audit trail)

### Journal
- **Model:** `JournalEntry`
- **Action:** `UpsertJournalEntryAction`
- **Service:** `JournalEntryService`
- **Repository:** `JournalEntryRepository`
- **Livewire:** `JournalEntryForm`

### Media
- **Model:** `TradeScreenshot`
- **Actions:** `UploadTradeScreenshotAction`, `DeleteTradeScreenshotAction`
- **Service:** `TradeScreenshotService`
- **Livewire:** `TradeScreenshotUploader`

### Behavior
- **Model:** `BehavioralSignal`
- **Services:** `BehavioralSignalDetector`, `GeneratedBehavioralSignalSynchronizer`, `SignalDetectionContext`
- 11 enums for signal types, tiers, categories, sources, detection modes, status, severity
- Detection engine triggers during `ExecutionLifecycleOrchestrator::replay()`

### AI (Planned — Scaffolded)
- **Model:** `AiInsight`
- Engine not yet built (planned FastAPI sidecar).
- Bindings in `AIServiceProvider` (scaffolded).

---

## Livewire Components (23 total)

| Component | Route/View | Purpose |
|---|---|---|
| `DashboardOverview` | `/admin/dashboard` | Aggregated P&L stats, win rate, recent executions |
| `TraderWorkspace` | `/admin/workspace` | Hub showing active/planned/needs-review counts |
| `ActiveExecutionsPanel` | Workspace | Active trades list |
| `PlannedExecutionsPanel` | Workspace | Planned trades list |
| `NeedsReviewPanel` | Workspace | Trades needing post-close review |
| `RecentLessonsPanel` | Workspace | Recent lessons learned |
| `StrategyIndex` | `/admin/strategies` | Strategy list with aggregated stats |
| `StrategyForm` | `/admin/strategies/create` | Create a strategy + publish v1 |
| `PublishVersionForm` | Strategy show page | Publish new version |
| `QuickTradeForm` | Strategy show page | One-form trade entry |
| `ExecutionIndex` | `/admin/executions` | Paginated, filterable execution list |
| `PlanExecutionForm` | `/admin/executions/create` | Plan execution |
| `OpenExecutionForm` | Execution show | Open planned execution with entry leg |
| `CloseExecutionForm` | Execution show | Close open execution |
| `AddLinkedExecutionForm` | Execution show | Add sibling execution in same group |
| `CloseGroupForm` | Group show | Batch-close all open in a group |
| `TradeIndex` | `/admin/trades` | Legacy trades list |
| `TradeForm` | `/admin/trades/create` | Create legacy trade |
| `CloseTradeForm` | Trade show | Close/cancel legacy trade |
| `JournalEntryForm` | Execution/trade show | Create/edit journal entry |
| `TradeScreenshotUploader` | Trade show | Upload/delete chart screenshots |
| `LoginForm` | `/login` | Login form |
| `Logout` | POST `/logout` | Logout action |

Plus Volt-based auth pages: register, login, forgot-password, reset-password, verify-email, confirm-password.

---

## Routes

| Route | Auth | Purpose |
|---|---|---|
| `/` | Public | Welcome page |
| `/admin/dashboard` | Verified | Dashboard |
| `/admin/workspace` | Verified | Trader workspace |
| `/admin/profile` | Auth | Profile page |
| `/admin/trades/*` | Verified | Legacy trades (CRUD) |
| `/admin/strategies/*` | Verified | Strategy management (CRUD) |
| `/admin/executions/*` | Verified | Execution lifecycle (CRUD) |
| `/admin/groups/{group}` | Verified | Execution group detail |
| `/logout` | Auth | Logout (POST) |
| Auth routes (Volt) | Guest | register, login, forgot-password, reset-password, verify-email, confirm-password |

---

## Database Schema (19 migrations)

### Core Tables
| Table | Purpose | Key columns |
|---|---|---|
| `users` | Auth | id, name, email, password |
| `strategies` | Named strategies | id, user_id, name (unique per user), description, archived_at |
| `strategy_versions` | Versioned rule sets | id, strategy_id, version_number, entry_rules, exit_rules, risk_rules, timeframe, markets (JSON), is_active, effective_from |
| `strategy_executions` | ⭐ Central trade lifecycle | id, user_id, strategy_version_id, execution_group_id, symbol, market, direction, session_type, market_regime, execution_environment, planned_quantity/entry/stop/target, realized_pnl (decimal 20,8), realized_r (decimal 8,2), status (planned/open/closed/cancelled/abandoned), planned_at, opened_at, closed_at |
| `execution_groups` | Batch grouping | id, user_id, strategy_version_id, label, notes, decided_at |
| `trade_legs` | Individual fills | id, strategy_execution_id, kind (entry/scale_in/partial_exit/exit/stop/target), side (buy/sell), quantity, price, fees, broker_order_id, executed_at |
| `journal_entries` | Post-trade reflections | id, strategy_execution_id (unique), execution_group_id, setup_type, confidence_rating, emotion_before, emotion_after, execution_notes, mistakes, lessons |
| `execution_reviews` | Review header | id, user_id, strategy_execution_id (unique), strategy_version_id, current_version_id, status (draft/submitted/revised) |
| `execution_review_versions` | Versioned review scores | id, execution_review_id, version_number, followed_plan, would_repeat_setup, confidence_before/after, execution_quality_score, discipline_score, dominant_emotion, biggest_mistake/strength_type, signal_responses (JSON), lesson_learned, improvement_intent, freeform_reflection |
| `behavioral_signals` | Detected patterns | id, user_id, strategy_execution_id, execution_group_id, strategy_version_id, journal_entry_id, type, tier, category, source, detection_mode, status, confidence, severity, evidence (JSON), artifact_hash, rule_key, rule_version, detected_at, confirmed_at, rejected_at, superseded_at |
| `ai_insights` | AI analysis records | id, strategy_execution_id, analysis_type, model, prompt_version, response (JSON), confidence, cost_usd, generated_at |

### Legacy Tables
| Table | Purpose |
|---|---|
| `trades` | Flat trade log (being replaced) |
| `trade_screenshots` | Screenshots attached to trades (will migrate to executions) |

### Key Design Decisions
- **Denormalized `user_id`** on hot-path tables to avoid multi-join user scoping
- **Decimal(20,8)** for all price/quantity fields (crypto precision)
- **String-backed enums** stored as short VARCHAR columns
- **BigInt auto-increment** PKs (UUID migration path documented)
- **No soft deletes** except `strategies.archived_at`

---

## Enums Catalog

| Enum | Values | Context |
|---|---|---|
| `ExecutionStatus` | planned, open, closed, cancelled, abandoned | Execution |
| `Direction` | long, short | Execution |
| `LegKind` | entry, scale_in, partial_exit, exit, stop, target | Execution |
| `LegSide` | buy, sell | Execution |
| `SessionType` | pre_market, regular, post_market, overnight, weekend | Execution |
| `MarketRegime` | trending_up, trending_down, ranging, volatile, quiet | Execution |
| `ExecutionEnvironment` | live, paper, backtest, replay | Execution |
| `CostBasisMethod` | fifo | Execution Metrics |
| `Market` | mcx, nse, bse, nyse, nasdaq, forex, crypto, other | Trades |
| `TradeSide` | buy, sell | Trades |
| `TradeStatus` | open, closed, cancelled | Trades |
| `ExecutionReviewStatus` | draft, submitted, revised | Review |
| `PlanAdherenceAnswer` | yes, partial, no | Review |
| `RepeatSetupAnswer` | yes, no, maybe | Review |
| `ReviewEmotion` | 10+ emotion types | Review |
| `ReviewMistakeType` | 15+ mistake categories | Review |
| `ReviewStrengthType` | 10+ strength categories | Review |
| `SetupType` | 12+ chart patterns | Journal |
| `EmotionState` | 12+ emotion states | Journal |
| `BehavioralSignalType` | 10+ signal types | Behavior |
| `BehavioralSignalTier` | critical, major, minor, info | Behavior |
| `BehavioralSignalCategory` | position_sizing, risk_management, etc. | Behavior |
| `BehavioralSignalSource` | rule_engine, llm, hybrid, manual | Behavior |
| `BehavioralSignalDetectionMode` | reactive, proactive | Behavior |
| `BehavioralSignalStatus` | active, confirmed, rejected, superseded, dismissed | Behavior |
| `BehavioralSignalSeverity` | critical, high, medium, low, info | Behavior |

---

## Architecture Patterns

### DDD Hexagonal Structure
Each bounded context is self-contained. Business logic lives in domain services and action classes — never in Livewire components or controllers.

### Repository Pattern
All data access goes through contract interfaces bound in `DomainServiceProvider`:
```php
$this->app->bind(StrategyExecutionRepository::class, EloquentStrategyExecutionRepository::class);
```

### Action Classes
Single-responsibility invokable classes. One method: `__invoke()` or a descriptively named method. No side-effects beyond their single responsibility.

### State Machine Pattern
`ExecutionStateMachine` enforces valid status transitions with typed exceptions. Every status mutation must pass through the state machine.

### Livewire-First UI
23 components handle all interactivity. Controllers exist only for auth verification. Forms use `Rule::enum()` for enum validation.

### Decimal-Safe Math
`PnlCalculator` uses `bcmath` functions throughout — no floating point. `LegMatchingEngine` implements FIFO-based lot matching.

---

## Coding Conventions

- **Controllers:** Thin routing endpoints only. No business logic or DB queries.
- **Services:** Receive DTOs, not raw request data. Compose Actions, dispatch Events.
- **Repositories:** Return Models or Collections, not Query Builders. All queries scope by `user_id`.
- **DTOs:** `final readonly` classes with typed properties and enum types.
- **Enums:** Always `string`-backed, stored as VARCHAR, validated with `Rule::enum()`.
- **Validation:** Array syntax in Livewire `rules()`. `Rule::enum()` for enum fields.
- **Naming:** Models singular PascalCase, tables plural snake_case, DTOs PascalCase+`Data` suffix, Actions `Verb+Noun`.
- **Migrations:** One table per file. Always define `down()`. Foreign keys use `->constrained()->cascadeOnDelete()`.
- **Livewire:** Inject services/repositories via method injection (not constructor). Use `session()->flash()` for success messages. One form per component.
- **Security:** All repository methods scope by `user_id`. Policies gate `view/update/delete`. Validate file uploads on private disk.

---

## Queue Architecture

| Setting | Current | Production Target |
|---|---|---|
| Driver | `database` | `redis` |
| Workers | `queue:listen` via `composer dev` | Supervisor-managed |
| Retry | `--tries=1` | `--tries=3` with backoff |

---

## Dev Commands

```bash
composer dev           # Run dev server + queue + logs + Vite concurrently
composer test          # Run tests
composer setup         # Fresh project setup (composer install, env, key, migrate, npm)
php artisan migrate    # Run migrations
php artisan db:pull    # Sync production → local (see Machine Setup below)
```

---

## Machine Setup

### Syncing local DB with production (`db:pull`)

`php artisan db:pull` pulls the production MySQL database into local over SSH. It backs up local first, pulls append-only warehouse tables incrementally (by id watermark), full-reloads mutable tables, then runs local migrations. Requires one-time setup per machine:

1. **Set prod SSH credentials in `.env`:**
   ```
   DB_PULL_SSH_HOST=157.90.244.59
   DB_PULL_SSH_USER=root
   DB_PULL_SSH_PORT=22
   ```

2. **SSH key auth is required** — `db:pull` uses OpenSSH `ssh` which cannot handle interactive password prompts. Generate a keypair and install the public key on prod:
   ```bash
   ssh-keygen -t ed25519          # accept defaults, no passphrase
   plink -pw <PROD_SSH_PASS> root@157.90.244.59 "cat >> ~/.ssh/authorized_keys" < ~/.ssh/id_ed25519.pub
   ```
   Then set `DB_PULL_SSH_KEY` to the private key path (forward slashes!):
   ```
   DB_PULL_SSH_KEY="C:/Users/<username>/.ssh/id_ed25519"
   ```

3. **Remote MySQL user** — set `DB_PULL_REMOTE_DB_USER` and `DB_PULL_REMOTE_DB_PASS` to a MySQL user on prod with `mysql_native_password` (TCP auth). The `tradegenome` user is pre-configured for this.

4. **Binary paths MUST use forward slashes** — the dotenv parser treats `\` as escape sequences:
   ```
   DB_PULL_MYSQL_BIN="E:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe"
   DB_PULL_MYSQLDUMP_BIN="E:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqldump.exe"
   ```
   Never use `"E:\laragon\..."` — it silently breaks.

5. **Run it:**
   ```bash
   php artisan db:pull          # interactive confirm, auto-backup
   php artisan db:pull --force  # skip confirm
   php artisan db:pull --dry-run  # show plan without changes
   ```

---

## Current Phase Status

- **Phase 1 (Foundation):** ✅ Complete — Auth, legacy trades, DDD structure
- **Phase 2 (Journal & Media):** 🟡 Partial — Journal + Media built, but missing ScreenshotPolicy and repository formalization
- **Phase 3 (Strategy & Execution):** ✅ Complete — Full execution lifecycle with state machine
- **Phase 4 (Groups & Repointing):** ✅ Complete — Execution groups, journal repointed
- **Phase 5 (Legacy Cutover):** 🔜 Next — Migrate trades→executions, remove legacy
- **Phase 6 (AI Engine):** 🔜 Planned — FastAPI sidecar, analysis pipeline
- **Phase 7+:** Future — Analytics, influencer strategies, monetization
