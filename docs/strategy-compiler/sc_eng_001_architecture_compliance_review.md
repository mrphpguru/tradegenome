# Architecture Compliance Review — SC-ENG-001

This document provides a comprehensive review of the completed **SC-ENG-001: CompilerHost Interface & Lifecycle** implementation against the TradeGenome Strategy Compiler specifications (SC-1 documents).

---

## 1. Architecture Compliance Matrix

| Document Reference | Architecture Specification | Implementation Alignment | File/Line Reference |
| :--- | :--- | :--- | :--- |
| **SC-1_00: Doctrine** | **Doctrine 4**: Only the trader can authorize a Strategy Version. | `authorizeDraft` accepts `userId`, transitions the Draft through review/approved, and logs the user as `approverId` on the Version DTO. | [CompilerHostImpl.php:87-115](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Compiler/CompilerHostImpl.php#L87-L115) |
| **SC-1_00: Doctrine** | **Doctrine 6**: Execution is deterministic after compilation. | Implemented a 100-iteration test loop checking that same inputs generate exact matching outputs with clean state tracking. | [CompilerHostImplTest.php:143-172](file:///E:/laragon/www/tradegenome/tests/Unit/Domain/StrategyCompiler/CompilerHostImplTest.php#L143-L172) |
| **SC-1_02: System Architecture** | **User Isolation**: Drafts must be user-scoped; no cross-user visibility. | `InMemoryDraftStore` segregates draft storage by `userId` and enforces checks on all lookups and modifications. | [InMemoryDraftStore.php:15-59](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Infra/InMemoryDraftStore.php#L15-L59) |
| **SC-1_02: System Architecture** | **Immutability Rules**: Draft is mutable until approval; Version is immutable. | `Draft` properties are updated using copy-on-write `clone` methods. `Version` has only `readonly` fields and offers no state changes. | [Draft.php:107-157](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Model/Draft.php#L107-L157) / [Version.php:17-38](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Model/Version.php#L17-L38) |
| **SC-1_02: System Architecture** | **Compiler Version**: Every draft and version must specify `compiler_version`. | Both the draft proposal and the final authorized version enforce attaching `StrategyCompilerConsts::COMPILER_VERSION` ("sc-1.0.0"). | [CompilerHostImpl.php:40, 107](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Compiler/CompilerHostImpl.php#L40) |
| **SC-1_05: Compiler Passes** | **Pass 12 & 13**: Draft review transition and Version promotion. | Enforces strict state transitions (`editing` -> `pending_review` -> `approved`) and purges the draft from active store on Version creation. | [CompilerHostImpl.php:95-110](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Compiler/CompilerHostImpl.php#L95-L110) |
| **SC-1_09: Domain Model** | **Core Domain Entities**: Draft, Version, ExplainTrace, SourceRef, AstPatch. | Implemented as typed, immutable-update PHP DTOs and entities aligning with the domain specification. | [Model Directory](file:///E:/laragon/www/tradegenome/app/Domain/StrategyCompiler/Model/) |

---

## 2. Public API Inventory

### Interface: `App\Domain\StrategyCompiler\Contracts\CompilerHost`
The core facade/entry-point for all strategy compiler operations.

* **`proposeDraft(string $userId, array $sourceRefs): Draft`**
  * *Responsibility*: Initializes a new Strategy Draft for a user in the `editing` state.
  * *Parameters*: `userId` (owner), `sourceRefs` (array of `SourceRef` objects marking source file origins).
  * *Returns*: The newly created `Draft` entity.

* **`getDraft(string $userId, string $draftId): ?Draft`**
  * *Responsibility*: Securely retrieves a draft by ID. Enforces user isolation.
  * *Parameters*: `userId` (requesting context), `draftId` (target draft).
  * *Returns*: The `Draft` if it exists and belongs to the user; otherwise `null`.

* **`updateDraft(string $userId, string $draftId, array $patches): Draft`**
  * *Responsibility*: Applies AST modifications to an editable draft.
  * *Parameters*: `userId` (requesting context), `draftId` (target draft), `patches` (array of `AstPatch`).
  * *Returns*: A new `Draft` instance with incremented patches and updated timestamp.
  * *Throws*: `RuntimeException` if draft is not in `editing` state; `InvalidArgumentException` on invalid patch parameters.

* **`authorizeDraft(string $userId, string $draftId): Version`**
  * *Responsibility*: Promotes a draft to an approved, immutable Version. Cleans up the working draft from active storage.
  * *Parameters*: `userId` (requesting context), `draftId` (target draft).
  * *Returns*: The newly generated `Version` metadata.
  * *Throws*: `RuntimeException` if the draft does not exist or fails state transition checks.

* **`explainDraft(string $userId, string $draftId): ExplainTrace`**
  * *Responsibility*: Returns auditability and provenance metadata for a draft.
  * *Parameters*: `userId` (requesting context), `draftId` (target draft).
  * *Returns*: An `ExplainTrace` object containing serializable trace metadata.

---

## 3. Module Dependency Graph

The compiler module structure is organized under a clean architectural layers pattern:

```mermaid
graph TD
    subgraph Client Layer
        DomainServiceProvider[DomainServiceProvider]
    end

    subgraph Facade Layer
        CompilerHost[CompilerHost Interface]
        CompilerHostImpl[CompilerHostImpl]
    end

    subgraph Storage Layer
        InMemoryDraftStore[InMemoryDraftStore]
    end

    subgraph Domain Model Layer
        Draft[Draft Entity]
        Version[Version Entity]
        CompilerContext[CompilerContext DTO]
        ExplainTrace[ExplainTrace DTO]
        AstPatch[AstPatch Value Object]
        SourceRef[SourceRef Value Object]
    end

    subgraph Constants & Utils
        StrategyCompilerConsts[StrategyCompilerConsts]
        IdGenerator[IdGenerator]
    end

    %% Bindings
    DomainServiceProvider -->|registers| CompilerHost
    DomainServiceProvider -->|registers singleton| InMemoryDraftStore
    CompilerHostImpl -.->|implements| CompilerHost

    %% Inject Dependency
    CompilerHostImpl -->|uses| InMemoryDraftStore

    %% Facade Actions
    CompilerHostImpl -->|creates & updates| Draft
    CompilerHostImpl -->|creates| Version
    CompilerHostImpl -->|creates| ExplainTrace
    CompilerHostImpl -->|uses| IdGenerator
    CompilerHostImpl -->|uses| StrategyCompilerConsts

    %% DTO Dependencies
    Draft -->|contains| SourceRef
    Draft -->|contains| AstPatch
    Version -->|contains| SourceRef
    CompilerContext -->|references| StrategyCompilerConsts
```

---

## 4. Repository Tree

Below is the directory layout of `app/Domain/StrategyCompiler/`:

```
app/Domain/StrategyCompiler/
├── Compiler/
│   └── CompilerHostImpl.php                 # Facade implementation
├── Contracts/
│   └── CompilerHost.php                     # Public facade contract
├── Infra/
│   └── InMemoryDraftStore.php               # User-isolated store (in-memory)
├── Model/
│   ├── AstPatch.php                         # AST patch DTO
│   ├── CompilerContext.php                  # Compiler context DTO
│   ├── Draft.php                            # Mutable draft lifecycle model
│   ├── ExplainTrace.php                     # Execution trace DTO
│   ├── SourceRef.php                        # Source-code location reference
│   └── Version.php                          # Immutable authorized strategy
├── Util/
│   └── IdGenerator.php                      # UUID v4 generator
└── StrategyCompilerConsts.php               # Versioning constants
```

---

## 5. Architectural Decisions, Trade-offs & Technical Debt

### Architectural Decisions
1. **DateTimeImmutable vs DateTime**: Swapped native `DateTime` references to `DateTimeImmutable` for all compiler context and DTO objects. This ensures that timestamps cannot be retroactively modified after construction, maintaining strict auditability.
2. **Deletion on Authorization**: In `authorizeDraft`, the draft is purged from the `InMemoryDraftStore` as soon as it transitions to a `Version`. This satisfies the "cleaned up on transition" specification, ensuring that finalized strategies cannot be modified or re-authorized.
3. **ATOM ISO-8601 Serialization**: Switched date formatting to `DateTimeInterface::ATOM` inside `toArray()` methods to replace the missing Carbon-specific `toIso8601String()` method.

### Trade-offs
1. **In-Memory Volatility**: The draft store (`InMemoryDraftStore`) is purely map-based in memory. Drafts do not persist across HTTP requests or process restarts. While this is perfect for Sprint 1 verification and rapid testing cycles, it will require database persistence adapter injection in Sprint 2.
2. **State Machine Transitions inside Draft**: The state machine is implemented on the `Draft` entity itself. It uses a `clone` and copy-on-write model. This keeps the class semi-immutable and testable but exposes internal state transitions (e.g. `transitionToPendingReview()`) to any service that has a handle to a `Draft`.

### Technical Debt / Deferred Scopes
1. **Unused `CompilerContext`**: The `CompilerContext` DTO is implemented but not yet used by `CompilerHostImpl` since pass execution (PassRunner) is out of scope for SC-ENG-001. It will be wired up in **SC-ENG-002**.
2. **Draft Deletion preventing post-authorization `explainDraft`**: Because authorized drafts are deleted, calling `explainDraft` on a draft after it is converted to a version will throw a `Draft not found` exception. A permanent solution in Phase 2 will link traces directly to the persisted `Version` record.
3. **Stub Tracing and Basic Patch Validation**: `explainDraft` returns a stub trace, and `updateDraft` only validates the shape/existence of JSON patches without verifying their syntax against an actual AST parser (deferred to validation/parsing passes).
