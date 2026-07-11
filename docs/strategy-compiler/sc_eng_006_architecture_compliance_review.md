# Architecture Compliance Review — SC-ENG-006 (AST Construction Infrastructure)

Review of the completed **SC-ENG-006 — AST Construction Infrastructure** against the Strategy
Compiler specifications (SC-1 docs) and the SC-ENG-006 story.

> **Framing (owner-directed).** SC-ENG-006 is delivered as *AST Construction Infrastructure*, not a
> "Node Factory." Its responsibilities are: **deterministic node id generation / hashing strategy,
> AST creation helpers, canonical construction rules, identity guarantees, and construction
> invariants.** Business nodes remain **out of scope** — so the story's per-type builders
> (`createLiteral`, `createVariable`, …) are correctly deferred with the business node types
> (SC-ENG-005 shipped only the abstract foundation). This story fills the `TODO(SC-ENG-006)` that
> the AST foundation left on node identity.

---

## 1. Walkthrough (what was built)

- **`NodeIdGenerator`** — the deterministic, content-addressed identity engine. A node's id is
  `SHA256(nodeType + canonical(payload) + childIds)` and *nothing else*. Same structure → same id;
  structurally-identical subtrees share an id (content addressing / dedup); identity is independent
  of provenance, wall-clock, and object identity.
  - `forContent(type, payload, childIds)` — raw structural hashing → `node_<sha256>`.
  - `forNode(type, payload, children)` — convenience reading child ids in order (guards non-nodes).
  - `forAst(compilerVersion, rootId)` — tree-level id → `ast_<sha256>`.
- **`AstAssembler`** — the AST creation helper: wraps a constructed root into a `StrategyAst` with a
  deterministic `astId` derived from the root id + compiler version.
- Both registered as stateless singletons in `DomainServiceProvider`.

**Canonical construction rule:** payload maps are recursively key-sorted before hashing (key order
never affects identity); **child order is significant** and preserved.

---

## 2. Architecture Compliance Matrix

| Document Reference | Specification | Implementation Alignment | File |
| :--- | :--- | :--- | :--- |
| **SC-ENG-006 · Deterministic IDs** | `SHA256(nodeType + payload + childIds)`; content-addressed. | Exactly this, with recursive payload canonicalization. | `Ast/Construction/NodeIdGenerator.php:forContent()` |
| **SC-ENG-006 · AC "same input → same ID"** | Ids reproducible across runs. | Determinism asserted over 200 runs. | `NodeIdGeneratorTest::test_id_is_deterministic_across_many_runs` |
| **SC-ENG-006 · AC "identical strategies → identical IDs"** | Content addressing. | Structurally-identical trees share ids end-to-end through nodes. | `NodeIdGeneratorTest::test_content_addressing_end_to_end_through_a_node` |
| **SC-ENG-006 · AC "prevents accidental mutation"** | Immutability. | Ids are pure/derived; nodes are readonly (SC-ENG-005). | (SC-ENG-005 base) |
| **SC-1_05 §17 / Doctrine 6 · Determinism** | Deterministic, reproducible, auditable. | Identity excludes provenance/timestamps; provenance-independence asserted. | `NodeIdGeneratorTest::test_identity_is_independent_of_provenance` |
| **SC-1_03 · AST is canonical** | Deterministic AST identity. | `forAst()` gives a stable tree id; `AstAssembler` produces the envelope. | `Ast/Construction/AstAssembler.php` |
| **SC-1_07 §6 · Provenance** | Creation context/trace per node. | Reused `NodeProvenance` (SC-ENG-005) as the creation trace — see ADR-01. | `Ast/NodeProvenance.php` |

---

## 3. Public API Review

### `Ast\Construction\NodeIdGenerator` (final, singleton)
- `forContent(string $nodeType, array<string,mixed> $payload, array<int,string> $childIds): string` → `node_<sha256>`.
- `forNode(string $nodeType, array<string,mixed> $payload, array<int,StrategyNode> $children): string` — reads child ids in order; *throws* `InvalidArgumentException` on a non-node child.
- `forAst(string $compilerVersion, string $rootId): string` → `ast_<sha256>`.

### `Ast\Construction\AstAssembler` (final, singleton)
- `__construct(NodeIdGenerator $ids)`.
- `assemble(StrategyNode $root, string $compilerVersion): StrategyAst` — envelope with deterministic astId.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Ast/Construction/
├── NodeIdGenerator.php   # NEW — deterministic content-addressed identity
└── AstAssembler.php      # NEW — AST creation helper (deterministic astId)
```
Registered in `app/Providers/DomainServiceProvider.php` (two singletons).

---

## 5. Architectural Decision Records

### ADR-SC-ENG-006-01 — Creation trace folded into `NodeProvenance`
The story lists a separate `CreationTrace` DTO. SC-ENG-005 already ships `NodeProvenance`
(compiler version, source refs, author, createdAt, derivedFrom) which *is* the per-node creation
trace. A parallel `CreationTrace` would duplicate it and split provenance across two types. Decision:
**no separate CreationTrace**; provenance is the single creation/audit record. (The owner's reframed
responsibility list omits tracing, consistent with this.)

### ADR-SC-ENG-006-02 — Identity excludes provenance; hashes structure only
Node id = `type + canonical(payload) + childIds` only. Provenance (author, timestamps, source refs)
is deliberately **excluded** so structurally-identical strategies are content-addressed to the same
id regardless of who/when. This is what makes replay, dedup, and auditability work. Trade-off: two
nodes that differ *only* in provenance are the same identity — correct for a content-addressed AST.

### ADR-SC-ENG-006-03 — Canonical payload, ordered children
Payload maps are recursively key-sorted before hashing (identity is key-order-independent); child
order is preserved and significant. This is the canonical construction rule that guarantees stable
ids across equivalent inputs.

### ADR-SC-ENG-006-04 — Infrastructure, not per-type builders
No `createLiteral`/`createEntry`/… builders — those need business node types (out of scope). This
story ships the *infrastructure* their constructors will call (`forNode(...)` → deterministic id),
demonstrated by the `ConstructedNode` test fixture that derives its own identity.

---

## 6. Technical Debt / Deferred Scope

1. **Per-type node builders** — arrive with the business node types (later stories); each node's
   constructor derives its id via `NodeIdGenerator::forNode()` (pattern shown by `ConstructedNode`).
2. **Full hex ids** — ids are full SHA-256 hex (`node_`/`ast_` prefixed). Truncation/encoding can be
   revisited if id length matters; full hash chosen for collision safety.
3. **SC-ENG-005 base still accepts caller-supplied `nodeId`** — unchanged here (additive story).
   Business nodes will always route through the generator; the base stays agnostic.

---

## 7. Definition of Done Checklist

- [x] Deterministic, content-addressed node id generation (`SHA256(type+payload+childIds)`).
- [x] AST creation helper (`AstAssembler`) with deterministic astId.
- [x] Canonical construction rule (recursive key-sort; ordered children) — asserted.
- [x] Identity guarantees — determinism (200 runs), content addressing, provenance-independence.
- [x] Construction invariants — non-node children rejected; ids pure/derived.
- [x] Registered in the service provider (two singletons).
- [x] Business nodes kept out of scope.
- [x] Unit tests green — 13 new (69 total / 1357 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: SC-ENG-006 story, SC-1_03 (IR), SC-1_05/Doctrine 6 (determinism), SC-1_07 §6
(provenance). No architectural contracts violated. Fills the node-identity TODO from SC-ENG-005 and
provides the construction infrastructure business node types will build on.
