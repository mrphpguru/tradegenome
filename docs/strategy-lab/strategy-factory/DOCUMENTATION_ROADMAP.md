# Strategy Library — Documentation Gap Analysis & Roadmap

> **Purpose of this file:** the plan to take the Strategy Library from "architecture designed"
> (00–06, **frozen**) to "an engineer can implement it without asking a single architectural
> question." This is a *roadmap only* — it does not write the missing documents; it specifies them.
>
> **Constraint honored:** 00–06 are treated as frozen. No existing decision is changed. A
> full read of 00–06 surfaced **no contradictions** (the apparent 00 §7 "no new table" vs 04
> `ReferenceBacktest` table is not one — content-in-JSON vs computed-evidence-table are distinct;
> logged in the Glossary spec below).

---

## Part 1 · What exists (frozen baseline)

| # | Doc | Layer | Covers |
|---|---|---|---|
| 00 | Architecture Overview | Vision/context | tiers, bounded context, storage strategy, rejections |
| 01 | Content Model | Domain (content) | `LibraryProfile` schema, genome vocab, promotable aggregate |
| 02 | Execution Capability Model | Domain (execution) | families, providers, resolver, cloners, tiers |
| 03 | Clone Bridge | Domain (write path) | clone action, provenance, hand-off |
| 04 | Seed Catalog | Data/content | launch 12, A→B reference-backtest policy |
| 05 | UX Surfaces | Presentation | index/detail, tier badges, clone affordance |
| 06 | Version 2 Backlog | Roadmap | genome, graph, versioning, editorial, AI, analytics |

**What 00–06 give an implementer:** the *conceptual* model, the DTO *shapes*, the *policies*, and
the *phasing*. **What they do not give:** the concrete persistence contract, the file-by-file class
map, the buildable task sequence, the test plan, the decision records that stop re-litigation, and
the operational runbooks. That is the gap.

---

## Part 2 · Gap analysis

Each missing document, with the four things the brief asks for. **Priority** = implementation-
readiness weight, not importance: *Blocking* (coding cannot responsibly start without it),
*High* (write alongside the first PRs), *Supporting* (write during build).

| Proposed doc | Why it is needed / problem it solves | V1/V2 | Est. size | Depends on | Priority |
|---|---|---|---|---|---|
| **07 Strategy Lifecycle** | 00–06 describe states in prose scattered across docs. An implementer needs one state model: authored → seeded → tier-resolved → cloned → handed off, and how the *library-side* lifecycle differs from the *user-cloned-strategy* lifecycle (which the Lab already owns). Prevents re-inventing status logic. | V1 | S (2–3 pg) | 00, 02, 03 | High |
| **08 Verification Model** | "Verified = clean reference backtest ≥N trades" is stated in 04 but not specified: the exact gate value, recompute triggers (engine version / warehouse window change), staleness handling, display rules, and the invariant that it is never authored. Without this, "Verified" gets implemented inconsistently. | V1 def / Phase-B impl | S (2–3 pg) | 04, 10 | High |
| **09 System Context & Context Map** | No diagram shows the Library context's boundaries and dependencies (Validation, Dataset/warehouse, Execution, Analytics, Workflow, future AI sidecar). Prevents wrong coupling (e.g., bypassing `AnalyticsService`, reading warehouse directly). C4 L1 + L2 in one doc. | V1 | S (2–3 pg) | 00, 02 | High |
| **10 Data Model & Persistence** | **The single biggest gap.** 00–06 give DTO shapes but no concrete schema: the `cloned_from_id` migration DDL, the `reference_backtests` table DDL (columns/indexes/FK), the `metadata_json.library` JSON contract as a validated schema, index strategy for the catalog query, alignment with `DATABASE_DESIGN.md`. An engineer cannot write migrations without this. | V1 | M (4–6 pg) | 01, 03, 04 | **Blocking** |
| **11 Operations & Seeding Runbook** | The Library's real "deployment flow" is house-side ops: `library:seed` and `library:reference-backtest` — how to run them, idempotency guarantees, recompute cadence/triggers, config flags, what to do when the engine version changes. Otherwise the catalog can't be operated or kept fresh. | V1 (seed) / Phase-B (ref) | S–M (3–4 pg) | 04, 08, 10 | Supporting |
| **12 Implementation Blueprint** | The file-by-file map grounded in `CODING_STANDARDS.md`: namespaces, class names, method signatures, the two `CapabilityProvider`s + two `Cloner`s, registry registration in a service provider, `CloneLibraryStrategyAction`, `CatalogQuery`, Livewire components, routes, blade views, policies. This is *the* "build without asking" doc. | V1 | L (8–12 pg) | 00–05, 09, 10 | **Blocking** |
| **13 Build Order** | Decomposes 00 §10 (P1–P5) into PR-sized, dependency-ordered steps, each with acceptance criteria and the tests that gate it. Turns architecture into a work plan. | V1 | M (4–6 pg) | 12, 14 | **Blocking** |
| **14 Testing Strategy** | This repo is test-invariant-heavy (forbidden-vocab guards, ownership scoping, derive-on-read, bcmath truncation). The Library adds new guard surfaces: content lint, tier-resolution unit tests, clone ownership/scoping, reference-backtest determinism, Livewire e2e. Must be specified so CI actually enforces the doctrine. **Not in the reviewer's list — a real gap.** | V1 | M (3–5 pg) | 12, 08 | High |
| **15 ADR Log** | Records the *why* of every contested decision so nobody re-litigates: read-only/ends-at-clone, clone-before-edit, tier-computed-not-stored, reference-backtests-house-computed, performance-is-derived, context-inside-Validation, content-in-JSON-for-V1, block-graph-rejected. One file, numbered records (ADR-001…008). | V1 | M (5–7 pg total) | 00–05 | **Blocking** |
| **16 Governance — NFRs & Review Checklist** | Non-functionals (catalog query cost, resolver cost per card, mobile/responsive per house UX, security = only clone house entries, config flags) + a pre-merge checklist that a reviewer runs (tier computed? clone scoped? no authored numbers? AnalyticsService not bypassed?). Merges the reviewer's "NFR" + "Architecture Review Checklist" (one concern). | V1 | S (2–3 pg) | 09, 12 | Supporting |
| **17 Glossary** | Pins terminology to stop drift: Deployable/Reference/Encyclopedia, ExecutionFamily, CapabilityVerdict, LibraryProfile, house entry, clone, reference backtest, Verified, genome. Includes the content-vs-evidence-table clarification. | V1 | S (1–2 pg) | all | Supporting |
| **18 Open Questions** | Living list of unresolved decisions so they're tracked, not lost: the ≥N verification threshold value, reference-backtest recompute cadence, whether to emit `strategy.cloned_from_library`, encyclopedia "notify me," ReferenceBacktest per-user vs house. Seeds with the items already raised in review. | V1 | S (1–2 pg) | all | Supporting |

