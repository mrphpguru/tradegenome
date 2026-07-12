# Architecture Compliance Review — MVP-001-01 (Slice AST Node Types)

Review of the completed **MVP-001-01 — Slice AST Node Types**, the first story of the **MVP-001
Strategy Compiler Vertical Slice** (see `MVP-001_VERTICAL_SLICE_ROADMAP.md`).

> **Nature:** MVP-001 validation scaffolding. All code is quarantined under
> `App\Domain\StrategyCompiler\Slice\` and is temporary — it exists only to prove the compiler can
> build a concrete AST for `Buy when Close > EMA(5)`. Nothing in production may depend on it; the
> whole `Slice/` namespace must be removable in a single deletion.

---

## 1. Walkthrough (what was built)

The six concrete `StrategyNode` subclasses that compose the slice AST:

| Node | Category | type | Payload | Children |
| :--- | :--- | :--- | :--- | :--- |
| `StrategyRoot` | Root | `strategy` | — | Entry |
| `EntryNode` | Structural | `entry` | `{name, side}` | Condition |
| `ConditionNode` | Behavioral | `condition` | — | Comparison |
| `ComparisonNode` | Expression | `comparison` | `{operator}` | operands (left, right) |
| `MarketFieldReference` | Reference | `market_field` | `{field}` | — |
| `IndicatorReference` | Reference | `indicator` | `{function, period}` | — |

Each extends the SC-ENG-005 `StrategyNode` base, declares its `category()`/`nodeType()`/`payload()`,
and **derives its own content-addressed id** in the constructor via the SC-ENG-006 `NodeIdGenerator`
(the established construction pattern). They compose into the exact target tree and assemble into a
deterministic `StrategyAst` via `AstAssembler`.

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **MVP-001-01 · six node types** | Minimal concrete nodes for the slice. | Exactly six, no more. | `Slice/Ast/*` |
| **SC-ENG-005 · immutable base** | Nodes extend `StrategyNode`, immutable. | Each is `final`, readonly state via the base. | `SliceNodeTypesTest::test_nodes_are_immutable_value_objects` |
| **SC-ENG-005 · category taxonomy** | Uses `NodeCategory`. | Root/Structural/Behavioral/Expression/Reference used correctly. | `SliceNodeTypesTest::test_nodes_expose_their_category_type_and_payload` |
| **SC-ENG-006 · content-addressed id** | Deterministic id from content. | `NodeIdGenerator::forNode` in each constructor; ancestor ids change with a leaf change. | `SliceNodeTypesTest::test_ids_are_content_addressed` |
| **MVP-001 · determinism** | Deterministic AST. | Identical trees → identical `toArray` + ids; assembles to a stable `ast_…`. | `SliceNodeTypesTest::test_serialization_is_deterministic`, `test_assembles_into_a_deterministic_strategy_ast` |
| **MVP-001 · composition** | Compose into the target tree. | Root→Entry→Condition→Comparison→[Market, Indicator]. | `SliceNodeTypesTest::test_tree_composes_in_the_expected_shape` |
| **MVP-001 · no validation** | No semantic validation in nodes. | Nodes only carry data (e.g. operator not validated). | (by construction) |
| **Hygiene · quarantine + removable** | `Slice/` only; nothing depends on it. | All classes under `Slice\Ast`; only depend on `Ast/`+`Enum/` (005/006). | `Slice/Ast/*` |
| **Hygiene · no lifecycle/persistence/UI** | No lifecycle coupling. | No reference to `CompilerHost`/`Draft`/`Version`/persistence/UI. | `Slice/Ast/*` |

---

## 3. Public API Review

Each node: `__construct(NodeIdGenerator $ids, NodeProvenance $provenance, …fields, array $children = [])`,
`category(): NodeCategory`, `nodeType(): string`, `protected payload(): array`, plus typed accessors:
- `EntryNode::entryName()/side()` · `ComparisonNode::operator()` · `MarketFieldReference::field()` ·
  `IndicatorReference::function()/period()`.
- Each declares a `TYPE` constant.

Leaf nodes (`MarketFieldReference`, `IndicatorReference`) pass no children.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Slice/Ast/
├── StrategyRoot.php
├── EntryNode.php
├── ConditionNode.php
├── ComparisonNode.php
├── MarketFieldReference.php
└── IndicatorReference.php
```
No existing files modified; no service-provider changes.

---

## 5. Architectural Decision Records

### ADR-MVP-001-01-01 — Nodes self-derive their content-addressed id
Each node's constructor computes its id via `NodeIdGenerator::forNode(type, payload, children)` rather
than accepting an explicit id. This makes the content-addressing invariant unbreakable (you cannot
construct a node whose id disagrees with its content) and directly exercises SC-ENG-006. Trade-off:
constructors take a `NodeIdGenerator` — acceptable, and the parser (MVP-001-02) threads one generator
through the build.

### ADR-MVP-001-01-02 — `category` from the closed enum, `nodeType` as an open string
Nodes reuse the SC-ENG-005 closed `NodeCategory` for their structural category and declare an open
`nodeType` string tag (`strategy`/`entry`/…), consistent with the AST-foundation design. No new
central taxonomy is introduced.

---

## 6. Technical Debt / Deferred Scope

1. **Slice scaffolding** — these six nodes are validation-only; the general business-node taxonomy
   (a later story) supersedes them. `Slice/` is removable in one deletion.
2. **No validation** — operator/side/field values are unvalidated (semantic validation is out of
   scope for MVP-001 and for the node layer generally).
3. **Payload duplication** — the constructor builds the id payload and `payload()` re-declares the
   same shape; kept identical by construction for these small nodes (no shared helper introduced).

---

## 7. Definition of Done Checklist

- [x] Six concrete slice node types, immutable, `final`.
- [x] Correct `NodeCategory` per node; open `nodeType` tags.
- [x] Content-addressed ids via SC-ENG-006 (ancestor ids change with content).
- [x] Compose into the exact `Buy when Close > EMA(5)` tree; assemble to a deterministic `StrategyAst`.
- [x] Deterministic serialization.
- [x] No validation / no lifecycle / no persistence / no UI; quarantined under `Slice/`.
- [x] Independent of SC-ENG-010 (Phase A).
- [x] Unit tests — 6 new (135 total / 1917 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: MVP-001 roadmap, SC-ENG-005 (AST foundation), SC-ENG-006 (construction infra). No
architectural contracts violated; no existing types modified; hygiene rules upheld.
