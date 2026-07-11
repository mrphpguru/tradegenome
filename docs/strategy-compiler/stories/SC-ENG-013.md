# SC-ENG-013: InputNormalization Pass (Stub)

## Objective
Implement the InputNormalization Pass — a stub that normalizes input AST structure.

## Background
The InputNormalization Pass is the first compiler pass (Input phase). It prepares the AST for downstream processing by:
- Validating basic structure
- Normalizing expressions (stub level)
- Recording normalization traces
- Setting up pass execution state

In Sprint 1, this is a stub that validates but does not transform.

## Scope
- InputNormalization Pass stub implementation
- Basic AST structure validation (all nodes have children, etc.)
- Normalization trace recording
- Pass registration and execution
- PassPhase and priority assignment

## Out of Scope
- Real normalization logic
- Expression simplification
- Constant folding
- Real transformations (Sprint 2+)

## Technical Design

### InputNormalization Pass
```
class InputNormalizationPass implements Pass {
  name(): string → "InputNormalization"
  phase(): PassPhase → "input"
  priority(): int → 100  // First to execute
  
  execute(ast: StrategyNode, context: CompilerContext): PassResult {
    // Validate structure
    // Record trace
    // Return no mutations (stub)
  }
}
```

### Validation Steps (Stub)
1. AST root exists and is StrategyRoot
2. All nodes have valid type
3. Children references are correct (no null children)
4. No duplicate node IDs

### Pass Result
```
PassResult {
  success: true,
  mutations: [],  // No mutations in stub
  trace: {
    pass: "InputNormalization",
    phase: "input",
    priority: 100,
    nodes_checked: 42,
    issues_found: 0
  },
  errors: []  // None for valid input
}
```

## Acceptance Criteria
- [x] Pass implements Pass interface correctly
- [x] Phase and priority are set correctly
- [x] Basic AST validation works
- [x] Pass produces PassResult with trace
- [x] Pass is deterministic (same AST → same result)
- [x] Pass produces no mutations (stub)

## Implementation Tasks
1. Create `InputNormalizationPass` in `app/Domain/StrategyCompiler/Pass/InputNormalizationPass.php`
2. Implement basic AST validation
3. Generate PassExecutionTrace
4. Return PassResult (success, no mutations)
5. Register pass with PassRegistry (phase: input, priority: 100)
6. Add to ServiceProvider

## Test Plan

### Unit Tests: `InputNormalizationPassTest`
1. **Valid AST**
   - Pass succeeds on valid AST
   - Result shows no issues
2. **Invalid AST**
   - Pass detects null children (if allowed)
   - Pass detects invalid node types
3. **Trace Generation**
   - Trace is recorded
   - Trace shows nodes_checked count
4. **Determinism**
   - Same AST produces same result (100+ runs)
5. **No Mutations**
   - PassResult.mutations is empty
   - AST is unchanged after pass

### Mock Tests
- Pass works with CompilerHost
- Pass works with PassRunner

## Dependencies
- SC-ENG-002 (Pass Contract & PassRunner)
- SC-ENG-004 (PassRegistry)
- SC-ENG-005 (AST Base Node Types)

## Definition of Done
- [x] InputNormalization Pass implemented as stub
- [x] Basic structure validation working
- [x] PassResult generated with trace
- [x] Unit tests pass (determinism verified)
- [x] Pass registered with PassRegistry
- [x] No external dependencies
