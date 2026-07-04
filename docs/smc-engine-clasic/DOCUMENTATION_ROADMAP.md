# Documentation Roadmap — Price Structure Platform

The canonical document set. Each document **owns exactly one concern**; there is no duplication.
Read the tiers in order — later tiers assume the earlier ones.

## How this improves the originally-proposed structure

The proposed list (00_PRODUCT_VISION … 24_IMPLEMENTATION_ROADMAP) was strong. Six deliberate
changes make it a *platform* architecture rather than an SMC-engine architecture:

1. **Added `03_FACT_MODEL` (the Fact Envelope).** The universal, immutable, versioned record every
   detector emits is the single most load-bearing abstraction. It deserves its own canonical doc,
   not a buried section. Everything else is defined in terms of it.
2. **Added `08_LENS_FRAMEWORK`.** The proposed set documented SMC but had no home for *"reusable for
   ICT / Wyckoff / Dow / Price Action / …"*. A **Lens** is a registered methodology that interprets
   facts. This is the seam that turns an SMC engine into a price-structure *platform*. Without it the
   reusability goal is a slogan, not an architecture.
3. **Reframed "Event Model" → `05_EVENT_SOURCING_AND_LIFECYCLE`.** The hardest requirement —
   *"facts are immutable; never mutate; create new facts"* — collides with the fact that an order
   block gets mitigated later. Resolved by making the store **event-sourced**: lifecycle transitions
   are *new facts*, current state is a *projection*. This is a whole concern, elevated accordingly.
4. **Added `04_STRUCTURE_GRAPH`.** Facts reference lower facts (order block → BOS → swings). That DAG
   is a first-class model (traversal, provenance, cascade-on-rebuild), split out from the domain model.
5. **Added `24_FACT_SUBSTRATE_CROSS_ENGINE`.** Directly answers *"how should Price / Option / Behavior
   / Execution / AI stores share philosophy?"* — a shared kernel, not five copies.
6. **Merged Forward/Backtest/Automation into one `23_` doc.** They are the same concern — *consume
   facts as-of-T* — so one doc owns it; three would duplicate.

Net: the platform kernel (Fact Model, Structure Graph, Event Sourcing, Query Engine, Lens Framework,
Fact Substrate) is first-class; the five detection layers and the consumer integrations hang off it.

## Tier 1 · Foundations (the platform kernel) — read first

| Doc | Owns | Status |
|---|---|---|
| `00_PRODUCT_VISION.md` | Why a price-structure *platform*; the product bet; methodologies as a first-class future; place in the TradeGenome OS | ✅ drafted |
| `01_ENGINE_OVERVIEW.md` | The 10,000-ft pipeline: candles → detectors → facts → store → query → lenses/consumers | ✅ drafted |
| `02_ARCHITECTURE.md` | Component decomposition, boundaries, data flow, the detection⁄interpretation seam, dependency rules | ✅ drafted |
| `03_FACT_MODEL.md` | The universal Fact envelope, fact identity, fact types, the Fact Registry | ✅ drafted |
| `04_STRUCTURE_GRAPH.md` | Facts-reference-facts DAG; provenance; traversal; cascade | ⬜ to author |
| `05_EVENT_SOURCING_AND_LIFECYCLE.md` | Append-only facts; lifecycle = new facts; projections; replay; audit | ✅ drafted |
| `06_STRUCTURE_STORE.md` | Persistence: fact log + projections; storage layout; partitioning | ⬜ to author |
| `07_STRUCTURE_QUERY_ENGINE.md` | The temporal, as-of-T query contract; no-look-ahead enforced centrally | ⬜ to author |
| `08_LENS_FRAMEWORK.md` | Methodologies as registered Lenses; the Lens Registry; SMC as Lens #1 | ✅ drafted |

## Tier 2 · Detection layers (per-layer engine specs)

Each: the facts it emits, its inputs (only the layer below + candles), its deterministic rules, its
parameters/versions, its edge cases, its tests. Strict dependency chain.

| Doc | Layer | Status |
|---|---|---|
| `09_SWING_ENGINE.md` | 1 · Swing (High/Low, Internal/External) | ⬜ to author |
| `10_STRUCTURE_ENGINE.md` | 2 · Structure (HH/HL/LH/LL, BOS, CHoCH, Trend) | ⬜ to author |
| `11_LIQUIDITY_ENGINE.md` | 3 · Liquidity (Equal H/L, Pool, Sweep) | ⬜ to author |
| `12_IMBALANCE_ENGINE.md` | 4 · Imbalance (FVG, Inverse FVG, Gap, Balanced Range) | ⬜ to author |
| `13_ORDERFLOW_ENGINE.md` | 5 · Order Flow (Order Block, Breaker, Mitigation, Rejection) | ⬜ to author |

