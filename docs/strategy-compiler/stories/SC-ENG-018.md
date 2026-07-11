# SC-ENG-018: Validator Registration & Composition

## Objective
Implement the Validator registration system and composition framework.

## Background
Validators are pluggable components that check specific invariants:
- Type validators check expression types
- Reference validators check symbol resolution
- Presence validators check required fields
- Structure validators check AST structure

The validator framework allows:
- Registration of new validators without modifying ValidationPass
- Composition of validators (run all, report all findings)
- Deterministic execution order
- Reusability across passes

## Scope
- Validator interface definition
- ValidatorRegistry for registration and retrieval
- Validator composition (execute all, merge findings)
- Deterministic validator ordering
- Error handling (validator exceptions don't crash compiler)

## Out of Scope
- Specific validator implementations (SC-ENG-019)
- Real validation logic
- Performance optimization

## Technical Design

### Validator Interface
```
interface Validator {
  name(): string
  category(): FindingCategory
  canValidate(node: StrategyNode): bool
  validate(node: StrategyNode, context: CompilerContext): ValidationFinding[]
}

abstract class BaseValidator implements Validator {
  protected report: ValidationReport
  
  abstract validate(node: StrategyNode, context: CompilerContext): ValidationFinding[]
  
  protected addFinding(
    severity: FindingSeverity,
    category: FindingCategory,
    nodeId: string,
    message: string,
    code: string
  ): void
}
```

### ValidatorRegistry
```
class ValidatorRegistry {
  private validators: Validator[] = []
  private frozen: bool = false
  
  register(validator: Validator): void
  freeze(): void
  getValidators(): Validator[]
  getValidatorsByCategory(category: FindingCategory): Validator[]
  validate(ast: StrategyNode, context: CompilerContext): ValidationReport
}
```

### Validator Composition
```
class ValidatorComposer {
  private registry: ValidatorRegistry
  
  composeValidation(ast: StrategyNode, context: CompilerContext): ValidationReport {
    report = new ValidationReport()
    for each validator in registry.getValidators():
      try:
        findings = validator.validate(ast, context)
        for each finding in findings:
          report.addFinding(finding)
      catch exception:
        // Log error but don't crash
        report.addFinding(VALIDATOR_ERROR, validator.name(), exception.message)
    
    return report
  }
}
```

## Acceptance Criteria
- [x] Validator interface is clear and implementable
- [x] ValidatorRegistry supports registration and retrieval
- [x] Validators execute in deterministic order
- [x] All findings are collected (validator exceptions don't lose findings)
- [x] Validators can be filtered by category
- [x] Registry is immutable after freeze

## Implementation Tasks
1. Define `Validator` interface in `app/Domain/StrategyCompiler/Contracts/Validator.php`
2. Create `BaseValidator` abstract class in `app/Domain/StrategyCompiler/Validator/BaseValidator.php`
3. Implement `ValidatorRegistry` in `app/Domain/StrategyCompiler/Registry/ValidatorRegistry.php`
4. Implement `ValidatorComposer` in `app/Domain/StrategyCompiler/Validator/ValidatorComposer.php`
5. Register framework in ServiceProvider
6. Document validator creation guide inline

## Test Plan

### Unit Tests: `ValidatorRegistryTest`
1. **Registration**
   - Validators can be registered
   - Duplicate registration is allowed (or rejected)
2. **Retrieval**
   - getValidators() returns all registered validators
   - Validators in deterministic order
3. **Filtering**
   - getValidatorsByCategory() works
4. **Freeze Mechanism**
   - Registry can be frozen
   - Registration after freeze throws exception

### Unit Tests: `ValidatorComposerTest`
1. **Validation Execution**
   - All validators are called
   - Findings from all validators collected
2. **Error Handling**
   - Validator exceptions don't crash composer
   - Validator errors are reported
3. **Determinism**
   - Same AST produces same findings (100+ runs)
   - Validator order is deterministic

### Unit Tests: `BaseValidatorTest`
1. **Finding Addition**
   - addFinding() works
   - Findings have correct metadata

## Dependencies
- SC-ENG-015 (ValidationPass)
- SC-ENG-017 (ValidationReport)

## Definition of Done
- [x] Validator interface and framework implemented
- [x] ValidatorRegistry working with deterministic ordering
- [x] ValidatorComposer aggregating findings correctly
- [x] Error handling robust (validator exceptions contained)
- [x] Unit tests pass (determinism verified)
- [x] No external dependencies
