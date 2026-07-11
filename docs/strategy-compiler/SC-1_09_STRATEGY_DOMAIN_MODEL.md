SC-1_09_STRATEGY_DOMAIN_MODEL — Conceptual Strategy Domain Model

Purpose

Provide a concise, implementation-agnostic domain model that maps compiler artifacts (Draft, Version, Canonical payload) to higher-level domain entities used by product, UX, validation, and runtime teams. This is a conceptual contract: no code, no DTOs, no database schemas. It clarifies ownership, relationships, lifecycle transitions, and invariants.

Core domain entities

1. Strategy (authoring unit)
- Definition: the trader-authored idea expressed as a Draft or Version. Conceptually contains structural sections (Entry, Exit, Risk, Position, Filter, Session) and Metadata.
- Variants: Draft (editable), Version (immutable approved snapshot), CanonicalRepresentation (lowered execution payload produced from a Version).
- Ownership: owned by a User; single-tenant scoping applies (all queries scoped by user_id).
- Invariants: a Version references immutable node identifiers and provenance. Drafts may evolve; Versions are append-only.

2. StrategyDraft
- Definition: editable AST + annotations + validation findings; persisted as the working artifact for authoring and review.
- Purpose: serve UX, incremental validation, explainTrace exploration, and iterative authoring.
- Mutability: fully editable by owner and authorized collaborators until promoted.
- Persistence: contains sourceRefs, compiler_version marker, and transient annotations; not authoritative for execution.

3. StrategyVersion
- Definition: approved, immutable snapshot derived from a Draft after review and acceptance.
- Purpose: audit-grade representation; used to create Canonical payloads and for historical trace.
- Invariants: provenance immutable; validation errors must be absent (warnings allowed); compiler_version is fixed.
- Visibility: read-only for downstream consumers.

4. CanonicalStrategy (Lowered Payload)
- Definition: minimal, deterministic execution payload derived from a StrategyVersion by the Lowering pass. Contains only runtime-relevant primitives and explicit provenance references.
- Purpose: consumed by execution engines or order planners; must be deterministic and self-contained for replay and audit.
- Constraints: contains no presentational Annotations; all ambiguous constructs must be resolved at lowering time or block lowering.

5. AST Node (abstract)
- Definition: conceptual node representing language primitives (see SC-1_07 taxonomy).
- Role: authoritative structural representation inside Drafts and Versions; AST is the source of truth for lowering.
- Mutability: editable in Drafts; immutable when snapshot into Version.

6. Dependency DAG (derived artifact)
- Definition: computation graph derived deterministically from AST nodes; represents producer→consumer relations and shared computations.
- Role: used by optimisers and runtime planners; not user-editable and always re-derived from AST.

7. Symbol Table
- Definition: registry of named computations, indicators, market resolvers, and variables used during Symbol Resolution.
- Role: canonicalises indicator names, parameter permutations, and provides resolver adapters for external definitions.
- Governance: versioned resolvers; resolver updates require migration guidance for historical Versions.

8. ExplainTrace
- Definition: provenance-rich, per-node example evaluation showing inputs, outputs, and human-friendly explanation.
- Role: used by validators, explainability UI, and audit trails. ExplainTraces are persisted with Versions and referenced by Canonical payloads.

9. ValidationReport
- Definition: structured collection of Validation nodes (errors/warnings/info) produced by Semantic Analysis and Validation passes.
- Role: blocks Version creation on error-level findings; warnings recorded and surfaced in Draft and Version metadata.

10. Annotation & Provenance
- Annotation: presentational notes attached to nodes; persist in Draft only unless promoted to Metadata.
- Provenance: mandatory trace fields attached to every node (sourceRefs, pass history, compiler_version, author, timestamps). Immutable in Versions.

11. User / Account Context
- User: owner of Strategies and Drafts; single-tenant scoping applies.
- Account Context: runtime parameters (capital, lot-sizes) used by Lowering to convert Position rules into concrete quantities. Account context is provided at lowering or execution time and is not stored in Version unless explicitly captured as an audit snapshot.

Relationships and cardinality (conceptual)
- Strategy has many Entry, Exit, Position, Risk, Filter, Session nodes.
- Entry may reference Position and Risk nodes; Exit may reference Entry nodes.
- StrategyDraft → (promote) → StrategyVersion; Version → (lower) → CanonicalStrategy.
- AST nodes → DAG derivation produces many-to-many mapping between AST nodes and DAG nodes (shared computations).
- ExplainTraces and ValidationReports link to nodes by id and are retained with Versions for audit.

Lifecycle and transitions
1. Authoring: create/update Draft (mutable) — sourceRefs recorded.
2. Validation: run Semantic Analysis and Validation; attach ValidationReport.
3. Review: human review, explainTrace inspection, annotations and edits.
4. Approval: promote Draft to Version — Version snapshot created with immutable provenance.
5. Lowering: Lowering pass converts Version → CanonicalStrategy; any unresolved ambiguities block lowering.
6. Execution: runtime consumes CanonicalStrategy; explainTrace & provenance support replay and audit.

Repository boundaries & APIs (conceptual)
- Authoring API: CRUD for Drafts, incremental validation endpoints, explainTrace viewer, suggestion diffs.
- Versioning API: snapshot/publish endpoints, read-only retrieval for Versions and Canonical payloads.
- Lowering API: deterministic conversion endpoint that produces CanonicalStrategy and lowering trace.
- Runtime API: accepts CanonicalStrategy and account-context parameters, returns execution plan or rejects if constraints violated.

Invariants and governance
- Determinism: given same Version and same account-context, Lowering must yield identical Canonical payload.
- Traceability: every node in a Version must be traceable to sourceRefs and pass sequence.
- No hidden AI: AI may propose suggestions in Drafts but may not modify Versions or Canonical payloads without explicit human approval.
- Separation of concerns: AST authoritative; DAG derived; annotations presentational only.

Final note

SC-1_09 defines the canonical domain model vocabulary and lifecycle rules that bind product, compiler, and runtime teams. It is intentionally abstract — concrete API shapes, DB models, and DTOs are a separate engineering exercise and must implement these semantics and invariants exactly.