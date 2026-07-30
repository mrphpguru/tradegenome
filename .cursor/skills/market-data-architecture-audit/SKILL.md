# Market Data Architecture Audit Skill

## Purpose

Run a Staff-Architect level audit for TradeGenome market-data architecture by reconciling:

- `docs/api-work/*` (design + decisions)
- current source code and schedules

Output an implementation-truth report:

- what is implemented
- what is partial
- what is docs-only
- what is missing
- risks, debt, and next milestone

## Scope

Primary scope:

- `docs/api-work/README.md`
- `docs/api-work/PLATFORM_ARCHITECTURE.md`
- `docs/api-work/P1_PLAN.md`
- `docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md`
- `docs/api-work/00_GOALS.md`

Then include all remaining docs under `docs/api-work/` for reconciliation context.

Code scope:

- `routes/console.php`
- `app/Domain/MarketData/**`
- `app/Domain/Dataset/**`
- `app/Console/Commands/**` related to market data
- `database/migrations/**` related to market data identity/acquisition/quality
- `sidecar/**` (only where market-data ingestion flow is relevant)

## Required Process

1. **Read docs first, no coding**
   - Extract frozen decisions, current phase, accepted architecture, and deferred items.
2. **Build architecture map**
   - Identity plane
   - Acquisition plane
   - Storage plane
   - Quality plane
   - Consumption layer
3. **Verify in code**
   - Prove each claim with concrete files/classes/commands/tables.
4. **Classify each major capability**
   - Implemented
   - Partially implemented
   - Docs-only
   - Missing
5. **Surface architectural mismatches**
   - Example: canonical identity rules vs actual DB keys
   - Example: UTC policy vs read-path usage
   - Example: planned failover/certification vs operational reality
6. **Produce recommendation**
   - Single next milestone with rationale and sequencing.

## Non-Negotiables

- Do **not** write feature code during audit.
- Do **not** assume docs are current truth without code evidence.
- Prefer additive, low-risk migration sequencing.
- Respect repository invariants (single-tenant scope, analytics read-only rules, etc.).
- Keep conclusions decision-ready for CTO-level review.

## Output Format

Always output these sections:

1. Executive summary
2. Architecture diagram (text)
3. Completed components
4. In-progress components
5. Missing components
6. Technical debt
7. Risks
8. Recommended next milestone
9. Docs vs code matrix (implemented / partial / docs-only / missing)
10. Implementation Roadmap

## Mandatory Additions (owner-requested)

In every audit run, also include:

- Architectural inconsistencies
- Missing implementation steps
- Verification of Indian Global Identity Plane implementation correctness
- Exact completion percentage for Phase 1 (state the scoring method and denominator)
- Single highest-priority next milestone
- Ordered implementation tasks for that milestone
- Decisions that must be made before coding begins

## Section 10 · Implementation Roadmap (required template)

After the audit, always produce:

- Immediate next milestone
- Prerequisites
- Estimated effort
- Ordered task list
- Expected deliverables
- Acceptance criteria

Then provide a ticket-ready **execution checklist** (read-only planning), including:

- Task id/title
- Dependency order
- Done definition

Do not implement tasks.

## Definition of Done

Audit is complete only when:

- every critical claim references concrete code artifacts, and
- next milestone is specific enough to execute without reopening architecture, and
- Section 10 + execution checklist are present and complete.
