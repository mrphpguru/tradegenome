# SC-ENG-019: Sample Validators (Presence, Type, Reference Integrity)

## Objective
Implement sample validators for presence checks, type checks, and reference integrity.

## Background
Sample validators demonstrate the validator framework and provide basic validation for Sprint 1:
- PresenceValidator: checks required fields are present
- TypeValidator: checks expression types match expected
- ReferenceValidator: checks symbol references are resolvable

These are sufficient for basic validation in Sprint 1. More validators follow in later sprints.

## Scope
- PresenceValidator implementation (checks required fields)
- TypeValidator implementation (checks type consistency)
- ReferenceValidator implementation (checks symbol resolution)
- Registration of validators with ValidatorRegistry
- Test coverage for each validator

## Out of Scope
- Complex semantic validation
- Performance validation
- Risk validation

## Technical Design

### PresenceValidator
```
class PresenceValidator extends BaseValidator {
  name(): string → "PresenceValidator"
  category(): FindingCategory → PRESENCE_ERROR
  
  validate(ast: StrategyNode, context: CompilerContext): ValidationFinding[] {
    // Check all required fields exist
    findings = []
    
    for each node in ast.allNodes():
      if node is Rule and not node.hasCondition():
        findings.add(MISSING_REQUIRED_FIELD, node.id, "Rule missing condition")
      if node is Signal and not node.hasExpression():
        findings.add(MISSING_REQUIRED_FIELD, node.id, "Signal missing expression")
      if node is FunctionCall and not node.hasFunctionName():
        findings.add(MISSING_REQUIRED_FIELD, node.id, "FunctionCall missing name")
    
    return findings
  }
}
```

### TypeValidator
```
class TypeValidator extends BaseValidator {
  name(): string → "TypeValidator"
  category(): FindingCategory → TYPE_ERROR
  
  validate(ast: StrategyNode, context: CompilerContext): ValidationFinding[] {
    // Check expression types are consistent
    findings = []
    
    for each expression in ast.allExpressions():
      expectedType = getExpectedType(expression.parent)
      actualType = inferType(expression)
      
      if actualType != expectedType:
        findings.add(TYPE_MISMATCH, expression.id, 
          "Expected {expectedType} but got {actualType}")
    
    return findings
  }
  
  private inferType(expression: StrategyNode): string {
    // Stub: return "number" for now
    return "number"
  }
}
```

### ReferenceValidator
```
class ReferenceValidator extends BaseValidator {
  name(): string → "ReferenceValidator"
  category(): FindingCategory → REFERENCE_ERROR
  
  constructor(protected symbolTable: SymbolTable) {}
  
  validate(ast: StrategyNode, context: CompilerContext): ValidationFinding[] {
    // Check all symbol references are resolvable
    findings = []
    
    for each reference in ast.allSymbolReferences():
      symbol = symbolTable.lookup(reference.kind, reference.key)
      
      if symbol == null:
        findings.add(INVALID_REFERENCE, reference.id,
          "Unresolved symbol: {reference.key}")
    
    return findings
  }
}
```

## Acceptance Criteria
- [x] PresenceValidator detects missing required fields
- [x] TypeValidator detects type mismatches (stub level)
- [x] ReferenceValidator detects unresolved symbols
- [x] All validators extend BaseValidator correctly
- [x] Validators return ValidationFinding[] with proper metadata
- [x] Validators are registered with ValidatorRegistry
- [x] Each validator is testable in isolation

## Implementation Tasks
1. Create `PresenceValidator` in `app/Domain/StrategyCompiler/Validator/PresenceValidator.php`
2. Create `TypeValidator` in `app/Domain/StrategyCompiler/Validator/TypeValidator.php`
3. Create `ReferenceValidator` in `app/Domain/StrategyCompiler/Validator/ReferenceValidator.php`
4. Register all three validators in ServiceProvider
5. Register with ValidatorRegistry during boot
6. Add validation finder methods to StrategyNode (allNodes, allExpressions, allSymbolReferences)

## Test Plan

### Unit Tests: `PresenceValidatorTest`
1. **Missing Required Fields**
   - Rule without condition detected
   - Signal without expression detected
2. **Valid Structures**
   - Rules with conditions pass
   - Signals with expressions pass
3. **Batch Validation**
   - Multiple missing fields detected in single AST

### Unit Tests: `TypeValidatorTest`
1. **Type Mismatches**
   - Number vs string detected
   - Number vs boolean detected
2. **Type Consistency**
   - Matching types pass
3. **Stub Type Inference**
   - Stub correctly infers basic types

### Unit Tests: `ReferenceValidatorTest`
1. **Unresolved Symbols**
   - Missing symbol references detected
   - Unknown indicators detected
2. **Valid References**
   - Known symbols pass
   - Resolved references pass
3. **Symbol Table Integration**
   - Works with symbol table lookups

### Integration Tests (SC-ENG-020)
- All three validators work together
- Validator composition aggregates findings correctly

## Dependencies
- SC-ENG-017 (ValidationReport)
- SC-ENG-018 (Validator Framework)
- SC-ENG-009 (Symbol Table)

## Definition of Done
- [x] All three validators implemented
- [x] Validators properly extend BaseValidator
- [x] All validators registered and functional
- [x] Unit tests pass (100% coverage per validator)
- [x] Validators produce correct findings
- [x] No external dependencies
