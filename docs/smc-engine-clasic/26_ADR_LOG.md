# 26 · Architecture Decision Log

## 1 · Purpose

An append-only record of the load-bearing architecture decisions and *why* they were made, so future
maintainers understand the reasoning and do not silently reverse it.

## 2 · Why this exists

A frozen architecture is only durable if its rationale is captured. ADRs prevent re-litigation and
make deliberate reversal (with new context) explicit rather than accidental.

## 3 · What belongs here

One entry per decision: context, decision, alternatives rejected, consequences. Append-only.

---

**ADR-001 · Facts, not indicators.** The platform stores immutable structure *facts*, not chart
drawings. Rejected: a client/indicator that redraws structure. Consequence: chart == backtest ==
Coach; no repainting. (`00`, `03`)

**ADR-002 · Detection ≠ interpretation, joined only by the store.** Detectors know no consumer;
consumers read only facts. Rejected: detectors emitting signals. Consequence: methodology-neutral
reuse; test-guarded boundary. (`02`)

**ADR-003 · Two clocks (`formed_at` vs `confirmed_at`).** Every fact records where it sits and when it
became knowable. Rejected: single timestamp. Consequence: no-look-ahead is enforceable centrally.
(`03`, `07`)

**ADR-004 · Event-sourced immutability; state is a projection.** Lifecycle transitions (mitigation,
fill, sweep) are new facts; no mutable flags. Rejected: a `mitigated` boolean. Consequence: backtest
honesty, auditability, reproducibility. (`05`)

**ADR-005 · Deterministic content-hash ids.** `fact_id` hashes the identifying tuple incl. versions.
Rejected: sequential/random ids. Consequence: idempotent writes, safe rebuilds, version coexistence.
(`03`, `14`)

**ADR-006 · Query engine owns no-look-ahead, once.** The single read door filters `confirmed_at ≤
as_of`. Rejected: each consumer filtering. Consequence: honesty by construction for all consumers.
(`07`)

**ADR-007 · Methodologies are Lenses, not detectors.** SMC/ICT/Wyckoff interpret shared facts.
Rejected: per-methodology detection. Consequence: a new methodology is one registration. (`08`)

**ADR-008 · Playbooks are the trader-facing unit.** Named patterns compose facts; users don't
assemble primitives. Rejected: exposing raw facts to users. Consequence: the marketplace/teaching
unit. (`32`)

**ADR-009 · UTQL is the north-star, built incrementally.** One federated query surface across engines;
`07` is provider #1. Rejected: consumers querying each engine directly. Consequence: engine-agnostic
strategies; honesty enforced at federation. (`30`, `24`)

**ADR-010 · Shared Fact Substrate is a spec + one implementation first.** Do not build a multi-engine
framework before a second engine (MSC) adopts it. Rejected: upfront generalization. Consequence: no
premature abstraction; MSC validates the contract. (`24`)

**ADR-011 · 10-year design, Year-1 build.** Every doc separates MVP / Phase 2 / Future; abstractions
that can be added later without changing today's architecture are documented as Future only.
Consequence: elegant, not academically perfect. (todo.md philosophy)

**ADR-012 · Reuse the existing spine.** Templates = Library entries; deploy = the shipped clone→lab→
backtest→forward flow; stats = the reference-backtest pattern; Knowledge builds on Learning Assets.
Rejected: new deploy/marketplace machinery. Consequence: ecosystem is connective tissue, not a rewrite.
(`29`, `33`, `34`)

## 4 · What does NOT belong here

Design detail (lives in the owning doc) or transient implementation notes.

## 5–9

MVP: keep ADR-001…012 current. Future evolution: append as decisions land. Dependencies: all docs.
Risks: silent reversal — mitigated by requiring an ADR to change a frozen decision. Acceptance: every
load-bearing decision has an ADR; reversals are new ADRs, never edits.
