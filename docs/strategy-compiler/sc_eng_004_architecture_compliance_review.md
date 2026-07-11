# Architecture Compliance Review — SC-ENG-004 (Compiler Pipeline Configuration)

Review of the completed **SC-ENG-004 — Compiler Pipeline Configuration** against the Strategy
Compiler specifications (SC-1 docs) and the SC-ENG-004 story.

> **Framing (owner-directed re-scoping).** The SC-ENG-004 *story* is "PassRegistry & Deterministic
> Initialization" — but that `PassRegistry` (deterministic registration, freeze, `(phase, priority,
> name)` ordering, duplicate rejection) already shipped in **SC-ENG-002**. The owner reframed
> SC-ENG-004 to make the compiler pipeline an **explicit architectural component**: a
> `CompilerPipeline` + `PipelineBuilder` that assemble, validate, and freeze the pipeline on top of
> the existing registry/runner. This delivery implements that. Business passes, parsing, validation
> rules, AST transformations, and AI remain **out of scope** — the only passes available are the
> SC-ENG-002 test/`Noop` passes.

---

## 1. Walkthrough (what was built)

- **`CompilerPipeline`** — the compiler's execution plan made explicit: an immutable, frozen,
  deterministically-ordered set of passes plus orchestration. `run()` executes; `passes()`,
  `passNames()`, `phases()`, `passesByPhase()`, `count()`, `has()` inspect it. It **reuses** the
  `PassRunner` (SC-ENG-002) for ordering + execution, so it inherits the canonical order and
  per-run pass isolation rather than duplicating them.
- **`PipelineBuilder`** — fluent assembler: `add(passClass)`, `requirePhase(...)`, `haltOnError()`,
  `build()`. Collects pass *types* (class-strings → isolated instances per run), rejects duplicates,
  validates required phases, and freezes into an immutable pipeline. Single-use (cannot be rebuilt).
- **`PipelineValidationException`** — build-time config errors: `duplicatePass`, `missingRequiredPhase`.

Registration order never affects the result — the pipeline's order is the canonical `(phase,
priority, name)` sort, so the same passes always produce the same pipeline.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **Owner scope · CompilerPipeline abstraction** | Explicit pipeline component. | `CompilerPipeline` — immutable, owns orchestration. | `Pipeline/CompilerPipeline.php` |
| **Owner scope · PipelineBuilder** | Assemble + configure. | Fluent `PipelineBuilder` with `add/requirePhase/haltOnError/build`. | `Pipeline/PipelineBuilder.php` |
| **Owner scope · Deterministic registration** | Registration order-independent, reproducible. | Canonical sort; asserted equal across scrambled add-orders. | `PipelineBuilderTest::test_build_is_deterministic_regardless_of_add_order` |
| **Owner scope · Pipeline freezing** | Immutable after construction. | No mutators + readonly runner; builder single-use. | `CompilerPipelineTest::test_pipeline_is_immutable`, `PipelineBuilderTest::test_builder_cannot_be_reused_after_build` |
| **Owner scope · Duplicate pass detection** | Reject duplicates. | `add()` throws `PipelineValidationException::duplicatePass`. | `PipelineBuilderTest::test_detects_duplicate_pass` |
| **Owner scope · Missing phase validation** | Required phases enforced. | `requirePhase()` + `build()` throws `missingRequiredPhase`. | `PipelineBuilderTest::test_missing_required_phase_fails_build` |
| **Owner scope · Phase ordering enforcement** | Phase-first order guaranteed. | `passes()`/`phases()` in canonical `(phase, priority, name)` order. | `CompilerPipelineTest::test_passes_are_in_canonical_order`, `test_phases_are_distinct_and_ordered` |
| **Story · `getPassesByPhase`** | Phase grouping. | `passesByPhase(PassPhase)` filters canonical order. | `CompilerPipelineTest::test_passes_by_phase_groups_correctly` |
| **Invariant · reproducible order** | Same passes → same order. | `run()` reproducible over 100 runs. | `CompilerPipelineTest::test_run_is_reproducible` |
| **Invariant · orchestration owner, passes independent** | Pipeline orchestrates; passes independent. | `run()` delegates to `PassRunner`; passes untouched (SC-ENG-002). | `CompilerPipelineTest::test_run_delegates_to_ordered_execution` |
| **Invariant · public contracts only, no Laravel** | Depends only on Pass/AST contracts; framework-free. | Uses `Pass`/`PassPhase`/`CompilerContext`/`PassRunner`/`PassRegistry`; pure PHP; pure-unit tests. | `Pipeline/*` |

---

## 3. Public API Review

### `Pipeline\PipelineBuilder`
- `static create(): self`.
- `add(class-string<Pass> $passClass): self` — *throws* `InvalidArgumentException` (non-Pass), `PipelineValidationException` (duplicate), `RuntimeException` (after build).
- `requirePhase(PassPhase ...$phases): self`.
- `haltOnError(bool $halt): self` (default true).
- `build(): CompilerPipeline` — *throws* `PipelineValidationException` (missing required phase), `RuntimeException` (after build).

### `Pipeline\CompilerPipeline` (immutable)
- `run(object $ast, CompilerContext $context): PassRunResult`.
- `passes(): array<Pass>` · `passNames(): array<string>` · `phases(): array<PassPhase>` · `passesByPhase(PassPhase): array<Pass>` · `count(): int` · `has(string): bool`.

### `Pipeline\PipelineValidationException` (extends `RuntimeException`)
- `static duplicatePass(string)` · `static missingRequiredPhase(PassPhase)`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Pipeline/
├── CompilerPipeline.php             # NEW — immutable, frozen execution plan
├── PipelineBuilder.php              # NEW — fluent assembler + validation
└── PipelineValidationException.php  # NEW — build-time config errors
```
No existing files modified; no service-provider changes (see ADR-03).

---

## 5. Architectural Decision Records

### ADR-SC-ENG-004-01 — Reuse PassRegistry + PassRunner rather than reimplement
The pipeline delegates ordering/execution/isolation to the SC-ENG-002 `PassRegistry` (frozen, fresh
instances per run) and `PassRunner` (canonical sort, halt-on-error). `CompilerPipeline` is the
explicit facade + orchestration owner; it does **not** duplicate the sort or the runner. Trade-off:
the pipeline is coupled to those two types — acceptable, they are the compiler's own primitives.

### ADR-SC-ENG-004-02 — Builder collects pass *types*, not instances
`add()` takes a `class-string<Pass>`, mirroring `PassRegistry`, so the pipeline creates isolated
pass instances per run (preserving SC-ENG-002's "passes hold no state between runs" invariant). It
instantiates once at `add()` only to read the pass's `name()`/`phase()` for validation.

### ADR-SC-ENG-004-03 — No concrete pipeline bootstrap in the service provider
The story asks for a provider boot sequence that registers all passes and locks the registry. There
are **no business passes yet** (out of scope), so wiring a concrete, app-wide pipeline is premature
and would pull business concerns into bootstrap. The pipeline is assembled on demand via the
builder; a concrete bootstrap arrives with the real passes. Keeps the pipeline Laravel-free
(invariant) and the story additive.

### ADR-SC-ENG-004-04 — Pipeline-owned validation exception
Config errors surface as a dedicated `PipelineValidationException` (duplicate / missing phase) so
the pipeline's failures are explicit and catchable, rather than leaking the registry's generic
`InvalidArgumentException`. Non-Pass class-strings remain an `InvalidArgumentException` (a
programming error, not a config error).

---

## 6. Technical Debt / Deferred Scope

1. **Concrete compiler pipeline** — registering real passes into an application-wide pipeline waits
   on the business passes (later stories) + a bootstrap (see ADR-03).
2. **AST type** — `run()` accepts `object $ast` (consistent with `PassRunner`); narrows to
   `StrategyAst` when passes consume the AST (later).
3. **Phase-ordering "enforcement"** is by construction (canonical sort), not a rejectable condition —
   any subset of phases is legal (e.g. Input+Lowering without Intent), so there is no invalid phase
   *sequence* to reject beyond the required-phase check.
4. **SC-ENG-002 global `PassRegistry` singleton** remains bound in the provider; the pipeline is now
   the preferred explicit assembly path. Reconciling/retiring that singleton can be revisited once a
   concrete pipeline bootstrap exists.

---

## 7. Definition of Done Checklist

- [x] `CompilerPipeline` abstraction — explicit, immutable, orchestration owner.
- [x] `PipelineBuilder` — fluent assemble + validate + freeze.
- [x] Deterministic pass registration (order-independent; reproducible).
- [x] Pipeline freezing (immutable pipeline; single-use builder).
- [x] Pipeline validation (duplicate + missing-phase).
- [x] Phase ordering enforced (canonical `(phase, priority, name)`).
- [x] Duplicate pass detection.
- [x] Missing phase validation.
- [x] No business passes / parsing / validation rules / AST transforms / AI.
- [x] No Laravel inside the pipeline; depends only on public Pass/AST contracts.
- [x] Comprehensive unit tests — 14 new (105 total / 1712 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: SC-ENG-004 story (reframed), SC-ENG-002 (Pass/PassRegistry/PassRunner), SC-1_05 /
Doctrine 6 (determinism). No architectural contracts violated; no existing types modified.
