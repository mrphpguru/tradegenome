SC-1_05_COMPILER_PASSES — Deterministic Compiler Passes

Purpose

Define the deterministic compiler passes that transform trader intent into an immutable Strategy Version and canonical payload. Each pass is described conceptually: purpose, inputs, outputs, responsibilities, non-responsibilities, failure conditions, and extension points. Implementation details, DTOs, node fields, JSON schemas, and code are intentionally excluded.

Pipeline overview (high level)

Trader Intent
↓
Input Normalization
↓
Intent Extraction
↓
Ambiguity Detection
↓
Intent Resolution
↓
Strategy AST Construction
↓
Symbol Resolution
↓
Dependency DAG Derivation
↓
Semantic Analysis
↓
Validation
↓
Explainability Generation
↓
Strategy Draft Generation
↓
Trader Review
↓
Strategy Version Creation
↓
Canonical Strategy Lowering

1. Input Normalization

Purpose
- Normalize and canonicalize raw user input to a well-formed intermediate representation suitable for extraction.

Inputs
- Raw user payloads (text, form fields, templates), user locale/timezone.

Outputs
- Normalized input tokens, preserved original text references, pre-tokenised payload for extraction.

Responsibilities
- Normalize units, timezones, and common synonyms.
- Preserve exact original wording as sourceRefs.
- Flag obvious syntactic errors for the user (e.g., unclosed parentheses).

Non-responsibilities
- Do not attempt semantic interpretation or generate rules.

Failure conditions
- Malformed payloads that cannot be tokenised.
- Unsupported input type (binary attachments without OCR adapters).

Extension points
- Input adapters for new sources (voice→text, OCR→text, PineScript parsers).

2. Intent Extraction

Purpose
- Identify candidate trading concepts and produce initial AST fragments or intent tokens with sourceRefs.

Inputs
- Normalized tokens from Input Normalization.

Outputs
- Candidate AST fragments, intent tokens, confidence scores.

Responsibilities
- Map natural language and structured input to domain concepts (Entry, Exit, Indicator, Window, Position).
- Attach sourceRefs to created nodes for provenance.

Non-responsibilities
- Do not finalize canonical AST; do not persist the Draft as authoritative.

Failure conditions
- Low-confidence extraction (intent ambiguous beyond threshold) → escalate to Ambiguity Detection.

Extension points
- Integrate new NL parsers or domain-specific extraction heuristics.

3. Ambiguity Detection

Purpose
- Detect missing parameters, under-specified rules, and conflicting intents early and deterministically.

Inputs
- Candidate AST fragments and intent tokens with confidences.

Outputs
- Ambiguity reports (missing parameter, multi-interpretation, low-confidence tokens).

Responsibilities
- Classify ambiguities by category and severity.
- Never invent missing parameters.
- Produce human-actionable questions or hint suggestions.

Non-responsibilities
- Do not resolve ambiguities automatically.

Failure conditions
- Ambiguity classification cannot be produced (rare) — surface as internal error.

Extension points
- Domain-specific ambiguity detectors (options, complex order types).

4. Intent Resolution

Purpose
- Drive a human-in-the-loop resolution cycle: present questions, ingest explicit trader clarifications, update candidate AST fragments.

Inputs
- Ambiguity reports, candidate fragments.

Outputs
- Updated candidate fragments or resolved fragments.

Responsibilities
- Generate explicit, deterministic resolution prompts.
- Update AST fragments only in response to trader-provided clarifications.

Non-responsibilities
- Avoid implicit assumptions or silent fixes.

Failure conditions
- User does not resolve ambiguities — stop and present a clear failure state.

Extension points
- Optional guided wizard flows for common ambiguity classes.

5. Strategy AST Construction

Purpose
- Compose resolved fragments into an authoritative AST representing the full strategy structure.

Inputs
- Resolved AST fragments, sourceRefs, user metadata.

Outputs
- StrategyAST (deterministic, canonical node ordering, stable nodeIds) ready for symbol resolution.

