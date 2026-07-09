# 15 · ADR Log — Strategy Library

> Architecture Decision Records. Each record is **immutable once Accepted** — to reverse one, add a
> new ADR that supersedes it (never edit history). These pin the *why* behind every contested V1
> decision so they are not re-litigated during implementation. Format: Status · Context · Decision ·
> Consequences · Alternatives rejected.
>
> Scope: the frozen architecture in 00–06. Nothing here introduces a new decision; each ADR
> *records* one already made in 00–06 so an implementer sees the reasoning in one place.

| ADR | Title | Status |
|---|---|---|
| 001 | Library is read-only and ends at Clone | Accepted |
| 002 | Clone-before-edit (house entries are never edited in place) | Accepted |
| 003 | Tier is computed by a Capability Resolver, never stored | Accepted |
| 004 | Reference backtests are house-computed by the real engine (A→B) | Accepted |
| 005 | Performance is derived, never authored | Accepted |
| 006 | Library lives inside the Validation bounded context | Accepted |
| 007 | Content lives in `metadata_json.library` for V1 (no new content table) | Accepted |
| 008 | The block-graph "reusable building blocks" engine is rejected | Accepted |

---

## ADR-001 · Library is read-only and ends at Clone

**Status:** Accepted (2026-07-03)

**Context.** The brief frames the Library as a discovery/learning surface ("which proven strategy
would you like to start from?"), explicitly noting *"everything ends once the user clicks Clone."*
There is a live authoring/backtest/forward/deploy stack (Strategy Lab). A Library that also ran
backtests or hosted deployments would duplicate that stack and blur ownership.

**Decision.** The Library is a **read-only catalog** plus exactly one write action (Clone). It does
not run backtests, forward tests, or deployments; it does not edit strategies. All post-Clone work
happens in the existing Strategy Lab, to which Clone redirects.

**Consequences.**
- The Library surface (`StrategyLibraryIndex`, `StrategyLibraryDetail`) is read-only except the
  Clone button.
- No new execution/deployment code enters this context.
- The seam to the Lab is a redirect (03 §5), not an embedded engine.
- Reference backtests (ADR-004) are *house-side ops*, not a user-facing run button — no conflict
  with this ADR.

**Alternatives rejected.** (a) Library with an inline "try backtest" — duplicates the Lab, invites
divergence. (b) Library as the new home for authoring — contradicts the brief and orphans the Lab.

---

## ADR-002 · Clone-before-edit

**Status:** Accepted (2026-07-03)

**Context.** House catalog entries (`created_by = null`) are shared and curated. If a trader could
edit one in place, they would mutate shared content and lose the provenance link to the researched
original.

**Decision.** A trader never edits a house entry. Clone deep-copies it into a **user-owned**
`StrategyDefinition` (`created_by = user`), stamps `cloned_from_id`, and drops the trader into the
Lab on the *copy*. The house original is immutable to users.

**Consequences.**
- `CloneLibraryStrategyAction` is the only bridge from catalog → editable strategy (03).
- Provenance (`cloned_from_id`, ADR/Data-Model) is always set on a clone.
- Re-cloning is allowed and yields independent copies (03 §6); no shared mutable state.
- The house entry can be retired without affecting existing clones (`ON DELETE SET NULL`).

**Alternatives rejected.** (a) Copy-on-write proxies — complexity with no benefit at this scale.
(b) Editing house entries with per-user overlays — a versioning/branching system the product does
not need in V1 (deferred to 06).

---

## ADR-003 · Tier is computed by a Capability Resolver, never stored

**Status:** Accepted (2026-07-03)

**Context.** Whether a strategy is runnable depends on (a) whether an engine can express its family
and (b) whether warehouse data exists — both of which change over time as engines and data grow.
A stored tier would go stale and could falsely advertise "Deployable."

**Decision.** `LibraryTier` (Deployable / Reference / Encyclopedia) is **computed on every read** by
`CapabilityResolver`, composing a per-family `CapabilityProvider` verdict with
`StrategyCoverageProbe`. No `tier` column exists. Adding a family provider promotes every matching
entry automatically (02 §4.1).

**Consequences.**
- Zero migration/re-seed when an engine or the warehouse changes — the catalog row is unchanged.
- The Library and the Lab must share the *same* resolver so they never disagree; `StrategyLabHome`'s
  inline `expressible && coverage` logic migrates onto `CapabilityResolver` (02 §8, Build Order).
- Resolution cost is paid per card/read — an NFR (16) with a small, bounded cost (two pure checks +
  one coverage probe).

**Alternatives rejected.** (a) Stored tier updated by a job — stale-data risk, extra machinery.
(b) Tier authored in the seed — the exact "unearned claim" this codebase forbids.

---

## ADR-004 · Reference backtests are house-computed by the real engine (A→B)

**Status:** Accepted (2026-07-03)

**Context.** The brief's mock cards show performance numbers. The entire TradeGenome doctrine forbids
unearned/curated metrics. Yet a Strategy Library with *no* evidence of how strategies behaved is weak.

**Decision.** Launch with **A** (descriptive only — no numbers). Fast-follow **B**: the house runs
each Deployable entry through the **existing backtest engine against the real warehouse** and stores
a `ReferenceBacktest`. Numbers appear only from those runs, always labeled with provenance
(instrument · granularity · candle count · window · engine). "Verified" = a Deployable entry with a
ReferenceBacktest meeting the ≥N-trade gate (08).

**Consequences.**
- One computed-evidence table (`reference_backtests`, Data-Model §3) — the only place the Library
  persists numbers, and only for strategies the engine genuinely ran.
- A house-side command (`library:reference-backtest`) and recompute policy (Verification §, Ops §).
- Cards/detail render numbers only for Verified entries; below the gate → insufficient-sample copy.

**Alternatives rejected.** (a) Curated marketing numbers — doctrine violation, potentially
misleading. (b) No performance evidence ever — leaves the Library thin and undifferentiated.

---

## ADR-005 · Performance is derived, never authored

**Status:** Accepted (2026-07-03) · reinforces ADR-004

**Context.** Even with reference backtests, there is a temptation to let authors type "typical win
rate ~60%" into content prose. That reintroduces unearned claims through the back door.

**Decision.** Authored `LibraryProfile` content (01) may describe *method and conditions* but **may
not contain performance numbers**. All performance figures come from a computed `ReferenceBacktest`
and are rendered from a separate, labeled field — never from prose. A **content lint** (extending the
existing forbidden-vocabulary guards) fails CI on fabricated numbers or promotional/causal language.

**Consequences.**
- The content lint test is a required part of the Testing Strategy (14).
- Star ratings are rejected (no population; would be fabricated).
- Authored "expectation" fields are qualitative only (01 §6).

**Alternatives rejected.** Allowing "illustrative" numbers in prose — indistinguishable from claims
to a reader; erodes the doctrine.

---

## ADR-006 · Library lives inside the Validation bounded context

**Status:** Accepted (2026-07-03)

**Context.** The house rule is *"prefer extending existing bounded contexts over creating new
top-level structure."* The Library's executable substrate (`StrategyDefinition`, `StrategyProcess`,
`StrategyThesis`, the probes) all live in `app/Domain/Validation/`. A separate context would
duplicate ownership scoping, coverage, expressibility, and the backtest hand-off.

