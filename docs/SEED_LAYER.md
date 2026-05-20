# TradeGenome — Seed Layer (Phase SD-1)

> Canonical architecture reference for the deterministic behavioral
> seed system. Owned by the `Seeds` domain. Read this before adding
> any scenario, fixture builder, persona, or seed CLI command.
> Builds on `docs/ANALYTICS_FOUNDATION.md`, `docs/INSIGHT_LAYER.md`,
> `docs/LEGACY_CUTOVER.md`. Per-scenario behavioral specifications live
> in `docs/CANONICAL_SCENARIOS.md`.

## 1. Purpose & Scope

The Seed Layer is not demo data. It is a **deterministic analytical
verification substrate** — the same seed run always produces identical
analytics, identical workflow timing, identical insights, identical
cognition surfaces. No unstable randomness anywhere.

The platform now contains replay semantics, analytics, behavioral
signals, cognition mismatch detection, workflow reflection, insight
surfaces, and strategy evolution analysis. Each layer needs a stable
ground truth to validate against. Seeds become that ground truth.

**In scope for SD-1**:
- Deterministic clock + UUID generation
- Provenance tracking (every seeded entity is identifiable + cleanable)
- Reusable fixture builders bypassing the lifecycle orchestrator
- Canonical scenarios that intentionally trigger specific behaviors
- 5 canonical personas representing distinct behavioral archetypes
- A composite GoldenAnalyticalSet exercising every analytics surface
- CLI scaffolding for invocation and verification
- A verification CLI that becomes a future CI gate

**Explicitly out of scope**:
- Faker-style random data
- "Demo" rows without analytical intent
- Production environment seeding (guard refuses)
- Reseeding within tests (tests build their own data inline)

## 2. Sprint Breakdown

