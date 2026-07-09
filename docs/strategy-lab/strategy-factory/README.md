# Strategy Library ("Strategy Factory") — Architecture Handbook

> **Status: architecture-only (no code).** This folder is the single source of truth for the
> Strategy Library subsystem. It sits *on top of* the existing Strategy Lab / Validation engine
> and adds a curated, cloneable catalog of professionally-researched strategies.
>
> Product one-liner: **"Which proven strategy would you like to start from?"** — the discovery and
> learning surface that ends at **Clone**, handing off to the existing Strategy Lab for
> modify → backtest → forward test → deploy.

## The one architectural idea

**Catalog identity is decoupled from executable capability.** Every strategy lives in the catalog
with full rich content regardless of whether any engine can run it. Whether it is *runnable* is a
**computed verdict** produced by a per-family capability provider (a generalization of the existing
`StrategyExpressibility` check). Adding a new execution family (options, SMC, futures spreads) =
registering one capability provider + one cloner; every catalog entry of that family then
auto-promotes from Encyclopedia → Deployable with **zero catalog rework**. This is what lets us
ship 12 strategies now and grow toward all ~330 "one by one."

## Read order

| Doc | What it covers | Read before |
|---|---|---|
| [00_STRATEGY_LIBRARY_ARCHITECTURE.md](00_STRATEGY_LIBRARY_ARCHITECTURE.md) | Vision, principles, bounded context, the three tiers, non-goals & rejections. **Start here.** | Any Library work |
| [01_CONTENT_MODEL.md](01_CONTENT_MODEL.md) | The universal `LibraryProfile` metadata schema (the 40–60 section master template), storage, versioning. | Adding/editing catalog content |
| [02_EXECUTION_CAPABILITY_MODEL.md](02_EXECUTION_CAPABILITY_MODEL.md) | **The extensibility spine.** Execution families, capability providers, the resolver, tiering, family cloners, how new types "light up." | Adding any new strategy *type* |
| [03_CLONE_BRIDGE.md](03_CLONE_BRIDGE.md) | The Clone action contract, provenance (`cloned_from_id`), the hand-off into Strategy Lab. | Touching the clone path |
| [04_SEED_CATALOG.md](04_SEED_CATALOG.md) | The launch 12, per-strategy tier assignment, the A→B reference-backtest gate, the seeder pattern. | Changing the catalog set |
| [05_UX_SURFACES.md](05_UX_SURFACES.md) | Index / Detail / filters, tier badges, descriptive-only cards, the "not yet runnable" states. | Building the Livewire surfaces |
| [06_VERSION_2_BACKLOG.md](06_VERSION_2_BACKLOG.md) | **V2 roadmap** (from the CTO review): Strategy Genome, Knowledge Graph, Analytics, Versioning + Editorial, Learning Paths, AI Layer, the Knowledge-Base north-star — each ruled + its V1 seam. | Planning beyond MVP |

## Decisions of record (owner-approved 2026-07-03)

1. **Performance numbers: A → B.** Launch with *descriptive* catalog cards (intent, regime fit,
   difficulty, tier) — **no** returns, **no** star ratings. Fast-follow: computed **reference
   backtests** run by the house through the existing engine against the real warehouse, explicitly
   labeled. Curated marketing numbers are **rejected** (doctrine violation). See `04`.
2. **Scope: all types eventually, 12 now.** The architecture must express *every* strategy family
   (systematic, sequential/discretionary, SMC, options multi-leg, futures spreads, event-driven).
   Launch catalog = 12, spanning all three tiers to exercise the model. See `02`, `04`.
3. **Not another builder.** The Library reuses `StrategyDefinition` / `StrategyProcess` /
   `StrategyThesis` and the existing probes/backtest engine. It adds a catalog surface, a content
   schema, a capability resolver, and one clone action. See `00`.
4. **V1 architecture accepted as-is (CTO review 2026-07-03).** No rewrite. Enhancements
   (Genome, Knowledge Graph, Versioning, Editorial, AI, Analytics, Learning Paths, the
   Knowledge-Base north-star) are captured in `06` with their V1 seams. Two cheap V1 refinements
   were folded in: genome dimensions as controlled vocabularies + the content profile documented as
   a promotable aggregate (`01` §3.2–3.3).

## What this subsystem does NOT own (non-goals)

- It does not run backtests, forward tests, or deployments — that is Strategy Lab.
- It does not define a second rule/DSL/block-graph engine — `StrategyProcess` already is the
  reusable-block model.
- It does not author free-form documents — content is a typed, versioned schema.
- It does not display community ratings or curated performance claims.
