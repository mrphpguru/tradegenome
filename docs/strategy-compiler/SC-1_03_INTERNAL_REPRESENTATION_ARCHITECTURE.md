SC-1_03_INTERNAL_REPRESENTATION_ARCHITECTURE — Evaluation & Recommendation

Purpose

Decide and justify the compiler's canonical internal representation (IR). This document evaluates four candidates (AST, Graph, DAG, Hybrid IR), compares tradeoffs, and prescribes the IR the Strategy Compiler should adopt for validation, explainability, UI integration, canonical output and long-term extensibility.

Summary recommendation (short)

Adopt a Hybrid IR: a primary StrategyAST (hierarchical, syntactic) augmented by a Dependency DAG / Symbol Graph. The AST is the canonical structural surface the compiler works on; the DAG captures cross-node dataflow, shared subexpressions, and evaluation dependencies. The combined model provides the best balance of authoring fidelity, semantic reasoning, explainability, and scalability.

Why a canonical IR is required

A true compiler needs a stable, well-specified internal form to support multi-pass transforms, deterministic lowering, sound validation, explain traceability, and multiple sinks (UI, backtester, engine). The transient "Strategy Draft" (user-presented serialized blob) is insufficient: it mixes presentation concerns with compiler semantics and lacks a compact substrate for semantic analysis and reuse.

Candidates evaluated

1) Abstract Syntax Tree (AST)
- Strengths: clear syntactic hierarchy, natural for parsing NL → structured rules, straightforward to author and to walk for explainability and lowering.
- Weaknesses: poor at representing shared subexpressions (duplicate node duplication), limited for representing evaluation order and data dependencies across rules.
- Suitability: excellent for initial extraction and presentation, limited alone for optimisation/analysis and cross-rule diagnostics.

2) Strategy Graph (generic graph)
- Strengths: flexible; models arbitrary relationships, shared nodes and cycles, suitable for provenance and collaboration graphs.
- Weaknesses: can be too generic; harder to give a deterministic textual lowering; cycles complicate validation and deterministic lowering; less natural for representing nested, ordered rule expressions.
- Suitability: good for provenance and cross-artifact linkage, not ideal as sole structural representation.

3) Directed Acyclic Graph (DAG)
- Strengths: models dependencies and evaluation order, enables common subexpression elimination and planned evaluation pipelines; good for runtime scheduling and analytics-driven enrichment.
- Weaknesses: DAGs are less natural for representing ordered, nested rule grammars (e.g., nested logical expressions with syntactic anchors) and for user-facing presentation.
- Suitability: valuable for evaluation planning and optimisation, but incomplete as the sole IR.

4) Hybrid IR (recommended)
- Composition: StrategyAST (primary syntactic tree) + Dependency DAG / Symbol Graph (semantic overlay). The AST represents the logical, human-oriented structure; the DAG captures cross-node dependencies, shared indicators, evaluation order, and dataflow.
- Strengths: preserves readability and canonical syntax for explainability while enabling reuse, shared subexpressions, efficient analysis, incremental revalidation, and evaluation planning. It fits authoring workflows (AST) and operational needs (DAG).
- Weaknesses: requires a defined consistency layer (syncing AST ↔ DAG), slightly more engineering surface for canonicalization and serialization.
- Suitability: best fit for TradeGenome's long-term needs.

How Hybrid IR answers the architecture questions

1. What is canonical internal representation?
- The canonical IR is the StrategyAST + Dependency DAG pair. The AST is the authoritative syntactic structure; the DAG is the canonical semantic dependency graph derived deterministically from the AST.

2. Why is it right for trading strategies?
- Trading rules are both syntactic (ordered, nested rules) and semantic (shared indicators, data dependencies). The hybrid model preserves human-intelligible structure for explainability while enabling semantic analysis and efficient evaluation planning.

3. Alternatives considered
- AST-only: easy but brittle for cross-rule analysis and reuse.
- Graph-only: flexible but loses syntactic clarity; harder to lower to canonical textual forms.
- DAG-only: great for execution planning but poor UX and rule-authoring fidelity.

4. Interaction with Compiler, Draft, Builder, Version
- Compiler: owns AST and derives DAG in a canonical transform pass. All compiler passes are AST-centric, using the DAG where dependency reasoning or evaluation planning is required.
- Strategy Draft: persisted snapshot of AST + UI annotations + drafting metadata (user edits, comments). Drafts are a domain object derived from the AST but also carry presentation hints — they are persistable and versionable independent of the final Strategy Version.
- Visual Builder: consumes a presentation DTO generated from the AST (for ordered, nested editing) and may optionally expose DAG views for advanced debugging (shared indicators, evaluation paths). Builder edits map to AST patches which go through the compiler pipeline (re-derive DAG, revalidate).
- Strategy Version: immutable serialized representation generated by lowering the AST (and including DAG metadata hashes, compiler_version, and provenance). Consumers read the lowered canonical payload — not the Draft.

5. Compiler passes that operate on the Hybrid IR
- Parse/Extraction → initial AST (sourceRefs attached)
- Normalisation → canonical units, symbol resolution (AST transforms)
- DAG Derivation → build dependency graph from AST nodes (symbol table, shared nodes)
- Semantic Analysis → cross-node checks using AST + DAG
- Enrichment → attach market/contextary hints using AnalyticsService (DAG-informed)
- Validation → multi-pass validators on AST and DAG
- Explainability generation → AST walk + sourceRefs + DAG paths for provenance
- Lowering → produce canonical Strategy payload + Builder DTOs

6. Scalability & decade-long stability
- Extensibility: new node types (indicators, aggregations) add to AST node taxonomy and map to DAG edges; adapters from new inputs (voice, PineScript) translate to AST.
- Incremental edits: AST patches + localized DAG updates support responsive UI and cheaper revalidation.
- Reuse: DAG enables shared subexpression reuse and avoids duplication across large strategies.
- Versioning: include compiler_version and canonical AST hash to maintain reproducibility across compiler upgrades.

Implementation & operational consequences (architectural, not code)

- Define a small, stable AST node taxonomy (Entry/Exit/Condition/Indicator/Aggregation/Window/Position/Risk/Session/Metadata/Annotation).
- Define deterministic AST serialization (canonical ordering, stable nodeIds) and a canonical DAG derivation process.
- Draft is a persisted, user-scoped snapshot of the AST plus UI annotations — a bounded domain object.
- The compiler must expose clear APIs: proposeDraft(), explainDraft(), getDraft(), authorizeDraft() and include provenance metadata.
- AI outputs: must produce AST patches/suggested AST diffs, not direct Draft mutations.

Next steps (freeze & follow-ups)

1. Freeze SC-1_03_INTERNAL_REPRESENTATION_ARCHITECTURE.md as canonical.
2. Produce Node Schema Reference (SC-1_04_NODE_SCHEMA.md) that enumerates fields for each AST node type and DAG edge semantics.
3. Produce Compiler Pass Specifications (SC-1_05_COMPILER_PASSES.md) with deterministic transforms, validations and canonical lowering rules.
4. Produce sequence diagrams and UI mapping after SC-1_03 is approved.

Decision (final)

Use a Hybrid IR: StrategyAST + Dependency DAG as the canonical internal representation owned by the Strategy Compiler. Strategy Draft is a persisted, user-scoped snapshot derived from the AST and used by the Visual Builder. Freeze SC-1_03 and proceed to node schema and pass specs.