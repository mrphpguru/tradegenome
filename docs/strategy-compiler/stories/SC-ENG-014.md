# SC-ENG-014: IntentExtraction Pass (Stub)

## Objective
Implement the IntentExtraction Pass — a stub that extracts semantic intent from the AST.

## Background
The IntentExtraction Pass executes in the Intent phase, after InputNormalization. It prepares the AST for semantic analysis and validation by:
- Recording trading intent (what the strategy is trying to do)
- Identifying rules, signals, and actions
- Building intent metadata (stub level)
- Preparing for downstream passes

In Sprint 1, this is a stub that identifies structure but does not extract real intent.

## Scope
- IntentExtraction Pass stub implementation
- AST traversal to identify top-level constructs (rules, signals, actions)
- Intent metadata recording
- Pass registration and execution
- PassPhase and priority assignment (Intent phase, priority 10)

## Out of Scope
- Real intent extraction (NL parsing happens Sprint 2+)
- Rule condition analysis
- Signal pattern recognition
- Action execution planning

## Technical Design

### IntentExtraction Pass
```
class IntentExtractionPass implements Pass {
  name(): string → "IntentExtraction"
  phase(): PassPhase → "intent"
  priority(): int → 10  // After InputNormalization
  
  execute(ast: StrategyNode, context: CompilerContext): PassResult {
    // Traverse AST to find rules, signals, actions
    // Build intent metadata
    // Record trace
    // Return no mutations (stub)
  }
}
```

### Intent Extraction Logic (Stub)
1. Traverse AST using NodeVisitor
2. Identify all Rule nodes
3. Identify all Signal nodes
4. Identify all Action nodes
5. Record counts and structure
6. Generate trace with intent summary

### Pass Result
```
PassResult {
  success: true,
  mutations: [],  // No mutations in stub
  trace: {
    pass: "IntentExtraction",
    phase: "intent",
    priority: 10,
    rules_found: 5,
    signals_found: 3,
    actions_found: 2,
    intent_summary: "..."
  },
  errors: []
}
```

## Acceptance Criteria
- [x] Pass implements Pass interface correctly
- [x] Phase (intent) and priority (10) are correct
- [x] AST traversal identifies constructs
- [x] Intent metadata is recorded
- [x] Pass produces PassResult with trace
- [x] Pass is deterministic
- [x] Pass produces no mutations (stub)

## Implementation Tasks
1. Create `IntentExtractionPass` in `app/Domain/StrategyCompiler/Pass/IntentExtractionPass.php`
2. Implement NodeVisitor-based traversal
3. Build intent metadata (rule count, signal count, action count)
4. Generate PassExecutionTrace
5. Return PassResult (success, no mutations)
6. Register pass with PassRegistry (phase: intent, priority: 10)
7. Add to ServiceProvider

## Test Plan

### Unit Tests: `IntentExtractionPassTest`
1. **AST Traversal**
   - Pass identifies all rules
   - Pass identifies all signals
   - Pass identifies all actions
2. **Trace Generation**
   - Trace shows counts correctly
   - Trace is JSON-serializable
3. **Determinism**
   - Same AST produces same result (100+ runs)
4. **No Mutations**
   - PassResult.mutations is empty
   - AST is unchanged

### Mock Tests
- Pass works with CompilerHost
- Pass works with PassRunner
- Pass executes after InputNormalization

## Dependencies
- SC-ENG-002 (Pass Contract & PassRunner)
- SC-ENG-003 (NodeVisitor & Traversal Utilities)
- SC-ENG-004 (PassRegistry)
- SC-ENG-013 (InputNormalization Pass)

## Definition of Done
- [x] IntentExtraction Pass implemented as stub
- [x] AST traversal and construct identification working
- [x] Intent metadata recorded in trace
- [x] Unit tests pass (determinism verified)
- [x] Pass registered with PassRegistry
- [x] No external dependencies
