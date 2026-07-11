# Architecture Compliance Review — SC-ENG-003 (AST Traversal Framework)

Review of the completed **SC-ENG-003 — AST Traversal Framework** against the Strategy Compiler
specifications (SC-1 docs) and the SC-ENG-003 story.

> **Framing (owner-directed).** SC-ENG-003 is delivered as *infrastructure* — a read-only AST
> traversal + visitor framework. Business node types, validation, compiler passes, parsing, and AI
> integration are **out of scope**. It builds on the `children()` seam the AST foundation
> (SC-ENG-005) deliberately left for it, and modifies **no** existing AST types.

---

## 1. Walkthrough (what was built)

A read-only traversal framework where a **traverser drives** and a **visitor observes**:

- **`NodeVisitor`** (interface) — `visit(StrategyNode): void`. The per-node observer; accumulates
  its own state, never mutates the node.
- **`Traverser`** (interface) — `traverse(root, visitor): void`. Common contract for walkers.
- **`DepthFirstTraverser`** — DFS with `TraversalOrder::PreOrder` / `PostOrder`.
- **`BreadthFirstTraverser`** — level-order (queue-based).
- **`CallableVisitor`** — adapts a `callable(StrategyNode): void` into a visitor (backs the utils).
- **`NodeTraversalUtils`** — static one-off helpers: `walkDfs` / `walkBfs` / `flatten` / `findNodes`
  / `count` / `nodePath`.
- **`CountingVisitor`** — the reference visitor: tallies nodes by `nodeType()` (business-agnostic).

Traversal reads only the public AST contract (`children()`, `nodeId()`, `nodeType()`, `category()`).

---

## 2. Architecture Compliance Matrix

| Reference | Specification | Implementation Alignment | File / Test |
| :--- | :--- | :--- | :--- |
| **SC-ENG-003 · NodeVisitor** | Standard visitor mechanism for AST walking. | `NodeVisitor::visit()` single-dispatch; traverser drives. | `Ast/Traversal/NodeVisitor.php` |
| **SC-ENG-003 · DFS + BFS** | Both traversals implemented and correct. | Pre/post-order DFS + level-order BFS; exact orders asserted on a fixed tree. | `DepthFirstTraverserTest`, `BreadthFirstTraverserTest` |
| **SC-ENG-003 · AC "deterministic (same AST → same order)"** | Deterministic order. | Children ordered → stable order; asserted over 100 runs each. | `*TraverserTest::test_traversal_is_deterministic` |
| **SC-ENG-003 · AC "each node visited once"** | No double/missed visits. | Count + uniqueness asserted for DFS and BFS. | `*TraverserTest::test_every_node_visited_exactly_once` |
| **SC-ENG-003 · Utils** | `walkDFS/walkBFS/findNodes/getNodePath`. | `NodeTraversalUtils` with all four (+ flatten, count). | `NodeTraversalUtilsTest` |
| **Invariant · read-only** | Traversal must never mutate nodes. | Nodes immutable (SC-ENG-005); tree `toArray()` identical before/after a walk. | `*TraverserTest::test_traversal_does_not_mutate_the_tree` |
| **Invariant · public contracts only** | Operate only through public AST contracts. | Only `children()/nodeId()/nodeType()/category()` used; no AST type modified. | `Ast/Traversal/*` |
| **Invariant · no Laravel/AI deps** | Deterministic, framework-independent. | Pure PHP; tests extend `PHPUnit\Framework\TestCase`; no container/services. | `Ast/Traversal/*` |

---

## 3. Public API Review

- **`NodeVisitor`** — `visit(StrategyNode $node): void`.
- **`Traverser`** — `traverse(StrategyNode $root, NodeVisitor $visitor): void`.
- **`DepthFirstTraverser`** — `__construct(TraversalOrder $order = PreOrder)` · `traverse(...)`.
- **`BreadthFirstTraverser`** — `traverse(...)`.
- **`TraversalOrder`** (enum) — `PreOrder`, `PostOrder`.
- **`CallableVisitor`** — `__construct(callable(StrategyNode): void)` · `visit(...)`.
- **`NodeTraversalUtils`** (static) —
  `walkDfs(root, fn, order = PreOrder)` · `walkBfs(root, fn)` · `flatten(root, order): StrategyNode[]` ·
  `findNodes(root, predicate): StrategyNode[]` · `count(root): int` · `nodePath(root, targetId): ?StrategyNode[]`.
