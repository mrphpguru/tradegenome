# TradeGenome — Complete Project Understanding

**Last Updated:** May 11, 2026  
**Purpose:** Centralized documentation for all team members to stay on the same page  
**Audience:** All developers, regardless of machine or timezone

---

## 📱 **What Is TradeGenome?**

TradeGenome is an **AI-powered trading intelligence platform** that transforms how retail traders learn from their own behavior.

### Vision
> **"Your trading DNA, decoded."** — Reveal patterns, biases, and behavioral mistakes that traders cannot see on their own.

### Core Problems Solved
1. **No structured feedback loop** — Traders repeat mistakes without system to detect behavioral patterns
2. **Strategy drift** — Traders deviate from rules without realizing it
3. **Influencer blindness** — Retail traders follow YouTube strategies with no validation
4. **Journal fatigue** — Existing journals are too manual or too generic
5. **Fragmented tooling** — No single platform connects strategy → execution → reflection → AI analysis

---

## 🏗️ **Technical Stack**

```
Frontend Layer:
├─ Livewire 3 (reactive UI components, no JavaScript framework needed)
├─ AdminLTE 3 (Bootstrap-based admin dashboard)
├─ Vite (hot module reload for CSS/JS development)
└─ Alpine.js (lightweight interactivity)

Backend Layer:
├─ Laravel 12 (PHP framework)
├─ PHP 8.2+ (required minimum)
├─ Eloquent ORM (data access)
└─ Events & Listeners (domain-driven design)

Data Layer:
├─ MySQL 8 (relational database)
├─ Redis (cache, sessions, queues — in production)
└─ Database queue driver (development)

AI Layer (Planned):
├─ Python FastAPI (compute-heavy AI operations)
├─ LLM integration (Claude, GPT for behavioral analysis)
└─ Async HTTP jobs (queue-based communication with Laravel)

Development:
├─ XAMPP 8.2 (local development environment)
├─ Composer (PHP dependency manager)
└─ NPM (Node.js dependency manager)
```

---

## 🔄 **Core User Journey — Execution Lifecycle**

Every trade in TradeGenome follows a **state machine** with strict transitions:

```
┌─────────────┐
│   PLANNED   │  Step 1: Define the trade idea
└──────┬──────┘
       │
       ▼
┌─────────────┐
│    OPEN     │  Step 2: Record first leg (fill)
└──────┬──────┘
       │
       ├─→ Add Trade Legs (entries, partial exits, adds)
       │
       ▼
┌─────────────┐
│   CLOSED    │  Step 3: Finalize position, calculate P&L
└─────────────┘

Alternative Paths:
- PLANNED → CANCELLED (cancel before opening)
- PLANNED → ABANDONED (give up before opening)
- OPEN → ABANDONED (close without calculating P&L)
```

### Step-by-Step Process

**1. Create Strategy**
- User creates a named trading strategy with free-text rules
- Example: "Morning Breakout NIFTY Short Strategy"

**2. Publish Strategy Version**
- Lock rules into an immutable version snapshot
- Track strategy evolution over time
- Only one version can be "active" at a time

**3. Plan Execution**
```
Plan Phase captures:
├─ Symbol (NIFTY, CRUDEOIL, BTC, etc.)
├─ Market (NSE, MCX, crypto, forex, us)
├─ Direction (long or short)
├─ Execution Environment (live, paper, backtest)
├─ Session Type (pre_market, regular, post_market, overnight)
├─ Market Regime (trending, ranging, volatile, breakout)
├─ Planned Quantity (intended size)
├─ Planned Entry (target entry price)
├─ Planned Stop (stop-loss level)
└─ Planned Target (profit target)
   Status: PLANNED
```

**4. Open Execution**
```
Open Phase captures:
├─ First Trade Leg (fill details):
│  ├─ Quantity filled
│  ├─ Actual entry price
│  ├─ Trade type (entry, add, exit, partial_exit)
│  └─ Executed at (timestamp)
└─ Status: OPEN
```

**5. Add Trade Legs (Optional)**
```
Can add multiple legs:
├─ Additional entries (averaging up/down)
├─ Partial exits (taking profits early)
├─ Full exits (closing position)
└─ Each leg tracked individually
```

**6. Close Execution**
```
Close Phase calculates:
├─ Total Realized P&L (profit/loss in rupees)
├─ R-Multiple (risk-reward ratio)
│  e.g., if risk ₹1000, gain ₹3000 = 3R
├─ Win/Loss classification
└─ Status: CLOSED
```

**7. Write Journal Entry**
```
Reflection phase captures:
├─ Emotional state (confident, nervous, overconfident, etc.)
├─ Setup type (breakout, reversal, trend continuation, etc.)
├─ What went well
├─ What went wrong
└─ Linked directly to the execution
```