**Decision.** The Library is a **sub-namespace of Validation**: `app/Domain/Validation/Library/`
(+ `app/Livewire/Library/` for the surface). Promote to a standalone `app/Domain/StrategyLibrary/`
context **only if** it grows past catalog + clone (community submission, moderation, licensing).

**Consequences.**
- Direct, in-context reuse of `StrategyDefinition`/`StrategyProcess`/probes/narrators/thesis.
- No new repository/scoping infrastructure.
- The dependency on Validation is internal, not cross-context (System Context, 09).

**Alternatives rejected.** (a) New top-level context now — premature, duplicative. (b) Folding into
the existing `app/Domain/Strategy/` (the legacy trade-journal Strategy module) — wrong lineage; that
is not the validation/executable model.

---

## ADR-007 · Content lives in `metadata_json.library` for V1

**Status:** Accepted (2026-07-03)

**Context.** The rich content (`LibraryProfile`, 40–60 sections) could be a new `library_profiles`
table or JSON on the existing `StrategyDefinition`. Versioning + editorial workflow (06 items 2–3)
will eventually *require* a table, but neither exists in V1 (single-author, idempotent re-seed,
no version history).

**Decision.** For V1, `LibraryProfile` is stored as a **single self-contained object** under
`StrategyDefinition.metadata_json.library`, carrying its own `schema_version`. It is deliberately
self-contained so it lifts cleanly to a `library_profiles` table the moment Versioning or Editorial
land (01 §3.3), with no data reshaping.

**Consequences.**
- No new content table in V1; `StrategyDefinition` never becomes a wide "god" row (all content is one
  JSON key).
- The JSON contract is validated at seed time and rendered read-only (Data-Model §4).
- The V2 promotion is a documented, low-risk move (06 item 4).

**Alternatives rejected.** (a) A `library_profiles` table now — a table + join for zero V1 benefit.
(b) Scattering profile fields as columns on `StrategyDefinition` — the exact "300 columns" failure
mode the review warned against.

---

## ADR-008 · The block-graph "reusable building blocks" engine is rejected

**Status:** Accepted (2026-07-03)

**Context.** The brief proposes modeling strategies as a visually-composed graph of reusable blocks
(Setup/Entry/Risk/Management/Exit). This is attractive but overlaps heavily with an existing system.

**Decision.** **Reject** a second block-graph engine at the execution layer. `StrategyProcess`
(steps + named anchors + glossary + risk) *is* the reusable-block composition model, and
`StrategyBuilder` is its visual composer. The Library references Process; it does not re-implement
composition. (At the *knowledge* layer, a future Knowledge-Base ontology is a separate, deferred
concern — 06 item 7 — reached by extraction, not an up-front block engine.)

**Consequences.**
- The Library adds a catalog + content + resolver + clone action, not an engine (00 §9).
- Sequential/discretionary strategies are expressed as `StrategyProcess`; systematic as `ruleset`.
- Future families (options/SMC/futures) bind through the capability model (02), not a generic block
  graph.

**Alternatives rejected.** Building a parallel visual block engine — duplicates `StrategyProcess`,
splits the source of truth, and is textbook over-engineering for a pre-PMF product.
