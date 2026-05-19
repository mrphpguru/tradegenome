# TradeGenome — Coding Standards

## 1. Folder Structure

All business logic lives under `app/Domain/` organized by bounded context:

```
app/Domain/<Context>/
├── Actions/        # Single-responsibility command classes
├── DTOs/           # Immutable data transfer objects
├── Enums/          # PHP 8.1+ backed enums
├── Events/         # Domain events
├── Exceptions/     # Context-specific exceptions
├── Jobs/           # Queued background jobs
├── Listeners/      # Event listeners
├── Models/         # Eloquent models
├── Repositories/
│   ├── Contracts/  # Interface definitions
│   └── Eloquent/   # Eloquent implementations
├── Services/       # Orchestration services
├── StateMachines/  # State transition guards
└── Support/        # Helpers and calculators
```

**Current bounded contexts:** AI (scaffolded), Behavior, Execution, Identity (scaffolded), Journal, Media, Review, Strategy, Trades (legacy).

---

## 2. Controller Responsibilities

Controllers are **thin routing endpoints only**. They must NOT contain:
- Database queries
- Business logic
- Validation (handled by Livewire `rules()` or Form Requests)

In this project, most routes use `Route::view()` to render Blade templates directly. Livewire components handle all interactivity. Traditional controllers exist only for auth (Breeze).

---

## 3. Service Layer

Services orchestrate multi-step domain operations. They live in `Domain/<Context>/Services/`.

**Rules:**
- Services receive DTOs, not raw request data
- Services call Actions for individual steps
- Services dispatch Events for side-effects
- Services are injected via constructor DI, resolved from the container

Example: `ExecutionService::plan(ExecutionPlanData $data)` creates a planned execution, dispatches `ExecutionPlanned` event.

---

## 4. Repository Pattern

All data access goes through repository contracts, bound in `DomainServiceProvider`:

```php
// Contract
interface StrategyExecutionRepository {
    public function aggregatesForUser(int $userId, ?ExecutionEnvironment $env = null): array;
    public function recentForUser(int $userId, int $limit = 5, ?ExecutionEnvironment $env = null): Collection;
    public function listForUser(int $userId, int $perPage = 25, array $filters = []): LengthAwarePaginator;
    public function findForUser(int $id, int $userId): ?StrategyExecution;
    public function countForUserByStatus(int $userId, ExecutionStatus $status, ?ExecutionEnvironment $env = null): int;
}

// Implementation
class EloquentStrategyExecutionRepository implements StrategyExecutionRepository { ... }

// Binding (DomainServiceProvider)
StrategyExecutionRepository::class => EloquentStrategyExecutionRepository::class,
```

**Rules:**
- Never use Eloquent directly in Livewire components or controllers
- All queries must scope by `user_id` (enforced in repository implementation)
- Repository methods return Models or Collections, not Query Builders

---

## 5. DTOs (Data Transfer Objects)

DTOs are immutable `readonly` classes used to pass validated data between layers:

```php
final readonly class ExecutionPlanData {
    public function __construct(
        public int $userId,
        public int $strategyVersionId,
        public string $symbol,
        public Market $market,
        public Direction $direction,
        public CarbonImmutable $plannedAt,
        // ...
    ) {}
}
```

**Rules:**
- Always `final readonly`
- Use typed properties with enum types where applicable
- Construct from validated Livewire input, not raw request arrays

---

## 6. Action Classes

Single-responsibility command objects in `Domain/<Context>/Actions/`:

```php
final class PlanExecution {
    public function __invoke(ExecutionPlanData $data): StrategyExecution { ... }
}
```

**Rules:**
- One public method: `__invoke()` or a descriptively named method
- No side-effects beyond their single responsibility
- Side-effects handled by Events dispatched after the Action completes

---

## 7. Enums

All finite value sets use PHP 8.1+ backed enums:

```php
enum ExecutionStatus: string {
    case Planned   = 'planned';
    case Open      = 'open';
    case Closed    = 'closed';
    case Cancelled = 'cancelled';
    case Abandoned = 'abandoned';
}
```

