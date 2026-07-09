SC-1_04_COMPILER_MODEL — Conceptual Compiler Model

Purpose

Define the Strategy Compiler's conceptual building blocks (primitives), separate business concepts from compiler concepts, specify the Symbol Table and Dependency Graph roles, explain ownership of artifacts, describe lowering intent (AST→DAG→Draft→Version→Canonical), enumerate extension points, and record guiding principles. This document is intentionally conceptual — it avoids implementation details.

1. Fundamental compiler primitives (concepts)

These are the vocabulary items the compiler uses internally. They are conceptual definitions, not data models.

- Strategy
  - A complete candidate for a tradable plan: a coherent set of rules, sizing, and metadata intended to produce executable behaviour when approved.

- Expression
  - A composable logical or arithmetic unit that evaluates to a boolean, numeric, or structured value. Examples: comparisons, arithmetic ops, function calls.

- Condition
  - A boolean Expression that gates an Action (e.g., "price > EMA(20)").

- Action
  - A commanded behaviour triggered by Conditions (e.g., open position, close leg) — at the compiler level, Actions are semantic placeholders, not direct orders to brokers.

- Trigger
  - A temporal or event anchor that scopes when Conditions are evaluated (e.g., on bar close, on tick).

- Filter
  - A predicate applied to a set (e.g., filter instruments by liquidity) used by higher-level constructs.

- Indicator Reference
  - A symbolic reference to a market-derived series or indicator (e.g., EMA, RSI, OI). Indicators are first-class symbols in the compiler.

- Market Reference
  - Symbolic reference to an instrument or instrument family (e.g., NIFTY-FUT, BTC-USD).

- Session
  - Trading session constraints (start/end time, regime) that scope evaluation windows.

- Position Rule
  - A rule describing intended position sizing, entry quantity, and layering behaviour.

- Risk Rule
  - Constraints on allowable loss, max position, stop loss logic, and capital usage limits.

- Metadata
  - Non-executable descriptive data: title, author, version, tags, timestamps.

- Annotation
  - Developer or UI notes attached to nodes for explainability, warnings, or guidance.