### Deltas from the reviewer's example list (07–20)

Senior curation, not rubber-stamp:

- **Merged** the reviewer's *09 System Context* + *10 Context Map* → one **09** (C4 L1+L2; two docs for one concern is overkill at this scale).
- **Consolidated** the five separate ADR files (11–15 in the example) → one **15 ADR Log** with numbered records (lighter for a pre-PMF repo; still one ADR = one record).
- **Merged** the reviewer's *NFR/governance* + *19 Review Checklist* → one **16 Governance**.
- **Added — not in the reviewer's list:** **10 Data Model & Persistence** (the biggest real gap — nobody can write migrations without it), **14 Testing Strategy** (mandatory given this repo's guard culture), **11 Operations & Seeding Runbook** (the Library's actual "deployment flow" — house-side seed/recompute).
- **Kept** 07 Lifecycle, 08 Verification, 17 Glossary, 18 Open Questions as the reviewer had them (renumbered).
- **Dropped** a standalone "diagrams" doc — diagrams live inside 09 (context) and 07 (lifecycle) where they're used, not as an orphan file.

---

## Part 3 · Proposed final documentation tree

```
docs/strategy-lab/strategy-factory/
│
├── README.md                          (index — frozen; add pointers to new docs only)
│
├── ── FROZEN · V1 architecture (00–06) ──
├── 00_STRATEGY_LIBRARY_ARCHITECTURE.md
├── 01_CONTENT_MODEL.md
├── 02_EXECUTION_CAPABILITY_MODEL.md
├── 03_CLONE_BRIDGE.md
├── 04_SEED_CATALOG.md
├── 05_UX_SURFACES.md
├── 06_VERSION_2_BACKLOG.md
│
├── ── TO AUTHOR · implementation-readiness (07–18) ──
├── 07_STRATEGY_LIFECYCLE.md
├── 08_VERIFICATION_MODEL.md
├── 09_SYSTEM_CONTEXT_AND_MAP.md
├── 10_DATA_MODEL_AND_PERSISTENCE.md         ★ blocking
├── 11_OPERATIONS_AND_SEEDING_RUNBOOK.md
├── 12_IMPLEMENTATION_BLUEPRINT.md           ★ blocking
├── 13_BUILD_ORDER.md                        ★ blocking
├── 14_TESTING_STRATEGY.md
├── 15_ADR_LOG.md                            ★ blocking
├── 16_GOVERNANCE_NFR_AND_REVIEW.md
├── 17_GLOSSARY.md
├── 18_OPEN_QUESTIONS.md
│
└── DOCUMENTATION_ROADMAP.md            (this file — planning artifact, not part of the handbook)
```

---

## Part 4 · Per-document specifications

> For each: **Purpose · Audience · Key Sections · Est. Length · Dependencies · Priority.**

### 07 · Strategy Lifecycle
- **Purpose:** one authoritative state model for a library entry, and how it relates to (but does
  not duplicate) the user's cloned-strategy lifecycle the Lab owns.
- **Audience:** backend implementer, UX implementer.
- **Key Sections:** library-entry states (authored → seeded → capability-resolved → {Deployable /
  Reference / Encyclopedia}); the clone event as the boundary; the user-strategy lifecycle
  hand-off (Encoded → Backtested → Forward → Deployed, already in the Lab); a state diagram; what
  is computed vs stored at each state.
- **Length:** S (2–3 pg). **Deps:** 00, 02, 03. **Priority:** High.

### 08 · Verification Model
- **Purpose:** define "Verified" precisely and its recompute lifecycle.
- **Audience:** backend implementer, product.
- **Key Sections:** definition (Deployable + ReferenceBacktest ≥ N trades); the N threshold and
  where it's configured; recompute triggers (engine version change, warehouse window change, seed
  update); staleness/invalidation; display rules (provenance-first, insufficient-sample copy);
  invariants (never authored, never on Reference/Encyclopedia).
