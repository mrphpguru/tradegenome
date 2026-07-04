# 12 · Implementation Blueprint

> The file-by-file build map. Grounded in `docs/CODING_STANDARDS.md` (DTOs = `final readonly`,
> Actions = single-purpose, registries/bindings in `DomainServiceProvider`, Livewire under
> `app/Livewire`). An engineer should create every class, route, view, and registration for V1 from
> this doc without an architectural question. Signatures are the contract; bodies follow the cited
> reuse.
>
> **Nothing here contradicts 00–06.** Where a class wraps existing code, the existing surface is
> named so it is reused, not reimplemented (09 §5).

## 1 · Namespace tree

```
app/Domain/Validation/Library/
├── Enums/
│   ├── ExecutionFamily.php
│   └── LibraryTier.php
├── DTOs/
│   ├── LibraryProfile.php
│   ├── CapabilityVerdict.php
│   └── LibraryEntry.php               (view model for the surface)
├── Capability/
│   ├── CapabilityProvider.php         (interface)
│   ├── SystematicSingleCapabilityProvider.php
│   ├── SequentialProcessCapabilityProvider.php
│   ├── CapabilityProviderRegistry.php
│   └── CapabilityResolver.php
├── Cloning/
│   ├── StrategyCloner.php             (interface)
│   ├── SystematicSingleCloner.php
│   ├── SequentialProcessCloner.php
│   └── ClonerRegistry.php
├── Actions/
│   └── CloneLibraryStrategyAction.php
├── Catalog/
│   └── CatalogQuery.php               (read model)
├── Seeding/
│   ├── LibraryProfileValidator.php
│   └── definitions/                   (the launch-12 definitions, code-as-config — 04)
└── Models/
    └── ReferenceBacktest.php          (Phase B)

app/Console/Commands/
├── LibrarySeedCommand.php             (library:seed)
└── LibraryReferenceBacktestCommand.php(library:reference-backtest — Phase B)

app/Livewire/Library/
├── StrategyLibraryIndex.php
└── StrategyLibraryDetail.php

app/Policies/                          (extend existing StrategyPolicy or add LibraryPolicy)
database/migrations/
├── ..._add_cloned_from_id_to_strategy_definitions.php
└── ..._create_reference_backtests_table.php   (Phase B)

resources/views/
├── admin/library/{index,detail}.blade.php     (route shells → mount the Livewire component)
└── livewire/library/{strategy-library-index,strategy-library-detail}.blade.php
```

## 2 · Enums

### `ExecutionFamily` (backed enum)
```php
enum ExecutionFamily: string {
    case SystematicSingle  = 'systematic_single';
    case SequentialProcess = 'sequential_process';
    case StructureSmc      = 'structure_smc';        // registered id; no provider yet (02)
    case OptionsMultileg   = 'options_multileg';
    case FuturesSpread     = 'futures_spread';
    case EventDriven       = 'event_driven';

    public function label(): string;                 // human label for badges/filters
}
```
> Registering an id here does NOT make it runnable — that requires a provider+cloner (§4, §5).
> Ids without a provider resolve to Encyclopedia (ADR-003).

### `LibraryTier` (backed enum)
```php
enum LibraryTier: string {
    case Deployable   = 'deployable';
    case Reference    = 'reference';
    case Encyclopedia = 'encyclopedia';

    public function label(): string;
    public function isCloneable(): bool;             // Deployable|Reference => true
}
```

## 3 · DTOs (`final readonly`)

### `LibraryProfile`
Typed view of `metadata_json.library` (10 §4). `fromArray()` tolerant of missing optional keys;
`toArray()` for the seeder.
```php
final readonly class LibraryProfile {
    public function __construct(
        public int $schemaVersion,
        public ExecutionFamily $family,
        public string $category,
        public string $difficulty,
        public array $overview,        // typed sub-shapes may be promoted to their own DTOs later
        public array $applicability,
        public array $method,
        public array $risk,
        public array $expectation,
        public array $examples,
        public array $relationships,
        public array $tags,
        public array $provenance,
    ) {}
    public static function fromArray(array $a): self;   // reads metadata_json.library
    public function toArray(): array;
    public function summary(): string;                  // overview.summary (card subtitle)
}
```

### `CapabilityVerdict`
```php
final readonly class CapabilityVerdict {
    public function __construct(
        public bool $executable,
        public ?string $reason = null,     // set when !executable ("needs order-block primitive")
        public array $requires = [],       // named platform capabilities (diagnostics/roadmap)
    ) {}
    public static function ok(): self;
    public static function no(string $reason, array $requires = []): self;
}
```

