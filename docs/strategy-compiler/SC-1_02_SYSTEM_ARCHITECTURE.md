SC-1_02_SYSTEM_ARCHITECTURE — Strategy Compiler (full)

Purpose

Define how trader intent flows from capture to canonical Strategy Version; specify major subsystems, ownership, data flows, the compiler boundary, and where AI may operate. This is an architecture-first document: design a compiler, not an AI system.

Executive summary

The Strategy Compiler is the translator and guardian between human intent and executable strategy. It accepts user input, extracts and formalises rules, validates them, and produces an immutable, versioned Canonical Strategy that all downstream systems consume. The compiler preserves intent, is deterministic after compilation, and never changes an approved Strategy Version.

Architectural goals & constraints

- Conform to the Doctrine (SC-1_00_DOCTRINE): trader ownership, preserve intent, deterministic compilation.
- Compiler is a design-time system; runtime execution decisions must remain outside the compiler.
- All artifacts must be auditable and provenance-rich.
- Backwards compatibility: schema versioning must avoid mutating historical versions.

Major subsystems — responsibilities, owned data, interfaces

1. Input Layer
- Responsibilities: collect trader input (forms, templates, free-text), normalise units/timezones, run lightweight syntactic checks.
- Owned data: raw_input (payload, source, user_id, timestamps).
- Interfaces: submitInput(raw_input) → draft_id; previewSyntax(input_id) → syntaxHints.
- Notes: this layer is shallow — avoid heavy NLP here; pass rich context to the Compiler.

2. Strategy Compiler (bounded subsystem)
The compiler is the only system that may read raw intent and write a Draft. Internals:
  a. Intent Extraction
   - Map free-text & structured inputs → Intent Model (tokens, predicates, operands).
   - Output: intent_tokens, confidence_scores, canonical units.
  b. Rule Extraction
   - Convert Intent Model → formal rule objects (expressions, comparison operators, time windows, aggregation primitives).
   - Output: rule_ir (intermediate representation).
  c. Validation Engine
   - Syntactic: missing parameters, type mismatches.
   - Semantic: contradictory rules, invalid windows, impossible parameters.
   - Feasibility: sample-size / data-availability checks via AnalyticsService hooks (non-mutating reads).
   - Output: validation_findings (errors/warnings, severity, fix-suggestions).
  d. Strategy Draft assembly
   - Package rule_ir + metadata → Draft payload (with provenance: input_id, compiler_version, extraction_logs).
  e. Explanation & Trace
   - Human-readable mapping: which tokens produced which rules; confidence and suggestions.
  f. Builder Population
   - Produce UI-ready primitives for the Visual Builder (form fragments, operand pickers).
- Owned data (transient): draft (mutable until approval), extraction logs, validation artifacts.
- Interfaces: proposeDraft(user_id, input_id) → draft_id; getDraft(draft_id); updateDraft(draft_id, edits); explainDraft(draft_id).
- Invariants: compiler_version required on every draft; deterministic output for same inputs + compiler_version.

3. Visual Builder
- Responsibilities: render Draft, surface validation findings, enable edits, show provenance and diff between versions.
- Owned data: UI edit buffer (unsaved), presentation DTOs.
- Interfaces: loadDraft(draft_id), saveEdits(draft_id, edits) → updates draft, requestRecompile(draft_id).
- Notes: Visual Builder is the human edit loop; it must call compiler APIs to recompile updated drafts.

4. Trader Approval
- Responsibilities: explicit user action to convert Draft → Strategy Version; record authorization metadata.
- Owned data: approval records (who, when, notes), finalization lock.
- Interfaces: authorizeDraft(draft_id, user_id) → version_id.
- Invariants: authorization is required for persistence as Strategy Version; approval binds the canonical payload immutably.

5. Strategy Version (Strategy Domain)
- Responsibilities: persist canonical, versioned strategy artifacts; provide read APIs for execution and analytics.
- Owned data: canonical_payload (immutable), version metadata, provenance (draft_id, input_id, compiler_version, author_id, approved_at).
- Interfaces: fetchVersion(version_id), listVersions(user_id), getExecutionSchema(version_id).
- Contract: consumers must treat Version as authoritative; no in-place mutation permitted.

6. Consumers
- Backtester, Forward-Test runner, Strategy Engine, Deployment, Analytics.
- Responsibilities: deterministic consumption of canonical payload; record execution metadata (which version, compiler version, runtime params).
- Interfaces: runVersion(version_id, runContext).
- Contract: never request the compiler to reinterpret natural language at runtime.