## Tier 3 · Cross-cutting engine concerns

| Doc | Owns | Status |
|---|---|---|
| `14_VERSIONING.md` | detector/parameter/schema/fact-type versions; derivation runs; coexistence | ⬜ to author |
| `15_REBUILD_BACKFILL_REPLAY.md` | Historical reconstruction; incremental detection; backfill; replay | ⬜ to author |
| `16_MULTI_TIMEFRAME_MULTI_SYMBOL.md` | Scoping keys; confluence as a query concern | ⬜ to author |
| `17_PERFORMANCE_AND_SCALING.md` | Storage growth, partitioning, compaction, parallel detection, caching | ⬜ to author |
| `18_DATABASE_DESIGN.md` | Concrete schema: fact log, projections, registries, indexes, partitions | ⬜ to author |
| `19_API_AND_QUERY_CONTRACTS.md` | Internal fact/query API; the "structure question" grammar | ⬜ to author |

## Tier 4 · Consumer integrations

| Doc | Owns | Status |
|---|---|---|
| `20_STRATEGY_FACTORY_INTEGRATION.md` | `structure_smc` family; strategies as fact queries; zero candle-scanning | ⬜ to author |
| `21_AI_COACH_INTEGRATION.md` | Facts → explanations; relationship to the AI Store | ⬜ to author |
| `22_CHART_OVERLAY.md` | Rendering facts (a read-only consumer) | ⬜ to author |
| `23_BACKTEST_FORWARD_AUTOMATION.md` | The shared "consume facts as-of-T" pattern for all three | ⬜ to author |

## Tier 5 · Cross-engine & governance

| Doc | Owns | Status |
|---|---|---|
| `24_FACT_SUBSTRATE_CROSS_ENGINE.md` | Shared kernel across Price/Option/Behavior/Execution/AI stores | ⬜ to author |
| `25_TESTING_STRATEGY.md` | Determinism, golden-fact fixtures, no-look-ahead, per-detector isolation | ⬜ to author |
| `26_ADR_LOG.md` | Architecture decisions + rationale (append-only) | ⬜ to author |
| `27_IMPLEMENTATION_ROADMAP.md` | Phased build order; what gates what | ⬜ to author |
| `28_GLOSSARY.md` | Fact types + terms, single definition each | ⬜ to author |

## Tier 6 · The Trading Ecosystem (product layers above the platform)

Added after the platform-vs-product review (see `29 §2`). These carry the platform from *facts* to a
*trading product*: named patterns users actually think in, a federated query language across all
engines, structured knowledge for the AI Coach, one-click templates, and a computed-stats community.
The kernel (Tiers 1–5) stands alone; this tier is how it becomes an ecosystem.

| Doc | Owns | Status |
|---|---|---|
| `29_ECOSYSTEM_VISION.md` | The 5-year product-architect view; the full stack; the verdict on each addition; sequencing | ✅ drafted |
| `30_UNIFIED_TRADE_QUERY_LANGUAGE.md` | **UTQL** — federated, temporal, no-look-ahead query across every engine; the north-star. Generalizes `07` + `24` | ✅ drafted |
| `31_KNOWLEDGE_LAYER.md` | Structured definitions/relationships/examples/mistakes over facts, Lens terms, playbooks; AI-Coach foundation; reconciles shipped Learning Assets | ✅ drafted |
| `32_PLAYBOOK_LAYER.md` | Named trading patterns (Breaker Retest, Judas Swing, …) composed in UTQL + entry/risk; the keystone missing layer | ✅ drafted |
| `33_STRATEGY_TEMPLATES.md` | Playbook + bound parameters → one-click deploy; bridges to the shipped Library clone flow | ✅ drafted |
| `34_COMMUNITY_MARKETPLACE.md` | Playbooks/Templates/Strategies as shared assets with *computed* stats; design-for now, build last | ✅ drafted |

**Relationship to the kernel:** UTQL (`30`) is the evolution of the Structure Query Engine (`07`)
and the Fact Substrate (`24`) — `07` is UTQL's first provider. Lens conditions (`08`) and Playbook
definitions (`32`) compile *to* UTQL. Templates (`33`) generate the Strategy-Library catalog; the
Community (`34`) ranks Playbooks by the computed forward results of the Strategies deployed from them.

## Authoring order

Foundations (00→08) are frozen first — everything references them. Then Tier 2 layers bottom-up.
Then Tier 3/4/5 in parallel. Tier 6 (the ecosystem) is designed alongside the kernel because it
shapes the fact vocabulary and the store's semantic keys, but is *built* in the sequence of `29 §5`.
`26_ADR_LOG` and `28_GLOSSARY` grow continuously as decisions land.
