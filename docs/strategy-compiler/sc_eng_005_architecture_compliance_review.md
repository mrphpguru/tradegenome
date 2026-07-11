# Architecture Compliance Review — SC-ENG-005 (AST Foundation)

Review of the completed **SC-ENG-005 — Strategy AST Foundation** against the Strategy Compiler
specifications (SC-1 docs) and the SC-ENG-005 story.

> **Scope note (owner-directed re-scoping).** The SC-ENG-005 story as written covers the *complete*
> node taxonomy (all Expression/Control/Declaration/Reference node classes + a full `NodeType`
> enum + `NodeTypeChecker`). The owner explicitly narrowed this story to the **structural
> foundation** only, and resequenced it *ahead of* SC-ENG-003 (which depends on a concrete AST).
> This delivery implements exactly that foundation. Concrete/business node types, the NodeVisitor,
> traversal, the node factory/hashing, and validation are **out of scope** and remain later stories.

---

## 1. Walkthrough (what was built)

The immutable structural substrate every future AST node and compiler pass builds on:

- **`StrategyNode`** (abstract) — the base of every node. Provides the four universals: **identity**
  (`nodeId()`), **provenance** (`NodeProvenance`, present on every node), **structure** (ordered
  `children()`, top-down containment), and **canonical serialization** (`toArray()` via a template
  method — the base owns the envelope, subclasses contribute `payload()`).
- **`NodeCategory`** (enum) — the closed, foundational category taxonomy (Root / Structural /
  Behavioral / Expression / Reference / Annotation) from SC-1_07. Concrete *types* stay open via a
  `nodeType(): string` tag, so business node types are added later without amending this enum.
- **`NodeProvenance`** — the authoritative per-node trace (compiler version, source refs, author,
  createdAt, derivedFrom), immutable value object (SC-1_07 §6).
- **`StrategyAst`** — the AST root envelope: a single root `StrategyNode` + AST-level metadata
  (`astId`, `compilerVersion`). This is what passes receive and thread (SC-1_03: AST is the primary IR).
- **`SerializableNode`** — the explicit serialization contract (deterministic `toArray()`).

Construction is immutable (readonly, build-complete). `children()` is the documented **visitor
extension point** for SC-ENG-003; no `accept()`/NodeVisitor is defined here by design.

---

## 2. Architecture Compliance Matrix

| Document Reference | Specification | Implementation Alignment | File |
| :--- | :--- | :--- | :--- |
| **SC-1_03 · Hybrid IR** | AST is the primary, authoritative structural IR that passes operate on. | `StrategyAst` envelope wraps the root `StrategyNode`; the tree is the substrate compiler passes consume. | `Ast/StrategyAst.php` |
| **SC-1_07 · Node categories** | Taxonomy: Root, Structural, Behavioral, Expression, Reference, Annotation/Provenance. | `NodeCategory` enum encodes exactly these categories. | `Enum/NodeCategory.php` |
| **SC-1_07 §6 · Provenance** | Provenance is attached to *every* node; immutable in a Version. | `StrategyNode` requires a `NodeProvenance` on construction; immutable value object. | `Ast/StrategyNode.php:47` · `Ast/NodeProvenance.php` |
| **SC-1_07 · Node invariants** | Every node traceable to sourceRefs; AST authoritative. | Provenance carries `sourceRefs` + `derivedFrom`; nodes are readonly, top-down. | `Ast/NodeProvenance.php` |
| **SC-1_08 · Common fields** | id, source_refs, provenance, children/sections, compiler_version. | `nodeId`, `NodeProvenance{sourceRefs, compilerVersion, author, createdAt, derivedFrom}`, `children`. | `Ast/StrategyNode.php` · `Ast/NodeProvenance.php` |
| **SC-ENG-005 · AC "immutable (final)"** | Nodes immutable. | Base state is `readonly` (asserted by reflection test); concrete test nodes are `final`. | `StrategyNodeTest::test_node_state_is_readonly` |
| **SC-ENG-005 · AC "explicit type info"** | Each node has a clear type. | `category(): NodeCategory` + `nodeType(): string`. | `Ast/StrategyNode.php:62,70` |
| **SC-ENG-005 · AC "source refs preserved"** | Provenance/source refs preserved. | `NodeProvenance::sourceRefs()` round-trips through `toArray()`. | `NodeProvenanceTest` |
| **SC-ENG-005 · AC "traversable (getChildren)"** | Structure can be walked. | `children()` returns ordered direct children — the traversal seam. | `StrategyNodeTest::test_parent_child_containment_is_ordered` |
| **SC-1_05 §17 / Doctrine 6 · Determinism** | Deterministic representation. | `toArray()` has a fixed key set + in-order children; determinism asserted. | `StrategyNodeTest`/`StrategyAstTest::test_serialization_is_deterministic` |

---

## 3. Public API Review

### `Ast\StrategyNode` (abstract, implements `SerializableNode`)
- `__construct(string $nodeId, NodeProvenance $provenance, array<StrategyNode> $children = [])` —
  validates every child is a `StrategyNode` (*throws* `InvalidArgumentException`).
