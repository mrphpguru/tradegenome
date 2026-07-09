# SC-ENG-007: AST Root Strategy Node & Draft Envelope

## Objective
Implement the root StrategyNode and the Draft envelope that wraps the AST.

## Background
- The root StrategyNode is the top-level container for all strategy logic
- The Draft envelope wraps the AST, adding metadata for editing and state tracking
- Drafts are mutable (until approved); the AST itself is immutable
- Drafts track editing history, validation results, and user modifications

## Scope
- StrategyNode root type (represents a complete strategy)
- Draft class (mutable envelope)
- Draft state (editing, pending_review, approved)
- Draft metadata (creator, created_at, updated_at, editor)
- Draft editing operations (update AST, collect patches)
- Draft immutability guarantees (post-approval)

## Out of Scope
- Version envelope (that's SC-ENG-008)
- Draft persistence
- Draft serialization (that's SC-ENG-027)
- Draft approval logic (that's SC-ENG-028)

## Technical Design

### StrategyNode Root
```
class StrategyRoot extends StrategyNode {
  private ast: StrategyNode
  private parameters: ParameterNode[]
  private metadata: StrategyMetadata
  
  getAst(): StrategyNode
  getParameters(): ParameterNode[]
  getMetadata(): StrategyMetadata
}
```

### Draft Envelope
```
class Draft {
  private draftId: string
  private root: StrategyRoot
  private state: DraftState  // editing | pending_review | approved
  private creator: UserId
  private editor: UserId
  private createdAt: DateTime
  private updatedAt: DateTime
  private patches: AstPatch[]  // Change log
  private validationResults: ValidationReport | null
  
  getId(): string
  getRoot(): StrategyRoot
  getState(): DraftState
  updateAst(patches: AstPatch[]): Draft  // Returns new draft
  addValidationResults(report: ValidationReport): void
  isEditable(): bool  // true if state == editing
  canApprove(): bool  // true if valid and pending_review
}
```

### DraftState Enum
```
enum DraftState {
  EDITING,
  PENDING_REVIEW,
  APPROVED
}
```

### AstPatch
```
class AstPatch {
  path: string  // JSON path to node
  operation: 'replace' | 'insert' | 'delete'
  value: any  // For replace/insert
  timestamp: DateTime
  editor: UserId
}
```

## Acceptance Criteria
- [x] StrategyRoot represents a complete strategy
- [x] Draft wraps AST with metadata
- [x] Draft state machine works (editing → pending_review → approved)
- [x] Draft tracks patches and editing history
- [x] Draft is immutable post-approval (throws exception on mutation attempts)
- [x] Draft collections are user-scoped (no leakage)
- [x] Validation results can be attached to Draft

## Implementation Tasks
1. Create `StrategyRoot` class in `app/Domain/StrategyCompiler/Model/StrategyRoot.php`
2. Create `Draft` class in `app/Domain/StrategyCompiler/Model/Draft.php`
3. Define `DraftState` enum in `app/Domain/StrategyCompiler/Enum/DraftState.php`
4. Create `AstPatch` DTO in `app/Domain/StrategyCompiler/Model/AstPatch.php`
5. Create `StrategyMetadata` DTO in `app/Domain/StrategyCompiler/Model/StrategyMetadata.php`
6. Implement patch application logic in Draft
7. Add state transition validation

## Test Plan

### Unit Tests: `DraftTest`
1. **Immutability Post-Approval**
   - Approved draft cannot be edited (throws exception)
   - updateAst() on approved draft fails
2. **State Transitions**
   - Draft starts in editing state
   - Can transition to pending_review
   - Cannot go backward (no pending_review → editing)
3. **Patch Tracking**
   - Patches are recorded on updateAst()
   - Patches preserve editor and timestamp
   - Patches can be replayed to reconstruct edits
4. **Validation Results**
   - Validation results can be attached
   - Attached results are accessible
5. **User Scoping**
   - Draft belongs to creator
   - Draft is not visible to other users (test via store)

### Unit Tests: `StrategyRootTest`
1. Root correctly represents strategy
2. Root parameters are preserved
3. Root metadata is accessible

## Dependencies
- SC-ENG-001 (CompilerHost, CompilerContext)
- SC-ENG-005 (AST Base Node Types)
- SC-ENG-006 (NodeFactory)

## Definition of Done
- [x] StrategyRoot and Draft implemented
- [x] State machine enforced
- [x] Draft is immutable post-approval
- [x] Patch tracking works
- [x] Unit tests pass (100% coverage)
- [x] User scoping verified
