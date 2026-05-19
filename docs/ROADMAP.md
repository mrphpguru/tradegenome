# TradeGenome — Development Roadmap

## Phase 1: Foundation (✅ Complete)

**Goal:** Working auth system + basic trade logging.

### Delivered
- [x] Laravel 12 project scaffolding
- [x] Breeze + Livewire Volt authentication (login, register, verify, reset)
- [x] AdminLTE 3 integration with sidebar navigation
- [x] MySQL database with users table
- [x] Legacy `trades` table — flat trade logging (symbol, side, quantity, entry/exit, P&L)
- [x] `TradeForm`, `CloseTradeForm`, `TradeIndex` Livewire components
- [x] `TradePolicy` for user-scoped authorization
- [x] Basic Blade components: stat-card, status-badge, side-badge, empty-state

### Technical Priorities
- [x] DDD folder structure under `app/Domain/`
- [x] Repository pattern with contract/implementation split
- [x] `DomainServiceProvider` for repository bindings
- [x] Enum-based market and trade status values

---

## Phase 2: Journal & Media (🟡 Partial)

**Goal:** Add reflection and visual record-keeping to trades.

### Delivered
- [x] `journal_entries` table — repointed from `trades` to `strategy_executions` with added `execution_group_id` FK
- [x] Rich journal columns: setup_type, confidence_rating, emotion_before, emotion_after, execution_notes, mistakes, lessons
- [x] `trade_screenshots` table for chart uploads (still linked to legacy `trades`)
- [x] `JournalEntryForm` Livewire component
- [x] `TradeScreenshotUploader` Livewire component
- [x] Journal domain: Models, DTOs, Enums (EmotionState, SetupType), Service, Action, Repository (Contract + Eloquent)
- [x] Media domain: Model, DTO, Service, Upload + Delete actions

### Outstanding
- [ ] `ScreenshotPolicy` in `app/Policies/` (screenshot ownership currently enforced inline in the Livewire component)
- [ ] Route `TradeScreenshotUploader` reads through the service instead of `TradeScreenshot::query()` directly
- [ ] Media `TradeScreenshotRepository` contract + Eloquent impl — **deferred to Phase 5**, since the model will be repointed from `trades` to `strategy_executions` and a repository built now would be rewritten then
- [ ] Journal: split single `UpsertJournalEntryAction` into explicit Create/Update actions if a second caller appears (not blocking)

---

## Phase 3: Strategy & Execution Lifecycle (✅ Complete)

**Goal:** Replace flat trade log with strategy-driven execution model.

### Delivered
- [x] `strategies` table — named trading strategies per user
- [x] `strategy_versions` table — immutable versioned rule snapshots
- [x] `strategy_executions` table — full lifecycle tracking (plan → open → close)
- [x] `trade_legs` table — individual fills/orders within an execution
- [x] `ai_insights` table — placeholder for AI analysis results
- [x] `ExecutionStateMachine` — enforced state transitions with `InvalidExecutionStateTransition` exception
- [x] Rich enum system: Direction, ExecutionStatus, ExecutionEnvironment, SessionType, MarketRegime, LegKind, LegSide
- [x] `PlanExecutionForm`, `OpenExecutionForm`, `AddLinkedExecutionForm`, `CloseExecutionForm` Livewire components
- [x] `StrategyForm`, `PublishVersionForm` Livewire components
- [x] Strategy and Execution policies
- [x] Denormalized `user_id` on executions for fast user-scoped queries
- [x] Hot-path indexes: `(user_id, status)`, `(user_id, opened_at)`, `(user_id, execution_environment, status)`

---

## Phase 4: Execution Groups & Journal Repointing (✅ Complete)

**Goal:** Group related executions and migrate journal entries to the new model.

### Delivered
- [x] `execution_groups` table — batch decisions (e.g., "Morning breakout batch")
- [x] `ExecutionGroup` model with user + strategy_version relationships
- [x] `ExecutionGroupPolicy` for authorization
- [x] `execution_group_id` FK added to `strategy_executions`
- [x] Journal entries repointed from legacy `trades` to `strategy_executions`
- [x] Dashboard overview with P&L stats, win rate, recent executions
- [x] Legacy trades marked with "legacy" badge in sidebar

---

## Phase 4b: Behavioral Signals & Execution Reviews (✅ Complete)

**Goal:** Automated behavioral pattern detection and structured post-close self-assessment.

### Delivered
- [x] `behavioral_signals` table — detected trading psychology patterns with type, tier, category, source, confidence, evidence
- [x] `BehavioralSignalDetector` — orchestrates detection rules against execution data
- [x] `GeneratedBehavioralSignalSynchronizer` — persists detected signals to DB
- [x] `execution_reviews` table — header per execution with status (draft/submitted/revised)
- [x] `execution_review_versions` table — immutable versioned score snapshots
- [x] `CreateDraftExecutionReviewAction` — auto-creates draft when execution closes
- [x] `SubmitExecutionReviewAction` — submits draft, creates first versioned score record
- [x] Review enums: ReviewEmotion, ReviewMistakeType, ReviewStrengthType, PlanAdherenceAnswer, RepeatSetupAnswer, ExecutionReviewStatus
- [x] Behavioral enums: BehavioralSignalType, BehavioralSignalTier, BehavioralSignalCategory, BehavioralSignalSource, BehavioralSignalDetectionMode, BehavioralSignalStatus, BehavioralSignalSeverity
- [x] Integrated into `ExecutionLifecycleOrchestrator::replay()` — runs on every state mutation

