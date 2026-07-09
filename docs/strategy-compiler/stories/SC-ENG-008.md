# SC-ENG-008: Version Envelope & Immutability Guarantee

## Objective
Implement the Version envelope, representing an approved, immutable strategy snapshot.

## Background
- A Version is created when a Draft is approved
- Versions are immutable and cannot be modified
- Versions include the canonical payload (execution schema)
- Versions are the basis for execution and backtesting
- Multiple versions of the same strategy can coexist

## Scope
- Version class (immutable envelope)
- Version metadata (approval_timestamp, approver, version_number)
- Canonical payload (execution schema representation)
- Version state guarantees
- Version immutability enforcement

## Out of Scope
- Persistence of versions
- Execution of versions (that's later)
- Backtesting of versions
- Version comparison or diffing

## Technical Design

### Version Envelope
```
class Version {
  private versionId: string
  private versionNumber: int
  private root: StrategyRoot  // Approved AST
  private canonicalPayload: CanonicalStrategy  // Execution schema
  private approver: UserId
  private approvalTimestamp: DateTime
  private compilerVersion: string
  private createdDrafts: string[]  // Draft IDs that led to this version
  
  getId(): string
  getVersionNumber(): int
  getRoot(): StrategyRoot
  getCanonicalPayload(): CanonicalStrategy
  getApprover(): UserId
  getApprovalTimestamp(): DateTime
  isImmutable(): bool  // Always true
}
```

### CanonicalPayload
```
class CanonicalStrategy {
  id: string
  version: int
  indicators: CanonicalIndicator[]
  rules: CanonicalRule[]
  signals: CanonicalSignal[]
  actions: CanonicalAction[]
  metadata: VersionMetadata
}

class CanonicalIndicator {
  id: string
  name: string
  formula: string  // Serialized expression
  inputs: InputParam[]
}

class CanonicalRule {
  id: string
  name: string
  condition: string  // Serialized boolean expression
  actions: string[]  // Action IDs
}

// ... Similar for Signal, Action
```

### Immutability Guarantee
- Version is marked as final (cannot be subclassed)
- All properties are private and final
- No setter methods
- Any attempt to access as Draft throws exception
- Version is its own proof of immutability

## Acceptance Criteria
- [x] Version is immutable (no mutations allowed)
- [x] Version includes canonical payload (stubbed for Sprint 1)
- [x] Version metadata is complete (approval info, compiler version)
- [x] Version cannot be converted back to Draft
- [x] Version immutability is enforced in code
- [x] Multiple versions of same strategy can coexist

## Implementation Tasks
1. Create `Version` class in `app/Domain/StrategyCompiler/Model/Version.php`
2. Create `CanonicalStrategy` DTO in `app/Domain/StrategyCompiler/Model/CanonicalStrategy.php`
3. Create canonical node DTOs (CanonicalIndicator, CanonicalRule, etc.)
4. Implement immutability enforcement (no setters, final class)
5. Create `VersionFactory` for creating versions from drafts
6. Add immutability tests

## Test Plan

### Unit Tests: `VersionTest`
1. **Immutability**
   - Version has no public setters
   - Attempting to modify throws exception
   - Properties are read-only
2. **Metadata Preservation**
   - Approval info is preserved
   - Compiler version is captured
   - Version number is unique
3. **Canonical Payload**
   - Canonical payload is accessible
   - Canonical payload structure is correct (stub level)
4. **No Downgrade to Draft**
   - Version cannot be converted back to Draft
   - Casting fails or returns null

### Integration Tests (in SC-ENG-032)
- Version is created when Draft is approved
- Version persists immutably

## Dependencies
- SC-ENG-007 (Draft envelope, StrategyRoot)

## Definition of Done
- [x] Version implemented as immutable envelope
- [x] CanonicalStrategy payload structure defined (stub level)
- [x] Immutability enforced in code (no setters, final class)
- [x] Unit tests pass (immutability verified)
- [x] No external dependencies
