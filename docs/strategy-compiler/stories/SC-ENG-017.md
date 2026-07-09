# SC-ENG-017: ValidationReport Structure & Error/Warning Severity

## Objective
Implement the ValidationReport structure and finding severity framework.

## Background
The ValidationReport aggregates all validation findings from the ValidationPass. It provides:
- Structured finding collection
- Severity levels (Error, Warning, Info)
- Finding categories (Type, Reference, Presence, Structure)
- Human-readable formatting
- JSON serialization for storage and transport

## Scope
- ValidationFinding DTO (immutable)
- ValidationReport class (collection)
- Finding severity enumeration (Error, Warning, Info)
- Finding category enumeration
- Report formatting and JSON serialization
- Filtering helpers (by severity, category)

## Out of Scope
- Validator implementation (SC-ENG-019)
- Real validation logic
- Database persistence
- UI rendering

## Technical Design

### ValidationFinding DTO
```
class ValidationFinding {
  private id: string  // UUID
  private severity: FindingSeverity  // error | warning | info
  private category: FindingCategory  // type | reference | presence | structure
  private nodeId: string  // Which node has the issue
  private message: string  // Human-readable message
  private code: string  // Machine-readable code (e.g., "TYPE_MISMATCH")
  private suggestion: string | null  // Optional fix suggestion
  private timestamp: DateTime
  
  getId(): string
  getSeverity(): FindingSeverity
  getCategory(): FindingCategory
  getNodeId(): string
  getMessage(): string
  getCode(): string
  getSuggestion(): string | null
}

enum FindingSeverity {
  ERROR,
  WARNING,
  INFO
}

enum FindingCategory {
  TYPE_ERROR,
  REFERENCE_ERROR,
  PRESENCE_ERROR,
  STRUCTURE_ERROR,
  SEMANTIC_WARNING
}
```

### ValidationReport
```
class ValidationReport {
  private findings: ValidationFinding[] = []
  private createdAt: DateTime
  
  addFinding(finding: ValidationFinding): void
  getFindings(): ValidationFinding[]
  getErrors(): ValidationFinding[]
  getWarnings(): ValidationFinding[]
  getInfos(): ValidationFinding[]
  getFindingsByCategory(category: FindingCategory): ValidationFinding[]
  getFindingsByNodeId(nodeId: string): ValidationFinding[]
  
  hasErrors(): bool
  hasWarnings(): bool
  getErrorCount(): int
  getWarningCount(): int
  
  toJson(): string
  toHumanReadable(): string
}
```

### Finding Codes
- `TYPE_MISMATCH`: Type of expression doesn't match expected
- `MISSING_REQUIRED_FIELD`: Required field is null/missing
- `INVALID_REFERENCE`: Symbol reference cannot be resolved
- `INVALID_STRUCTURE`: Node structure is malformed
- `DUPLICATE_SYMBOL`: Symbol defined twice

## Acceptance Criteria
- [x] ValidationFinding is immutable
- [x] ValidationReport aggregates findings
- [x] Severity levels work (Error > Warning > Info)
- [x] Categories are complete
- [x] Filtering by severity and category works
- [x] JSON serialization works
- [x] Human-readable formatting works

## Implementation Tasks
1. Create `ValidationFinding` class in `app/Domain/StrategyCompiler/Model/ValidationFinding.php`
2. Create `ValidationReport` class in `app/Domain/StrategyCompiler/Model/ValidationReport.php`
3. Define `FindingSeverity` enum in `app/Domain/StrategyCompiler/Enum/FindingSeverity.php`
4. Define `FindingCategory` enum in `app/Domain/StrategyCompiler/Enum/FindingCategory.php`
5. Implement JSON serialization (toJson, fromJson)
6. Implement human-readable formatting
7. Add filtering helper methods

## Test Plan

### Unit Tests: `ValidationFindingTest`
1. **Immutability**
   - ValidationFinding properties are immutable
2. **Creation**
   - Creating findings with different severities
   - Creating findings with different categories

### Unit Tests: `ValidationReportTest`
1. **Finding Collection**
   - Findings can be added
   - Findings are retrieved correctly
2. **Filtering**
   - getErrors() returns only errors
   - getWarnings() returns only warnings
   - getFindingsByCategory() filters correctly
3. **Counters**
   - getErrorCount() is accurate
   - hasErrors() works
4. **Serialization**
   - toJson() produces valid JSON
   - toJson() includes all finding data
5. **Human-Readable Format**
   - toHumanReadable() produces readable output
   - Format is clear and organized

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)

## Definition of Done
- [x] ValidationFinding and ValidationReport implemented
- [x] Severity and category enums complete
- [x] Filtering methods working
- [x] JSON serialization tested
- [x] Human-readable formatting tested
- [x] Unit tests pass (100% coverage)
- [x] No external dependencies
