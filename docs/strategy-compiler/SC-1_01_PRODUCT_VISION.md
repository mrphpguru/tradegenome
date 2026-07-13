SC-1_01_PRODUCT_VISION — Strategy Compiler

Read SC-1_00_DOCTRINE.md before editing. All statements in this document must conform to the doctrine.

1. Vision Statement

The Strategy Compiler is the front door to TradeGenome's Strategy Factory: a durable, user-owned system that converts trader intent into a canonical, auditable, and executable strategy representation. It empowers traders to publish versioned strategies they can backtest, forward-test, and deploy with confidence.

The Strategy Compiler transforms logical trading ideas into executable strategy models while preserving trader intent.

2. Mission

Help traders precisely express what they intend to trade, validate that intent against historical and live data, and produce a single canonical strategy artifact that drives execution and analytics — without generating or prescribing trading ideas.



3. Problem Statement

Traders suffer from fragmented tooling: free-text notes, ad-hoc rules, and brittle spreadsheets that do not translate reliably into executable strategies. This leads to configuration drift, unreproducible results, and accidental strategy changes when moving from design to execution.

4. The Strategy Compiler Solution

The Compiler provides a deliberate, auditable path from human intent to executable strategy:
- capture intent in expressive but structured authoring flows;
- validate and surface ambiguities or contradictions for trader resolution;
- produce a Canonical Strategy that is the sole executable representation across the system;
- require explicit trader authorization for any Strategy Version published for execution.

5. What is the Strategy Compiler?

A product-layer service that: accepts trader input (natural language or guided UI), extracts and formalises intent, validates semantic and operational correctness, and emits a deterministic Canonical Strategy. It is a translator and guardrail — not a generator of trading ideas.

"The compiler gives traders the ability to convert any logical trading idea into an executable strategy model."

6. Product Responsibilities

- Translate trader intent into a canonical, versioned Strategy Draft.
- Surface validation warnings, ambiguities, and recommended actions for the trader to accept or reject.
- Preserve trader intent; any suggested transformation must be opt-in and produce a new version when accepted.
- Produce deterministic output suitable for backtest, forward-test, deployment, and analytics.
- Provide clear provenance: who authored, who approved, and which draft maps to which version.

7. Product Non-Responsibilities

- The Compiler will not create trading ideas or recommend blind optimisations.
- It will not authorize, approve, or auto-publish strategies for execution without explicit trader action.
- It will not perform runtime AI interpretation that can change execution logic after compilation.

8. Product Principles

- Trader ownership: strategies are owned and authorized by the trader.
- Single source of truth: the Canonical Strategy is authoritative for all downstream consumers.
- Determinism: compilation yields reproducible execution semantics.
- Transparency: every transformation, warning, or suggestion is visible and requires consent to take effect.
- Minimal surprise: never change intent silently; the system should fail explicitly and explain why.

9. Success Criteria

Short-term (ship):
- Authoring flow that produces a Canonical Strategy Draft and a clear approve/publish step.
- Validation engine that detects syntactic and semantic ambiguities and surfaces them for resolution.
- Canonical Strategy consumed by a backtest runner with identical behaviour to forward-test and deployment in a small sample of strategies.

Medium-term (adoption):
- Traders create and publish versioned strategies; forward-test outcomes are traceable to the canonical artifact.
- Reduction in support incidents caused by ambiguous strategy definitions.

Long-term (trust):
- Traders rely on the Compiler for auditability and reproducibility; the canonical artifact is accepted as the single ground truth across the product.

10. Long-Term Vision

A composable Strategy Factory where traders author robust, versioned strategies that flow seamlessly into backtests, forward-tests, automated deployment pipes, and analytics — with the Compiler guaranteeing intent preservation, determinism, and clear provenance. The Compiler remains a translator and guardian: it amplifies trader agency without replacing it.

—

Target Users

- Active retail traders who iterate on rules and need reproducible execution.
- Aspiring traders who require structured authoring to validate ideas before risking capital.
- Semi-professional traders who need versioned, auditable strategies for deployment.
- Trading educators and coaches who want a stable, teachable compiler for strategy pedagogy.

Design Philosophy

- Clear separation: authoring, compilation, and execution are distinct concerns.
- Fail-fast validation: surface ambiguities immediately so the trader resolves them explicitly.
- Conservatism: prefer explicit trader choices over automated repairs or opaque fixes.
- Provenance and auditability: every strategy version carries who authored and who approved it.

The Strategy Factory Workflow — Describe → Build → Validate → Backtest → Forward Test → Deploy → Improve

This sequence is the platform-level workflow that the Strategy Compiler participates in; it is not exclusive to the compiler.

1. Describe: the trader captures intent (natural language, templates, or UI).
2. Build: the Compiler extracts intent and produces a Strategy Draft (canonical candidate).
3. Validate: the system detects contradictions, missing parameters, or ambiguities; the trader resolves them.
4. Backtest: the Canonical Strategy is run deterministically against historical data.
5. Forward Test: run in paper/live-without-money to verify behaviour in real-time.
6. Deploy: trader authorizes the Strategy Version for execution or automation.
7. Improve: iterate by editing, producing new drafts and versions; analytics trace outcomes to the canonical artifact.

Position Within TradeGenome

TradeGenome Platform

├── Strategy Compiler
│
├── Strategy Management
│
├── Strategy Engine
│
├── Backtesting
│
├── Forward Testing
│
├── Deployment
│
└── Analytics

The Strategy Compiler is responsible only for transforming trader intent into a validated Strategy Draft. It does not own execution, analytics, deployment, or optimisation responsibilities — those belong to their respective domains. This bounded-context separation ensures the compiler remains a translator and guardian, not a runtime decision engine.

Expanded Non-Responsibilities

- The Compiler will not auto-generate trading ideas, perform undisclosed optimisations, or auto-tune parameters without explicit opt-in.
- The Compiler will not infer intent silently or rewrite trader-specified rules.
- The Compiler will not become an execution-time decision engine that queries AI to alter behaviour at runtime.

Out of Scope (Version 1)

- Runtime AI adaptations that change execution logic post-compilation.
- Full backtesting engine internals, deployment pipelines, or broker integrations — these are separate implementation documents.
- Strategy marketplace or sharing flows; focus is single-trader ownership and auditability.

Notes

Avoid implementation detail in future SC-1 documents. Implementation and engineering specifics (validation engines, prompts, language models, JSON schemas) belong in SC-1_xx implementation documents that must also conform to the doctrine.