| Sprint | Scope | Status |
|---|---|---|
| **Sprint 1** | DeterministicClock, DeterministicUuid, base fixture builders, provenance support, CanonicalScenario contract, AveragingLoserScenario, minimal GoldenAnalyticalSet, CLI scaffolding, verification tests, this doc | shipped |
| **Sprint 2** | DisciplinedScalerScenario (Alice), OversizedPositionScenario (Carol's secondary), StrategyEvolutionScenario (Eve), EvidenceFixture + reusable asset pack, LegacyTradeFixture, LegacyCleanTraderScenario, LegacyAnomalousTraderScenario, ReplayIntegrityChecker, AnalyticsSnapshotTest, verifier expansion, `composer test:seeds` CI gate | shipped |

## 3. Architectural Overview

```
app/Domain/Seeds/
├── Clock/              # DeterministicClock — fixed anchor 2026-05-15 09:00 IST
├── Support/            # EnvironmentGuard, DeterministicUuid, ProvenanceRecorder
├── Models/             # SeedProvenance (audit row per seeded entity)
├── Contracts/          # CanonicalScenario, CanonicalPersona interfaces
├── Fixtures/           # Per-entity builders: Strategy, StrategyVersion, Execution, Leg, Signal, Review, Journal, WorkflowEvent, Evidence, EvidenceAssetPack, LegacyTrade
├── Scenarios/          # AveragingLoserScenario, OversizedPositionScenario, DisciplinedScalerScenario, StrategyEvolutionScenario
│   └── Legacy/         # LegacyCleanTraderScenario, LegacyAnomalousTraderScenario
├── Personas/           # Alice, Bob, Carol, Dave, Eve + LegacyCleanTrader, LegacyAnomalousTrader
├── Sets/               # SeedRegistry, GoldenAnalyticalSet — composite, opt-in
└── Verifiers/          # GoldenSetVerifier (invariants), ReplayIntegrityChecker (pnl reproducibility)
```

```
app/Console/Commands/
├── SeedListCommand                  # php artisan seed:list
├── SeedScenarioCommand              # php artisan seed:scenario --scenario=... --user=...
├── SeedGoldenSetCommand             # php artisan seed:golden-set
└── SeedVerifyGoldenCommand          # php artisan seed:verify-golden
```

**One-way boundary**: `app/Domain/Seeds/` consumes domain models +
fixture builders. Nothing in `app/Domain/` (other than `Seeds/`)
depends on the Seeds layer. The standard `database/seeders/DatabaseSeeder`
does **not** auto-include SD-1 — golden seeds are explicitly opt-in via
the CLI commands above.

## 4. Determinism Rules (load-bearing)

**No `now()`, `rand()`, `fake()`, `Str::random()` anywhere inside the
Seeds domain.** All time generation flows through `DeterministicClock`.
All identifier generation flows through `DeterministicUuid`. Violating
this rule breaks analytics regression locking.

### `DeterministicClock`

Fixed anchor: **`2026-05-15 09:00:00 Asia/Kolkata`**.

```php
final readonly class DeterministicClock
{
    public function __construct(public CarbonImmutable $anchor) {}

    public static function default(): self;

    public function daysAgo(int $days): CarbonImmutable;
    public function dayOffsetAt(int $dayOffset, int $hour, int $minute): CarbonImmutable;
    public function nextTradingDay(CarbonImmutable $from): CarbonImmutable;  // skips weekends
    public function sessionOpen(int $dayOffset): CarbonImmutable;            // 09:15 IST
    public function sessionClose(int $dayOffset): CarbonImmutable;           // 15:30 IST
}
```

CLI commands accept `--anchor=YYYY-MM-DD` to override for demo polish.
Tests always use `DeterministicClock::default()` unless explicitly
testing anchor-relative behavior.

### `DeterministicUuid`

```php
DeterministicUuid::from(
    scenario: 'averaging_loser',
    entity: 'execution',
    ordinal: 4,
); // returns stable UUID v5 string
```

Used for:
- Workflow `session_hash` values during seeding (so seed-generated events have stable session identifiers)
- Behavioral signal `artifact_hash` values
- Future evidence file paths (Sprint 2)
- Any other ID that would otherwise use `Str::ulid()` / `Str::uuid()` inside scenarios

Output is a real UUID v5 (RFC 4122) using a fixed SD-1 namespace UUID
so the strings round-trip through any UUID-aware system unchanged.

## 5. Provenance Tracking

**Every seeded entity gets a `seed_provenance` row.** Schema:

```
seed_provenance
    id              bigint PK
    entity_type     varchar(64)         # 'strategy', 'execution', 'leg', etc. — logical alias not FQN
    entity_id       bigint
    seed_source     varchar(64)         # 'sd1'
    seed_persona    varchar(64) NULL    # 'alice', 'bob', 'carol', ...
    seed_scenario   varchar(96)         # 'averaging_loser', etc.
    seed_version    varchar(16)         # '1.0' (sprint version)
    payload         json NULL
    seeded_at       timestamp
    timestamps

    UNIQUE (entity_type, entity_id)
    INDEX (seed_persona, seed_scenario)
```

`ProvenanceRecorder` is the single API:

```php
$recorder->record(
    $model,
    scenario: 'averaging_loser',
    persona: 'carol',
    payload: ['narrative_day' => 5],
);
```

The recorder is invoked automatically by every Fixture builder's
`create()` method — scenarios don't have to remember.

**Cleanup pattern**: `seed:golden-set` and `seed:scenario --reset`
look up entities via `seed_provenance` and cascade-delete them. No
provenance row = not seeded = never touched by cleanup. This is the
safety net that prevents accidental wipes of real user data.

`payload` is a free-form JSON column for scenario-specific metadata
(e.g., "this is the 5th averaging-loser trade in the narrative"). Used
by verifiers and future AI grounding pipelines.

## 6. Fixture Builders

One class per entity in `app/Domain/Seeds/Fixtures/`. Builder pattern
(explicit, chainable), not Factory pattern.

| Fixture | Builds | Sprint |
|---|---|---|
| `StrategyFixture` | Strategy + StrategyVersion(s) | 1 |
| `ExecutionFixture` | StrategyExecution with planned_at/opened_at/closed_at from clock | 1 |
| `LegFixture` | TradeLeg with executed_at from clock | 1 |
| `SignalFixture` | BehavioralSignal with deterministic artifact_hash | 1 |
| `ReviewFixture` | ExecutionReview + ExecutionReviewVersion | 1 |
| `JournalFixture` | JournalEntry | 1 |
| `WorkflowEventFixture` | WorkflowEvent with deterministic session_hash | 1 |
| `EvidenceFixture` | ExecutionEvidence with asset-pack file path | 2 |
| `LegacyTradeFixture` | Legacy `trades` row for Phase 5 testing | 2 |

**Critical default**: fixtures **bypass** `ExecutionLifecycleOrchestrator::replay()`
AND `BehavioralSignalDetector`. They write directly to the DB. This means:
- Seeded `realized_pnl` is exactly what the scenario specifies
- Seeded signals are exactly the types the scenario declares
- Reviews aren't auto-created by lifecycle hooks

This is deliberate. Seeds are an **analytical truth fixture**, not a
behavioral simulation. Scenarios that explicitly test orchestrator
behavior can opt into replay via a future `Scenario::withReplayVerification()`
mode (Sprint 2).

Every fixture's `create()` method ends with `ProvenanceRecorder::record(...)`.

## 7. CanonicalScenario Contract

```php
interface CanonicalScenario
{
    public function id(): string;                  // 'averaging_loser'
    public function description(): string;
    public function expectedSignals(): array;      // list of {type, min_count}
    public function expectedMetrics(): array;      // list of {key, approximate_value}
    public function tags(): array;                 // ['behavioral', 'cognitive_mismatch', ...]

    public function build(User $user, DeterministicClock $clock): void;
}
```

`id()` is the kebab-case slug used in CLI `--scenario=` arguments and
in `seed_provenance.seed_scenario` rows.

`expectedSignals()` and `expectedMetrics()` are the load-bearing
metadata for `GoldenSetVerifier` — they declare what the scenario
asserts will be true after building. Mismatch → verifier fails.

## 8. CanonicalPersona Contract

```php
interface CanonicalPersona
{
    public function id(): string;       // 'alice'
    public function name(): string;     // 'Alice — Patient Scaler'
    public function email(): string;    // 'alice@tradegenome.test'
    public function description(): string;

    public function scenariosFor(DeterministicClock $clock): array;  // list<CanonicalScenario>
}
```

All persona emails end in `@tradegenome.test` for unambiguous
identification + safe cleanup. The golden-set CLI ONLY wipes users
whose email matches that pattern — real user accounts are untouchable.

Registered personas:

| Persona | Archetype | Scenarios (Sprint 1) | Scenarios (Sprint 2) | Scenarios (SD-1b deferred) |
|---|---|---|---|---|
| Alice | Patient scaler | — | `DisciplinedScalerScenario` | — |
| Bob | Revenge re-entry | — | — | `RevengeReentryScenario` |
| **Carol** | **Averaging loser** | **`AveragingLoserScenario`** | `OversizedPositionScenario` | — |
| Dave | Fearful early exit | — | — | `EarlyExitFearfulScenario` |
| Eve | Strategy evolver | — | `StrategyEvolutionScenario` | — |
| LegacyCleanTrader | (system) | — | `LegacyCleanTraderScenario` | — |
| LegacyAnomalousTrader | (system) | — | `LegacyAnomalousTraderScenario` | — |

Bob and Dave ship users but no trading data after Sprint 2 — their
scenarios are deferred to SD-1b per `docs/task.md` §2. They exist as
empty cohorts so analytics smoke-checks can verify the per-user scoping
invariant ("no data" surfaces don't crash).

## 9. Operational Safety Rules

1. **`EnvironmentGuard::assertNotProduction()`** is called at the
   entry point of every public seed method. Throws if `APP_ENV === 'production'`.
2. **Persona email namespacing** (`*@tradegenome.test`). Golden-set
   wipe scans for this pattern only.
3. **Cascade-delete via provenance**: `seed:golden-set --reset` finds
   entities through `seed_provenance` and deletes them. No provenance =
   not touched.
4. **No `DatabaseSeeder` integration**: SD-1 is opt-in via explicit CLI.
5. **Anchor is a fixed date**, not `now()`. Override per-invocation.
6. **Seed data is read-only after creation**. Tests must not mutate it
   — clone or build new instead.

## 10. Verification Tooling

`php artisan seed:verify-golden` runs `GoldenSetVerifier`. After
Sprint 2 the verifier covers:

**Presence**
- All 7 persona users exist with correct emails (5 archetypes + 2 legacy)
- Every persona has a corresponding `seed_provenance` row
- Every seeded execution and signal has a provenance row

**Carol** (AveragingLoser + OversizedPosition)
- ≥8 closed executions
- ≥4 `averaged_loser` signals
- ≥4 `oversized_position` signals
- ≥8 review versions with `discipline_score ≤ 2`
- Signal-row invariants: all `detected`, all `mechanical` tier, unique non-null `artifact_hash`
- `executionBehavior.sampleSize` matches closed count
- `signalCorrelation` has rows for both `averaged_loser` and `oversized_position`
- `workflowFriction.totalEvents ≥ 16`

**Alice** (DisciplinedScaler)
- ≥4 closed executions
- ≥4 `scaled_winner` signals
- ≥4 review versions with `discipline_score ≥ 4`
- ≥4 evidence rows
- Signal-row invariants

**Eve** (StrategyEvolution)
- Exactly 3 strategy versions
- ≥14 closed executions
- Expectancy is monotonically increasing v1 < v2 < v3

**Legacy fixtures**
- `legacy_clean_trader` has exactly 5 trades, zero modern executions
- `legacy_anomalous_trader` has exactly 5 trades, all 5 tagged with an anomaly in `seed_provenance.payload.anomaly`

**Replay integrity** (proves the determinism canary)
- For every seeded closed execution, `realized_pnl` reproduces from
  `trade_legs` via `PnlCalculator::realizedFromLegs()` within `0.01` tolerance.
- Powered by `ReplayIntegrityChecker`. Runs automatically as part of
  `seed:verify-golden`; can also be invoked alone for finer-grained
  reporting.

**Analytics snapshot** (separate test, not part of `verify-golden`)
- `tests/Feature/Domain/Seeds/AnalyticsSnapshotTest` builds the
  golden set and compares the analytics output (sample sizes,
  decimal-string metric values) against
  `tests/Fixtures/seeds/golden_analytics_snapshot.php`.
- Regenerate after intentional seed changes:
  `SEED_SNAPSHOT_UPDATE=1 php artisan test --filter=AnalyticsSnapshot`.

**CI gate**: `composer test:seeds` runs `php artisan test --filter=Seeds`
end-to-end (clock + uuid unit tests, provenance integration, full
golden-set apply + verify + snapshot + replay integrity).

Exit code 0 if all invariants hold, non-zero on any failure with a
specific report of what diverged.

**SD-1b deferred** (post-Sprint 2): RevengeReentryScenario (Bob),
EarlyExitFearfulScenario (Dave).

## 11. CLI Commands

```
php artisan seed:list
    Lists every registered persona and scenario with id() / description() / tags()

php artisan seed:scenario --scenario=<id> --user=<id>
    Runs one scenario against one user. User must exist (no auto-create in Sprint 1).

php artisan seed:golden-set [--reset]
    Wipes seed users (*@tradegenome.test) via provenance, recreates them, applies
    each persona's scenarios. --reset is mandatory if any seed users already exist.

php artisan seed:verify-golden
    Runs the GoldenSetVerifier. Exit 0 if all invariants hold.
```

All commands call `EnvironmentGuard::assertNotProduction()` first.

## 12. Implementation Priority

| # | Deliverable | Sprint |
|---|---|---|
| 1 | `DeterministicClock` | 1 |
| 2 | `DeterministicUuid` | 1 |
| 3 | `seed_provenance` table + `SeedProvenance` model + `ProvenanceRecorder` | 1 |
| 4 | `EnvironmentGuard` | 1 |
| 5 | `CanonicalScenario` + `CanonicalPersona` contracts | 1 |
| 6 | Base fixture builders (Strategy, Execution, Leg, Signal, Review, Journal, WorkflowEvent) | 1 |
| 7 | `AveragingLoserScenario` | 1 |
| 8 | 5 personas (Alice, Bob, Carol, Dave, Eve) | 1 |
| 9 | Minimal `GoldenAnalyticalSet` | 1 |
| 10 | CLI commands (list / scenario / golden-set / verify-golden) | 1 |
| 11 | `GoldenSetVerifier` | 1 |
| 12 | This doc + `docs/CANONICAL_SCENARIOS.md` | 1 |
| 13 | `StrategyEvolutionScenario`, `OversizedPositionScenario` | 2 |
| 14 | Replay validation mode | 2 |
| 15 | `EvidenceFixture` + asset pack | 2 |
| 16 | Legacy migration fixtures | 2 |
| 17 | Analytics snapshot tests | 2 |

## 13. Decisions of Record

| # | Decision | Rationale |
|---|---|---|
| 1 | 5 personas (Alice/Bob/Carol/Dave/Eve) | One archetype each; collapsing loses analytical coverage |
| 2 | 4 behavioral + 1 composite scenario in Sprint 1 ship | Smaller surface to validate before expanding |
| 3 | Fixed anchor 2026-05-15 09:00 IST | Determinism beats demo recency; override via CLI flag |
| 4 | Direct DB write for signals (default) | Stable canonical fixtures; detector heuristics can evolve independently |
| 5 | No replay after seed (default) | Faster, more deterministic; opt-in mode for replay-testing scenarios |
| 6 | **Reusable evidence asset pack** (Sprint 2) | NOT placeholder paths — browser UX realism + AI grounding prep |
| 7 | **Provenance metadata on every seeded entity** | Debugging, cleanup, future AI training filters, scenario introspection |
| 8 | **Deterministic UUID generation** (`DeterministicUuid::from`) | Stable identifiers for session hashes, artifact hashes, future asset paths |
| 9 | **Scenario metadata contract** (`expectedSignals`, `expectedMetrics`, `tags`) | Powers verifier + future AI eval harnesses |
| 10 | **Legacy migration fixtures in Sprint 2** | Substrate for Phase 5 testing |
| 11 | Opt-in only seeders; NOT in `DatabaseSeeder` | Surprising `db:seed` consumers with test users is wrong default |
| 12 | **Two docs**: `SEED_LAYER.md` (this) + `CANONICAL_SCENARIOS.md` (per-scenario specifications) | Architecture vs catalog — different audiences |
| 13 | **`seed:verify-golden` CLI** as future CI gate | Locks analytics regression to seed determinism |
| 14 | **Sprint 1 narrowly scoped** to foundation + one scenario | Validate the substrate works before expanding |

## 14. Future Considerations (Sprint 2+)

- **Sprint 2** items listed above
- Snapshot testing — render dashboard/insights/reports with golden seed and diff against stored HTML/JSON
- AI grounding pipeline — golden-set entities become canonical examples for prompt engineering
- Scenario composability — declare scenarios that compose other scenarios
- Per-scenario reset (`seed:scenario --scenario=X --user=Y --reset`)
- `seed:export` — dump golden set as portable JSON for cross-machine setup
