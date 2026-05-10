# TradeGenome — System Architecture

## 1. High-Level Architecture

The system is a **Laravel monolith** with a planned **Python FastAPI sidecar** for AI operations.

- **Laravel 12** handles all user-facing functionality: auth, UI, domain logic, data access, queue dispatch.
- **Python FastAPI** (planned) handles compute-heavy AI: mistake detection, behavioral scoring, clustering, sentiment analysis.
- **MySQL 8** is the primary data store.
- **Redis** is planned for cache, sessions, and queue (currently using database driver).
- **AdminLTE 3 + Livewire 3** renders the UI with reactive forms.

Communication between Laravel and FastAPI will use **queued HTTP jobs**: Laravel dispatches a job, the worker POSTs to FastAPI, and stores the result as an `AiInsight` record.

---

## 2. Laravel App Responsibilities

| Responsibility | Implementation |
|---|---|
| Authentication | Breeze + Livewire Volt |
| Authorization | Policy classes per domain model via `Gate::policy()` |
| UI Rendering | AdminLTE Blade layouts + Livewire components |
| Domain Logic | Action classes and Services in `app/Domain/` |
| Data Access | Repository pattern (contract + Eloquent) |
| State Management | `ExecutionStateMachine` for status transitions |
| Queue Dispatch | Database queue (Redis in production) |
| File Storage | Local disk (S3 in production) |

## 3. Python AI Engine (Planned)

Scaffolded but not yet implemented:
- `app/Domain/AI/Clients/Contracts/` — FastAPI client interface
- `app/Domain/AI/Clients/Http/` — HTTP implementation
- `app/Domain/AI/Pipelines/` — Analysis pipeline stages
- `app/Domain/AI/Prompts/` — LLM prompt templates
- `AIServiceProvider` — Bindings for client and LLM providers

## 4. Queue Architecture

| Setting | Current | Production Target |
|---|---|---|
| Driver | `database` | `redis` |
| Workers | `queue:listen` via `composer dev` | Supervisor-managed |
| Retry | `--tries=1` | `--tries=3` with backoff |

## 5. Domain Layer Structure

Each bounded context in `app/Domain/` follows:

```
Domain/<Context>/
├── Actions/          # Single-responsibility commands
├── DTOs/             # Data Transfer Objects
├── Enums/            # PHP 8 backed enums
├── Events/           # Domain events
├── Exceptions/       # Domain-specific exceptions
├── Jobs/             # Queued jobs
├── Listeners/        # Event listeners
├── Models/           # Eloquent models
├── Repositories/     # Contract interfaces + Eloquent implementations
├── Services/         # Orchestration services
├── StateMachines/    # State transition guards
└── Support/          # Helpers (e.g., PnlCalculator)
```

**Active domains:** AI, Execution, Identity, Journal, Media, Strategy, Trades (legacy)

## 6. Event-Driven Design

Domain events decouple side-effects from core actions:
- `ExecutionClosed` → Update stats, trigger AI analysis, notify user
- `StrategyVersionPublished` → Invalidate cache
- Events dispatched from Action classes; Listeners handle side-effects

## 7. Security Architecture

- Session-based auth (bcrypt, 12 rounds)
- Policy authorization at route + component level
- All repository queries scoped by `user_id`
- Livewire validation with `Rule::enum()` on all enum fields
- Blade auto-escaping for XSS prevention
- Private disk storage for uploads

## 8. Deployment (Current)

Local development via XAMPP + `composer dev` which runs concurrently:
- `php artisan serve`
- `php artisan queue:listen`
- `php artisan pail` (log viewer)
- `npm run dev` (Vite)

Production target: Docker containers for web, queue worker, scheduler, and Python AI engine.

## 9. Key Folder Structure

```
app/
├── Domain/           # 7 bounded contexts (DDD)
├── Http/Controllers/ # Minimal (auth only)
├── Livewire/         # 16 reactive components
├── Models/           # User (framework level)
├── Policies/         # 4 authorization policies
├── Providers/        # App, Domain, AI, Volt
└── View/Components/  # Blade components
```

See [DATABASE_DESIGN.md](DATABASE_DESIGN.md) for full schema and [CODING_STANDARDS.md](CODING_STANDARDS.md) for conventions.