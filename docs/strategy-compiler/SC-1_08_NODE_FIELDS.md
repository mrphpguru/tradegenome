SC-1_08_NODE_FIELDS — Conceptual Node Field Reference (Guidance only)

Purpose

Provide a conceptual reference of recommended field names and their semantic role for each canonical node type documented in SC-1_07. This is explicitly implementation-agnostic: it describes field concepts and their intent (required vs optional, single vs list, semantics), not JSON, DB schema, DTOs, or code.

Guidelines

- Field descriptions must remain abstract: describe purpose, cardinality, mutability, and how provenance/validation attach.
- Do NOT prescribe data types beyond high-level categories (string, numeric, boolean, timestamp, reference, list, map).
- Do NOT provide JSON examples or field ordering.
- Annotate whether field is persisted in Draft vs Version vs Canonical payload and provenance rules.

Per-node field guidance (high level)

Strategy (root)
- id (reference): canonical identifier for references in Draft/Version lifecycle; immutable when part of a Version.
- title (string): human title; presentation only.
- description (string): human description; presentation only.
- author (reference): user id/email; provenance.
- created_at/updated_at (timestamps): audit.
- source_refs (list of references): origin artifacts (uploads, text, PineScript) used to build Draft.
- sections (list): container for Entry/Exit/Risk/Position/Filter/Session nodes.
- metadata (map): presentation-only key/value pairs; not executable.

Entry
- id (reference): local id within Strategy; stable in Version.
- name (string): user-friendly name/label.
- conditions (list): Condition nodes composing the entry logic.
- trigger (reference): Trigger node or reference.
- position (reference): Position node or inline sizing expressions.
- filters (list): Filter nodes that further restrict instruments.
- annotations (list): Annotation nodes.
- provenance (map): sourceRefs, compiler_version, last_editor.

Exit
- id, name, conditions, trigger, position/scale_rules, annotations, provenance.
- target_entries (list of references): explicit linkage to Entry ids when exit targets a specific entry.

Position
- id, name
- sizing_mode (string): e.g., fixed, percent, formula
- sizing_expression (expression node or reference): conceptual formula
- layering_rules (list): optional layering descriptors
- reentry_limits (map): max reentries, cooldown
- provenance

Risk
- id, name
- risk_type (string): stop-loss, max-drawdown, per-trade-risk
- constraint_expression (expression): numeric threshold or boolean condition
- enforcement (string): hard|soft (semantic only — lowering must map to enforcement mechanism)
- provenance

Session
- id, name
- timezone (string): canonical tz
- windows (list): human-friendly windows (start/end or named sessions)
- recurrence (string): optional schedule descriptor
- provenance

Filter
- id, name
- instrument_selector (expression/reference): conceptual filter
- sample_example (list): sample instruments matching filter (explainability aid)
- provenance

Action
- id, kind (string): OpenPosition|ClosePosition|ScaleUp|ScaleDown
- parameters (map): conceptual parameters (target position, quantity formula)
- target (reference): position/entry id
- provenance

Trigger
- id, kind (string): onBarClose|onTick|onSignal|schedule
- cadence (string): bar size or tick
- parameters (map): timing parameters
- provenance

Condition
- id
- expression (Expression node reference)
- short_description (string): plain-language summary for UI
- sample_evaluations (list): small set of {timestamp,value,result} for explainTrace
- provenance

Comparison / LogicalOperator / Aggregation / Window (Expression primitives)
- id
- operator (string): e.g., '>', 'AND', 'AVG'
- operands (list): expression references or literals
- window_spec (for aggregation/window): human-friendly spec (e.g., 3 x 5m)
- fallback_policy (string): behaviour for insufficient data (e.g., treat as false|defer)
- provenance

IndicatorReference
- id
- indicator_name (string): canonical name (EMA, RSI)
- parameters (map): conceptual params (periods, source)
- cache_hint (string): suggestion that this may be deduplicated in DAG
- provenance

MarketReference
- id
- selector (string/map): conceptual market selector (symbol, family, qualifiers)
- resolved_sample (list): sample concrete instruments for explainability
- provenance

Symbol/VariableReference
- id
- name (string)
- scope (string): local|strategy|account
- mutability (string): constant|parameter|runtime
- resolved_value_hint (optional): last-known resolved value for explainability
- provenance

Annotation / Validation / Provenance nodes
- message (string)
- severity (for Validation): error|warning|info
- validator_id (for Validation)
- examples (list): example data refs for explainTrace
- source_refs
- timestamp, author

Dependency Hint
- source_node (reference)
- target_node (reference)
- hint_kind (string): shared_computation|ordering_hint
- cost_estimate (optional): conceptual cost measure for optimizer
- provenance

Persistence guidance
- Draft: full AST + Annotations + Validation nodes + editable provenance.
- Version: immutable snapshot of AST nodes, core provenance, Validation summaries; Annotations may be retained in metadata only.
- Canonical payload: minimal executable subset produced by Lowering; includes provenance and explainTrace references but excludes presentational Annotations.

Final note

SC-1_08 stays intentionally high-level. It provides implementers with field semantics and persistence expectations without prescribing data shapes or code. Concrete field types, JSON payloads, and DB schemas remain a separate engineering task and must conform to the semantics and invariants captured here.