### `LibraryEntry` (surface view model)
What the Index/Detail render — the definition + its resolved tier + (Phase B) reference backtest.
```php
final readonly class LibraryEntry {
    public function __construct(
        public int $id,
        public string $name,
        public LibraryProfile $profile,
        public LibraryTier $tier,
        public bool $cloneable,                 // tier.isCloneable() && cloner supportsClone()
        public ?ReferenceBacktest $reference = null,   // Phase B; null in Phase A
    ) {}
}
```

## 4 · Capability

### `CapabilityProvider` (interface)
```php
interface CapabilityProvider {
    public function family(): ExecutionFamily;
    public function evaluate(StrategyDefinition $s): CapabilityVerdict;   // pure; no candles
}
```

### `SystematicSingleCapabilityProvider`
Thin wrapper over the **existing** `StrategyExpressibility` (09 §5).
```php
final class SystematicSingleCapabilityProvider implements CapabilityProvider {
    public function __construct(private StrategyExpressibility $expressibility) {}
    public function family(): ExecutionFamily => ExecutionFamily::SystematicSingle;
    public function evaluate(StrategyDefinition $s): CapabilityVerdict {
        $r = $this->expressibility->check($s->ruleset ?? []);
        return $r->ok ? CapabilityVerdict::ok() : CapabilityVerdict::no($r->reason ?? 'DSL gap');
    }
}
```

### `SequentialProcessCapabilityProvider`
Codifies the validity checks `StrategyBuilder::save()` already performs (exactly one `EnterWhen` +
an `Exit`, glossary terms resolve, anchors referenced after they are marked).
```php
final class SequentialProcessCapabilityProvider implements CapabilityProvider {
    public function family(): ExecutionFamily => ExecutionFamily::SequentialProcess;
    public function evaluate(StrategyDefinition $s): CapabilityVerdict; // valid StrategyProcess?
}
```

### `CapabilityProviderRegistry`
Same shape as the existing `CandleAcquisitionRegistry` (constructed with an array of providers).
```php
final class CapabilityProviderRegistry {
    /** @param CapabilityProvider[] $providers */
    public function __construct(array $providers);      // keyed by ->family()
    public function for(ExecutionFamily $family): ?CapabilityProvider;   // null ⇒ Encyclopedia
}
```

### `CapabilityResolver` — the single source of "runnable?" (ADR-003)
```php
final class CapabilityResolver {
    public function __construct(
        private CapabilityProviderRegistry $providers,
        private StrategyCoverageProbe $coverage,        // existing
    ) {}

    public function resolve(StrategyDefinition $s): LibraryTier {
        $family = ExecutionFamily::from($s->metadata_json['library']['family']);
        $provider = $this->providers->for($family);
        if ($provider === null) return LibraryTier::Encyclopedia;
        if (! $provider->evaluate($s)->executable) return LibraryTier::Encyclopedia;
        $instrument  = strtoupper($s->instrument_scope[0] ?? '');
        $granularity = Granularity::tryFrom((string) $s->timeframe) ?? Granularity::M1;
        return $this->coverage->probe($instrument, $granularity) === null
            ? LibraryTier::Reference : LibraryTier::Deployable;
    }
}
```
> **Refactor task (Build Order):** `StrategyLabHome` currently computes `expressible && coverage`
> inline. Migrate it to call `CapabilityResolver` so Lab and Library never disagree (09 §4 rule 5).

## 5 · Cloning

### `StrategyCloner` (interface)
```php
interface StrategyCloner {
    public function family(): ExecutionFamily;
    public function supportsClone(): bool;                              // false ⇒ no clone button
    public function clone(StrategyDefinition $house, User $user): StrategyDefinition;
}
```

### `SystematicSingleCloner` / `SequentialProcessCloner`
Both deep-copy the executable binding into a **user-owned** `StrategyDefinition`, stamp
`cloned_from_id`, and copy the thesis (03 §2). Reuse:
- name-dedup → `"My <name>"` with numeric suffix if taken (per user).
- thesis: `StrategyThesis::record($clone, $user, $house->thesis?->toData(), lock: false)` — copied
  but **unlocked** so the trader can adjust before locking (existing `record()` + `toData()`).