**8. Upload Chart Screenshot**
```
Visual proof:
├─ Chart image attached to trade
├─ Stored in file storage (local or S3)
└─ Referenced for future analysis
```

**9. [Future] AI Analysis**
```
Automated insights (Phase 6):
├─ Mistake Detection
│  ├─ Revenge trading
│  ├─ Oversizing
│  ├─ Ignoring stops
│  └─ Trading outside planned sessions
├─ Behavioral Scoring
│  ├─ Discipline score per execution
│  ├─ Compares plan vs actual
│  └─ Weighted scoring
├─ Pattern Recognition
│  ├─ Clustering similar trades
│  ├─ Hidden pattern discovery
│  └─ "You lose on NIFTY shorts in ranging markets"
└─ Stored as AiInsight records
```

---

## 📊 **Database Architecture**

### Entity Relationship Diagram

```
┌─────────────────────────────────────────────────────────┐
│                      USERS                              │
│  (Standard Laravel auth table)                          │
└────────┬────────────────────────────────┬───────────────┘
         │                                │
         │                                │
    ┌────▼─────────────────┐    ┌────────▼──────────────┐
    │   STRATEGIES          │    │  EXECUTION_GROUPS     │
    │                       │    │                       │
    │ - name                │    │ - label               │
    │ - description         │    │ - notes               │
    │ - archived_at         │    │ - decided_at          │
    │ - created_at          │    │ - created_at          │
    └────┬───────────────────┘    └────────┬──────────────┘
         │                                 │
         │                                 │
    ┌────▼────────────────────────┐  ┌────▼──────────────────┐
    │  STRATEGY_VERSIONS           │  │ STRATEGY_EXECUTIONS ⭐│
    │                              │  │                      │
    │ - version_number             │  │ - symbol             │
    │ - rules (JSON)               │  │ - market             │
    │ - notes                      │  │ - direction          │
    │ - is_active                  │  │ - status ⭐          │
    │ - published_at               │  │ - session_type       │
    └────┬───────────────────────┐ │  │ - market_regime      │
         │                       │ │  │ - execution_env      │
         └───────────────────────┼─┼──┼─ planned_quantity    │
                                 │ │  │ - planned_entry      │
                                 │ │  │ - planned_stop       │
                                 │ │  │ - planned_target     │
                                 │ │  │ - realized_pnl       │
                                 │ │  │ - realized_r         │
                                 │ │  │ - planned_at         │
                                 │ │  │ - opened_at          │
                                 │ │  │ - closed_at          │
                                 │ └──┴─ created_at          │
                                 │      └──────┬─────────────┘
                                 │             │
                                 │    ┌────────▼──────────────┐
                                 │    │   TRADE_LEGS          │
                                 │    │                       │
                                 │    │ - quantity            │
                                 │    │ - price               │
                                 │    │ - kind (entry/add/ex) │
                                 │    │ - side (long/short)   │
                                 │    │ - executed_at         │
                                 │    └───────────────────────┘
                                 │
                    ┌────────────┤
                    │            │
         ┌──────────▼──────┐  ┌──▼────────────────┐
         │  JOURNAL_ENTRIES│  │  EXECUTION_REVIEWS│
         │                 │  │                   │
         │ - content       │  │ - review_content  │
         │ - emotion_state │  │ - reviewed_at     │
         │ - setup_type    │  └───────────────────┘
         │ - created_at    │
         └─────────────────┘

         ┌──────────────────┐
         │ BEHAVIORAL_SIGNALS│
         │                  │
         │ - signal_type    │
         │ - confidence     │
         │ - created_at     │
         └──────────────────┘

         ┌──────────────────┐
         │   AI_INSIGHTS     │
         │                  │
         │ - insight_type   │
         │ - content        │
         │ - generated_at   │
         └──────────────────┘

         ┌──────────────────┐
         │ TRADE_SCREENSHOTS│
         │                  │
         │ - path           │
         │ - uploaded_at    │
         └──────────────────┘
```

### Key Tables Explained

| Table | Purpose | Key Columns |
|---|---|---|
| **users** | Authentication & identity | id, name, email, password |
| **strategies** | Named trading strategies | id, user_id, name, description, archived_at |
| **strategy_versions** | Immutable rule snapshots | id, strategy_id, version_number, rules (JSON), is_active |
| **strategy_executions** ⭐ | CORE TABLE — full trade lifecycle | id, user_id, strategy_version_id, symbol, market, direction, status, planned_*, realized_pnl, realized_r |
| **execution_groups** | Batch-group related trades | id, user_id, strategy_version_id, label, notes, decided_at |
| **trade_legs** | Individual fills/orders | id, strategy_execution_id, quantity, price, kind, side, executed_at |
| **journal_entries** | Post-trade reflection | id, strategy_execution_id, content, emotion_state, setup_type |
| **execution_reviews** | Execution review tracking | id, strategy_execution_id, review_content, reviewed_at |
| **behavioral_signals** | AI-detected patterns (Phase 6) | id, strategy_execution_id, signal_type, confidence |
| **ai_insights** | AI analysis results (Phase 6) | id, strategy_execution_id, insight_type, content, generated_at |
| **trade_screenshots** | Chart uploads | id, strategy_execution_id, path, uploaded_at |
| **trades** | Legacy flat trade log | DEPRECATED — to be removed in Phase 5 |

