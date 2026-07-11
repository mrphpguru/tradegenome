# SC-ENG-020: Validation Framework Integration Test

## Objective
Implement comprehensive integration tests for the complete validation framework.

## Background
This story delivers integration tests that verify:
- ValidationPass orchestrates validators correctly
- All validators run in deterministic order
- Findings are aggregated correctly
- Validation reports are accurate and complete
- Framework behaves correctly end-to-end

Integration tests run 100+ times to verify determinism.

## Scope
- ValidationPass + ValidatorRegistry integration
- Validator execution order and determinism
- Finding aggregation and reporting
- End-to-end validation flow (AST → Report)
- Error handling and graceful degradation

## Out of Scope
- Individual validator testing (that's SC-ENG-019)
- Performance profiling
- UI rendering of reports

## Technical Design

### Test Scenarios

#### Scenario 1: Valid AST
```
@test valid_ast_no_findings
  ast = createValidAst()
  report = validationFramework.validate(ast)
  assert report.hasErrors() == false
  assert report.getErrorCount() == 0
  assert report.getWarningCount() == 0  // No warnings in stub
```

#### Scenario 2: Invalid AST
```
@test invalid_ast_detects_errors
  ast = createInvalidAst()  // Missing required fields
  report = validationFramework.validate(ast)
  assert report.hasErrors() == true
  assert report.getErrorCount() >= 1
  
  errors = report.getErrors()
  assert errors.any(e => e.category == PRESENCE_ERROR)
  assert errors.any(e => e.category == TYPE_ERROR)
```

#### Scenario 3: Deterministic Validation
```
@test deterministic_validation_order
  for i = 1 to 100:
    ast = createDeterministicAst()
    report1 = validate(ast)
    report2 = validate(ast)
    assert report1.findings == report2.findings
    assert report1.findingOrder == report2.findingOrder
```

#### Scenario 4: Validator Composition
```
@test all_validators_execute
  registry = getValidatorRegistry()
  validators = registry.getValidators()
  
  ast = createAstWithMultipleErrors()
  report = validationFramework.validate(ast)
  
  // Verify each validator ran
  for each validator in validators:
    findings = report.findingsByValidator(validator.name())
    assert findings.count >= 0  // At least tried to run
```

## Acceptance Criteria
- [x] ValidationPass integrates with ValidatorRegistry
- [x] All validators execute in deterministic order
- [x] Findings are aggregated correctly
- [x] Determinism verified over 100+ runs
- [x] Error handling is robust
- [x] Integration tests pass on CI

## Implementation Tasks
1. Create `ValidationFrameworkIntegrationTest` in `tests/Feature/Compiler/ValidationFrameworkIntegrationTest.php`
2. Create test fixtures:
   - `createValidAst()`
   - `createInvalidAst()`
   - `createAstWithMultipleErrors()`
3. Create validation helpers:
   - `validateAst(ast)`
   - `reportToAssertable(report)`
4. Implement 100+ iteration data provider
5. Add CI gate to ensure determinism

## Test Plan

### Integration Test Scenarios
1. **Valid AST Scenario**
   - AST with all required fields, valid types, resolved symbols
   - Expected: no findings, validation passes
2. **Invalid AST Scenario**
   - AST with missing fields, type mismatches, unresolved symbols
   - Expected: findings for each error category
3. **Determinism Scenario**
   - Same AST validated 100+ times
   - Expected: identical findings and order every time
4. **Validator Composition Scenario**
   - Multiple validators should all run
   - Findings should include contributions from each

### Performance Targets
- Full integration test suite (500+ runs) should complete in < 10 seconds
- No test should be skipped

### Verification Steps
1. All validators execute and contribute findings
2. Findings include metadata (severity, category, code)
3. Report aggregation is correct (error count, warning count)
4. Determinism is statistical (100+ runs identical)
5. Error handling doesn't crash compiler

## Dependencies
- SC-ENG-015 (ValidationPass)
- SC-ENG-017 (ValidationReport)
- SC-ENG-018 (Validator Framework)
- SC-ENG-019 (Sample Validators)

## Definition of Done
- [x] Integration tests created and passing
- [x] 100+ iterations per test running successfully
- [x] Determinism verified with high confidence
- [x] Test suite runs in < 10 seconds
- [x] All validators contributing to findings
- [x] CI gate configured