- Dependency
  - A semantic edge expressing that one primitive relies on another (e.g., an Exit references an Entry's average price).

- Symbol
  - A named, resolvable entity in the Symbol Table: indicators, variables, sessions, reusable expressions, or named windows.

2. Business concepts vs Compiler concepts

Business concepts (domain-facing):
- Entry, Exit, Risk, Position, Session, Strategy, Trade Plan.

Compiler concepts (language/analysis-facing):
- Expression, Logical Operator, Comparison, Symbol, Reference, Dependency, Node, Edge, IR transforms.

Why separate layers?
- Business concepts express trader intent in domain language; compiler concepts provide the analytical machinery to represent, validate, and lower that intent. Keeping them separate preserves domain clarity while enabling powerful compiler analysis without leaking implementation details into product-facing language.

3. The Symbol Table (conceptual)

What is a Symbol?
- A resolved, named binding representing an indicator, variable, session, reusable expression, or market reference. A Symbol has identity and stable semantics across compiler passes.

Why every compiler needs one
- Avoid duplication: shared expressions become named symbols.
- Resolve references: user input refers to "EMA(20)" which the symbol table maps to a canonical EMA node with parameters.
- Enable reuse and optimization: common subexpressions are shared via symbols and referenced from multiple nodes.

How indicators, sessions, variables, and reusable expressions become symbols
- During extraction, common expressions and named items are registered in the Symbol Table with unique identifiers. Example: an indicator "EMA(20) on NIFTY" becomes symbol EMA_NIFTY_20.

Symbol Table interaction with AST and DAG
- AST nodes reference symbols by symbolId instead of inlining full expressions where appropriate.
- DAG edges connect symbol producers and consumers, enabling dependency analysis and efficient updates when a symbol changes.

4. The Dependency Graph (conceptual)

What dependencies are represented?
- Data dependencies: indicator outputs feeding conditions.
- Temporal dependencies: windows and session anchors determining evaluation order.
- Semantic dependencies: cross-rule references (e.g., an Exit referencing Entry's average price or position size).

Why DAG is derived from AST
- The AST captures syntactic nesting; the DAG flattens and normalises that structure into explicit producer-consumer relationships useful for analysis, validation, and evaluation planning.

Why DAG is never edited directly
- The AST is the canonical source. The DAG is a derived semantic view. Editing the DAG would break provenance and create two inconsistent sources of truth.

How DAG supports validation, explainability, and execution planning
- Validation: DAG exposes cross-node relationships enabling checks that span multiple rules (e.g., exit refers to undefined entry).
- Explainability: DAG paths show how data flows into a decision, enabling textual traces like "Exit node X depends on EMA_NIFTY_20 computed at nodes A → B".
- Execution planning: DAG orders computation and identifies shared computations to avoid duplication at runtime.

5. Ownership responsibilities

- AST
  - Owned by: Strategy Compiler (mutable during drafting and compilation passes).
  - Responsibility: structural, human-oriented representation; primary target for extraction and semantic transforms.

- DAG
  - Owned by: Strategy Compiler (derived, transient artifact per compilation pass).
  - Responsibility: capture dataflow and dependencies; aid validation and planning. Re-derived whenever AST changes.

- Symbol Table
  - Owned by: Strategy Compiler (resolution stage) but symbol definitions may be persisted in the Strategy Draft for reuse.
  - Responsibility: provide stable references to reusable expressions, indicators, and sessions.

- Strategy Draft
  - Owned by: Strategy Domain (user-scoped persisted artifact) after being produced by the compiler; during editing the Draft may be considered the working snapshot of the AST with UI annotations.
  - Responsibility: enable persistence, collaboration, comparison, and human editing.

- Strategy Version
  - Owned by: Strategy Domain (immutable artifact persisted on approval).
  - Responsibility: canonical, execution-only artifact consumed by downstream systems.

6. Lowering (architectural intent)

How the compiler transforms artifacts (conceptual flow):
- Trader Intent → Extraction → AST (sourceRefs attached)
- AST → DAG Derivation (semantic edges) for cross-node reasoning
- AST + DAG → Validation & Enrichment (analytics-backed feasibility checks)
- AST → Strategy Draft (serializable snapshot + UI annotations) stored as a Draft for user edits
- Approved Draft → Strategy Version (immutable AST snapshot persisted) → Lowering produces the Canonical Strategy payload for consumers

Architectural intent: lowering preserves provenance, ensures deterministic transforms, and separates mutable draft state from immutable versions.

7. Extension points (how new concepts are added)

- Add AST node types: the taxonomy supports new node classes (e.g., Fair Value Gap node) without changing pipeline mechanics.
- Register new symbols: new indicators or market references become symbol table entries with resolver adapters.
- Input adapters: new inputs (PineScript, OCR, Voice) implement parsers that produce AST fragments or full ASTs.
- Validation plugins: new validators can be registered to operate on AST/DAG nodes (e.g., options-structure validators).

Key rule: extension should be additive. New node types must define lowering rules to existing canonical primitives or provide explicit downstream adapters.

8. Guiding principles

- AST is authoritative: all transformations originate from and are traceable to AST nodes.
- DAG is derived: semantic dependency graph derived from AST for validation and planning.
- Symbol Table owns reusable references: canonicalised indicators/expressions live here.
- Strategy Draft is user-editable: persisted snapshot for UX workflows, collaboration and iteration.
- Strategy Version is immutable: approved artifact that downstream consumers rely on.
- Canonical Strategy is execution-only: runtime systems consume lowered artifacts, not AST directly.

Final note

SC-1_04_COMPILER_MODEL.md defines the compiler's conceptual model. It intentionally avoids field-level, DTO, or implementation detail. On approval, follow-up documents will specify node schema, compiler passes, and canonical strategy schema.