- **`CountingVisitor`** — `visit(...)` · `total(): int` · `countsByType(): array<string,int>` · `countOf(string): int`.

---

## 4. Repository Tree (added)

```
app/Domain/StrategyCompiler/Ast/Traversal/
├── NodeVisitor.php            # NEW — visitor contract
├── Traverser.php              # NEW — traverser contract
├── TraversalOrder.php         # NEW — DFS order enum
├── DepthFirstTraverser.php    # NEW — DFS (pre/post)
├── BreadthFirstTraverser.php  # NEW — BFS (level-order)
├── CallableVisitor.php        # NEW — callback → visitor adapter
├── NodeTraversalUtils.php     # NEW — static one-off helpers
└── CountingVisitor.php        # NEW — reference visitor
```
No existing files modified; no service registration needed (stateless / instantiated directly).

---

## 5. Architectural Decision Records

### ADR-SC-ENG-003-01 — Traverser drives, visitor observes (external iteration)
The story sketches `DepthFirstVisitor` / `BreadthFirstVisitor` abstract *visitor* base classes
(traversal baked into the visitor via inheritance). Instead, traversal order lives in **`Traverser`**
classes and visitors are pure observers. This decouples the two concerns — any visitor
(`CountingVisitor`) runs under any traverser (DFS/BFS) unchanged — matching the owner's separate
scope items ("visitor dispatch" vs "depth/breadth-first traversal"). Trade-off: two small interfaces
instead of one hierarchy.

### ADR-SC-ENG-003-02 — Single-dispatch `visit(node)`; no `accept()` / type-specific methods
Double-dispatch (`node->accept($v)` → `visitEntry`/`visitCondition`/…) requires concrete business
node types, which are out of scope. So the framework uses single-dispatch `visit(StrategyNode)`;
visitors branch on the public `nodeType()`/`category()` when needed. Consequently the merged
`StrategyNode` base is **not modified** (no `accept()` added). Type-specific dispatch can be layered
on once business nodes exist.

### ADR-SC-ENG-003-03 — Omit the story's generic `result(): mixed`
The story's `NodeVisitor` includes a generic `result()`. A `mixed` result is not type-safe (an AC
here is "type-safe"); instead each concrete visitor exposes its own typed accessor
(`CountingVisitor::total()/countsByType()`). Trade-off: no uniform result getter across visitors.

### ADR-SC-ENG-003-04 — `SymbolCollector` deferred
The story lists a `SymbolCollector` example visitor. Symbol *references* are business Reference node
types (out of scope), so it is deferred; the generic `CountingVisitor` demonstrates the pattern
without any business node type.

---

## 6. Technical Debt / Deferred Scope

1. **Type-specific double-dispatch** (`accept()` + `visitX` per node type) — arrives with business
   node types; the base is intentionally left untouched for it.
2. **Mutation / rewriting visitors** — out of scope (story) and forbidden by the invariants
   (nodes immutable; any transformation must produce *new* nodes). No rewriting API is provided.
3. **`SymbolCollector` / domain visitors** — deferred with the Reference node types.
4. **BFS uses `array_shift`** — fine for strategy-sized trees; a deque could be swapped in if very
   large trees ever appear (not a concern at this scale).

---

## 7. Definition of Done Checklist

- [x] `NodeVisitor` contract — intuitive, type-safe, read-only.
- [x] Depth-first traversal (pre-order + post-order).
- [x] Breadth-first traversal (level-order).
- [x] Visitor dispatch via `Traverser` (DFS/BFS both implement it).
- [x] Traversal utilities (`walkDfs/walkBfs/flatten/findNodes/count/nodePath`).
- [x] Read-only tree walking — non-mutation asserted (tree identical before/after).
- [x] Deterministic — asserted over 100 runs per traverser.
- [x] Reference visitor (`CountingVisitor`) demonstrates the pattern.
- [x] No business nodes / validation / passes / parsing / AI.
- [x] No Laravel/AI dependencies (pure unit).
- [x] Comprehensive unit tests — 22 new (91 total / 1587 assertions).
- [x] Pint passes · PHPStan level 6 **No errors**.

---

Reviewed against: SC-ENG-003 story, SC-1_07 (node structure / `children()` contract), SC-1_05 /
Doctrine 6 (determinism), and the owner's traversal-framework scope + invariants. No architectural
contracts violated; no existing AST types modified.
