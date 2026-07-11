SC-1_07_NODE_SCHEMA — Strategy AST Node Taxonomy (Conceptual)

Purpose

Define the canonical Strategy AST node taxonomy. This document is strictly implementation-agnostic: it describes node types, their purpose, relationships, semantic constraints, validation responsibilities, explainability requirements, lowering responsibilities, extension rules, and lifecycle behaviour. It does NOT define concrete fields, JSON schemas, DTOs, database models, or code.

Guidance for every node

For each node type the spec documents:
- Purpose: why the node exists and what problem it models.
- Meaning: high-level semantic interpretation (what it evaluates to or represents).
- Parent relationships: what node types may contain it.
- Child relationships: what node types it may contain.
- Allowed references: which reference nodes or symbol kinds it may use.
- Semantic constraints: domain constraints and type/unit expectations.
- Validation responsibilities: which passes validate it and what to check.
- Explainability requirements: what must be reportable to the trader (human-readable intent, provenance, examples).
- Lowering responsibilities: what the lowering pass must produce or preserve.
- Extension rules: how new variants can be added without breaking existing semantics.
- Editing & provenance policy: whether users may edit it, AI generation policy, and whether it can appear in Draft/Version/Canonical output.
- Compiler pass interactions: which compiler passes create, update, or consume this node.

Node categories

1. Root Nodes

Strategy
- Purpose: top-level container for a trading idea; the canonical authoring unit.
- Meaning: a cohesive set of rules (entry, exit, risk, position, filters) that describe intended behaviour across instruments and sessions.
- Parents: repository/root draft container.
- Children: Metadata, Entry, Exit, Risk, Position, Filter, Session, Annotation nodes.
- Allowed references: Market, Symbol, Indicator, Variable references.
- Semantic constraints: must contain at least one Entry node; global Risk nodes must not conflict with per-entry Risk nodes (semantic analysis enforces alignment rules).
- Validation: presence checks, top-level invariants, cross-rule conflicts, sample-scope checks.
- Explainability: must provide a human summary, provenance to sourceRefs, and an example trade narrative for review.
- Lowering: lower into a Version-level artifact containing immutable references to constituent nodes and lowering trace.
- Extension: new top-level sections may be introduced with a migration adapter; unknown sections are treated as annotations until explicit semantics are added.
- Edit/AI policy: user-editable in Draft; AI may propose suggestions but not auto-apply; appears in Draft and, after approval, in Versions and Canonical payload.
- Passes: created/assembled by AST Construction and Intent Extraction; validated by Semantic Analysis; finalized by Version Creation and Lowering.

Metadata
- Purpose: human-facing descriptive container (title, description, tags, authorship, provenance hints).
- Meaning: non-executable descriptive information attached to Strategy; may carry presentation hints but not execution semantics.
- Parents: Strategy.
- Children: Annotation nodes (optional).
- Allowed references: none executable; may reference sourceRefs.
- Semantic constraints: must not change execution semantics; edits do not alter compiled output beyond labels.
- Validation: presence/format checks; forbidden vocabulary guard (analytics/insights rules).
- Explainability: used to render summaries and change logs.
- Lowering: persisted as trace metadata in Version; not used by runtime execution other than display.
- Extension: new descriptive fields are allowed; must not be used to encode logic.
- Edit/AI policy: user-editable; AI may suggest copy edits; safe to include in Draft/Version.
- Passes: populated during Draft Generation and preserved at Version Creation.

2. Structural Nodes

Entry
- Purpose: declares one named entry plan (atomic or composite) for opening positions.
- Meaning: describes WHEN and WHY a position should be opened, with associated Position and Risk references.
- Parents: Strategy, Grouping nodes.
- Children: Condition, Trigger, Position, Annotation, Risk (optional reference), Filter.
- Allowed references: Indicator, Market, Variable, Session.
- Semantic constraints: must contain at least one executable Condition and a Trigger; Position sizing must be resolvable.
- Validation: semantic checks (units, symbol resolution), conflict checks (contradictory sizing), explainTrace generation for example bar(s).
- Explainability: must be representable as a concise human sentence and example entry event with provenance.
- Lowering: map to execution-intent primitives: entry intent id, pre-checks, sizing plan.
- Extension: can be parameterised (e.g., multi-leg entry) via composition rather than altering core semantics.
- Edit/AI policy: editable in Draft; AI may propose alternate entry rules as suggestions only.
- Passes: created by AST Construction; consumed by Symbol Resolution, DAG Derivation, Semantic Analysis, Validation, Lowering.