### Outstanding
- [ ] Detection rule classes in `app/Domain/Behavior/Rules/` (OversizedPosition, AveragedLoser, ScaledWinner, ScaleInBehavior, PartialProfitTaken, MechanicalSignal) — signal data model and engine built, rule implementations pending

---

## Phase 5: Legacy Trade Cutover (🔜 Next)

**Goal:** Complete migration away from flat `trades` table.

### Planned
- [ ] Data migration script: convert existing `trades` rows into `strategy_executions` + `trade_legs`
- [ ] Migrate `trade_screenshots` to reference `strategy_executions` instead of `trades`
- [ ] Complete Media DDD: add `TradeScreenshotRepository` contract + Eloquent impl, `ScreenshotPolicy`, route Livewire reads through service (carried over from Phase 2)
- [ ] Remove legacy trade routes, views, and Livewire components
- [ ] Remove `trades` table (or archive)
- [ ] Remove "LEGACY" sidebar section
- [ ] Update documentation

### What NOT to Build
- Don't add new features to the legacy trades module
- Don't build a dual-view system — commit to the execution model

---

## Phase 6: AI Engine Integration (🔜 Planned)

**Goal:** Connect Python FastAPI engine for automated trade analysis.

### Planned
- [ ] Build FastAPI service with analysis endpoints
- [ ] Implement `HttpFastApiClient` in `app/Domain/AI/Clients/Http/`
- [ ] Create `AnalyzeExecutionJob` — queued job that POSTs to FastAPI
- [ ] Wire `AIServiceProvider` with client and LLM provider bindings
- [ ] Build analysis pipeline stages in `app/Domain/AI/Pipelines/`
- [ ] Create prompt templates in `app/Domain/AI/Prompts/`
- [ ] Add `backtest_runs` table and wire FK from `strategy_executions.backtest_run_id`
- [ ] Compute and persist `realized_pnl` and `realized_r` with audit verification
- [ ] Display AI insights on execution detail page

### AI Analysis Types (Initial)
1. **Mistake Detection** — revenge trading, oversizing, ignored stops, session-inappropriate entries
2. **Discipline Scoring** — plan vs actual comparison (planned entry/stop/target vs executed legs)
3. **Journal Sentiment** — emotional state tracking from journal text over time

### Technical Priorities
- Switch queue driver from `database` to `redis`
- Switch cache and session drivers to `redis`
- Add cost tracking per AI API call (`cost_usd` on `ai_insights`)
- Implement retry logic with exponential backoff for AI jobs

---

## Phase 7: Analytics & Behavioral Insights (📋 Future)

**Goal:** Rich analytics dashboards and pattern detection.

### Planned
- [ ] Per-strategy performance metrics (win rate, expectancy, max drawdown, Sharpe ratio)
- [ ] Per-symbol, per-session, per-regime performance breakdowns
- [ ] Trade clustering — find hidden patterns using embeddings
- [ ] Calendar heatmap view (trading activity + P&L by day)
- [ ] Equity curve charting
- [ ] Automated weekly/monthly performance reports
- [ ] AI-generated improvement suggestions

---

## Phase 8: Influencer Strategy Validation (📋 Future)

**Goal:** Import and test strategies promoted by YouTube trading influencers.

### Planned
- [ ] Strategy import workflow (manual rule definition from video content)
- [ ] Backtesting engine against historical market data
- [ ] Side-by-side comparison: influencer claims vs backtested results
- [ ] Public strategy scorecard (optional sharing)

---

## Phase 9: Scale & Monetization (📋 Future)

**Goal:** Production readiness, SaaS billing, and growth.

### Planned
- [ ] Docker-based deployment (web, worker, scheduler, AI containers)
- [ ] S3 file storage for screenshots
- [ ] Laravel Cashier for subscription billing
- [ ] Tiered pricing: Free / Pro / Premium
- [ ] Email notifications (daily digest, execution reminders)
- [ ] API for third-party integrations
- [ ] Multi-broker account support
- [ ] Rate limiting and abuse prevention

---

## Anti-Patterns to Avoid

| Don't | Why |
|---|---|
| Don't build a custom auth system | Breeze is battle-tested and sufficient |
| Don't add WebSocket real-time updates yet | SSR Livewire is fine until scale demands it |
| Don't build a full charting engine | Embed TradingView Lightweight Charts instead |
| Don't over-index on UI polish before PMF | AdminLTE is good enough for validation |
| Don't build multi-tenancy yet | Single-tenant user scoping is simpler and correct now |
| Don't add broker API integrations before manual flow is proven | Validate the journal workflow first |

---

## Technical Debt Watchlist

| Item | Risk | When to Address |
|---|---|---|
| Database queue driver | Slow under load | Phase 6 (switch to Redis) |
| No automated tests | Regression risk | Phase 5 (before legacy cutover) |
| No database seeders | Slow onboarding/demo | Phase 5 |
| `APP_NAME` still "Laravel" | Branding inconsistency | Immediate |
| Mixed Tailwind + AdminLTE CSS | Style conflicts | Phase 7 (decide on one system) |
| No error monitoring | Blind to production issues | Phase 9 (Sentry or similar) |
| Behavioral Rules/ directory not yet populated | Detection engine scaffolded but rules pending | Phase 5–6 |
| TradeScreenshotUploader reads via direct query | Bypasses repository abstraction | Phase 5 |
| No ScreenshotPolicy | Authorization gap for media | Phase 5 |

## Completed Upgrades

| Date | Upgrade | Description |
|---|---|---|
| 2026-05-16 | Laravel 12 → 13 | Upgraded framework, PHP 8.2→8.3, updated deps. See [task.md](task.md) for full details. |