Data flows & ownership

- Raw input → Draft: Input Layer collects raw_input (user-scoped) and calls Compiler.proposeDraft(). Compiler owns the draft while editable.
- Draft → Version: After trader approval, an authorize step persists the canonical payload in the Strategy Domain; ownership transfers to Strategy Version domain (immutable).
- Provenance flow: every artifact carries input_id, draft_id, compiler_version, user_id, timestamps, and extraction confidence.
- Read-only downstream: Consumers read Strategy Version; any derived artifacts (backtest runs) record version_id + compiler_version.

Compiler boundary & contractual surface

- Boundary: the visible Compiler contract is defined by its APIs (proposeDraft, getDraft, explainDraft, authorizeDraft) and by the canonical Strategy schema produced on authorization.
- The compiler may mutate a Draft but may never mutate an approved Strategy Version.
- The canonical Strategy JSON schema is the agreed contract for downstream consumers; schema changes must be versioned and backward-compatible via adapters.

AI policy — allowed and forbidden uses

Allowed (design-time helpers):
- Intent Extraction (generate tokens / confidence estimates).
- Suggest clarifications and candidate normalisations.
- Produce explanation text and mapping traces.
- Offer optional fix-suggestions as explicit, labelled recommendations.

Forbidden (runtime or silent changes):
- No runtime AI decision-making altering execution logic.
- No AI auto-approval or silent parameter tuning.
- No hidden optimisation that changes trader intent without explicit consent.

Governance rules:
- Any AI-produced change must be surfaced as a suggested Draft with provenance and an opt-in path to accept.
- AI outputs must be labelled with model id, prompt hash, and timestamp for audit.

Validation: placement and responsibilities

- Validation is layered:
  - Input Layer: lightweight syntactic checks.
  - Compiler/Validation Engine: semantic validation using internal rules; feasibility via AnalyticsService reads.
  - Visual Builder: renders validation findings and drive-for-resolve.
- Validation artifacts are stored with the Draft and included in explainTrace for auditing.

Determinism & reproducibility

- Deterministic compilation: same raw_input + compiler_version → same Draft payload and extraction logs.
- Compiler must publish compiler_version and include it in Draft/Version metadata.
- Backtest and deployment must record compiler_version to reproduce results.
- Upgrades: new compiler versions produce new drafts/versions; historical versions remain immutable.

Security, tenancy, and operational concerns

- Multi-tenant scoping: all artifacts scoped by user_id; authorization enforced.
- Secrets: compiler must not handle broker credentials.
- Logging retention: extraction logs, validation artifacts, and explainTraces retained per retention policy for audits.
- Testing: unit tests for extraction/rule-extraction; integration tests asserting replay-invariance; property tests for determinism.

Answers to the eight architectural questions

1. Major subsystems: Input Layer, Strategy Compiler (with subcomponents), Visual Builder, Trader Approval, Strategy Version domain, Consumers.
2. Owned data: outlined per subsystem above.
3. Data flows: raw_input → draft → approved version → consumers; provenance accompanies artifacts.
4. Who owns the Draft? Compiler while draft; Strategy Domain after approval.
5. Where validation occur? Input Layer + Compiler Validation Engine + Analytics hooks; Visual Builder surfaces results.
6. Where is AI allowed? Design-time only; see AI policy.
7. Compiler boundary? Compiler may read raw intent and write Drafts; it must not mutate approved Versions.
8. Where does the Strategy domain begin? At the authorization step when Draft becomes an immutable Strategy Version.

Operations & lifecycle

- Compiler upgrades: embed compiler_version; provide migration/adaptation guidance for consumers.
- Auditability: require extraction logs, validation artifacts, explainTrace retention.
- Monitoring: health metrics for compiler latency, recompile error rates, and draft->version conversion rate.

Next steps

- Expand each subsystem into sequence diagrams and API contracts.
- Author SC-1_03_COMPILER_PIPELINE.md describing transformations with examples.
- Define SC-1_04_CANONICAL_SCHEMA.md with the canonical Strategy schema and versioning rules.

Appendix: glossary
- Draft, Strategy Version, Intent Token, Rule IR, Compiler Version, ExplainTrace

--

Document provenance: drafted per SC-1_00_DOCTRINE and SC-1_01_PRODUCT_VISION.