Exit
- Purpose: declares exit logic for closing or scaling positions.
- Meaning: WHEN to close/scale a position and on what conditions.
- Parents: Strategy, Entry (can be nested or referential).
- Children: Condition, Trigger, Position (scale rules), Annotation.
- Allowed references: same as Entry; may reference Entry by id.
- Semantic constraints: must ensure clear target (which position/entry it applies to); no ambiguous cross-entry closure without explicit reference.
- Validation: ensure referential integrity, non-overlapping guarantees, explainTrace for example exit event.
- Explainability: human-readable rationale and example outcome.
- Lowering: map to exit primitives (close all/scale/partial) with linkage to position ids.
- Extension: support tactical exits (time-based, trailing) via composable rules.
- Edit/AI policy: editable; AI suggestions allowed but explicit acceptance required.
- Passes: AST Construction, Symbol Resolution, Semantic Analysis, Validation, Lowering.

Position
- Purpose: encapsulates sizing, layering, and allocation semantics associated with an Entry (or Strategy-level default).
- Meaning: how much to buy/sell, layering rules, re-entry limits, allocation formulae.
- Parents: Entry, Strategy.
- Children: Expression nodes (for formulae), Annotation.
- Allowed references: Variables, Account constraints, Market parameters.
- Semantic constraints: must resolve to concrete sizing given account context at lowering; must not violate global Risk nodes.
- Validation: risk-alignment checks, unit/percentage semantics, fold-test with sample capital numbers.
- Explainability: renderable sizing example and rationale.
- Lowering: produce concrete quantities or executable sizing formulas with explicit precedence for partial fills.
- Extension: new sizing modes (percentile-of-VWAP) via new Expression primitives.
- Edit/AI policy: editable; AI may propose sizing but acceptance required.
- Passes: Symbol Resolution, Semantic Analysis, Validation, Lowering.

Risk
- Purpose: global or per-entry constraints (stop-loss, stop-out, max-drawdown, position-level risk limits).
- Meaning: hard or soft constraints enforced at execution planning time.
- Parents: Strategy, Entry.
- Children: Condition, Expression (thresholds), Annotation.
- Allowed references: Variables, Account metrics, Market volatility measures.
- Semantic constraints: must be expressible in units the execution planner understands (e.g., price, r-r, percentage), cannot be vague.
- Validation: cross-check with Position and Entry; ensure enforcement path exists in lowering.
- Explainability: must state enforcement modality and expected behaviour when triggered.
- Lowering: map to pre-checks and runtime-enforced constraints (stop orders, cancel on breach) with explicit trace.
- Extension: new risk measures introduced as new semantic primitives and resolver adapters.
- Edit/AI policy: editable; AI may propose stricter/looser limits but cannot set without explicit user approval.
- Passes: Semantic Analysis, Validation, Lowering.

Session
- Purpose: define temporal evaluation windows or market sessions for rule activation.
- Meaning: restrict evaluation to specified time ranges or exchange sessions.
- Parents: Strategy, Entry, Filter.
- Children: none or nested Session definitions.
- Allowed references: Calendar/timezone specs, Market session labels.
- Semantic constraints: must be concrete (timezone-aware), non-overlapping in contradictory ways.
- Validation: timezone sanity checks, edge-case handling for DST, session precedence.
- Explainability: present as human-friendly schedule and examples.
- Lowering: produce evaluation masks for runtime engine.
- Extension: new session types allowed via adapters.
- Edit/AI policy: editable; AI may propose but not apply without acceptance.
- Passes: AST Construction, Semantic Analysis, Validation, Lowering.

