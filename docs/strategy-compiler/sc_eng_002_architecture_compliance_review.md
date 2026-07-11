# Architecture Compliance Review — SC-ENG-002

Review of the completed **SC-ENG-002: Pass Contract & PassRunner Framework** against the
Strategy Compiler specifications (SC-1 docs) and the SC-ENG-002 story.

---

## 1. Walkthrough (what was built)

SC-ENG-002 adds the deterministic **pass execution framework** on top of the SC-ENG-001
lifecycle. Nothing computes anything real yet — it is the machinery that will run the real
passes (SC-ENG-013+).

- A **`Pass`** is any compiler transformation. It declares an identity — `name()`, `phase()`,
  `priority()` — and an `execute(object $ast, CompilerContext): PassResult`.
- **`PassRegistry`** is the global, freeze-once catalog of pass *types* (class-strings, not
  instances). It enforces unique names and, once `freeze()`d, refuses further registration.
- **`PassRunner`** pulls fresh pass instances from the registry, sorts them into a **total order**
  `(phase asc, priority desc, name asc)`, and runs them sequentially, threading a **single AST
  object** through the chain so each pass sees the state left by the ones before it. On a failing
  pass it halts (configurable) and marks the run halted.
- Each pass emits its own **`PassExecutionTrace`** (identity + timing + work counts); the runner
  collects them, in order, inside a **`PassRunResult`** — the single JSON-serializable artifact
  that "shows order" for a run.
- **`NoopPass`** is the reference pass (does nothing) used to exercise the framework and to seed
  the registered pipeline.

The AST is deliberately typed as `object` in Sprint 1 — the real `StrategyAST` is SC-ENG-005 and
explicitly out of scope here. Tests thread a mutable `RecordingAst` stand-in.

---

## 2. Architecture Compliance Matrix

| Document Reference | Specification | Implementation Alignment | File |
| :--- | :--- | :--- | :--- |
| **SC-1_00 · Doctrine 6** | Execution is deterministic after compilation; no guesswork alters logic. | Total-order comparator `(phase, -priority, name)`; determinism asserted over 200 runs. | `Compiler/PassRunner.php:70` · `tests/…/PassRunnerTest.php:63` |
| **SC-1_05 §17 · Pass Independence** | Each pass is deterministic, composable, independently testable; pure inputs → pure outputs. | `Pass` takes `(ast, context)` and returns an immutable `PassResult`; no shared/static state; fresh instances per run. | `Contracts/Pass.php` · `Registry/PassRegistry.php:instances()` |
| **SC-1_05 §18 · Extension Points** | New passes can be inserted between existing passes without changing contracts. | Ordering is data-driven from `phase()`/`priority()`; adding a pass = registering a class. | `Registry/PassRegistry.php:register()` |
| **SC-1_05 · Pipeline order** | input → intent → … → validation → lowering. | `PassPhase::order()` encodes the pipeline stage as the primary sort key. | `Model/PassPhase.php:order()` |
| **SC-1_02 · Immutability** | Compiler artifacts are immutable snapshots. | `PassResult`, `PassExecutionTrace`, `PassRunResult`, `AstMutation` are all `final` with `readonly` state and no setters. | `Model/*.php` |
| **SC-ENG-002 · AC "deterministic order"** | Same passes always run in same order. | `orderedPasses()` + 200-run determinism test. | `PassRunnerTest.php:56,63` |
| **SC-ENG-002 · AC "isolation"** | No shared state except AST + context. | Registry hands out fresh instances (`assertNotSame`); passes hold no state. | `PassRegistryTest.php:test_instances_are_fresh_each_call` |
| **SC-ENG-002 · AC "sees prior state"** | Each pass sees the AST left by prior passes. | Single AST reference threaded; `RecordingAst` accumulates names in execution order. | `PassRunnerTest.php:test_each_pass_sees_state_left_by_prior_passes` |
| **SC-ENG-002 · AC "registry immutable"** | Immutable after init; register-after-lock raises. | `freeze()` + guarded `register()` throwing `RuntimeException`. | `PassRegistry.php:register(),freeze()` |
| **SC-ENG-002 · AC "trace shows order"** | PassRunner produces a trace showing order. | `PassRunResult::traces()` / `orderedPassNames()`, JSON round-tripped in test. | `Model/PassRunResult.php` · `PassRunnerTest.php:test_run_result_is_json_serializable_and_shows_order` |