---

## 🎯 **Domain Modules (app/Domain/)**

TradeGenome uses **Domain-Driven Design (DDD)** — each business context is a separate module.

### Current Domains

#### 1. **Identity Domain** ✅
```
Responsibility: User authentication and profiles
Files: app/Domain/Identity/
├─ Models/User.php
├─ Actions/
├─ Services/
└─ Repositories/
Status: ✅ Complete (Breeze + Livewire Volt)
```

#### 2. **Strategy Domain** ✅
```
Responsibility: Strategy definitions and versioning
Files: app/Domain/Strategy/
├─ Models/
│  ├─ Strategy.php (named strategies)
│  └─ StrategyVersion.php (immutable rule snapshots)
├─ Actions/
│  ├─ CreateStrategyAction
│  └─ PublishVersionAction
├─ Services/
├─ Repositories/
├─ DTOs/ (data transfer objects)
├─ Enums/ (categorical values)
└─ Events/
Status: ✅ Complete
```

#### 3. **Execution Domain** ⭐ ✅
```
Responsibility: Full trade lifecycle — plan → open → close
Files: app/Domain/Execution/
├─ Models/
│  ├─ StrategyExecution.php (⭐ central entity)
│  ├─ ExecutionGroup.php (batch grouping)
│  └─ TradeLeg.php (individual fills)
├─ Actions/
│  ├─ PlanExecutionAction
│  ├─ OpenExecutionAction
│  ├─ AddTradeLegsAction
│  ├─ CloseExecutionAction
│  └─ CreateExecutionGroupAction
├─ Services/ ExecutionService (orchestration)
├─ StateMachines/
│  └─ ExecutionStateMachine (enforces valid transitions)
├─ Repositories/
├─ DTOs/
├─ Enums/ (Status, Direction, SessionType, MarketRegime, etc.)
├─ Events/
│  ├─ ExecutionPlanned
│  ├─ ExecutionOpened
│  ├─ ExecutionClosed
│  └─ TradeLegsAdded
├─ Exceptions/
│  └─ InvalidExecutionStateTransition
└─ Support/
    └─ PnlCalculator (P&L computation)
Status: ✅ Complete & Central to system
```

#### 4. **Journal Domain** ✅
```
Responsibility: Post-trade reflection and emotional tracking
Files: app/Domain/Journal/
├─ Models/ JournalEntry.php
├─ Actions/
│  └─ UpsertJournalEntryAction
├─ Services/
├─ Repositories/
├─ DTOs/
├─ Enums/ (EmotionState: confident, nervous, overconfident, etc.)
└─ Events/
Status: ✅ Complete
Linked to: strategy_executions (not trades anymore)
```

#### 5. **Media Domain** ✅
```
Responsibility: File uploads, screenshots, storage
Files: app/Domain/Media/
├─ Models/ TradeScreenshot.php
├─ Actions/
│  ├─ UploadScreenshotAction
│  └─ DeleteScreenshotAction
├─ Services/
├─ DTOs/
├─ Support/
│  └─ Storage helpers
└─ Events/
Status: ✅ Complete
Outstanding: Formal repository pattern (deferred to Phase 5)
```

#### 6. **Review Domain** ✅
```
Responsibility: Execution reviews and version tracking
Files: app/Domain/Review/
├─ Models/
│  ├─ ExecutionReview.php
│  └─ ExecutionReviewVersion.php
├─ Actions/
├─ Services/
├─ Repositories/
├─ DTOs/
└─ Events/
Status: ✅ Complete
```

#### 7. **Behavior Domain** 🟡
```
Responsibility: Behavioral signal detection (AI-ready)
Files: app/Domain/Behavior/
├─ Models/ BehavioralSignal.php
├─ Actions/
├─ Services/
├─ Repositories/
├─ DTOs/
├─ Enums/ (signal types)
└─ Events/
Status: 🟡 Scaffolded, ready for AI integration
Planned: Mistake detection (revenge trading, oversizing, etc.)
```

