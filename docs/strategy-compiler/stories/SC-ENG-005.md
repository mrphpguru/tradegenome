# SC-ENG-005: AST Base Node Types & Taxonomy

## Objective
Define the complete base node type hierarchy and taxonomy for the StrategyAST.

## Background
The AST is the primary representation of a strategy. All nodes inherit from a common base type and follow a strict taxonomy:
- Expression nodes (Literal, Variable, Function, etc.)
- Control nodes (Sequence, Condition, Loop, etc.)
- Declaration nodes (Rule, Signal, etc.)
- Reference nodes (SymbolRef, etc.)

All nodes are immutable, have explicit type information, and carry source references.

## Scope
- StrategyNode base class (immutable, versioned)
- Expression node types (Literal, Variable, FunctionCall, BinaryOp, etc.)
- Control node types (Sequence, Condition, Loop, etc.)
- Declaration node types (Rule, Signal, Action, etc.)
- Reference node types (SymbolRef, FieldRef, etc.)
- Node type enumeration and type checking utilities
- Node metadata (source references, type info, node IDs)

## Out of Scope
- Node mutation (nodes are immutable)
- Node creation factory (that's SC-ENG-006)
- Node serialization (that's SC-ENG-007)
- Node visiting (that's SC-ENG-003)

## Technical Design

### StrategyNode Base Class
```
abstract class StrategyNode {
  protected nodeId: string  // Deterministic hash-based
  protected nodeType: NodeType
  protected sourceRef: SourceRef[]
  protected children: StrategyNode[]
  
  abstract accept(visitor: NodeVisitor): void
  abstract getType(): NodeType
  abstract getChildren(): StrategyNode[]
}
```

### Node Types (Examples)
- **Expression Nodes**: Literal, Variable, FunctionCall, BinaryOp, UnaryOp, Comparison, Logical
- **Control Nodes**: Sequence (AND, OR composition), Condition, Loop, Switch
- **Declaration Nodes**: Rule, Signal, Action, Parameter
- **Reference Nodes**: SymbolRef, FieldRef, IndexRef

### NodeType Enumeration
```
enum NodeType {
  LITERAL,
  VARIABLE,
  FUNCTION_CALL,
  BINARY_OP,
  UNARY_OP,
  SEQUENCE,
  CONDITION,
  RULE,
  SIGNAL,
  ACTION,
  // ... 15+ more
}
```

### Metadata
- `nodeId`: deterministic hash based on node structure (not assigned here; SC-ENG-006)
- `sourceRef`: array of SourceRef (file, line, column)
- `type`: NodeType enum value

## Acceptance Criteria
- [x] All node types are immutable (final classes)
- [x] Node hierarchy is clear and non-overlapping
- [x] Type information is explicit (NodeType enum)
- [x] Source references are preserved
- [x] Node structure can be traversed (getChildren works)
- [x] Each node type has clear semantics

## Implementation Tasks
1. Define `StrategyNode` base class in `app/Domain/StrategyCompiler/Model/StrategyNode.php`
2. Define `NodeType` enum in `app/Domain/StrategyCompiler/Enum/NodeType.php`
3. Define `SourceRef` DTO in `app/Domain/StrategyCompiler/Model/SourceRef.php`
4. Create Expression node types in `app/Domain/StrategyCompiler/Model/Expression/`
5. Create Control node types in `app/Domain/StrategyCompiler/Model/Control/`
6. Create Declaration node types in `app/Domain/StrategyCompiler/Model/Declaration/`
7. Create Reference node types in `app/Domain/StrategyCompiler/Model/Reference/`
8. Add type checking utilities in `app/Domain/StrategyCompiler/Util/NodeTypeChecker.php`

## Test Plan

### Unit Tests: `NodeTypeTest`
1. **Node Immutability**
   - All nodes are immutable (final classes)
   - Attempting to modify throws exception or fails
2. **Type Information**
   - Each node has correct NodeType
   - getType() returns expected enum value
3. **Hierarchy Structure**
   - Child nodes are correct types
   - getChildren() returns all direct children
   - No cross-contamination between node types
4. **Source References**
   - Source references are preserved
   - Multiple source refs work correctly
5. **Type Checking**
   - NodeTypeChecker correctly identifies node types
   - Type predicates (isExpression, isControl, etc.) work

### Unit Tests: `NodeTaxonomyTest`
1. Node taxonomy is complete (all required types exist)
2. No duplicate type names
3. Type hierarchy is non-overlapping

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)
- SC-ENG-003 (NodeVisitor interface)

## Definition of Done
- [x] All node types implemented and immutable
- [x] NodeType enumeration complete
- [x] SourceRef metadata working
- [x] Type checking utilities provided
- [x] Unit tests pass (100% coverage of node types)
- [x] No external dependencies
- [x] Node taxonomy documented inline
