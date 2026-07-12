# Architecture Compliance Review — SC-ENG-010 (Reference Resolution Framework)

Review of the completed **SC-ENG-010 — Reference Resolution Framework** against the Strategy
Compiler specifications and the SC-ENG-010 story. Second story of the **Semantic Layer**.

> **Framing (owner-directed).** The SC-ENG-010 *story* is trading-flavored (`StubIndicatorResolver`,
> `StubMarketResolver`, `kind(): SymbolKind`, resolves to `SymbolDefinition`). The owner excluded
> indicators, trading symbols, semantic validation, and AI, and reframed it as a domain-neutral
> **Reference Resolution Framework**. This delivery implements that: references resolve to
> {@see Symbol}s from the SC-ENG-009 Symbol Table, with pluggable resolvers, a deterministic
> pipeline, and diagnostics — no trading resolvers, no `SymbolDefinition`.

---

## 1. Walkthrough (what was built)

- **`Reference`** — immutable, domain-neutral reference to resolve: `category` + `name` (matching a
  Symbol) + optional `origin` (diagnostics only).
- **`Resolver`** — pluggable contract: `name()`, `canResolve(Reference)`, `resolve(Reference,
  ResolutionContext): ?Symbol`. Composable and independently testable; never mutates the table.
- **`ResolutionContext`** — read-only environment: the `SymbolTable` + the `scopeId` to resolve
  from (so lexical lookup can walk ancestors).
- **`ResolverRegistry`** — ordered, duplicate-rejecting, freezable catalog of resolvers (registration
  order = resolution order).
- **`ReferenceResolver`** — the deterministic pipeline: tries resolvers in order; first that
  `canResolve` **and** yields a symbol wins; a willing-but-null resolver falls through
  (composition); none → unresolved with a deterministic diagnostic. `resolveAll()` preserves order.
- **`ResolutionResult`** — immutable outcome: resolved (symbol + `resolvedBy`) or unresolved
  (diagnostics).
- **`ResolutionDiagnostic`** — deterministic, machine-readable problem record (stable `code`,
  message derived from the reference).
- **`SymbolTableResolver`** — the base, domain-neutral catch-all resolver: lexical lookup in the
  Symbol Table; read-only.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **Owner · Reference abstraction** | First-class reference. | Immutable `Reference` value object. | `Resolution/Reference.php` |
| **Owner · Resolver contract** | Pluggable resolver. | `Resolver` interface. | `Resolution/Resolver.php` |
| **Owner · Resolver registry** | Pluggable registry. | `ResolverRegistry` (ordered, freezable). | `Resolution/ResolverRegistry.php` |
| **Owner · Resolution context** | Resolution environment. | `ResolutionContext` (table + scope, read-only). | `Resolution/ResolutionContext.php` |
| **Owner · Resolution result** | Outcome object. | `ResolutionResult` (resolved / unresolved). | `Resolution/ResolutionResult.php` |
| **Owner · Resolution diagnostics** | Diagnostics. | `ResolutionDiagnostic` (stable code + message). | `Resolution/ResolutionDiagnostic.php` |
| **Owner · Deterministic pipeline** | Deterministic resolution. | `ReferenceResolver`; order-based; asserted. | `ReferenceResolverTest` |
| **Owner · Resolver composition** | Compose resolvers. | First-match + fall-through on null. | `ReferenceResolverTest::test_composition_*` |
| **Invariant · never mutates table** | Read-only resolution. | Resolvers only `lookup`; table `toArray()` unchanged. | `ReferenceResolverTest::test_resolution_never_mutates_the_symbol_table` |
| **Invariant · every unresolved → diagnostics** | Deterministic diagnostics. | Unresolved → `ResolutionDiagnostic::unresolved`; determinism asserted. | `ReferenceResolverTest::test_unresolved_reference_produces_deterministic_diagnostic` |
| **Invariant · composable + independently testable** | Isolation. | Resolvers are standalone; `FixedResolver` test double. | `Support/Resolution/FixedResolver.php` |
| **Invariant · no Laravel / compiler contracts only** | Framework-neutral. | Uses SymbolTable/Symbol + own types; pure-unit tests. | `Resolution/*` |
| **SC-ENG-009 integration** | Resolve against Symbol Table. | `SymbolTableResolver` lexical lookup (scope + ancestors). | `ReferenceResolverTest::test_lexical_resolution_uses_context_scope` |

---

## 3. Public API Review

