SC-1_10_COMPILER_INTEGRATION_ARCHITECTURE — System Integration Architecture (Conceptual)

Purpose

Define how the Strategy Compiler sits inside TradeGenome, the integration responsibilities between the compiler and every major subsystem, and the architectural principles that govern those interactions. This is an implementation-independent integration architecture: no code, no APIs, no database schemas, no frameworks.

Read these first (canonical dependencies)
- SC-1_00_DOCTRINE.md
- SC-1_01_PRODUCT_VISION.md
- SC-1_02_SYSTEM_ARCHITECTURE.md
- SC-1_03_INTERNAL_REPRESENTATION_ARCHITECTURE.md
- SC-1_04_COMPILER_MODEL.md
- SC-1_05_COMPILER_PASSES.md
- SC-1_06_CANONICAL_LANGUAGE.md
- SC-1_07_NODE_SCHEMA.md
- SC-1_08_NODE_FIELD_SEMANTICS.md
- SC-1_09_STRATEGY_DOMAIN_MODEL.md

1. Platform Context

Positioning
- The Strategy Compiler is the authoring and intent-normalisation bounded context: it transforms trader input (natural language, visual builder, imports) into authoritative ASTs, validated Drafts, Version snapshots, and ultimately a deterministic Canonical payload via Lowering.
- It is not an execution engine, database modeler, analytics engine, or runtime authoring tool. It provides explicit, versioned contracts consumed downstream.

Key relationships (high level)
- Strategy Compiler ↔ AI Gateway: advisory suggestions, diffs, and explainability helpers only.
- Strategy Compiler ↔ Strategy Domain: Drafts and Versions storage; domain owns lifecycle rules and access control.
- Strategy Compiler → Strategy Engine / Backtest / Forward Test / Deployment Engine: consumers of Canonical payloads.
- Strategy Compiler → Visual Builder: produces and validates artifacts the builder renders; Builder is a consumer and authoring UX.
- Strategy Compiler → Analytics / Journal / Opportunity / Market Structure Coach: consumers of execution results; can provide UX feedback but must not change execution artifacts.

2. Integration responsibilities (per subsystem)

For each subsystem the document below states: what the Compiler provides, what it consumes, and what it must never depend on.

AI Gateway (consume + advisory)
- Provides: structured suggestion diffs, natural-language explanations, summarised candidate normalisations (always as suggestions), and explainTrace descriptors for UI.
- Consumes: suggestion requests (payloads limited to Draft AST and controlled examples), labelled prompts, and resolver metadata.
- Must never depend on: a particular model provider, runtime model availability, or model-in-the-loop for lowering. All AI-derived changes require explicit user acceptance and provenance.

Strategy Domain (storage & lifecycle)
- Provides: persistent storage for Drafts, Versions, Version metadata, provenance, and access controls.
- Consumes: canonicalised artifacts from Compiler (Draft snapshots, Version snapshots, explainTrace links).
- Must never depend on: runtime-only account contexts for lowering; those are supplied later.

Visual Builder (authoring UX)
- Provides: editable rendering of Draft AST, inline validation highlights, accept/reject UI for AI suggestions, and arrival points for imports.
- Consumes: AST fragments, explainTrace snippets, ValidationReports, and provenance metadata.
- Must never depend on: Builder must not inject execution-only semantics; it remains a consumer and presentation layer, not an authority for lowering decisions.

Strategy Engine (execution consumer)
- Provides: deterministic execution of Canonical strategies across backtest/forward-test/paper/live.
- Consumes: Canonical payloads and account-context at execution time.
- Must never depend on: AST, Drafts, or on-the-fly AI transforms. Canonical payload is the single source for runtime behaviour.

Backtest / Forward Test / Deployment Engine
- Provides: replayable evaluation and deployment scaffolding using the Canonical payload.
- Consumes: Canonical payload and runtime datasets (market data, fills) plus account-context.
- Must never depend on: Draft-level annotations or presentational fields that alter execution.