- **Length:** S (2–3 pg). **Deps:** 04, 10. **Priority:** High.

### 09 · System Context & Context Map
- **Purpose:** draw the Library context's boundaries and its dependencies to prevent wrong coupling.
- **Audience:** any implementer, reviewer.
- **Key Sections:** C4 L1 system context (trader ↔ Library ↔ Lab); C4 L2 container/context map —
  Library ↔ Validation (StrategyDefinition/Process/Thesis/probes), ↔ Dataset (coverage/warehouse),
  ↔ Execution, ↔ Analytics (consume facade only), ↔ Workflow (clone event), ↔ future AI sidecar;
  integration contracts + anti-corruption notes (e.g., never bypass `AnalyticsService`).
- **Length:** S (2–3 pg). **Deps:** 00, 02. **Priority:** High.

### 10 · Data Model & Persistence   ★ blocking
- **Purpose:** the concrete persistence contract — migrations, schema, indexes, JSON contract.
- **Audience:** backend implementer.
- **Key Sections:** `cloned_from_id` migration DDL (FK, index, ON DELETE SET NULL); `reference_backtests`
  table DDL (columns, indexes, FK, uniqueness); the `metadata_json.library` JSON contract as a
  validated schema (required vs optional, enums, `schema_version`); catalog-query index strategy
  (house scope + tier inputs); alignment with `DATABASE_DESIGN.md` conventions; what is NOT a table
  (content, tier) and why.
- **Length:** M (4–6 pg). **Deps:** 01, 03, 04. **Priority:** Blocking.

### 11 · Operations & Seeding Runbook
- **Purpose:** how to seed and keep the catalog fresh — the Library's house-side "deployment flow."
- **Audience:** operator/owner, backend implementer.
- **Key Sections:** `library:seed` (idempotency, single-writer, reconcile behavior); `library:reference-backtest`
  (when to run, determinism, recompute cadence/triggers); config flags; engine-version-change
  procedure; failure/rollback; scheduling (if any).
- **Length:** S–M (3–4 pg). **Deps:** 04, 08, 10. **Priority:** Supporting.

### 12 · Implementation Blueprint   ★ blocking
- **Purpose:** the file-by-file build map so implementation needs no architectural guesswork.
- **Audience:** backend + Livewire implementer.
- **Key Sections:** namespace tree under `app/Domain/Validation/Library/` + `app/Livewire/Library/`;
  class-by-class specs with method signatures (`ExecutionFamily`, `CapabilityProvider` ×2,
  `CapabilityProviderRegistry`, `CapabilityResolver`, `StrategyCloner` ×2, `ClonerRegistry`,
  `CloneLibraryStrategyAction`, `CatalogQuery`, `LibraryProfile` DTO, `CapabilityVerdict`,
  `LibraryTier`); service-provider registrations; routes; Livewire components + blade contracts;
  policy/authorization; reuse map (DefinitionToDraft, narrators, probes, StrategyThesis::record).
- **Length:** L (8–12 pg). **Deps:** 00–05, 09, 10. **Priority:** Blocking.