Responsibilities
- Assemble hierarchical node structure; ensure syntactic well-formedness.
- Attach provenance metadata (compiler_version placeholder, input_ids).

Non-responsibilities
- Do not perform heavy semantic analysis (defer to Semantic Analysis pass).

Failure conditions
- Structural inconsistencies (e.g., exit referencing non-existent named entry) — surface as errors for resolution.

Extension points
- AST transforms for shorthand expansion or macro-like constructs.

6. Symbol Resolution

Purpose
- Build and populate the Symbol Table: canonicalise indicator references, sessions, named expressions, and reusable items.

Inputs
- StrategyAST.

Outputs
- Symbol Table (symbolIds mapped to canonical definitions), AST nodes annotated with symbol references.

Responsibilities
- Deduplicate identical expressions into symbols.
- Resolve symbol references deterministically.

Non-responsibilities
- Do not persist symbols as global mutable state; symbols are per-draft (unless promoted by domain rules).

Failure conditions
- Unresolvable references (unknown instrument, unavailable indicator) — error and surface guidance.

Extension points
- External symbol registries, user-defined symbol libraries.

7. Dependency DAG Derivation

Purpose
- Derive a DAG from the AST and Symbol Table that expresses dataflow, shared subexpressions, and evaluation order.

Inputs
- Annotated StrategyAST, Symbol Table.

Outputs
- Dependency DAG (nodes as computation units, edges as producer→consumer relations).

Responsibilities
- Identify shared computations, order dependencies, and temporal anchors.
- Ensure DAG is acyclic; detect cycles as semantic errors needing user resolution.

Non-responsibilities
- DAG is a derived artifact — do not treat it as writable source-of-truth.

Failure conditions
- Cycles detected in DAG (e.g., circular references) — surface as validation errors.

Extension points
- DAG optimisers or partitioners for runtime planning.

8. Semantic Analysis

Purpose
- Perform cross-node reasoning to detect impossible logic, inconsistent units, or semantic conflicts.

Inputs
- StrategyAST, Dependency DAG, Symbol Table.

Outputs
- Semantic findings: conflicts, unit mismatches, logical impossibilities.

Responsibilities
- Cross-check references, ensure referenced symbols produce compatible types and units.
- Use DAG to reason about dataflow and temporal alignment.

Non-responsibilities
- Do not attempt runtime simulation; that's the job of backtest/forward-test.

Failure conditions
- Detected semantic conflicts that cannot be auto-resolved.

Extension points
- Domain-specific semantic analyzers (options chain validity, multi-leg structures).

9. Validation

Purpose
- Produce deterministic diagnostics (errors/warnings) that the UI surfaces and that gate Strategy Version creation.

Inputs
- AST, DAG, semantic findings, symbol definitions.

Outputs
- Validation report: ordered diagnostics with severity, sourceRefs, and recommended fixes.

Responsibilities
- Enforce compiler invariants (no mutation of approved versions, preserve provenance, never execute natural language).
- Define pass/fail criteria for strategy approval.

Non-responsibilities
- Avoid heuristic-only rules that are silence-failing — diagnostics must be explicit.

Failure conditions
- Critical validation failures: the strategy must not proceed to versioning.

Extension points
- Pluggable validators (regulatory checks, broker capability checks).

10. Explainability Generation

Purpose
- Generate traceable, human-readable explanations linking strategy decisions back to sourceRefs and AST nodes.

Inputs
- AST, DAG, Symbol Table, extraction logs.

Outputs
- ExplainTrace artifacts: per-node narratives, provenance chains, confidence annotations.

Responsibilities
- Provide tileable explanation fragments that the UI can compose into reviewer-friendly text.

Non-responsibilities
- Do not alter AST; explanations are derivations only.

Failure conditions
- Missing provenance for a node — surface as degraded explanation.

Extension points
- Multi-lingual explanation generators, richer natural language templates.

11. Strategy Draft Generation

Purpose
- Produce a user-editable, persistable Draft representing the AST plus UI annotations and validation findings.

Inputs
- AST, ExplainTrace, Validation report.

