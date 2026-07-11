# Architecture Compliance Review — SC-ENG-009 (Symbol Table)

Review of the completed **SC-ENG-009 — Symbol Table** against the Strategy Compiler specifications
and the SC-ENG-009 story. This story opens the **Semantic Layer**.

> **Framing (owner-directed).** The SC-ENG-009 *story* is trading-flavored (`SymbolKind =
> INDICATOR/MARKET/SESSION`, keys like `indicator:ema:20`, `SymbolDefinition{expression:"EMA(20)"}`).
> The owner explicitly excluded **indicator semantics, trading-specific symbols, and reference
> resolution**, and asked for the *foundation of semantic analysis, not simply a lookup table*. So
> this delivery is a **domain-neutral** symbol table: category is an **open string tag** (trading
> kinds are added later without amending a central enum — mirroring the `nodeType` precedent from
> SC-ENG-005), symbols carry a free-form attributes bag instead of a trading `SymbolDefinition`, and
> there is no `usageCount` (mutable) or `createdAt` (non-deterministic).

---

## 1. Walkthrough (what was built)

- **`Symbol`** — immutable, content-identified entry: `symbolId`, `category` (open tag), `name`,
  `scopeId`, `attributes` (free-form). Purely content-defined; serializable.
- **`SymbolScope`** — immutable scope descriptor (`scopeId`, `name`, `parentId`); scopes nest as
  deterministic path ids (`root`, `root/entry`, `root/entry/leg`).
- **`SymbolKeyGenerator`** — deterministic `localKey` (`category:name`, readable, unique per scope)
  and content-addressed `symbolId` (`sym_<sha256>` over scope+category+name+canonical attributes).
- **`SymbolRegistry`** — the flat, authoritative store for **one scope**: deterministic registration,
  duplicate rejection, immutable lookups (by key / id / category / all), serialization.
- **`SymbolTable`** — the **scoped** structure: a tree of scopes each backed by a registry, with
  **lexical lookup** (a scope sees its ancestors; inner scopes shadow outer), a global id index,
  cross-scope queries, and deterministic serialization.
- **`DuplicateSymbolException`** — duplicate symbol or scope.

Depends only on its own value objects; no Laravel; no trading assumptions.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **Owner · Symbol abstraction** | Atomic symbol. | Immutable `Symbol` value object. | `SymbolTable/Symbol.php` |
| **Owner · SymbolTable** | Authoritative registry. | `SymbolTable` — scoped, lexical. | `SymbolTable/SymbolTable.php` |
| **Owner · SymbolRegistry** | Registration store. | `SymbolRegistry` — flat per-scope store. | `SymbolTable/SymbolRegistry.php` |
| **Owner · Symbol identity** | Deterministic identity. | Content-addressed `sym_<sha256>`; determinism asserted (100 runs). | `SymbolKeyGeneratorTest::test_symbol_id_is_deterministic` |
| **Owner · Symbol categories** | Categorization. | Open `category` string tag; `byCategory()` filtering. | `SymbolRegistryTest::test_by_category_and_all` |
| **Owner · Nested scopes** | Scopes where appropriate. | Scope tree + lexical lookup + shadowing. | `SymbolTableTest::test_inner_scope_shadows_outer` |
| **Owner · Immutable lookup** | Lookups never mutate. | All `lookup*` are pure reads; symbols/scopes are readonly. | `SymbolTableTest`, `SymbolRegistryTest` |
| **Owner · Deterministic registration** | Reproducible. | Deterministic ids/keys; `toArray()` sorted; asserted. | `SymbolTableTest::test_registration_and_ids_are_deterministic` |
| **Owner · Serialization** | Serialization support. | `toArray()` on Symbol / Scope / Registry / Table (deterministic). | `SymbolRegistryTest::test_serialization_is_deterministic` |
| **Invariant · duplicates rejected** | Reject duplicates. | `register` + `declareScope` throw `DuplicateSymbolException`. | `SymbolRegistryTest::test_rejects_duplicate_symbol`, `SymbolTableTest::test_declare_scope_rejects_duplicate` |
| **Invariant · no Laravel / no trading** | Framework- and domain-neutral. | Pure PHP; open category; free-form attributes; pure-unit tests. | `SymbolTable/*` |
| **Story · isolation** | No cross-scope/user leakage. | Tables are independent instances (structural isolation). | `SymbolTableTest::test_tables_are_isolated_from_each_other` |

---

## 3. Public API Review

### `SymbolTable\SymbolTable`
- `const ROOT_SCOPE = 'root'` · `rootScopeId(): string`.
- `declareScope(string $name, string $parentId = ROOT_SCOPE): SymbolScope` — *throws* on unknown parent / empty name / duplicate.
- `register(string $scopeId, string $category, string $name, array $attributes = []): Symbol` — *throws* on unknown scope / empty names / duplicate.
- `lookup(scopeId, category, name): ?Symbol` (lexical) · `lookupLocal(...): ?Symbol` (scope only) · `lookupById(string): ?Symbol` (global).
- `scopes(): SymbolScope[]` · `hasScope(string): bool` · `symbolsInScope(scopeId): Symbol[]` · `byCategory(string): Symbol[]` · `all(): Symbol[]` · `count(): int` · `toArray(): array`.

