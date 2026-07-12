# Architecture Compliance Review — MVP-001-03 (Symbol Population & Reference Resolution)

Review of the completed **MVP-001-03 — Symbol Population & Reference Resolution**, the first story of
**Phase B** of the MVP-001 Strategy Compiler Vertical Slice (`MVP-001_VERTICAL_SLICE_ROADMAP.md`).

> **Nature:** MVP-001 validation scaffolding under `App\Domain\StrategyCompiler\Slice\`, removable with
> the rest of `Slice/`. Depends on SC-ENG-009 (Symbol Table) + SC-ENG-010 (Resolution) — both now on
> `main` — plus the slice AST (01) and parser (02).

---

## 1. Walkthrough (what was built)

The slice's symbol population + reference resolution step, **composing existing infrastructure** with
no duplication:

- **`SliceReferenceExtractor`** — walks the AST via the SC-ENG-003 `NodeTraversalUtils::findNodes`
  (Reference-category nodes) and maps each slice reference node to a `ReferenceBinding` (a SC-ENG-010
  `Reference` + the symbol attributes). Read-only; deterministic (DFS pre-order).
- **`ReferenceBinding`** — the single place the slice's node→symbol mapping lives
  (`MarketFieldReference` → `market:close`; `IndicatorReference` → `indicator:ema(5)`).
- **`SliceReferenceResolver`** — the orchestrator: extract → build a **fresh** SC-ENG-009 `SymbolTable`
  and populate it → resolve every reference via the SC-ENG-010 `ReferenceResolver` +
  `SymbolTableResolver` → aggregate into a report.
- **`SymbolResolutionReport`** — read-only output: per-reference `ResolutionResult`s, the populated
  symbol table, aggregated diagnostics, `isFullyResolved()`, and `toArray()`.

Reused as-is: `SymbolTable`/`SymbolRegistry` (009), `Reference`/`Resolver`/`ResolverRegistry`/
`ReferenceResolver`/`SymbolTableResolver`/diagnostics (010), `NodeTraversalUtils` (003). No new
resolution or symbol-table infrastructure was written.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **MVP-001-03 · symbol population from AST** | Populate a fresh table. | `SliceReferenceResolver` builds a fresh `SymbolTable`, registers referenced symbols. | `SliceReferenceResolverTest::test_resolves_all_references_against_a_fresh_symbol_table` |
| **MVP-001-03 · reference extraction** | Extract refs from AST. | `SliceReferenceExtractor` via traversal (003). | `SliceReferenceResolverTest::test_extracts_the_two_references_in_order` |
| **MVP-001-03 · reference resolution** | Resolve via 010. | `ReferenceResolver` + `SymbolTableResolver`; both resolve. | same |
| **MVP-001-03 · diagnostics** | Deterministic diagnostics. | Report aggregates `ResolutionDiagnostic`s; partial-resolution path tested. | `SymbolResolutionReportTest` |
| **MVP-001-03 · Symbol Resolution Report** | Aggregate output. | `SymbolResolutionReport` (results + table + diagnostics + `toArray`). | `SliceReferenceResolverTest::test_report_toArray_shape` |
| **Invariant · deterministic** | Repeatable. | Report `toArray` identical across runs. | `SliceReferenceResolverTest::test_report_is_deterministic` |
| **Invariant · read-only, no AST mutation** | Never mutate AST. | AST `toArray()` unchanged after resolve. | `SliceReferenceResolverTest::test_resolution_never_mutates_the_ast` |
| **Invariant · fresh table per compilation; never mutate an existing one** | Fresh table each run. | Each `resolve()` news its own `SymbolTable`; instances independent. | `SliceReferenceResolverTest::test_a_fresh_symbol_table_is_built_per_compilation` |
| **Invariant · no duplication of infra** | Reuse. | Zero new symbol-table/resolver types; only orchestration. | `Slice/Resolution/*` |
| **Invariant · no Laravel/AI/Draft/Version/persistence** | Pure. | None referenced; quarantined under `Slice/`. | `Slice/Resolution/*` |

---

## 3. Public API Review

- **`SliceReferenceExtractor::extract(StrategyAst): ReferenceBinding[]`** — read-only.
- **`ReferenceBinding`** — `reference(): Reference` · `attributes(): array`.
- **`SliceReferenceResolver::__construct(SliceReferenceExtractor = new)` · `resolve(StrategyAst): SymbolResolutionReport`**.
- **`SymbolResolutionReport`** — `resolutions(): ResolutionResult[]` · `symbolTable(): SymbolTable` ·
  `isFullyResolved(): bool` · `diagnostics(): ResolutionDiagnostic[]` · `toArray(): array`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Slice/Resolution/
├── ReferenceBinding.php
├── SliceReferenceExtractor.php
├── SliceReferenceResolver.php
└── SymbolResolutionReport.php
```
No existing files modified.

---

## 5. Architectural Decision Records

### ADR-MVP-001-03-01 — Population and resolution share one binding mapping
`ReferenceBinding` is the single source of the node→symbol mapping, used both to populate the table
(category, name, attributes) and to resolve (the `Reference`). This guarantees what is populated is
exactly what is resolved and keeps the slice's domain knowledge in one place.

### ADR-MVP-001-03-02 — Fresh table + de-dup on populate
A fresh `SymbolTable` is created per `resolve()` (never a shared/existing one), and each referenced
symbol is registered once (guarded by `lookupLocal`) so repeated references don't trip the Symbol
Table's duplicate rejection. Resolution itself is strictly read-only over that table.

### ADR-MVP-001-03-03 — Orchestration only; reuse SC-ENG-009/010/003
No new resolver, registry, or symbol-table type was introduced — the story is pure composition of
the existing Semantic-Layer and traversal infrastructure, per the "do not duplicate" invariant.

---

## 6. Technical Debt / Deferred Scope

1. **Slice mapping is type-switched** — `SliceReferenceExtractor::bind()` `instanceof`-matches the two
   slice reference node types. That is correct for the slice; a general extractor (many node types)
   is future work behind the same interface.
2. **Happy-path always resolves** — because population registers exactly the referenced symbols, the
   slice always fully resolves; the diagnostics path is validated directly at the report level.
3. **Slice scaffolding** — removable with `Slice/`.

---

## 7. Definition of Done Checklist

- [x] Symbol population from the slice AST into a **fresh** `SymbolTable`.
- [x] Reference extraction via SC-ENG-003 traversal.
- [x] Reference resolution via SC-ENG-010 (`ReferenceResolver` + `SymbolTableResolver`).
- [x] Deterministic diagnostics; `SymbolResolutionReport` aggregate.
- [x] Reuses Symbol Table / Resolver framework / traversal — no duplicated infrastructure.
- [x] Deterministic; read-only; never mutates the AST; fresh table per compilation.
- [x] No Laravel / AI / Draft / Version / persistence; quarantined under `Slice/`.
- [x] Unit tests — 8 new (172 total / 2040 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

## 8. Does this move the Strategy Compiler (Labs) page closer to working?

**Yes.** This story produces the **Symbol Resolution Report** and the populated **Resolved Symbols**
— two of the artifacts the Labs page renders (the collapsible "Resolved Symbols" section, and the
resolution status the Builder/Explain projections depend on). It is a required input to MVP-001-06
(Explain Projection) and MVP-001-07 (Compilation Report), and is consumed directly by the page in
MVP-001-08. Nothing here is infrastructure-for-its-own-sake — it is a projection the browser will show.

---

Reviewed against: MVP-001 roadmap (frozen), SC-ENG-009 (Symbol Table), SC-ENG-010 (Resolution),
SC-ENG-003 (traversal). No architectural contracts violated; no existing types modified; hygiene
rules upheld.