- `abstract category(): NodeCategory` · `abstract nodeType(): string` · `abstract protected payload(): array` (subclass fields).
- `nodeId(): string` · `provenance(): NodeProvenance` · `children(): array<StrategyNode>` · `hasChildren(): bool`.
- `final toArray(): array<string,mixed>` — canonical envelope `{node_id, category, type, provenance, payload, children}`.

### `Ast\StrategyAst` (final, implements `SerializableNode`)
- `__construct(string $astId, string $compilerVersion, StrategyNode $root)`.
- `astId(): string` · `compilerVersion(): string` · `root(): StrategyNode` · `toArray(): array<string,mixed>`.

### `Ast\NodeProvenance` (final, implements `SerializableNode`)
- `__construct(string $compilerVersion, array<SourceRef> $sourceRefs = [], ?string $author = null, DateTimeImmutable $createdAt = now, array<string> $derivedFrom = [])`.
- Getters for each + `toArray()`.

### `Enum\NodeCategory` (backed enum)
- Cases: `Root`, `Structural`, `Behavioral`, `Expression`, `Reference`, `Annotation`.

### `Ast\SerializableNode` (interface)
- `toArray(): array<string,mixed>` — the serialization contract.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/
├── Ast/
│   ├── SerializableNode.php     # NEW — serialization contract
│   ├── NodeProvenance.php       # NEW — per-node authoritative trace
│   ├── StrategyNode.php         # NEW — abstract immutable base
│   └── StrategyAst.php          # NEW — AST root envelope
└── Enum/
    └── NodeCategory.php         # NEW — foundational category taxonomy
```
(reuses `Model/SourceRef.php` from SC-ENG-001.)

---

## 5. Architectural Decision Records

### ADR-SC-ENG-005-01 — `Ast/` namespace, separate from `Model/`
AST types live under `app/Domain/StrategyCompiler/Ast/` (per the plan's recommended `AST/` folder,
SC-2_00 §4) rather than `Model/` (which the story text names). Keeps the AST substrate distinct from
the SC-ENG-001 lifecycle DTOs (Draft/Version/Pass). Trade-off: minor deviation from the story's file
paths; the plan's structure is the architecture-canonical layout.

### ADR-SC-ENG-005-02 — `category` is a closed enum, `nodeType` is an open string
The foundational **category** is a closed `NodeCategory` enum; the concrete **type** is a
`nodeType(): string` tag. PHP enums are not extensible, so a single closed `NodeType` enum would
force this foundation to enumerate business types (out of scope) or block later stories from adding
them. Splitting closed-category / open-type lets business node types register their own type tag
without amending the foundation. Trade-off: `nodeType` is a string, not a compile-time enum.

### ADR-SC-ENG-005-03 — No upward parent pointers
Parent→child is modelled as top-down containment (`children()`) only; nodes do not store a parent
reference. Upward pointers would break immutable value semantics (construction cycles, shared
mutable state) and are unnecessary for traversal, which flows top-down. Trade-off: computing a
node's parent requires a downward walk (a traversal concern, SC-ENG-003).

### ADR-SC-ENG-005-04 — Visitor seam without the visitor
`children()` is the documented traversal/visitor extension point; `accept(NodeVisitor)` and the
NodeVisitor contract are deliberately **not** defined here (SC-ENG-003). This keeps the foundation's
scope tight while giving SC-ENG-003 everything it needs to add double-dispatch on top.

---

## 6. Technical Debt / Deferred Scope

1. **Node identity is caller-supplied** — `nodeId`/`astId` are accepted as constructor args.
   Deterministic structural hashing is **SC-ENG-006** (NodeFactory); marked `TODO(SC-ENG-006)`.
2. **No concrete/business node types** — Entry, Exit, Condition, expression primitives, references,
   annotations are later stories. The foundation ships the abstract base + one root envelope; tests
   use `Support/Ast` concrete nodes to exercise the base.
3. **No NodeVisitor / traversal** — SC-ENG-003 (resequenced after this).
4. **No `NodeTypeChecker` / category predicates** — not in the owner's foundation scope; deferred.
5. **Provenance mutability on Draft** — SC-1_07 allows Draft provenance to update pre-Version; the
   value object is fully immutable here (copy-on-write update belongs with AST editing, later).

---

## 7. Definition of Done Checklist

- [x] Abstract `StrategyNode` base — identity, provenance, ordered children, canonical serialization.
- [x] `StrategyAst` root envelope.
- [x] `NodeProvenance` metadata on every node.
- [x] `NodeCategory` foundational taxonomy + open `nodeType()` tag.
- [x] Parent/child containment ordered + guarded (non-node child throws).
- [x] Immutable construction (readonly base state — reflection-asserted).
- [x] Serialization contract (`SerializableNode`) + deterministic `toArray()` (asserted).
- [x] Visitor extension point (`children()`) documented; NodeVisitor correctly deferred.
- [x] Unit tests green — 13 new (56 total / 1137 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.
- [x] No external dependencies or I/O.

---

Reviewed against: SC-1_03 (IR), SC-1_07 (Node taxonomy), SC-1_08 (Node fields), SC-1_05/Doctrine 6
(determinism), and the SC-ENG-005 story (owner-narrowed to the foundation). No architectural
contracts violated. Provides the structural substrate required by SC-ENG-003 and all future passes.