### `SymbolTable\SymbolRegistry`
- `__construct(string $scopeId, SymbolKeyGenerator $keys = new)`.
- `register(category, name, attributes = []): Symbol` — *throws* empty / duplicate.
- `lookup / lookupById / has / byCategory / all / count / scopeId / toArray`.

### `SymbolTable\SymbolKeyGenerator`
- `localKey(category, name): string` · `symbolId(scopeId, category, name, attributes): string`.

### `SymbolTable\Symbol` / `SymbolScope`
- Immutable getters + `toArray()`.

### `SymbolTable\DuplicateSymbolException`
- `static forSymbol(scopeId, localKey)` · `static forScope(scopeId)`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/SymbolTable/
├── Symbol.php                     # NEW — immutable symbol value object
├── SymbolScope.php                # NEW — immutable scope descriptor
├── SymbolKeyGenerator.php         # NEW — deterministic keys + ids
├── SymbolRegistry.php             # NEW — flat per-scope store
├── SymbolTable.php                # NEW — scoped structure + lexical lookup
└── DuplicateSymbolException.php   # NEW — duplicate symbol/scope
```
No existing files modified; no service-provider changes (a symbol table is built per compilation).

---

## 5. Architectural Decision Records

### ADR-SC-ENG-009-01 — `category` is an open string, not a `SymbolKind` enum
The story's `SymbolKind` enumerates trading kinds (indicator/market/session/signal/action), which
are out of scope. PHP enums are not extensible, so a closed enum would force this foundation to
bake in trading kinds or block later stories from adding them. `category` is therefore an open,
validated string tag (`byCategory()` filters on it) — trading kinds arrive as categories +
attributes in later stories. Consistent with the AST's open `nodeType` (SC-ENG-005).

### ADR-SC-ENG-009-02 — Free-form `attributes` instead of a trading `SymbolDefinition`
The story's `SymbolDefinition{expression:"EMA(20)", params, type}` is indicator-specific. Replaced
with a domain-neutral `array<string,mixed> $attributes` bag; the deterministic `symbolId` hashes it
canonically. Indicator/market definitions become attribute shapes later.

### ADR-SC-ENG-009-03 — No `usageCount`, no `createdAt`
The story's `usageCount` + `incrementUsage()` is mutable state (violates "immutable lookups") and
`createdAt` makes identity/serialization non-deterministic. Both omitted: a symbol is defined purely
by its content, so it is immutable and deterministically serializable.

### ADR-SC-ENG-009-04 — Two-class split: flat `SymbolRegistry` + scoped `SymbolTable`
`SymbolRegistry` is the flat authoritative store for a single scope; `SymbolTable` composes one
registry per scope into a scope tree with lexical resolution. Clear, non-overlapping roles that
satisfy both named deliverables; `SymbolTable` keeps a global id index for O(1) `lookupById`.

### ADR-SC-ENG-009-05 — Duplicate rejection over silent dedup
The story frames the table around dedup ("same key → same symbol", returned). The owner invariant is
"duplicate symbols are rejected", so `register` **throws** on a duplicate rather than returning the
existing symbol. Get-or-create / interning is a semantic-analysis concern (reference resolution,
explicitly out of scope) and can be layered on top later.

---

## 6. Technical Debt / Deferred Scope

1. **Trading symbol kinds + definitions** — indicator/market/session categories and their attribute
   shapes arrive with the resolver stories (SC-ENG-010/011/012).
2. **Reference resolution / interning** (get-or-create, dedup of identical expressions) — deferred
   (out of scope); the registry rejects duplicates, callers `lookup`-then-`register` for now.
3. **Per-user binding** — isolation is structural (one table per compilation). Formally binding a
   table to a `CompilerContext`/user is an integration concern for a later story.
4. **Shared canonical hasher** — `SymbolKeyGenerator` and `NodeIdGenerator` (SC-ENG-006) each carry a
   small canonicalize+sha256 routine; a shared `ContentHasher` could be extracted if a third
   consumer appears (not yet warranted).

---

## 7. Definition of Done Checklist

- [x] Symbol abstraction (immutable value object).
- [x] SymbolTable (scoped, lexical) + SymbolRegistry (flat store).
- [x] Symbol identity (deterministic, content-addressed).
- [x] Symbol categories (open tag + `byCategory`).
- [x] Nested scopes (tree + lexical lookup + shadowing).
- [x] Immutable lookup operations.
- [x] Deterministic registration (asserted).
- [x] Duplicate symbols/scopes rejected.
- [x] Serialization support (deterministic `toArray`).
- [x] No indicator semantics / business validation / AI / strategy rules / reference resolution / trading symbols.
- [x] No Laravel; depends only on its own contracts.
- [x] Comprehensive unit tests — 24 new (129 total / 1881 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: SC-ENG-009 story (reframed domain-neutral), SC-1_07 §6 (symbol resolution intent),
SC-1_05 / Doctrine 6 (determinism), and the owner's Symbol Table scope + invariants. No
architectural contracts violated; no existing types modified.
