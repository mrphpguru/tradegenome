# SC-ENG-006: NodeFactory & Node Creation

## Objective
Implement the NodeFactory for deterministic, traceable node creation.

## Background
Nodes are created via a factory to ensure:
- Deterministic node IDs (not random UUIDs)
- Consistent hashing of identical nodes
- Traceability of node creation
- Prevention of accidental mutation
- Support for replay and auditability

## Scope
- NodeFactory interface and implementation
- Deterministic node ID generation (hash-based)
- Node builders for each node type
- Creation tracing (context-aware)
- Idempotent creation (same input → same node)

## Out of Scope
- Node mutation
- Node serialization
- Node visiting
- Node validation

## Technical Design

### Deterministic Node IDs
- Hash-based IDs derived from node structure
- Algorithm: `SHA256(nodeType + payload + childIds)`
- Enables identical strategies to produce identical AST
- Makes nodes effectively content-addressed

### NodeFactory Interface
```
interface NodeFactory {
  createLiteral(value: any, type: string, sourceRef: SourceRef[]): LiteralNode
  createVariable(name: string, sourceRef: SourceRef[]): VariableNode
  createFunctionCall(name: string, args: StrategyNode[], sourceRef: SourceRef[]): FunctionCallNode
  // ... builders for all node types
  
  createBinary(op: string, left: StrategyNode, right: StrategyNode, sourceRef: SourceRef[]): BinaryOpNode
  createSequence(items: StrategyNode[], operator: 'AND'|'OR', sourceRef: SourceRef[]): SequenceNode
}
```

### Node Builders
- Fluent builder pattern for complex nodes
- Builder validates constraints before creation
- Builder collects source references

### Creation Tracing
- Each created node records creation context (pass, timestamp, source)
- Trace is immutable and auditable
- Enables "why was this node created" queries

## Acceptance Criteria
- [x] Node IDs are deterministic (same input → same ID)
- [x] Identical strategies produce identical node IDs
- [x] Node creation is traceable (context preserved)
- [x] Factory prevents accidental node mutation
- [x] Builders work for all node types
- [x] Re-creating a node produces identical result

## Implementation Tasks
1. Implement `NodeFactory` interface in `app/Domain/StrategyCompiler/Contracts/NodeFactory.php`
2. Implement `NodeFactoryImpl` in `app/Domain/StrategyCompiler/Factory/NodeFactoryImpl.php`
3. Implement deterministic ID generation via `NodeIdGenerator`
4. Create builder classes for each node type in `app/Domain/StrategyCompiler/Builder/`
5. Create `CreationTrace` DTO for tracing
6. Register factory in ServiceProvider

## Test Plan

### Unit Tests: `NodeFactoryTest`
1. **Deterministic IDs**
   - Creating same literal twice produces same node ID
   - Different values produce different IDs
   - IDs are reproducible across runs
2. **Idempotent Creation**
   - createVariable("x") called twice produces identical nodes
   - Identical expressions produce identical subtree IDs
3. **Builder Pattern**
   - Builders work for all node types
   - Builders validate constraints
   - Builders produce identical results
4. **Creation Tracing**
   - CreationTrace is captured
   - Trace includes context information
   - Trace is immutable

### Unit Tests: `NodeIdGeneratorTest`
1. Deterministic hash generation
2. Same structure → same ID
3. Different structure → different ID

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)
- SC-ENG-005 (AST Base Node Types)

## Definition of Done
- [x] NodeFactory implemented with deterministic ID generation
- [x] All node types have builders
- [x] Node IDs are deterministic and reproducible
- [x] Creation tracing works
- [x] Unit tests pass (100+ determinism verification runs)
- [x] No external dependencies