Filter
- Purpose: instrument-level predicate to restrict which markets/instruments the Strategy applies to.
- Meaning: a pre-selection applied before per-instrument evaluation (e.g., only options with >X open interest).
- Parents: Strategy, Entry.
- Children: Expression or Reference nodes.
- Allowed references: Market Reference, Indicator Reference, Variable Reference.
- Semantic constraints: must be decidable per candidate instrument using available metadata.
- Validation: ensure filter is computable with available instrument metadata and dataset windows.
- Explainability: show example instrument set and explain exclusion rationale.
- Lowering: produce instrument selection sets or pre-filters for executor.
- Extension: domain-specific filters added via adapter.
- Edit/AI policy: editable; AI may suggest but not auto-apply.
- Passes: AST Construction, Symbol Resolution, Semantic Analysis, Validation.

3. Behavioral Nodes

Action
- Purpose: declarative intent to change position state (OpenPosition, ClosePosition, ScaleUp, ScaleDown).
- Meaning: non-executable semantic action; lowering maps it to execution plan.
- Parents: Entry, Exit.
- Children: Position reference, Parameters (via Expression nodes), Annotation.
- Allowed references: Position node, Variables.
- Semantic constraints: must target a resolvable position/entry.
- Validation: ensure action semantics are supported by lowering (e.g., partial vs full close), check for contradictions.
- Explainability: must be presentable as plain-language intent.
- Lowering: translate into execution primitives and preconditions.
- Extension: add new action kinds by mapping to lower-level execution primitives.
- Edit/AI policy: user-editable; AI may propose actions as diffs only.
- Passes: AST Construction, Semantic Analysis, Lowering.

Trigger
- Purpose: define WHEN Conditions are evaluated (onBarClose, onTick, onSignal, scheduled times).
- Meaning: execution cadence anchor; modifies evaluation semantics of Conditions.
- Parents: Entry, Exit, Condition container.
- Children: none or timing parameter Expressions.
- Allowed references: Session nodes, Time expressions.
- Semantic constraints: must be compatible with data cadence (e.g., onBarClose requires bar-based inputs), must be deterministic.
- Validation: ensure data availability and determinism; DST/timezone checks.
- Explainability: human-friendly description of cadence.
- Lowering: produce execution schedule and event hooks for runtime engine.
- Extension: allow custom triggers via adapters.
- Edit/AI policy: editable; AI may propose but not apply automatically.
- Passes: AST Construction, Semantic Analysis, Validation, Lowering.

Condition
- Purpose: boolean predicate that gates Actions; composed of Expressions and Logical Operators.
- Meaning: yields true/false given instrument time-series and context.
- Parents: Entry, Exit, Risk, Filter.
- Children: Expression nodes, Logical Operators, Aggregation, Window.
- Allowed references: Indicator, Variable, Market, Symbol.
- Semantic constraints: operands must be type-compatible; windowed operations must reference explicit windows or inherit defaults.
- Validation: type/unit checks, short-circuit tests, sample evaluation on representative data points for explainTrace.
- Explainability: must be convertible to plain-language and show example evaluation timeline.
- Lowering: map to a deterministic evaluable computation graph node with provenance.
- Extension: new boolean primitives can be added with resolver adapters.
- Edit/AI policy: editable; AI may propose condition rewrites but proposals must be explicit diffs.
- Passes: Expression Simplification, Symbol Resolution, DAG Derivation, Semantic Analysis, Validation.

4. Expression Nodes

Comparison
- Purpose: binary comparison between operands (>, <, ==, etc.).
- Meaning: returns boolean; must respect unit/type compatibility.
- Parents: Condition, Expression containers.
- Children: operand Expressions (indicators, literals, aggregations).
- Allowed references: Indicator, Variable, Aggregation.
- Semantic constraints: enforce units (price vs ratio) and cast rules where meaningful.
- Validation: operand compatibility, edge-case handling (division by zero), tolerance semantics.
- Explainability: show operand values and example comparison timeline.
- Lowering: translate to primitive operations in DAG.
- Extension: new comparator kinds allowed via adapters.
- Passes: Expression Simplification, Semantic Analysis, Validation.

Logical Operator
- Purpose: compose boolean Expressions (AND/OR/NOT) with deterministic precedence.
- Meaning: boolean combinator with short-circuit semantics.
- Parents: Condition.
- Children: boolean Expressions.
- Allowed references: none beyond boolean Expressions.
- Semantic constraints: precedence and associativity defined; must be reproducible.
- Validation: ensure no ambiguous mixing of operator precedence (parenthesize or explicit grouping required).
- Explainability: show truth-table style example for a representative bar set.
- Lowering: convert to DAG-level boolean nodes with short-circuit annotations.
- Extension: N/A.
- Passes: Expression Simplification, DAG Derivation, Validation.