- **`Reference`** — `__construct(category, name, ?origin)`; `category/name/origin/label/toArray`.
- **`Resolver`** (interface) — `name(): string` · `canResolve(Reference): bool` · `resolve(Reference, ResolutionContext): ?Symbol`.
- **`ResolutionContext`** — `__construct(SymbolTable, scopeId = ROOT)`; `symbolTable()/scopeId()`.
- **`ResolverRegistry`** — `register(Resolver)` (*throws* on frozen / duplicate name) · `freeze/isFrozen/has/count/resolvers`.
- **`ReferenceResolver`** — `__construct(ResolverRegistry)`; `resolve(Reference, ResolutionContext): ResolutionResult` · `resolveAll(Reference[], ResolutionContext): ResolutionResult[]`.
- **`ResolutionResult`** — `static resolved(ref, symbol, resolvedBy)` · `static unresolved(ref, ...diagnostics)`; `isResolved/reference/symbol/resolvedBy/diagnostics/toArray`.
- **`ResolutionDiagnostic`** — `static unresolved(Reference)`; `code/message/reference/toArray`; `const UNRESOLVED_REFERENCE`.
- **`SymbolTableResolver`** — catch-all resolver (`canResolve` always true) doing lexical lookup.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Resolution/
├── Reference.php              # NEW — reference abstraction
├── Resolver.php               # NEW — resolver contract
├── ResolutionContext.php      # NEW — read-only resolution environment
├── ResolverRegistry.php       # NEW — ordered, freezable resolver catalog
├── ReferenceResolver.php      # NEW — deterministic resolution pipeline
├── ResolutionResult.php       # NEW — resolved / unresolved outcome
├── ResolutionDiagnostic.php   # NEW — deterministic diagnostic
└── SymbolTableResolver.php    # NEW — base lexical resolver (SC-ENG-009)
```
No existing files modified; no service-provider changes (see ADR-03).

---

## 5. Architectural Decision Records

### ADR-SC-ENG-010-01 — Resolve to `Symbol`, not `SymbolDefinition`
The story resolves to a trading `SymbolDefinition{expression:"EMA(20)"}`. SC-ENG-009 (owner-reframed)
has no `SymbolDefinition`; symbols carry free-form attributes. So resolution produces a
`Symbol` from the Symbol Table. Indicator/market *meaning* lives in symbol attributes added later.

### ADR-SC-ENG-010-02 — Fall-through composition (first to produce a symbol wins)
The story implies "first resolver that `canResolve` is THE resolver." Instead, a willing resolver
that returns null lets the pipeline **fall through** to the next, and the first resolver to actually
produce a symbol wins. This is more composable (specialised resolver + catch-all fallback) and
stays deterministic (registration order). Trade-off: `canResolve` is a pre-filter, not an exclusive
claim.

### ADR-SC-ENG-010-03 — No provider bootstrap; resolvers assembled per compilation
The story registers stub resolvers in the service provider. The stubs are trading-specific (out of
scope) and there are no business resolvers yet, so wiring a concrete registry into bootstrap is
premature and would couple the framework to Laravel (invariant: no Laravel). A `ResolverRegistry` is
assembled per compilation; the base `SymbolTableResolver` is the only concrete resolver shipped.

### ADR-SC-ENG-010-04 — Registry (composition config) separate from pipeline (execution)
`ResolverRegistry` holds/oreders resolvers; `ReferenceResolver` executes resolution. Mirrors the
`PassRegistry`/`PassRunner` and `SymbolRegistry`/`SymbolTable` separations — config vs execution —
keeping each independently testable.

---

## 6. Technical Debt / Deferred Scope

1. **Trading resolvers** (indicator/market/session) — later stories (SC-ENG-011/012), registered
   ahead of the `SymbolTableResolver` catch-all.
2. **Interning / get-or-create** — resolution is read-only (never mutates the table). Auto-declaring
   missing symbols during resolution is a separate concern (deferred).
3. **Richer diagnostics** — only `unresolved_reference` exists; ambiguity/type diagnostics come with
   semantic analysis (out of scope here).
4. **Provider bootstrap** — a concrete, app-wide resolver registry waits on the business resolvers.

---

## 7. Definition of Done Checklist

- [x] Reference abstraction.
- [x] Resolver contract (composable, independently testable).
- [x] Resolver registry (ordered, freezable, duplicate-rejecting).
- [x] Resolution context (read-only table + scope).
- [x] Resolution result (resolved / unresolved).
- [x] Resolution diagnostics (deterministic).
- [x] Deterministic resolution pipeline.
- [x] Resolver composition (first-match + fall-through).
- [x] Resolution never mutates the Symbol Table (asserted).
- [x] Every unresolved reference → deterministic diagnostic (asserted).
- [x] No indicators / trading symbols / semantic validation / AI.
- [x] No Laravel; depends only on compiler contracts.
- [x] Comprehensive unit tests — 14 new (143 total / 1930 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: SC-ENG-010 story (reframed domain-neutral), SC-ENG-009 (Symbol Table), SC-1_05 /
Doctrine 6 (determinism). No architectural contracts violated; no existing types modified.
