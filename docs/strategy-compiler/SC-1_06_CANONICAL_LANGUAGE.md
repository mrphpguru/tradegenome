SC-1_06_CANONICAL_LANGUAGE — Strategy Compiler Language (Conceptual)

Purpose

Define the canonical conceptual language understood by the Strategy Compiler. This document is intentionally implementation-agnostic: it specifies primitives, grammar, semantics, invariants, extensibility, and relationships to the AST/DAG/Draft/Version lifecycle. It does not define syntax, JSON, node fields, or database schemas.

1. What is the Strategy Compiler Language?

The Strategy Compiler Language is the conceptual, machine-interpretable vocabulary and compositional rules that the compiler uses to represent trading intent. It is a domain-specific language (DSL) in concept only — not a concrete textual syntax. The language's purpose is to provide a stable, deterministic, and explainable set of primitives that every compiler pass, validator, and downstream consumer understands.

Philosophy

- Human-first: primitives map directly to trader-facing domain concepts (Entry, Exit, Risk) while remaining precise for analysis.
- Deterministic: language constructs have unambiguous semantics; composition yields reproducible behaviour.
- Explainable: every construct can be traced back to sourceRefs and expressed in human terms.
- Extensible: new primitives can be added without breaking existing constructs.

2. Language primitives (conceptual)

- Action — semantic placeholder describing intent to change position state (e.g., OpenPosition, ClosePosition). Actions are abstract at compiler time; execution specifics are lowered later.

- Condition — a boolean Expression that gates Actions (e.g., price > EMA(20)). Conditions can combine Expressions, Logical Operators and Triggers.

- Expression — a composable arithmetic or boolean unit: comparisons, function calls, arithmetic ops, or references to Indicators, Variables, or Aggregations.

- Comparison — binary expression comparing operands (>, <, ==, >=, <=) with defined operand semantics and compatible units.

- Indicator Reference — symbolic reference to a technical/mkt-derived series (EMA, RSI, OI). Resolved via Symbol Table.

- Market Reference — a symbol identifying an instrument, class, or market (e.g., NIFTY-FUT, BTC-USD, OPTIONS:NIFTY).

- Session Constraint — temporal scope limiting evaluation (e.g., RegularMarketHours, PreMarket, custom sessions).

- Position Rule — intent about sizing, layering, and entry quantity (percentage-based, fixed lot, formula-based).

- Risk Rule — constraints like stop-loss, max-drawdown, risk-per-trade, capital limits.

- Trigger — event/timing anchor (onBarClose, onTick, onSignal) determining when Conditions are evaluated.

- Logical Operator — AND/OR/NOT composing Conditions.

- Aggregation — reduce over a window (count of events, average over N bars, percentile).

- Window — lookback period or sampling granularity (e.g., 5-min bars, last 3 candles closed).

- Metadata — descriptive fields (title, description, tags, author).

- Annotation — non-executable notes, warnings, or UI hints attached to AST nodes.

3. Grammar (conceptual composition)

Strategies are composed as top-level containers of domain sections:

Strategy → {
  // one or more
  EntryRules,
  ExitRules,
  RiskRules,
  PositionRules,
  Filters,
  Sessions,
  Metadata
}

- EntryRules: list of named entry constructs, each composed of Condition(s), Trigger(s), PositionRule(s), and optional Annotations.
- ExitRules: similarly structured; may reference EntryRules or Positions.
- RiskRules: global or per-entry constraints applied across positions.
- PositionRules: sizing and layering semantics attached to entries.
- Filters: instrument-level predicates to restrict applicable markets.
- Sessions: define evaluation windows applied to rules.

4. Language rules (invariants)

- Every Strategy must contain at least one EntryRule.
- Every EntryRule must have at least one executable Condition and a Trigger.
- Comparisons must have semantically compatible operands (unit/type checks enforced by Semantic Analysis).
- All Indicator and Market References must resolve via Symbol Table during Symbol Resolution.
- Language constructs are deterministic: given the same AST and compiler_version, semantics do not change.

5. Language semantics (meaning distinctions)

- Condition vs Trigger: Condition evaluates boolean predicates; Trigger defines WHEN evaluation happens. A Condition alone does not imply WHEN it should be checked; a Trigger pairs with Condition for temporal semantics.

- Filter vs Condition: Filters operate on instrument sets and are applied before per-instrument rule evaluation. Conditions operate on time-series values of a selected instrument.

- Action vs Condition: Conditions guard Actions; Actions express the intent to change position state; the lowering pass maps Actions to execution primitives.

6. Extensibility (adding new concepts)

- Add node-type as a first-class primitive in the language taxonomy (e.g., FairValueGap). Supply:
  - Definition of semantics (what it evaluates to and under what inputs).
  - Mapping rules to existing primitives or lowering guidance for execution.
- New indicators become new Indicator References registered in Symbol Table with resolver adapters.
- Import adapters (PineScript, OCR) translate input into this conceptual language by producing AST fragments composed of these primitives.
- Backwards-compat: define how new primitives map to older compound constructs or create explicit adapter layers.

7. Language invariants

- Natural language never reaches runtime — only lowered canonical payload does.
- Language is deterministic and explainable; evaluation semantics are unambiguous.
- Every construct is versionable and traceable to sourceRefs.
- All constructs must be representable in the AST; if not, raise as Unsupported Concept.

8. Relationship to Compiler Model

- Language → AST: Language primitives are the conceptual building blocks the AST represents. The AST nodes correspond to language primitives and compose them hierarchically.
- AST → DAG: The AST is used to derive the Dependency DAG: nodes become computation units, edges denote producer→consumer relationships.
- DAG → Strategy Draft: The Draft encapsulates the AST (and optionally DAG metadata) with UI annotations and validation findings for human review.
- Strategy Draft → Strategy Version: After approval, the Draft becomes an immutable Version; lowering produces the Canonical Strategy for execution.

Final note

SC-1_06 defines the conceptual Strategy Compiler Language — it is the canonical, implementation-agnostic spec of what the compiler understands. Follow-up documents will map these primitives to node schema and lowering rules.