Analytics Engine
- Provides: read-only analysis surfaces over execution results; feedback to authors as informational signals (not automatic changes).
- Consumes: execution records, Canonical payload identifiers, and ExplainTraces for mapping outcomes back to intent.
- Must never depend on: modifying Strategies or Versions; analytics feedback is advisory and surfaced in the authoring UX only.

Journal System / Opportunity Engine / Market Structure Coach / Option Strategy Engine
- Provides: domain-specific consumptions (journals link trades to versions; opportunity engine flags potential ideas; MSC consumes market-structure signals).
- Consumes: Version identifiers, explainTrace links, execution results, and optionally anonymised metrics.
- Must never depend on: altering canonical execution artifacts.

3. AI Gateway integration (detailed)

Topology
- Compiler → AI Gateway → model providers (Ollama, Claude, future). The AI Gateway normalises interactions, enforces prompt policing, rate limits, and logs model responses as advisory suggestions.

Rules
- The Compiler interacts only with the AI Gateway via well-defined request/response contracts (suggestion requests, explanation requests), not directly with model endpoints.
- AI outputs are advisory: they produce suggested AST diffs, human-language explanations, or diagnostic hypotheses. They are never auto-applied.
- All AI activity is traced (sourceRefs, prompt_id, model_hint) and recorded as part of provenance when a suggestion is accepted.

4. Visual Builder integration

Flow
- Drafts feed the Builder (AST fragments + explainTrace + ValidationReports).
- Builder edits produce AST diffs which are re-validated by the Compiler's deterministic passes.
- Visual Builder remains a consumer of Compiler artifacts and a producer of user edits that must re-enter the Compiler pipeline for symbolic resolution and lowering.

Constraints
- UI-only annotations must be segregated from executable nodes; promotion to Metadata requires explicit user action and becomes part of provenance.

5. Strategy Engine integration

Contract
- The Strategy Engine accepts Canonical payloads plus execution-time account-context. Engines for Backtest, Forward Test, Paper, and Live must run identical Canonical payloads to ensure parity.

Responsibilities
- The Compiler guarantees deterministic lowering; Strategy Engine guarantees deterministic execution given the same market data snapshot and account-context.

6. Analytics integration

Feedback loop
- Analytics consumes execution outputs and produces signals surfaced as non-authoritative suggestions in the authoring UX (e.g., top failure modes, performance drift signals).
- Any analytic-derived suggestion must be presented via the AI Gateway or as a plain suggestion in the UX; it cannot rewrite Drafts or Versions automatically.

7. Future integration points (extensibility)

Design for adapters
- PineScript Import, OCR Import, Voice Authoring, API Imports, Strategy Marketplace, Team Collaboration, AI Coaching: all integrate through adapters that map inputs to AST fragments or suggestion diffs.
- Adapters register resolver metadata in the Symbol Table and must provide deterministic, testable translation rules.

8. Architectural principles (rules)

- The compiler never executes strategies; it produces deterministic contracts for execution.
- The Strategy Engine never interprets natural language; it consumes Canonical payloads only.
- Analytics never mutate execution artifacts; they provide advisory signals only.
- AI may assist but must never bypass human approval: all AI-suggested edits require explicit acceptance and are recorded in provenance.
- All subsystems communicate through explicit, versioned contracts and provenance traces.

9. End-to-end lifecycle and ownership

Stage ownership (conceptual)
- Authoring & Compiler passes: Strategy Compiler team (AST, Validation, Explainability).
- Draft storage & lifecycle: Strategy Domain team.
- Visual editing & UX: Product/UI team (consumer of Compiler artifacts).
- Lowering & Canonical payload: Compiler team with clear pass ownership and deterministic guarantees.
- Backtest/ForwardTest/Deployment/Execution: Strategy Engine and Deployment teams.
- Analytics and feedback: Analytics team; surfaced as suggestions in UX.

Final principle

"The Strategy Compiler is the authoring boundary of TradeGenome. Every downstream subsystem consumes explicit contracts rather than natural language, ensuring deterministic execution, traceability, and long-term maintainability."

This document defines integration architecture only and must remain implementation-independent.