### 13 · Build Order   ★ blocking
- **Purpose:** the dependency-ordered, PR-sized task sequence with acceptance criteria.
- **Audience:** implementer, PM.
- **Key Sections:** P1 catalog-read → P2 clone bridge → P3 content render → P4 reference backtests →
  P5 family expansion, each decomposed into steps; per-step acceptance criteria + gating tests;
  the `StrategyLabHome`→`CapabilityResolver` refactor placement; what ships behind a flag.
- **Length:** M (4–6 pg). **Deps:** 12, 14. **Priority:** Blocking.

### 14 · Testing Strategy
- **Purpose:** specify the tests that enforce the doctrine so CI is the guardrail.
- **Audience:** implementer, reviewer.
- **Key Sections:** test rings (unit: resolver/verdict/genome-vocab; integration: clone
  ownership+provenance, catalog query, reference-backtest determinism; Livewire e2e: index/detail/
  clone); the content forbidden-vocabulary guard (extend existing pattern); ownership-scoping tests;
  fixtures/seeds; the ≥N-trade gate test; what must fail CI.
- **Length:** M (3–5 pg). **Deps:** 12, 08. **Priority:** High.

### 15 · ADR Log   ★ blocking
- **Purpose:** immutable decision records so settled calls aren't reopened.
- **Audience:** all, especially future contributors.
- **Key Sections (one record each, context/decision/consequences):** ADR-001 read-only Library
  (ends at Clone); ADR-002 clone-before-edit; ADR-003 tier computed-not-stored via resolver;
  ADR-004 reference backtests house-computed (A→B); ADR-005 performance is derived, never authored;
  ADR-006 Library inside Validation context; ADR-007 content in `metadata_json` for V1;
  ADR-008 block-graph rejected (StrategyProcess is the composer).
- **Length:** M (5–7 pg total). **Deps:** 00–05. **Priority:** Blocking.

### 16 · Governance — NFRs & Review Checklist
- **Purpose:** non-functional bar + a pre-merge gate a reviewer can run.
- **Audience:** reviewer, implementer.
- **Key Sections:** NFRs (catalog query cost at ~330 entries, resolver cost per card, mobile/
  responsive per house UX, security = only house entries cloneable, config flags); the review
  checklist (tier computed? clone scoped to user? no authored numbers? AnalyticsService not
  bypassed? single-root Livewire? forbidden-vocab clean?).
- **Length:** S (2–3 pg). **Deps:** 09, 12. **Priority:** Supporting.

### 17 · Glossary
- **Purpose:** fix the vocabulary; kill terminology drift.
- **Audience:** all.
- **Key Sections:** term definitions (tiers, ExecutionFamily, CapabilityVerdict, LibraryProfile,
  house entry, clone, reference backtest, Verified, genome, promotable aggregate); the
  content-table vs evidence-table clarification (00 §7 vs 04).
- **Length:** S (1–2 pg). **Deps:** all. **Priority:** Supporting.

### 18 · Open Questions
- **Purpose:** track unresolved decisions so they surface, not vanish.
- **Audience:** owner, architect.
- **Key Sections (seeded):** the ≥N verification threshold value; reference-backtest recompute
  cadence; emit `strategy.cloned_from_library` event? (recommended); encyclopedia "notify me";
  confirm ReferenceBacktest is house-shared not per-user; when to promote content to its own table
  (V2 trigger). Each with owner + status.
- **Length:** S (1–2 pg). **Deps:** all. **Priority:** Supporting.

---

## Part 5 · Recommended authoring order

Write in dependency order, front-loading the four **Blocking** docs so implementation can start the
moment they land:

1. **15 ADR Log** — cheapest, settles the "why," unblocks everything (no deps).
2. **10 Data Model & Persistence** — the schema every later doc references.
3. **09 System Context & Context Map** — fixes boundaries before class design.
4. **12 Implementation Blueprint** — the file map (needs 09, 10).
5. **07 Lifecycle** + **08 Verification** — state + evidence semantics (parallelizable).
6. **14 Testing Strategy** — pairs with the Blueprint.
7. **13 Build Order** — sequences everything above into PRs.
8. **11 Operations**, **16 Governance**, **17 Glossary**, **18 Open Questions** — supporting, write during build.

**Definition of done for the handbook:** an engineer can, from 00–18 alone, create every migration,
class, route, component, and test for P1–P4 without a single architectural question. When that is
true, the objective — *complete architecture, not more documentation* — is met.

## Part 6 · Estimated total

12 new docs · ~45–60 pages · 4 Blocking (write first, ~1 focused pass) + 8 High/Supporting. All V1
except the Phase-B sections of 08/11 (reference backtests), which document a V1-designed / later-
implemented capability. No V2 architecture doc is needed here — 06 already owns that.