#### 8. **AI Domain** 🟡
```
Responsibility: AI engine integration (FastAPI)
Files: app/Domain/AI/
├─ Models/ AiInsight.php (results storage)
├─ Clients/
│  ├─ Contracts/ (interface definitions)
│  └─ Http/ (FastAPI HTTP client)
├─ Pipelines/ (analysis pipeline stages)
├─ Prompts/ (LLM prompt templates)
├─ Actions/
├─ Services/
├─ Jobs/ (queue jobs for async analysis)
├─ DTOs/
└─ Events/
Status: 🟡 Scaffolded, not implemented yet
Purpose: Mistake detection, behavioral scoring, pattern recognition
Timeline: Phase 6 (next after legacy cutover)
```

#### 9. **Trades Domain** 🔴
```
Responsibility: Legacy flat trade logging (deprecated)
Files: app/Domain/Trades/
├─ Models/ Trade.php
├─ Actions/
├─ Services/
├─ Repositories/
├─ DTOs/
├─ Enums/ (Market, TradeStatus)
└─ Events/
Status: 🔴 DEPRECATED
Phase 5: Will migrate all trades → strategy_executions
Phase 5: Will remove legacy routes, views, components
```

---

## 🖥️ **Frontend Architecture (Livewire)**

Livewire 3 components handle all interactivity — no traditional controllers needed.

### Component Structure

```
app/Livewire/
├─ Dashboard/
│  ├─ DashboardStats.php (P&L, win rate, recent trades)
│  └─ RecentExecutions.php (live feed)
│
├─ Executions/ (Strategy execution forms)
│  ├─ PlanExecutionForm.php (create planned execution)
│  ├─ OpenExecutionForm.php (record first leg)
│  ├─ AddLinkedExecutionForm.php (add trade legs)
│  ├─ CloseExecutionForm.php (finalize & calculate)
│  └─ ExecutionIndex.php (list view)
│
├─ Strategies/ (Strategy management)
│  ├─ StrategyForm.php (create/edit strategy)
│  ├─ PublishVersionForm.php (publish rule version)
│  ├─ QuickTradeForm.php (quick entry)
│  └─ StrategyIndex.php (list view)
│
├─ Journal/ (Post-trade reflection)
│  ├─ JournalEntryForm.php (write journal)
│  └─ JournalIndex.php (list entries)
│
├─ Media/ (File uploads)
│  ├─ TradeScreenshotUploader.php (chart uploads)
│  └─ MediaGallery.php (view attachments)
│
├─ Trades/ (Legacy — to be removed)
│  ├─ TradeForm.php
│  └─ TradeIndex.php
│
├─ Workspace/ (Admin features)
│  └─ WorkspaceIndex.php
│
├─ Forms/ (Reusable form components)
│  ├─ SymbolInput.php
│  ├─ MarketSelect.php
│  ├─ DirectionToggle.php
│  └─ StatusBadge.php
│
└─ Actions/ (Middleware-like components)
    └─ Logout.php
```

### Key Livewire Principles

1. **Live Validation** — Real-time field validation as user types
2. **Reactive Binding** — Two-way data binding with `wire:model`
3. **Form Rules** — Validation rules defined in `rules()` method
4. **Enum Support** — `Rule::enum()` for strict categorical validation
5. **Event Listeners** — Components listen to domain events
6. **No JavaScript Framework** — Alpine.js for simple interactions only

---

## 🔐 **Authorization (Policies)**

Each domain model has a corresponding Policy class.

```
app/Policies/
├─ StrategyPolicy.php
│  ├─ view($user, $strategy) — can user see this strategy?
│  ├─ create($user) — can user create strategies?
│  ├─ update($user, $strategy)
│  ├─ delete($user, $strategy)
│  └─ publicSharee($user, $strategy)
│
├─ ExecutionPolicy.php
│  ├─ view($user, $execution) — can user see this execution?
│  ├─ create($user)
│  ├─ plan($user)
│  ├─ open($user, $execution)
│  ├─ closePolicy)
│  └─ abandon($user, $execution)
│
├─ ExecutionGroupPolicy.php
│  └─ view($user, $group)
│
└─ TradePolicy.php (legacy)
    └─ view($user, $trade)

Enforcement:
├─ Route level: Route::view(...)->can('view', $resource)
├─ Livewire level: $this->authorize('update', $resource)
├─ Repository level: queries scoped by user_id
└─ All policies return user_id comparison (simple scope guard)
```

---

## 📁 **Complete Project Structure**

