# SC-ENG-015: ValidationPass (Presence & Type Checks Stub)

## Objective
Implement the ValidationPass — a stub that performs presence and type validation on the AST.

## Background
The ValidationPass executes in the Validation phase, after Intent extraction. It verifies:
- Required fields are present
- Types are correct
- References are valid (basic checks)
- Expressions are well-formed (stub)

In Sprint 1, this is a stub that delegates to registered validators. Real validators are added separately (SC-ENG-019).

## Scope
- ValidationPass stub implementation
- Validator execution orchestration
- Validation result accumulation
- PassPhase and priority assignment (Validation phase, priority 5)
- Integration with ValidationReport and FindingRegistry

## Out of Scope
- Real validation logic (separate validators)
- Complex semantic checks
- Performance validation
- Risk checks

## Technical Design

### ValidationPass
```
class ValidationPass implements Pass {
  name(): string → "Validation"
  phase(): PassPhase → "validation"
  priority(): int → 5  // After intent extraction
  
  constructor(
    protected validators: Validator[] = [],
    protected registry: FindingRegistry
  ) {}
  
  execute(ast: StrategyNode, context: CompilerContext): PassResult {
    // Collect all validators
    // Run each validator on AST
    // Merge findings
    // Return result with findings
  }
}
```

### Validator Interface (Reuse from SC-ENG-018)
```
interface Validator {
  name(): string
  validate(ast: StrategyNode, context: CompilerContext): ValidationFinding[]
}
```

### FindingRegistry
```
class FindingRegistry {
  private findings: ValidationFinding[] = []
  
  addFinding(finding: ValidationFinding): void
  getAllFindings(): ValidationFinding[]
  getErrors(): ValidationFinding[]
  getWarnings(): ValidationFinding[]
  hasErrors(): bool
}
```

### Pass Result
```
PassResult {
  success: !findings.hasErrors(),
  mutations: [],
  trace: {
    pass: "Validation",
    phase: "validation",
    priority: 5,
    validators_run: 5,
    findings_count: 12,
    errors: 2,
    warnings: 10
  },
  errors: findings.getErrors()  // Return only errors
}
```

## Acceptance Criteria
- [x] Pass implements Pass interface correctly
- [x] Phase (validation) and priority (5) are correct
- [x] All registered validators are executed
- [x] Findings are accumulated in FindingRegistry
- [x] Validation result aggregates findings correctly
- [x] Pass produces PassResult with findings
- [x] Pass is deterministic

## Implementation Tasks
1. Create `ValidationPass` in `app/Domain/StrategyCompiler/Pass/ValidationPass.php`
2. Create `Validator` interface in `app/Domain/StrategyCompiler/Contracts/Validator.php`
3. Create `FindingRegistry` in `app/Domain/StrategyCompiler/Registry/FindingRegistry.php`
4. Implement validator execution loop
5. Merge findings into ValidationReport
6. Generate PassExecutionTrace
7. Return PassResult
8. Register pass with PassRegistry (phase: validation, priority: 5)

## Test Plan

### Unit Tests: `ValidationPassTest`
1. **Validator Execution**
   - All registered validators are called
   - Findings are collected from each validator
2. **Finding Aggregation**
   - Errors and warnings are separated
   - Finding order is deterministic
3. **Pass Result**
   - Result.success = false if there are errors
   - Result.success = true if only warnings
4. **Determinism**
   - Same AST produces same findings (100+ runs)

### Unit Tests: `FindingRegistryTest`
1. Findings can be added
2. getErrors() returns only errors
3. getWarnings() returns only warnings
4. hasErrors() works correctly

### Mock Tests
- Pass works with validators (mocked)
- Pass works with PassRunner

## Dependencies
- SC-ENG-002 (Pass Contract & PassRunner)
- SC-ENG-004 (PassRegistry)
- SC-ENG-005 (AST Base Node Types)
- SC-ENG-014 (IntentExtraction Pass)

## Definition of Done
- [x] ValidationPass implemented as orchestrator
- [x] Validator interface defined
- [x] FindingRegistry working
- [x] Findings aggregation working
- [x] Unit tests pass (determinism verified)
- [x] Pass registered with PassRegistry
- [x] No external dependencies