Aggregation
- Purpose: reduce series into scalar or series (sum, avg, count, percentile).
- Meaning: windowed aggregators over bars/events.
- Parents: Expression, Condition.
- Children: Window, Indicator references.
- Allowed references: Indicator, Window.
- Semantic constraints: window must be explicit or inherit clear default; alignment rules for sampling.
- Validation: ensure window availability, edge-case semantics (insufficient bars) and define fallback behaviour.
- Explainability: reveal sample source values and aggregation result.
- Lowering: map to DAG aggregator nodes with provenance and fallbacks.
- Extension: new aggregator functions via adapter.
- Passes: DAG Derivation, Semantic Analysis, Validation.

Window
- Purpose: define lookback scope or sampling granularity.
- Meaning: specifies how aggregations and indicators sample data.
- Parents: Aggregation, Expression.
- Children: none.
- Allowed references: time units, bar sizes.
- Semantic constraints: must be compatible with trigger/data cadence.
- Validation: DST/timezone checks, minimum bar availability.
- Explainability: display as explicit human-friendly window (e.g., 3 x 5m bars).
- Lowering: map to runtime evaluation masks.
- Passes: Semantic Analysis, Validation, Lowering.

5. Reference Nodes

Indicator Reference
- Purpose: symbolic reference to computed series (EMA, RSI, custom indicator).
- Meaning: refers to a time-series computation; resolved by Symbol Table to a canonical computation.
- Parents: Expression, Condition, Aggregation.
- Children: parameter Expressions.
- Allowed references: Variables, Market context.
- Semantic constraints: parameters must be valid for the indicator; indicator must be resolvable given available data.
- Validation: parameter checks, availability checks, determinism guarantees.
- Explainability: show canonical definition, parameter values, example output series snippet.
- Lowering: either inline computation or reference to shared computation node in DAG with dedup id.
- Extension: new indicators added via resolver adapters registered in Symbol Table.
- Passes: Symbol Resolution, DAG Derivation, Semantic Analysis, Validation.

Market Reference
- Purpose: identify instrument(s) the rule applies to.
- Meaning: resolves into concrete instrument identifiers or selection sets after Filter lowering.
- Parents: Strategy, Filter, Entry.
- Children: qualifiers (option expiry, strike range) – conceptual only.
- Allowed references: Market metadata.
- Semantic constraints: must be resolvable to real instrument identifiers in the target environment.
- Validation: ensure mapping exists for target market; ambiguity flagged.
- Explainability: list sample instruments and rationale.
- Lowering: produce instrument set or query used by executor.
- Extension: adapters for new market families.
- Passes: Symbol Resolution, Validation, Lowering.

Symbol/Variable Reference
- Purpose: reference named constants, variables, or previously computed values.
- Meaning: resolved to values at evaluation or lowering time depending on mutability.
- Parents: Expression, Position, Risk.
- Children: none.
- Allowed references: constants, account metrics.
- Semantic constraints: define mutability and scope clearly.
- Validation: ensure resolution path exists and mutability is honoured.
- Explainability: show resolved value and provenance.
- Lowering: embed or parametrize lowering outputs.
- Passes: Symbol Resolution, Validation, Lowering.

6. Annotation & Provenance Nodes

Annotation
- Purpose: non-executable notes, warnings, UI hints, editorial comments.
- Meaning: purely presentational; must not alter execution semantics.
- Parents: any node.
- Children: none.
- Allowed references: sourceRefs, user ids.
- Semantic constraints: must be segregated from authoritative AST content; persistence in Draft only unless explicitly promoted as Metadata.
- Validation: ensure annotations do not contain executable code or logic.
- Explainability: used to surface why a node exists or why a validator flagged it.
- Lowering: dropped from Canonical Strategy; preserved in Version metadata if explicitly included.
- Extension: freeform but must follow provenance tracing rules.
- Passes: preserved by Draft Generation and Version Creation as metadata only.