**Rules:**
- Always `string`-backed for database storage readability
- Store as `VARCHAR` columns (not integers)
- Validate with `Rule::enum(ClassName::class)` in Livewire rules
- Cast in models via `protected function casts()`
- Add helper methods (e.g., `label()`, `color()`, `icon()`) directly on the enum

---

## 8. Validation Standards

Validation happens in Livewire components via `rules()` method:

```php
protected function rules(): array {
    return [
        'symbol' => ['required', 'string', 'max:32'],
        'market' => ['required', Rule::enum(Market::class)],
        'direction' => ['required', Rule::enum(Direction::class)],
        'planned_quantity' => ['nullable', 'numeric', 'gt:0'],
    ];
}
```

**Rules:**
- Always use array syntax, not pipe-delimited strings
- Use `Rule::enum()` for all enum fields
- Numeric fields that represent money/prices: `'numeric', 'gt:0'`
- String fields always have `max:N` constraints matching the database column

---

## 9. State Machines

Financial state transitions are enforced by dedicated state machine classes:

```php
final class ExecutionStateMachine {
    public function assertCanOpen(StrategyExecution $execution): void {
        $this->require($execution, ExecutionStatus::Planned, 'open');
    }
    // Throws InvalidExecutionStateTransition on violation
}
```

**Rules:**
- Every status change must pass through the state machine
- State machines throw typed exceptions, never return booleans
- Document the state diagram in the class docblock

---

## 10. Naming Conventions

| Item | Convention | Example |
|---|---|---|
| Models | Singular PascalCase | `StrategyExecution` |
| Tables | Plural snake_case | `strategy_executions` |
| Columns | snake_case | `planned_entry` |
| Enums | PascalCase | `ExecutionStatus` |
| Enum values | PascalCase (PHP) / snake_case (DB) | `Planned` / `'planned'` |
| DTOs | PascalCase + `Data` suffix | `ExecutionPlanData` |
| Actions | Verb + Noun | `PlanExecution` |
| Services | Noun + `Service` | `ExecutionService` |
| Repositories | Noun + `Repository` | `StrategyExecutionRepository` |
| Policies | Model + `Policy` | `ExecutionPolicy` |
| Livewire | PascalCase | `PlanExecutionForm` |
| Events | PastTense PascalCase | `ExecutionClosed` |
| Jobs | Verb + Noun + `Job` | `AnalyzeExecutionJob` |
| Migrations | Timestamped snake_case | `create_strategy_executions_table` |
| Blade views | kebab-case | `plan-execution-form.blade.php` |
| Config keys | snake_case | `execution_environment` |

---

## 11. Database Migration Standards

- One table per migration file
- Use descriptive names: `create_X_table`, `add_X_to_Y_table`
- Always define `down()` method for rollback
- Foreign keys use `->constrained()->cascadeOnDelete()`
- Add indexes for columns used in WHERE/ORDER BY on hot paths
- Comment non-obvious columns inline
- Decimal fields: `decimal(20, 8)` for prices/quantities

---

## 12. Livewire Component Structure

```php
class PlanExecutionForm extends Component {
    // 1. Public properties (bound to form inputs)
    public string $symbol = '';
    
    // 2. Validation rules
    protected function rules(): array { ... }
    
    // 3. Action methods (called from wire:click)
    public function plan(ExecutionService $service): void { ... }
    
    // 4. Render (inject repositories for read data)
    public function render(StrategyRepository $strategies) { ... }
}
```

**Rules:**
- Inject services/repositories via method injection (not constructor)
- Use `session()->flash()` for success messages after redirects
- Use `$this->redirect()` after successful mutations
- Keep components focused — one form per component

---

## 13. Security Best Practices

- All repository methods must scope by authenticated `user_id`
- Use `->can('view', $model)` on routes with model binding
- Never expose auto-increment IDs in APIs (use UUIDs when building public API)
- Validate file uploads: type, size, and store on private disk
- Use `{{ }}` (escaped) in Blade; `{!! !!}` only for trusted HTML

---

## 14. Logging Standards

- Use Laravel's `Log` facade with structured context
- Log domain events at `info` level
- Log errors with full exception context at `error` level
- Queue job failures logged automatically via `failed_jobs` table
- Development log viewer: `php artisan pail`