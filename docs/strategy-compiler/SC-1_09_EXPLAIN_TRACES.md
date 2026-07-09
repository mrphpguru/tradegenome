SC-1_09_EXPLAIN_TRACES — Sample explainTrace snippets (Guidance)

Purpose

Provide small, synthetic explainTrace examples for core node types. Each trace demonstrates the minimal information validators and UI teams should expect: sample inputs, evaluated outputs, provenance (sourceRefs, compiler_version), and a human-friendly explanation. Traces remain conceptual and implementation-agnostic.

ExplainTrace format (recommended conceptual fields)
- node_id / node_kind
- timestamp (when evaluation occurred or example bar)
- inputs (short list of named input values or series snippets)
- evaluated_result (value or boolean)
- provenance (sourceRefs, compiler_version, pass_names)
- explanation (plain-language summary of why the result was produced)

1) Entry node — example
- node_id: entry-1
- timestamp: 2026-06-01T10:15:00+05:30 (bar-close)
- inputs:
  - price_series (last 3 closes): [18100, 18150, 18220]
  - EMA(20) at t: 18140
  - Volume (last bar): 12,400
- evaluated_result: true (entry_condition satisfied)
- provenance:
  - sourceRefs: ["upload:strategynote-42"], compiler_version: "sc-1.0.0", passes: [IntentExtraction, ASTConstruction, SemanticAnalysis]
- explanation: "Price closed above EMA(20) and volume > 10k — entry condition true at bar-close; suggested sizing plan attached (Position id: pos-3)."

2) Condition node — comparison example
- node_id: cond-7
- timestamp: 2026-06-01T10:15:00+05:30
- inputs:
  - left: RSI(14) = 32
  - right: constant 30
- evaluated_result: false
- provenance: sourceRefs: ["visual-builder:session-9"], compiler_version: "sc-1.0.0"
- explanation: "RSI(14)=32 is above 30; comparison RSI < 30 is false on this bar."

3) Aggregation node — moving-average example
- node_id: agg-2
- timestamp: 2026-06-01T10:15:00+05:30
- inputs:
  - price_series (last 5 closes): [18000, 18080, 18100, 18150, 18220]
  - function: average
  - window: 5 bars
- evaluated_result: 180, (explicit: 18110)  (example computed average 18110)
- provenance: sourceRefs: ["pinescript-import:line-12"], passes: [ASTConstruction, DAGDerivation]
- explanation: "5-bar average over the provided closes = 18110; used by downstream comparison."

4) IndicatorReference node — EMA(20) snippet
- node_id: ind-ema-20
- timestamp: 2026-06-01T10:15:00+05:30
- inputs:
  - source_series (close): last 5 closes: [18000,18080,18100,18150,18220]
  - params: period=20, source=close
- evaluated_result: EMA(20) = 18140 (sample)
- provenance: resolver: "builtin:ema-v2", sourceRefs: ["upload:indicator-definitions"], compiler_version: "sc-1.0.0"
- explanation: "EMA(20) resolved via builtin resolver; sample value 18140 used by comparisons."

5) Filter node — instrument selection example
- node_id: filter-9
- timestamp: 2026-06-01T00:00:00+05:30 (selection pass)
- inputs:
  - universe: [NIFTY-50, BANKNIFTY, INFY, TCS, RELIANCE]
  - predicate: optionable AND avg_daily_volume > 10000
- evaluated_result: [NIFTY-50, BANKNIFTY]
- provenance: sourceRefs: ["catalog:market-meta-2026-05-31"], passes: [SymbolResolution, Validation]
- explanation: "Filter selected instruments with avg daily volume > 10k and optionable flag; sample instruments shown."

6) Dependency Hint — shared computation
- node_id: dephint-1
- timestamp: 2026-06-01T10:15:00+05:30
- inputs:
  - producer: ind-ema-20
  - consumers: [cond-7, cond-11]
- evaluated_result: shared=true (suggest DAG reuse)
- provenance: produced by DAGDerivation pass
- explanation: "EMA(20) used by multiple conditions; DAG should deduplicate and compute once per instrument per cadence."

Validator expectations
- Validators should be able to request and display an explainTrace with these conceptual fields for any node in Draft or Version.
- For errors, Validation nodes must include sample inputs demonstrating failure and clear remediation suggestions.

Final note

SC-1_09 provides minimal, synthetic explainTrace exemplars to guide implementers and validators. Traces must preserve provenance and be human-interpretable; exact transport or serialization is an implementation concern handled separately.