Outputs
- Strategy Draft (persisted, user-scoped) with change history and metadata.

Responsibilities
- Capture editable annotations, track differences vs. previous Drafts, provide payload for Visual Builder.

Non-responsibilities
- Draft is not authoritative for execution until authorized.

Failure conditions
- Persistence failures or concurrent-edit conflicts (resolve via optimistic locking strategies at domain level).

Extension points
- Collaboration features (comments, review workflows).

12. Trader Review

Purpose
- Human step: trader reviews validation findings, explanations, and edits; optionally iterates.

Inputs
- Strategy Draft, Validation report, ExplainTrace.

Outputs
- Approved Draft payload or updated Draft after edits.

Responsibilities
- Ensure explicit authorization before Strategy Version creation; record approval provenance.

Non-responsibilities
- System must not auto-approve or auto-resolve.

Failure conditions
- Trader declines to approve — stop.

Extension points
- Guided approval checklists, peer review flows.

13. Strategy Version Creation

Purpose
- Convert an Approved Draft into an immutable Strategy Version persisted in the Strategy Domain.

Inputs
- Approved Draft, compiler_version metadata.

Outputs
- Strategy Version (immutable snapshot of AST with provenance) and version_id.

Responsibilities
- Persist immutable artifact; ensure downstream consumers can be deterministic referencing the version_id.

Non-responsibilities
- Do not perform deployment or backtest here — consumers handle those actions.

Failure conditions
- Persistence failure, version_id collision (avoid via durable IDs).

Extension points
- Audit hooks, event emission for downstream pipelines.

14. Canonical Strategy Lowering

Purpose
- Produce execution-only canonical payload derived deterministically from the approved AST/Version. This is the artifact downstream systems (backtest, engine) consume.

Inputs
- Strategy Version snapshot (AST + Symbol Table + DAG metadata).

Outputs
- Canonical Strategy payload (immutable, execution-focused, stable determinism guaranteed).

Responsibilities
- Lower high-level constructs into execution primitives; guarantee no AI-involvement; include compiler_version and provenance.

Non-responsibilities
- Do not include UI annotations or collaborative metadata.

Failure conditions
- Non-lowerable constructs present (e.g., unsupported broker-specific orders) — surface as blocking diagnostics.

Extension points
- Lowering adapters for broker-specific compatibility layers.

15. Compiler Invariants (rules every pass must obey)

- Never mutate original trader intent: preserve sourceRefs and original text.
- Never bypass ambiguity resolution: unresolved ambiguities block progression.
- Never modify approved Strategy Versions: only new versions may be created.
- Never execute natural language: runtime decision-making must rely on the canonical payload.
- Every pass must preserve provenance and attach compiler_version where relevant.

16. Error Handling Philosophy

Classification of errors
- Syntax ambiguity: user needs to correct input.
- Missing information: prompt trader to supply parameters.
- Semantic conflicts: compiler rejects with clear explanation.
- Validation failures: block approval until fixed.
- Unsupported concepts: explicit errors with guidance.

Handling
- Errors are deterministic and actionable; present with sourceRefs and suggested next actions.
- Non-blocking warnings still allow iteration but must be visible.

17. Pass Independence

- Each pass is deterministic, composable, and independently testable.
- Passes accept pure inputs and produce pure outputs (functional approach at architecture level), enabling easier reasoning and replacement.

18. Extension Points

- Insert new passes (AI suggestion, portfolio checks) between existing passes without changing established pass contracts.
- Validators and analyzers are pluggable modules operating on AST/DAG.

19. Final Compiler Lifecycle (summary)

Trader intent is normalised, extracted into an AST, enriched and validated via the DAG and symbol table, presented as a Draft for trader review, approved into an immutable Version, and lowered into a canonical execution artifact. Every step preserves provenance, determinism, and trader ownership.

Appendix: glossary (short)
- AST, DAG, Symbol Table, Draft, Version, Lowering, ExplainTrace, sourceRef, compiler_version


—

SC-1_05_COMPILER_PASSES.md created per SC-1 constraints (no implementation details).