```
TradeGenome/
│
├─ app/
│  ├─ Domain/              ⭐ ALL BUSINESS LOGIC LIVES HERE
│  │  ├─ AI/
│  │  ├─ Behavior/
│  │  ├─ Execution/
│  │  ├─ Identity/
│  │  ├─ Journal/
│  │  ├─ Media/
│  │  ├─ Review/
│  │  ├─ Strategy/
│  │  └─ Trades/
│  │
│  ├─ Http/
│  │  └─ Controllers/ (minimal — auth only)
│  │
│  ├─ Livewire/           ⭐ ALL INTERACTIVITY HERE
│  │  ├─ Dashboard/
│  │  ├─ Executions/
│  │  ├─ Strategies/
│  │  ├─ Journal/
│  │  ├─ Media/
│  │  ├─ Trades/
│  │  ├─ Workspace/
│  │  ├─ Forms/
│  │  └─ Actions/
│  │
│  ├─ Models/
│  │  └─ User.php (framework level only)
│  │
│  ├─ Policies/           ⭐ AUTHORIZATION
│  │  ├─ StrategyPolicy.php
│  │  ├─ ExecutionPolicy.php
│  │  ├─ ExecutionGroupPolicy.php
│  │  └─ TradePolicy.php
│  │
│  ├─ Providers/
│  │  ├─ AppServiceProvider.php
│  │  ├─ DomainServiceProvider.php (repository bindings)
│  │  ├─ AIServiceProvider.php (FastAPI client bindings)
│  │  └─ VoltServiceProvider.php (Livewire Volt)
│  │
│  └─ View/Components/     (Blade components)
│     ├─ status-badge.blade.php
│     ├─ side-badge.blade.php
│     ├─ stat-card.blade.php
│     └─ empty-state.blade.php
│
├─ bootstrap/
│  ├─ app.php
│  └─ providers.php
│
├─ config/
│  ├─ app.php
│  ├─ auth.php
│  ├─ database.php
│  ├─ cache.php
│  ├─ queue.php
│  ├─ services.php
│  └─ ... (other Laravel configs)
│
├─ database/
│  ├─ migrations/         ⭐ DATABASE SCHEMA
│  │  ├─ 0001_01_01_000000_create_users_table.php
│  │  ├─ 0001_01_01_000001_create_cache_table.php
│  │  ├─ 0001_01_01_000002_create_jobs_table.php
│  │  ├─ 2026_05_09_082007_create_trades_table.php (legacy)
│  │  ├─ 2026_05_09_095045_create_journal_entries_table.php
│  │  ├─ 2026_05_09_095046_create_trade_screenshots_table.php
│  │  ├─ 2026_05_09_120000_create_strategies_table.php
│  │  ├─ 2026_05_09_120001_create_strategy_versions_table.php
│  │  ├─ 2026_05_09_130000_create_strategy_executions_table.php
│  │  ├─ ... (more migrations)
│  │  └─ 2026_05_10_150001_create_execution_review_versions_table.php
│  │
│  ├─ factories/
│  │  └─ UserFactory.php
│  │
│  └─ seeders/
│     └─ (database seeders)
│
├─ docs/                  ⭐ DOCUMENTATION (Version controlled!)
│  ├─ PRODUCT_VISION.md (what is TradeGenome?)
│  ├─ SYSTEM_ARCHITECTURE.md (high-level tech design)
│  ├─ DATABASE_DESIGN.md (full schema + rationale)
│  ├─ CODING_STANDARDS.md (conventions & patterns)
│  ├─ ROADMAP.md (phases, timeline, what's next)
│  └─ PROJECT_UNDERSTANDING.md ⭐ (THIS FILE — team sync point)
│
├─ lang/
│  └─ vendor/ (localization)
│
├─ public/
│  ├─ index.php (entry point)
│  ├─ robots.txt
│  ├─ css/ (compiled styles)
│  ├─ js/ (compiled scripts)
│  ├─ img/ (static images)
│  └─ build/ (Vite builds)
│
├─ resources/
│  ├─ css/
│  │  └─ app.css (Tailwind)
│  │
│  ├─ js/
│  │  └─ app.js (Alpine, utilities)
│  │
│  └─ views/              ⭐ BLADE TEMPLATES
│     ├─ welcome.blade.php
│     ├─ dashboard.blade.php
│     ├─ profile.blade.php
│     ├─ admin/
│     │  ├─ dashboard/ (dashboard views)
│     │  ├─ executions/ (execution views)
│     │  ├─ strategies/ (strategy views)
│     │  ├─ trades/ (legacy trade views)
│     │  ├─ journal/ (journal views)
│     │  ├─ media/ (media views)
│     │  ├─ groups/ (execution group views)
│     │  └─ workspace/ (admin workspace)
│     │
│     ├─ auth/ (Breeze auth views)
│     └─ layouts/ (master layouts)
│
├─ routes/
│  ├─ web.php           ⭐ MAIN ROUTES (all in /admin prefix)
│  ├─ api.php (future)
│  ├─ console.php
│  └─ auth.php (Breeze auth)
│
├─ storage/
│  ├─ app/ (file storage)
│  ├─ framework/ (caches, sessions)
│  └─ logs/ (application logs)
│
├─ tests/
│  ├─ TestCase.php
│  ├─ Feature/ (integration tests)
│  └─ Unit/ (unit tests)
│
├─ vendor/               (Composer dependencies)
│  └─ ... (3rd-party packages)
│
├─ .env                  (environment variables)
├─ .env.example          (template)
├─ .gitignore
├─ composer.json         ⭐ PHP DEPENDENCIES
├─ composer.lock
├─ package.json          ⭐ NODE DEPENDENCIES
├─ package-lock.json
├─ vite.config.js        (Vite configuration)
├─ phpunit.xml           (testing config)
├─ artisan               (Laravel CLI)
├─ README.md             (setup instructions)
└─ .github/              (optional — CI/CD)
   └─ workflows/ (GitHub Actions)
```