---

## 3. Public API Review

### Interface `App\Domain\StrategyCompiler\Contracts\Pass`
- `name(): string` — stable unique id; the registry key and ordering tie-breaker. Must be constant.
- `phase(): PassPhase` — coarse pipeline stage (primary sort key).
- `priority(): int` — 0–100 weight within a phase; higher runs earlier.
- `execute(object $ast, CompilerContext $context): PassResult` — run the transformation and
  return its outcome + own trace. `$ast` is `object` in Sprint 1 (TODO: `StrategyAST`, SC-ENG-005).

### `Registry\PassRegistry` (singleton)
- `register(class-string<Pass> $passClass): void` — validates the class implements `Pass`,
  reads its `name()` for uniqueness, stores the class-string. *Throws* `RuntimeException` if frozen;
  `InvalidArgumentException` on non-Pass or duplicate name.
- `freeze(): void` / `isFrozen(): bool` — lock the catalog.
- `has(string $name): bool`, `count(): int`, `passClasses(): array<string,class-string>`.
- `instances(): array<int,Pass>` — **fresh** instances every call (isolation).

### `Compiler\PassRunner`
- `__construct(PassRegistry $registry, bool $haltOnError = true)`.
- `run(object $ast, CompilerContext $context): PassRunResult` — ordered, sequential execution;
  halts on failure when `haltOnError`.
- `orderedPasses(): array<int,Pass>` — the deterministically sorted pass list (exposed for testing).

### Model DTOs (all `final`, immutable, `toArray()`)
- `PassPhase` (enum: Input/Intent/Validation/Lowering) — `order(): int`.
- `AstMutation(type, path, ?description)` — audit record of one AST change.
- `PassExecutionTrace(passName, phase, priority, startedAt, endedAt, mutationCount, errorCount)` —
  `durationMicros()`, JSON-serializable.
- `PassResult(success, mutations[], trace, errors[])` — `hasErrors()`.
- `PassRunResult(results[], halted)` — `traces()`, `orderedPassNames()`, `success()`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/
├── Contracts/
│   └── Pass.php                 # NEW — pass contract
├── Compiler/
│   └── PassRunner.php           # NEW — deterministic ordered executor
├── Registry/
│   └── PassRegistry.php         # NEW — freeze-once pass catalog
├── Pass/
│   └── NoopPass.php             # NEW — reference pass
└── Model/
    ├── PassPhase.php            # NEW — pipeline-stage enum
    ├── AstMutation.php          # NEW — mutation record
    ├── PassExecutionTrace.php   # NEW — per-pass audit trace
    ├── PassResult.php           # NEW — single-pass outcome
    └── PassRunResult.php        # NEW — run envelope (ADR-01)