- `SystematicSingleCloner` copies `ruleset` (may reuse `DefinitionToDraft` for the Lab landing).
- `SequentialProcessCloner` copies `process_json`; Lab landing = `lab.build` (StrategyBuilder).
```php
final class SequentialProcessCloner implements StrategyCloner {
    public function supportsClone(): bool => true;
    public function clone(StrategyDefinition $house, User $user): StrategyDefinition {
        return StrategyDefinition::create([
            'created_by'      => $user->id,
            'influencer_id'   => null,
            'cloned_from_id'  => $house->id,
            'name'            => $this->dedupName($house->name, $user),
            'instrument_scope'=> $house->instrument_scope,
            'timeframe'       => $house->timeframe,
            'style'           => $house->style,
            'status'          => StrategyStatus::Encoded,
            'ruleset'         => [],
            'process_json'    => $house->process_json,
        ]); // + thesis copy (unlocked), + optional workflow event
    }
}
```
> Unsupported families (structure_smc, options_multileg, …) register **no cloner** (or one with
> `supportsClone() = false`) ⇒ the Detail page shows no clone button (05 §3, ADR-002).

### `ClonerRegistry`
Mirrors `CapabilityProviderRegistry`. `for(ExecutionFamily): ?StrategyCloner`.

## 6 · Action

### `CloneLibraryStrategyAction`
The one write path (03). Orchestrates: authorize → dispatch to family cloner → (optional) workflow
event → return the new strategy for redirect.
```php
final class CloneLibraryStrategyAction {
    public function __construct(private ClonerRegistry $cloners) {}
    public function execute(StrategyDefinition $house, User $user): StrategyDefinition {
        abort_unless($house->created_by === null, 403);          // house entries only (ADR-002)
        $family = ExecutionFamily::from($house->metadata_json['library']['family']);
        $cloner = $this->cloners->for($family);
        abort_if($cloner === null || ! $cloner->supportsClone(), 403);
        return DB::transaction(fn () => $cloner->clone($house, $user));
    }
}
```

## 7 · Catalog read model

### `CatalogQuery`
The only reader of the catalog (10 §5). Returns resolved `LibraryEntry` view models.
```php
final class CatalogQuery {
    public function __construct(
        private CapabilityResolver $resolver,
        private ClonerRegistry $cloners,
    ) {}
    /** @return Collection<int,LibraryEntry> */
    public function all(array $filters = []): Collection;      // house entries → resolve → filter
    public function find(StrategyDefinition $s): LibraryEntry; // single, for Detail
}
```
- Base query: `whereNull('created_by')->whereNotNull(json library key)->orderBy('name')` (10 §5).
- Resolves tier per row via `CapabilityResolver`; sets `cloneable` from tier + cloner.
- Applies `metadata_json.library.*` filters + the in-memory "Deployable only" toggle.
- Phase B: eager-loads the `ReferenceBacktest` for Deployable entries.

## 8 · Models

### `StrategyDefinition` (existing — add one relation)
```php
public function clonedFrom(): BelongsTo   // belongsTo(self, 'cloned_from_id')
public function referenceBacktest(): HasOne // Phase B
```
No other change; `cloned_from_id` is mass-assignable (add to `$fillable`).

### `ReferenceBacktest` (new, Phase B)
Model over the table in 10 §3. Casts `metrics`, `window_from/to`, `computed_at`. Helper
`isVerified(int $minTrades): bool` (`trades >= $minTrades`) for the Verified gate (08).

## 9 · Console commands

### `LibrarySeedCommand` (`library:seed`)
Idempotent by `name` (same pattern as `LabSeedStrategiesCommand`). For each of the launch-12
definitions: validate via `LibraryProfileValidator` (fail-closed), `updateOrCreate` a house
`StrategyDefinition` with `metadata_json.library` + executable binding (04). Single writer of house
content (ADR-007).

### `LibraryReferenceBacktestCommand` (`library:reference-backtest`) — Phase B
For each Deployable entry, run the existing backtest/capital engine over the configured window and
`updateOrCreate` a `reference_backtests` row (10 §3). Records `engine_version` for recompute
triggers (08, 11).

### `LibraryProfileValidator`
Asserts required keys, known `schema_version`, controlled-vocab ranges (10 §4.3), and the content
lint (no forbidden vocab / no numeric performance claims — ADR-005). Reused by the seeder and by a
CI test (14).

## 10 · Presentation

### Routes (`routes/web.php`, mirroring the `lab.*` block)
```php
Route::view('/library', 'admin.library.index')->middleware('verified')->name('library.home');
Route::get('/library/{strategy}',
    fn (StrategyDefinition $strategy) => view('admin.library.detail', ['strategy' => $strategy]))
    ->middleware('verified')->name('library.strategy');
```
`admin/library/{index,detail}.blade.php` are thin shells that mount the Livewire components
(same as `admin.lab.*`).

