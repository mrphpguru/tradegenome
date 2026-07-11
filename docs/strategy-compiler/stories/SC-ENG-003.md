# SC-ENG-003: NodeVisitor & Traversal Utilities

## Objective
Implement the NodeVisitor pattern for traversing and inspecting the AST.

## Background
The NodeVisitor pattern is a standard mechanism for walking the AST without coupling traversal logic to node types. Visitors enable:
- AST inspection without mutation
- Collection of statistics (symbol counts, node types, etc.)
- Validation passes
- Code generation and lowering

## Scope
- NodeVisitor interface with standard visit methods
- DepthFirstVisitor base implementation
- BreadthFirstVisitor base implementation
- NodeTraversalUtils helper methods
- Example visitors for testing (CountingVisitor, SymbolCollector)

## Out of Scope
- Mutation visitors (tree rewriting)
- Parallel traversal
- Lazy evaluation
- Visitor state persistence

## Technical Design

### NodeVisitor Interface
```
interface NodeVisitor {
  visit(node: StrategyNode): void
  visitChildren(node: StrategyNode): void
  result(): any  // Generic result holder
}

abstract class DepthFirstVisitor implements NodeVisitor {
  // Pre-order or post-order traversal
}

abstract class BreadthFirstVisitor implements NodeVisitor {
  // Level-by-level traversal
}
```

### NodeTraversalUtils
- Static helper methods: `walkDFS()`, `walkBFS()`, `findNodes()`, `getNodePath()`
- Enable one-off traversals without creating visitor classes

### Example Visitors
- `CountingVisitor`: counts nodes by type
- `SymbolCollector`: extracts all symbol references
- `DepthAnalyzer`: computes tree depth and node counts

## Acceptance Criteria
- [x] NodeVisitor interface is intuitive and type-safe
- [x] DFS and BFS visitors work correctly
- [x] Traversal is deterministic (same AST → same order)
- [x] Example visitors demonstrate pattern
- [x] NodeTraversalUtils are practical and tested

## Implementation Tasks
1. Define `NodeVisitor` interface in `app/Domain/StrategyCompiler/Contracts/NodeVisitor.php`
2. Implement `DepthFirstVisitor` in `app/Domain/StrategyCompiler/Visitor/DepthFirstVisitor.php`
3. Implement `BreadthFirstVisitor` in `app/Domain/StrategyCompiler/Visitor/BreadthFirstVisitor.php`
4. Create `NodeTraversalUtils` in `app/Domain/StrategyCompiler/Util/NodeTraversalUtils.php`
5. Create example `CountingVisitor` in `app/Domain/StrategyCompiler/Visitor/CountingVisitor.php`
6. Create example `SymbolCollector` in `app/Domain/StrategyCompiler/Visitor/SymbolCollector.php`

## Test Plan

### Unit Tests: `NodeVisitorTest`
1. **DFS Traversal**
   - Pre-order and post-order produce different orderings
   - Order is deterministic
   - All nodes are visited exactly once
2. **BFS Traversal**
   - Nodes visited level-by-level
   - All nodes are visited exactly once
3. **Example Visitors**
   - CountingVisitor accurately counts nodes
   - SymbolCollector extracts all symbols
4. **NodeTraversalUtils**
   - `walkDFS()` and `walkBFS()` work standalone
   - `findNodes()` filters by predicate
   - `getNodePath()` returns correct path from root

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)
- SC-ENG-005 (AST Base Node Types)

## Definition of Done
- [x] NodeVisitor interface intuitive and tested
- [x] Both DFS and BFS implemented and working
- [x] Example visitors demonstrate pattern
- [x] All traversals deterministic
- [x] Unit tests pass (100% coverage)
- [x] No external dependencies
