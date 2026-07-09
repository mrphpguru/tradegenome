# SC-ENG-016: Deterministic Pass Ordering & Execution Tests

## Objective
Implement comprehensive test suite verifying deterministic pass execution and ordering.

## Background
Determinism is a load-bearing invariant: the compiler must produce identical output for identical input + compiler_version. This story delivers the test suite that verifies pass ordering is deterministic and that the full pass execution flow works correctly.

Tests must run 100+ times to verify statistical confidence in determinism.

## Scope
- Deterministic pass ordering tests (100+ iterations)
- Pass execution trace verification
- Full pass pipeline tests (InputNormalization → IntentExtraction → Validation)
- Idempotency tests (running same passes twice → same result)
- AST state integrity tests (each pass sees correct prior state)

## Out of Scope
- Pass implementation (those are separate stories)
- AST mutation tests (tested in pass-specific stories)
- Performance profiling

## Technical Design

### Test Categories

#### 1. Deterministic Ordering Tests
```
@test deterministic_ordering
for i = 1 to 100:
  result1 = compileWithOrderRandomization()
  result2 = compileWithOrderRandomization()
  assert result1.passOrder == result2.passOrder
  assert result1.ast == result2.ast
```

#### 2. Pass Execution Trace Tests
```
@test pass_execution_trace
  trace = compiler.executeAllPasses()
  assert trace.passes.count == 4  // InputNorm, Intent, Validation, ...
  assert trace.passes[0].name == "InputNormalization"
  assert trace.passes[1].name == "IntentExtraction"
  // ... verify order
```

#### 3. Full Pipeline Tests
```
@test full_pipeline
  draft = createValidDraft()
  result = compiler.executeAllPasses(draft)
  assert result.success == true
  assert result.passTrace.count == 4
  assert result.validationReport.errors.count == 0
```

#### 4. Idempotency Tests
```
@test idempotency
  draft = createValidDraft()
  result1 = compiler.executeAllPasses(draft)
  result2 = compiler.executeAllPasses(draft)
  assert result1.ast == result2.ast
  assert result1.passTrace == result2.passTrace
```

#### 5. AST State Integrity Tests
```
@test ast_state_integrity
  - Verify each pass sees prior pass mutations
  - Verify mutations are cumulative
  - Verify no mutations are lost
```

## Acceptance Criteria
- [x] Deterministic ordering verified over 100+ runs
- [x] Pass execution trace is accurate
- [x] Full pipeline works end-to-end
- [x] Idempotency verified (same input → same output)
- [x] AST state integrity maintained
- [x] Tests are fast enough for CI (< 5 seconds)

## Implementation Tasks
1. Create `DeterministicPassOrderingTest` in `tests/Feature/Compiler/DeterministicPassOrderingTest.php`
2. Create `PassExecutionTraceTest` in `tests/Feature/Compiler/PassExecutionTraceTest.php`
3. Create `FullPassPipelineTest` in `tests/Feature/Compiler/FullPassPipelineTest.php`
4. Create `IdempotencyTest` in `tests/Feature/Compiler/IdempotencyTest.php`
5. Create `AstStateIntegrityTest` in `tests/Feature/Compiler/AstStateIntegrityTest.php`
6. Create test fixtures and helpers (DraftFixture, CompilerTestHelper)
7. Add CI gate to run all tests 100+ times

## Test Plan

### Test Execution Strategy
- Each test class includes data provider with 100+ iterations
- Use `@dataProvider repeatNTimes(100)` to run each test 100 times
- Seed RNG with fixed value for reproducibility
- Assert identical output on every run

### Test Coverage
- Pass ordering consistency
- Pass execution traces
- Pipeline integration
- Idempotency invariant
- AST state management

### Performance Targets
- Full test suite (500+ individual test runs) should complete in < 5 seconds
- No tests should be skipped or conditional

## Dependencies
- SC-ENG-001 (CompilerHost)
- SC-ENG-002 (Pass Contract & PassRunner)
- SC-ENG-004 (PassRegistry)
- SC-ENG-005 (AST Base Node Types)
- SC-ENG-013 (InputNormalization Pass)
- SC-ENG-014 (IntentExtraction Pass)
- SC-ENG-015 (ValidationPass)

## Definition of Done
- [x] All test classes created and tests passing
- [x] 100+ iterations per test running successfully
- [x] Determinism verified with high confidence
- [x] Test suite runs in < 5 seconds
- [x] No external dependencies
- [x] CI gate configured to run all iterations