### `StrategyLibraryIndex` (Livewire)
Read-only shelf (05 §2). Public filter props (`category`, `family`, `difficulty`, `deployableOnly`,
`search`). `render(CatalogQuery $catalog)` → grouped `LibraryEntry` collection. Single root `<div>`.

### `StrategyLibraryDetail` (Livewire)
```php
class StrategyLibraryDetail extends Component {
    public StrategyDefinition $strategy;
    public function mount(StrategyDefinition $strategy): void {
        abort_unless($strategy->created_by === null
            && isset($strategy->metadata_json['library']), 404);   // house catalog entries only
    }
    public function clone(CloneLibraryStrategyAction $action) {     // wired to the Clone button
        $new = $action->execute($this->strategy, auth()->user());
        $family = ExecutionFamily::from($this->strategy->metadata_json['library']['family']);
        return $family === ExecutionFamily::SequentialProcess
            ? $this->redirectRoute('lab.build', navigate: true)     // pre-load handled in builder
            : $this->redirectRoute('lab.strategy', ['strategy' => $new->id], navigate: true);
    }
    public function render(CatalogQuery $catalog, StrategyNarrator $n, ProcessNarrator $pn);
}
```
The Clone button is rendered only when `LibraryEntry.cloneable` (05 §3). Rules-as-prose reuses the
existing narrators.

### Authorization
Viewing: house entries are world-readable to authenticated users (mirrors `StrategyDetail`'s
`created_by === null` allowance). Cloning: `CloneLibraryStrategyAction` enforces house-only +
cloneable-family. If a policy is preferred, add `LibraryPolicy@clone`; otherwise the Action's
`abort_unless`/`abort_if` is sufficient for V1.

## 11 · Service-provider registration (`DomainServiceProvider::register()`)

Register the two registries as singletons, seeded with the two live providers/cloners — the exact
pattern already used for `CandleAcquisitionRegistry` / `DatasetGateway`:
```php
$this->app->singleton(CapabilityProviderRegistry::class, fn ($app) =>
    new CapabilityProviderRegistry([
        $app->make(SystematicSingleCapabilityProvider::class),
        $app->make(SequentialProcessCapabilityProvider::class),
    ]));
$this->app->singleton(ClonerRegistry::class, fn ($app) =>
    new ClonerRegistry([
        $app->make(SystematicSingleCloner::class),
        $app->make(SequentialProcessCloner::class),
    ]));
```
> Adding a family later = one more entry in each array (+ its provider/cloner class). Nothing else
> changes — the "deploy any type, one by one" mechanism (02 §7), realized in one file.

## 12 · Reuse map (build nothing that already exists)

| Need | Reused surface | New wrapper |
|---|---|---|
| Expressibility | `StrategyExpressibility::check()` | `SystematicSingleCapabilityProvider` |
| Coverage | `StrategyCoverageProbe::probe()` | `CapabilityResolver` |
| Process shape | `StrategyProcess`, `ProcessStep` | providers/cloner (read/copy only) |
| Thesis copy | `StrategyThesis::record(..., lock:false)`, `->toData()` | `*Cloner` |
| Flat-ruleset editable landing | `DefinitionToDraft::clone()` | `SystematicSingleCloner` |
| Rules-as-prose | `StrategyNarrator`, `ProcessNarrator` | `StrategyLibraryDetail` |
| Reference backtest | `LabBacktestService` / capital engine | `LibraryReferenceBacktestCommand` |
| Registry pattern | `CandleAcquisitionRegistry` (reference impl) | the two Library registries |
| Seeder pattern | `LabSeedStrategiesCommand` | `LibrarySeedCommand` |

## 13 · Phase mapping (→ Build Order, 13)

- **P1 (read-only catalog):** Enums, `LibraryProfile`, `CapabilityVerdict`, both providers,
  `CapabilityProviderRegistry`, `CapabilityResolver`, `CatalogQuery`, `LibraryEntry`,
  `StrategyLibraryIndex/Detail`, routes/views, `library:seed` + `LibraryProfileValidator`, the
  launch-12 definitions, the `StrategyLabHome`→resolver refactor. **No clone yet.**
- **P2 (clone bridge):** `cloned_from_id` migration, `StrategyCloner` + two cloners,
  `ClonerRegistry`, `CloneLibraryStrategyAction`, Clone button wiring, optional workflow event.
- **P3 (content render):** full `LibraryProfile` sections on Detail (schema already seeded in P1).
- **P4 (reference backtests / Verified):** `reference_backtests` migration + model,
  `LibraryReferenceBacktestCommand`, the Evidence block + Verified badge.
- **P5+ (families):** register a new provider+cloner per family (02 §7) — no other change.
