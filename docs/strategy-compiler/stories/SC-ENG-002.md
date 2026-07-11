# SC-ENG-002: Pass Contract & PassRunner Framework

## Objective
Define the Pass contract (interface), PassRunner orchestration, and deterministic pass ordering.

## Background
Every compiler transformation (extraction, validation, lowering) is a Pass. PassRunner ensures deterministic execution order and pass isolation. The framework must:
- Define a common interface all passes implement
- Execute passes in a deterministic, reproducible order
- Track pass execution state and results
- Isolate pass state to prevent leakage

## Scope
- Pass interface with signature: `execute(ast: StrategyAST, context: CompilerContext) -> PassResult`
- PassRunner class that:
  - Registers passes
  - Executes passes in deterministic order
  - Generates PassExecutionTrace
- PassRegistry (global, immutable pass list)
- Example noop Pass for testing
- Deterministic ordering enforcer (alphabetic + priority keys)

## Out of Scope
- Specific pass implementations (those are separate stories)
- Persistence of pass results
- Parallel pass execution
- Pass dependency graphs (linear ordering for Sprint 1)

## Technical Design

### Pass Interface
```
interface Pass {
  name(): string
  phase(): PassPhase  // 'input' | 'intent' | 'validation' | 'lowering'
  priority(): int     // 0-100, higher = earlier
  execute(ast: StrategyAST, context: CompilerContext): PassResult
}

class PassResult {
  success: bool
  mutations: AstMutation[]
  trace: PassExecutionTrace
  errors: ValidationFinding[]
}
```

### PassRunner
- Deterministic ordering: sort by (phase, priority, name)
- Execute passes sequentially
- Accumulate mutations and traces
- Halt on critical errors (configurable)

### PassRegistry
- Immutable after initialization
- Global singleton (thread-safe for tests)
- Register pass types (not instances)
- Instantiate passes on-demand during execution

### PassExecutionTrace
- JSON-serializable
- Records: pass name, phase, priority, start/end time, mutations, errors
- Enables replay and debugging

## Acceptance Criteria
- [x] Pass execution order is deterministic (same passes always run in same order)
- [x] Passes are isolated (no shared state except AST + context)
- [x] PassRunner produces a PassExecutionTrace showing order
- [x] PassRegistry is immutable after initialization
- [x] Each Pass sees the AST state left by prior Pass
- [x] Re-running same passes with same input yields identical AST

## Implementation Tasks
1. Define `Pass` interface in `app/Domain/StrategyCompiler/Contracts/Pass.php`
2. Define `PassPhase` enum (input, intent, validation, lowering)
3. Define `PassResult` DTO in `app/Domain/StrategyCompiler/Model/PassResult.php`
4. Define `PassExecutionTrace` DTO in `app/Domain/StrategyCompiler/Model/PassExecutionTrace.php`
5. Implement `PassRegistry` in `app/Domain/StrategyCompiler/Registry/PassRegistry.php`
6. Implement `PassRunner` in `app/Domain/StrategyCompiler/Compiler/PassRunner.php`
7. Create example `NoopPass` in `app/Domain/StrategyCompiler/Pass/NoopPass.php` (for testing)

## Test Plan

### Unit Tests: `PassRunnerTest`
1. **Deterministic Ordering**
   - Register 5+ passes with mixed phases and priorities
   - Execute 100+ times; verify order is identical every run
   - Verify order matches (phase, priority, name) sort
2. **Pass Isolation**
   - Each pass only sees AST mutations from prior passes
   - Pass A's mutations don't affect Pass B's input if B runs after A
   - Mock passes verify no shared state
3. **PassExecutionTrace Generation**
   - Trace includes all passes in order
   - Trace is JSON-serializable
   - Trace includes timing info
4. **PassRegistry Immutability**
   - Registry cannot be modified after initialization
   - Attempting to register a pass after locked raises exception
5. **Idempotency**
   - Running same passes twice on same AST produces identical result
   - Mutation count is identical

### Unit Tests: `PassRegistryTest`
1. Pass registration enforces uniqueness (no duplicate names)
2. Registry lookup returns correct pass type
3. Registry is thread-safe (if tested in concurrent context)

### Integration Points
- Works with CompilerHost (SC-ENG-001)
- Works with AST infrastructure (SC-ENG-005)
- Tested end-to-end in SC-ENG-016

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)

## Definition of Done
- [x] Pass interface and PassRunner implemented
- [x] PassRegistry immutable and singleton
- [x] Unit tests pass (deterministic ordering verified on 100+ runs)
- [x] PassExecutionTrace JSON example in tests
- [x] No external dependencies or I/O calls
- [x] Code reviewed: pass contract clear, no hidden state
- [x] Determinism verified on CI pipeline