```

---

## 5. Architectural Decision Records

### ADR-SC-ENG-002-01 — Introduce a `PassRunResult` run envelope
**Decision:** Add an immutable `PassRunResult` wrapping the ordered `PassResult[]` plus a `halted`
flag, beyond the per-pass `PassResult` enumerated in the story tasks.
**Why:** AC *"PassRunner produces a PassExecutionTrace showing order"* and *"halt on critical
errors"* need a run-level home. Without it, "did the run halt / in what order" has nowhere to live
and callers would reconstruct it from a bare array. It is small, immutable, and JSON-serializable.
**Trade-off:** One extra DTO vs. returning `PassResult[]`. Accepted — auditability is the program's
core value.

### ADR-SC-ENG-002-02 — Pass owns its own trace; runner owns ordering
**Decision:** `Pass::execute()` returns a `PassResult` that already contains the pass's own
`PassExecutionTrace` (including timing); the `PassRunner` only orders and collects them.
**Why:** The story's `PassResult { trace }` and "PassRunner generates PassExecutionTrace" conflict
about who builds the trace. Making the pass self-report and the runner assemble the ordered
collection avoids double-ownership and keeps passes pure/self-describing.
**Trade-off:** Minor per-pass boilerplate to build a trace (mitigated by a test base class).

### ADR-SC-ENG-002-03 — AST typed as `object` for Sprint 1
**Decision:** The `Pass`/`PassRunner` AST parameter is `object`, not a `StrategyAST` type.
**Why:** AST infrastructure (SC-ENG-005) is explicitly out of scope. `object` lets the framework
thread and mutate an AST carrier now; it narrows for free once `StrategyAST` (an object) lands.
**Trade-off:** Looser typing until SC-ENG-005. Marked with `TODO(SC-ENG-005)`.

---

## 6. Technical Debt / Deferred Scope

1. **AST is `object`** — narrow to `StrategyAST` in SC-ENG-005 (`Pass.php`, `PassRunner.php` TODOs).
2. **`PassResult::errors` is `string[]`** — becomes `ValidationFinding[]` in SC-ENG-017 (TODO in `PassResult`).
3. **No-arg instantiation** — `PassRegistry::instances()` uses `new $class`. When passes need
   dependencies, switch to container resolution (Sprint 2). Documented in `instances()`.
4. **Linear ordering only** — no pass dependency graph (out of scope; story defers to future).
5. **PHPStan/CI scope** — PHPStan + Larastan were installed with this story (`phpstan.neon.dist`,
   level 6) and a GitHub Actions gate (`.github/workflows/ci.yml`) runs PHPUnit + Pint + PHPStan.
   Both are **scoped to `app/Domain/StrategyCompiler`** for now; widening to the whole repo needs a
   phpstan baseline for legacy debt + resolving the 10 pre-existing PHPUnit baseline failures
   (Laravel 12→13 upgrade). Tracked as a separate infrastructure task.
6. **Enabling PHPStan surfaced pre-existing SC-ENG-001 annotation bugs** (a non-existent
   `@param DateTime` that should be `DateTimeImmutable`, and untyped `toArray(): array`). Fixed in
   this branch — annotation-only, no behavior change.

---

## 7. Definition of Done Checklist

- [x] Pass interface and PassRunner implemented — `Contracts/Pass.php`, `Compiler/PassRunner.php`.
- [x] PassRegistry immutable (freeze) and registered as a singleton — `Registry/PassRegistry.php`, `DomainServiceProvider.php:106-108`.
- [x] Deterministic ordering verified on 200 runs — `PassRunnerTest::test_order_is_deterministic_across_many_runs`.
- [x] PassExecutionTrace JSON example in tests — `PassRunnerTest::test_run_result_is_json_serializable_and_shows_order`.
- [x] Each pass sees prior AST state (single-threaded AST) — `PassRunnerTest::test_each_pass_sees_state_left_by_prior_passes`.
- [x] Halt-on-error + halt-disabled paths tested — `PassRunnerTest` (2 tests).
- [x] No external dependencies or I/O — pure in-memory; unit tests extend `PHPUnit\Framework\TestCase`.
- [x] Pint passes (`vendor/bin/pint --test` → passed).
- [x] All tests green — 43 passed / 1086 assertions (21 new for SC-ENG-002).
- [x] Container wiring verified — PassRegistry singleton + PassRunner auto-resolve confirmed via tinker.
- [x] PHPStan passes — level 6, `vendor/bin/phpstan analyse` → **No errors** (Larastan installed this story).
- [x] CI gate added — `.github/workflows/ci.yml` runs PHPUnit + Pint + PHPStan on push/PR.

---

Reviewed against: SC-1_00 (Doctrine), SC-1_05 (Compiler Passes), SC-1_02 (System Architecture),
SC-1_09 (Domain Model), and the SC-ENG-002 story. No architectural contracts violated.