---

## 🛠️ **Development Patterns & Conventions**

### 1. **Domain-Driven Design (DDD)**

Each business context is a separate domain with its own structure:

```
app/Domain/<Context>/
├─ Actions/          # Single-responsibility command classes
│  ├─ Create*.php
│  ├─ Update*.php
│  ├─ Delete*.php
│  └─ ComplexOperation*.php
│
├─ DTOs/             # Data Transfer Objects (immutable)
│  └─ *Data.php
│
├─ Enums/            # PHP 8.1+ backed enums
│  └─ *.php
│
├─ Events/           # Domain events
│  └─ *Event.php
│
├─ Exceptions/       # Context-specific exceptions
│  └─ *Exception.php
│
├─ Jobs/             # Queued background jobs
│  └─ *.php
│
├─ Listeners/        # Event listeners
│  └─ *Listener.php
│
├─ Models/           # Eloquent models
│  └─ *.php
│
├─ Repositories/
│  ├─ Contracts/     # Interface definitions (contract)
│  │  └─ *Repository.php
│  └─ Eloquent/      # Eloquent implementations
│     └─ Eloquent*Repository.php
│
├─ Services/         # Orchestration services
│  └─ *Service.php
│
├─ StateMachines/    # State transition guards
│  └─ *StateMachine.php
│
└─ Support/          # Helpers and calculators
   └─ *.php
```

### 2. **Service Layer**

Services orchestrate multi-step domain operations:

```php
class ExecutionService
{
    public function __construct(
        private PlanExecutionAction $planAction,
        private OpenExecutionAction $openAction,
        private CloseExecutionAction $closeAction,
        private EventDispatcher $events,
    ) {}

    public function plan(ExecutionPlanData $data): StrategyExecution
    {
        $execution = $this->planAction->execute($data);
        $this->events->dispatch(new ExecutionPlanned($execution));
        return $execution;
    }

    public function open(int $executionId, OpenExecutionData $data): StrategyExecution
    {
        $execution = $this->openAction->execute($executionId, $data);
        $this->events->dispatch(new ExecutionOpened($execution));
        return $execution;
    }

    public function close(int $executionId, CloseExecutionData $data): StrategyExecution
    {
        $execution = $this->closeAction->execute($executionId, $data);
        $this->events->dispatch(new ExecutionClosed($execution));
        return $execution;
    }
}
```

**Key Points:**
- Services receive DTOs, not raw request data
- Services call Actions for individual steps
- Services dispatch Events for side-effects
- Services are injected via constructor DI

### 3. **Action Classes**

Single-responsibility command classes:

```php
class PlanExecutionAction
{
    public function __construct(
        private StrategyExecutionRepository $repository,
    ) {}

    public function execute(ExecutionPlanData $data): StrategyExecution
    {
        // Validate strategy version exists and belongs to user
        // Create execution with PLANNED status
        // Return created execution
    }
}
```

### 4. **Enums for Categories**

Use PHP 8.1+ backed enums instead of strings:

```php
enum ExecutionStatus: string
{
    case PLANNED = 'planned';
    case OPEN = 'open';
    case CLOSED = 'closed';
    case CANCELLED = 'cancelled';
    case ABANDONED = 'abandoned';
}

enum Direction: string
{
    case LONG = 'long';
    case SHORT = 'short';
}

enum Market: string
{
    case NSE = 'nse';
    case MCX = 'mcx';
    case CRYPTO = 'crypto';
    case FOREX = 'forex';
    case US = 'us';
}
```

### 5. **State Machine Pattern**

Enforce valid state transitions:

```php
class ExecutionStateMachine
{
    private const VALID_TRANSITIONS = [
        ExecutionStatus::PLANNED => [
            ExecutionStatus::OPEN,
            ExecutionStatus::CANCELLED,
        ],
        ExecutionStatus::OPEN => [
            ExecutionStatus::CLOSED,
            ExecutionStatus::ABANDONED,
        ],
        ExecutionStatus::CLOSED => [],
        ExecutionStatus::CANCELLED => [],
        ExecutionStatus::ABANDONED => [],
    ];

    public function canTransition(ExecutionStatus $from, ExecutionStatus $to): bool
    {
        return in_array($to, self::VALID_TRANSITIONS[$from->value] ?? []);
    }

    public function assertCanTransition(ExecutionStatus $from, ExecutionStatus $to): void
    {
        if (!$this->canTransition($from, $to)) {
            throw new InvalidExecutionStateTransition(
                "Cannot transition from {$from->value} to {$to->value}"
            );
        }
    }
}
```

