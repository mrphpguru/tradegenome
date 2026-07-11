# SC-ENG-001: CompilerHost Interface & Lifecycle

## Objective
Design and implement the CompilerHost interface — the entry point for all compiler operations.

## Background
CompilerHost is the core facade. All compiler passes, validation, and lifecycle orchestration flow through it. The interface must:
- Provide read-only deterministic operations (same input → same output)
- Maintain user-scoped isolation
- Preserve provenance metadata through the compiler lifecycle
- Support idempotent operations where applicable

## Scope
- CompilerHost interface definition with core methods:
  - `proposeDraft(user_id, sourceRefs) -> Draft`
  - `getDraft(user_id, draft_id) -> Draft`
  - `updateDraft(user_id, draft_id, patches) -> Draft`
  - `authorizeDraft(user_id, draft_id) -> Version`
  - `explainDraft(user_id, draft_id) -> ExplainTrace`
- CompilerContext class:
  - user_id, draft_id, timestamps, compiler_version
  - Pass execution state tracking
  - Provenance metadata preservation
- In-memory Draft store (user-scoped, map-based)
- Compiler version constant (e.g., "sc-1.0.0")

## Out of Scope
- Persistence to database (in-memory only for Sprint 1)
- Integration with Strategy Domain models
- Execution of compiler passes (PassRunner is separate)
- Validation logic (ValidationPass is separate)
- Draft editing mechanics (AST patching is separate)

## Technical Design

### CompilerHost Interface
```
interface CompilerHost {
  proposeDraft(user_id: string, sourceRefs: SourceRef[]): Draft
  getDraft(user_id: string, draft_id: string): Draft | null
  updateDraft(user_id: string, draft_id: string, patches: AstPatch[]): Draft
  authorizeDraft(user_id: string, draft_id: string): Version | throw
  explainDraft(user_id: string, draft_id: string): ExplainTrace
}
```

### CompilerContext
- Immutable after construction
- Carries: user_id, draft_id, timestamp, compiler_version
- Available to all passes during execution
- Enables deterministic tracing and auditability

### Draft Store
- Map<user_id, Map<draft_id, Draft>>
- User-scoped queries only
- No cross-user visibility
- Cleaned up on Draft→Version transition

### Compiler Version
- Constant string (e.g., "sc-1.0.0")
- Attached to every Draft and Version
- Used for replay/auditability

## Acceptance Criteria
- [x] Interface is read-only deterministic (same input → same output)
- [x] Draft store is user-scoped (no cross-user leakage)
- [x] CompilerContext carries provenance (user, timestamp, compiler_version)
- [x] All methods are idempotent where applicable
- [x] getDraft returns null for missing drafts (no exceptions)
- [x] updateDraft validates patches before applying (basic sanity checks)

## Implementation Tasks
1. Define `CompilerHost` interface in `app/Domain/StrategyCompiler/Contracts/CompilerHost.php`
2. Define `CompilerContext` data class in `app/Domain/StrategyCompiler/Model/CompilerContext.php`
3. Implement `InMemoryDraftStore` in `app/Domain/StrategyCompiler/Infra/InMemoryDraftStore.php`
4. Define compiler version constant in `app/Domain/StrategyCompiler/StrategyCompilerConsts.php`
5. Create `CompilerHostImpl` in `app/Domain/StrategyCompiler/Compiler/CompilerHostImpl.php`
6. Integrate CompilerHost with ServiceProvider (DomainServiceProvider)

## Test Plan

### Unit Tests: `CompilerHostImplTest`
1. **User Isolation**
   - Draft from user A is not visible to user B
   - getDraft returns null for other users' drafts
2. **Compiler Version**
   - compiler_version is consistently set on all drafts
   - Version matches constant on authorization
3. **Draft Creation**
   - proposeDraft assigns unique draft_id
   - sourceRefs are preserved in Draft
4. **Draft Immutability**
   - Draft cannot be modified after authorization
   - authorizeDraft throws exception if Draft is already authorized
5. **Idempotency**
   - getDraft called multiple times returns same object
   - updateDraft with no patches returns unchanged Draft

### Integration Points (tested in later epics)
- PassRunner integration (passing CompilerContext to passes)
- Draft envelope structure (SC-ENG-007)
- Version envelope structure (SC-ENG-008)

## Dependencies
- None (foundational story — should be first)

## Definition of Done
- [x] CompilerHost interface designed and documented inline
- [x] CompilerContext class immutable and testable
- [x] InMemoryDraftStore user-scoped and validated
- [x] Unit tests pass (100% coverage of interface)
- [x] No external dependencies or persistence calls
- [x] Code reviewed: interface contracts clear, naming consistent
- [x] Determinism verified: same input produces same output (test 100+ times)
- [x] All methods are type-safe (no nulls except documented)