Provenance
- Purpose: capture sourceRefs, compiler_version, author, timestamps, and derivation links.
- Meaning: authoritative trace of where a node came from and which passes touched it.
- Parents: attached to every node.
- Children: none.
- Allowed references: source artifact identifiers.
- Semantic constraints: immutable once a Version is created; Draft provenance can update as edits occur.
- Validation: ensure provenance is complete for any node included in a Version.
- Explainability: must be queryable to show how a decision was reached.
- Lowering: embedded into Version and Canonical payloads for auditability.
- Extension: allow additional trace attributes but never remove core fields.
- Passes: written by AST Construction; appended by passes that transform nodes.

Validation
- Purpose: represent validation findings (errors, warnings, info) as attachable nodes.
- Meaning: non-executable diagnostics with severity and explanatory hints.
- Parents: any node (attached as child/annotation).
- Children: none.
- Allowed references: validator ids, example data refs.
- Semantic constraints: must not be used to encode business logic.
- Validation: validators produce these nodes; validators themselves are governed by test suites.
- Explainability: must contain human-friendly remediation suggestions and provenance.
- Lowering: warnings may be preserved as metadata; errors block Version creation.
- Extension: new validator categories allowed.
- Passes: produced by Semantic Analysis, Validation, Explainability passes.

7. Dependency Nodes (DAG helpers)

Dependency Hint
- Purpose: non-authoritative hint that a computation is shared or depends on another; used to derive DAG edges.
- Meaning: suggests producer→consumer relationships derived deterministically from AST; does not itself become authoritative execution order.
- Parents: Expression, Indicator Reference, Strategy.
- Children: reference to target node ids (conceptual only).
- Allowed references: indicators, computations.
- Semantic constraints: must be derivable from AST; cannot be user-edited to change semantics (user edits only the AST).
- Validation: ensure hint correctness and absence of cycles at DAG derivation time.
- Explainability: used to show reuse of computations and cost estimates.
- Lowering: used to build shared computation nodes in executor plan.
- Extension: tooling may add more detailed hints, but DAG derivation rules remain canonical.
- Passes: DAG Derivation, Expression Simplification, Optimization passes.

Node lifecycle (conceptual)

1. Creation: created by Intent Extraction / AST Construction from inputs (natural language, PineScript, visual builder) or by user edits in Draft.
2. Validation: Semantic Analysis and Validation passes attach Validation nodes and may block progression if errors are present.
3. Editing: users edit Draft nodes; provenance updates; validation re-runs incrementally.
4. Approval: user promotes Draft to Version; provenance for Version becomes immutable.
5. Lowering: Lowering pass maps approved nodes to Canonical execution payload; provenance and explainTrace preserved.
6. Execution: runtime consumes Canonical payload; provenance supports audit.

Node invariants

- Every node must be explainable in human terms and traceable to sourceRefs.
- AST is authoritative; DAG and Dependency nodes are derived artifacts — editing the DAG directly is forbidden.
- Validation nodes do not alter execution semantics; errors block approval, warnings can be documented and accepted.
- Annotations are presentational only and must not be parsed as logic.
- New node kinds must provide backward-compatible adapters or explicit migration guidance.

Extensibility model

- New node types: defined conceptually with semantics and lowering guidance. Backwards compatibility: existing consumers treat unknown nodes as non-executable annotations until an adapter exists.
- Indicator and market adapters: register resolvers in the Symbol Table; must provide canonical definition and determinism guarantees.
- Trigger and Action adapters: extend lowering to map new triggers/actions into executor primitives without changing old semantics.

Inter-pass responsibilities (summary)

- Intent Extraction / AST Construction: create Strategy, Structural, Behavioral, Reference nodes from inputs.
- Symbol Resolution: attach resolved references, validate indicator/market existence.
- DAG Derivation: create Dependency Hints and shared computation plan (non-authoritative).
- Semantic Analysis: enforce type/unit rules, ensure consistency across nodes.
- Validation: produce Validation nodes and block or annotate as required.
- Explainability: produce human-readable narratives and example traces for nodes.
- Lowering: convert authoritative AST nodes into Canonical execution payload with provenance and trace.

Final note

SC-1_07 defines the Strategy AST node taxonomy as the canonical conceptual contract between authors, compiler engineers, UX, and runtime teams. It is intentionally abstract; concrete node field schemas and JSON lowering formats are separate follow-ups and must adhere to the semantics and invariants captured here.