### 6. **Repository Pattern**

Contract-based data access:

```php
// Contract (app/Domain/Execution/Repositories/Contracts)
interface StrategyExecutionRepository
{
    public function findById(int $id): ?StrategyExecution;
    public function findByIdAndUser(int $id, User $user): ?StrategyExecution;
    public function allForUser(User $user): Collection;
    public function save(StrategyExecution $execution): StrategyExecution;
    public function delete(StrategyExecution $execution): bool;
}

// Implementation (app/Domain/Execution/Repositories/Eloquent)
class EloquentStrategyExecutionRepository implements StrategyExecutionRepository
{
    public function findByIdAndUser(int $id, User $user): ?StrategyExecution
    {
        return StrategyExecution::query()
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->first();
    }

    public function allForUser(User $user): Collection
    {
        return StrategyExecution::query()
            ->where('user_id', $user->id)
            ->orderByDesc('planned_at')
            ->get();
    }

    public function save(StrategyExecution $execution): StrategyExecution
    {
        $execution->save();
        return $execution;
    }
}

// Registration (app/Providers/DomainServiceProvider)
$this->app->bind(
    StrategyExecutionRepository::class,
    EloquentStrategyExecutionRepository::class
);
```

### 7. **Event-Driven Architecture**

Decouple side-effects from core actions:

```php
// Dispatch from Action/Service
class ExecutionService
{
    public function close(int $id, CloseExecutionData $data): StrategyExecution
    {
        $execution = $this->closeAction->execute($id, $data);
        event(new ExecutionClosed($execution));
        return $execution;
    }
}

// Listen in a Listener
class UpdateDashboardStats implements ShouldQueue
{
    public function handle(ExecutionClosed $event): void
    {
        $user = $event->execution->user;
        // Update cached stats
        Cache::put(
            "user:{$user->id}:stats",
            $this->computeStats($user)
        );
    }
}

// Register in EventServiceProvider
protected $listen = [
    ExecutionClosed::class => [
        UpdateDashboardStats::class,
        TriggerAiAnalysisJob::class,  // Phase 6
    ],
];
```

### 8. **Livewire Forms**

Reactive, validation-rich components:

```php
class PlanExecutionForm extends Component
{
    public ?int $strategy_version_id = null;
    public string $symbol = '';
    public string $market = '';
    public string $direction = 'long';
    // ... more properties

    protected function rules(): array
    {
        return [
            'strategy_version_id' => ['required', 'exists:strategy_versions,id'],
            'symbol' => ['required', 'string', 'max:32'],
            'market' => ['required', Rule::enum(Market::class)],
            'direction' => ['required', Rule::enum(Direction::class)],
            // ... more rules
        ];
    }

    public function plan(ExecutionService $service): void
    {
        $validated = $this->validate();
        $execution = $service->plan(new ExecutionPlanData(...$validated));
        $this->dispatch('execution-planned', execution: $execution);
        redirect()->route('executions.show', $execution);
    }

    public function render()
    {
        return view('livewire.executions.plan-execution-form', [
            'strategies' => auth()->user()->strategies,
        ]);
    }
}
```

---

## 📈 **Project Phases & Timeline**

| Phase | Goal | Status | Timeline |
|---|---|---|---|
| **1** | Foundation (auth, legacy trades) | ✅ Complete | Done |
| **2** | Journal & Media | ✅ Complete | Done |
| **3** | Strategy & Execution Lifecycle | ✅ Complete | Done |
| **4** | Execution Groups & Repointing | ✅ Complete | Done |
| **5** | Legacy Trade Cutover | 🔜 Next | 2-3 weeks |
| **6** | AI Engine Integration | 🔞 Planned | 4-6 weeks after Phase 5 |
| **7+** | Backtesting, Analytics, Influencer Validation | 🔞 Future | TBD |

### Phase 5: Legacy Trade Cutover (Next Priority)

**Goal:** Migrate all legacy trades to the new execution model and remove deprecated code.

**Tasks:**
1. [ ] Create migration script: `trades` → `strategy_executions + trade_legs`
2. [ ] Migrate `trade_screenshots` → reference `strategy_executions`
3. [ ] Complete Media DDD: `ScreenshotPolicy`, formal repository
4. [ ] Remove legacy trade routes `/admin/trades`
5. [ ] Remove legacy Livewire components: `TradeForm`, `TradeIndex`
6. [ ] Remove legacy views from `/resources/views/admin/trades/`
7. [ ] Remove "LEGACY" sidebar section
8. [ ] Drop `trades` table (archive first)
9. [ ] Update documentation

**After Phase 5:**
- Codebase is clean and unified
- All trades follow the execution lifecycle
- Ready for AI integration in Phase 6

---

## 🚀 **Local Development Setup**

### Prerequisites
```
✅ XAMPP 8.2 (PHP 8.2.12)
✅ Composer (PHP package manager)
✅ Node.js 20+ (npm)
✅ MySQL 8
```

### Installation Steps

```bash
# 1. Navigate to project
cd e:\xampp82\htdocs\tradegenome

# 2. Install PHP dependencies
composer install

# 3. Install Node dependencies
npm install

# 4. Set up environment
cp .env.example .env

# 5. Generate app key
php artisan key:generate

# 6. Run migrations
php artisan migrate

# 7. Build frontend assets
npm run build
```

### Running Locally

```bash
# Terminal 1: Laravel backend server
php artisan serve --host=0.0.0.0 --port=8000

# Terminal 2: Vite development server (hot reload)
npm run dev

# Terminal 3 (optional): Queue worker
php artisan queue:listen

# Terminal 4 (optional): Log viewer
php artisan pail
```

### Access Points
- **Application:** http://localhost:8000
- **Hot Reload:** http://localhost:5173
- **Default Credentials:** See `.env` file (MySQL root, no password)

---

## 🔑 **Key Concepts**

### State Machine
A strict workflow that prevents invalid transitions:
- PLANNED (idea exists) → OPEN (first fill) → CLOSED (position finalized)
- Alternative paths: PLANNED → CANCELLED, OPEN → ABANDONED

### Execution Lifecycle
Complete tracking from idea to closing:
- **Plan Phase:** Define the trade (quantity, entry, stop, target)
- **Open Phase:** Record first leg
- **Leg Phase:** Add additional fills/exits
- **Close Phase:** Finalize and calculate P&L

### Strategy Versioning
Immutable rule snapshots that track strategy evolution:
- Strategy can have multiple versions
- Each execution is linked to a specific version
- Know exactly which rule set produced which results

### User-Scoped Authorization
Every query filters by `user_id`:
- Repository methods scope queries
- Policies enforce at route/component level
- Private file storage for uploads

### Domain-Driven Design
Business logic organized by context:
- Minimal controllers (routing only)
- Rich domain models with behavior
- Service layer for orchestration
- Repository pattern for data access

---

## 📚 **Team Guidelines**

### Before Coding
1. Read [CODING_STANDARDS.md](../CODING_STANDARDS.md)
2. Read [SYSTEM_ARCHITECTURE.md](../SYSTEM_ARCHITECTURE.md)
3. Familiarize yourself with the domain you're working in
4. Check [ROADMAP.md](./ROADMAP.md) for current phase priorities

### When Adding Features
1. Create Action class for the operation
2. Create DTO for data transfer
3. Add Event class for side-effects
4. Register Listener if needed
5. Create Livewire component for UI
6. Write tests in `tests/Feature/` or `tests/Unit/`

### Code Style
- **Folder structure:** Follow DDD pattern in `app/Domain/`
- **Naming:** Action classes end in `Action`, DTOs end in `Data`
- **Enums:** Use backed enums for all categorical values
- **Validation:** Use Livewire `rules()` or Form Requests
- **Authorization:** Enforce at route and component level

### Database Changes
1. Create migration with descriptive name
2. Add foreign key constraints
3. Add indexes for hot-path queries
4. Document schema change in DATABASE_DESIGN.md

### Testing
- Write Feature tests for workflows
- Write Unit tests for business logic
- Test authorization policies
- Test state machine transitions

---

## 🤝 **Contributing**

**Got a question or stuck?**
1. Check the docs in `/docs/`
2. Ask in team chat with context
3. Open an issue on GitHub with reproduction steps

**Found a bug?**
1. Describe the issue
2. Provide steps to reproduce
3. Attach error logs

**Want to propose a feature?**
1. Discuss in team chat first
2. Check ROADMAP.md for planned phases
3. Open a GitHub discussion

---

## 📞 **Contacts & Resources**

- **Framework Docs:** https://laravel.com/docs
- **Livewire Docs:** https://livewire.laravel.com
- **Eloquent Docs:** https://laravel.com/docs/eloquent
- **Tailwind CSS:** https://tailwindcss.com

---

**Last Updated:** May 11, 2026  
**Version:** 1.0  
**Status:** Team Sync Point ✅

This document is the single source of truth for project understanding. Update it when:
- New domains are created
- Phases are completed
- Architecture changes
- New conventions are established

All team members should pull the latest version before starting work.
