# 05 · Implementation Roadmap

Phased build order once this package is reviewed. Heavily reuse-weighted — most of the detection math
and all of the strategy/backtest/forward machinery already exist.

## Phase −1 · Engine Platform milestone (owner amendment — precedes everything)

Before Option Structure implementation, do the platform work (`docs/engine-platform/`): freeze the
Engine Manifest / Contract / Checklist, and **extract the Engine contract in code** so an engine is a
registered first-class thing — then make **Price Structure conform explicitly** (a formal Manifest +
UTQL provider registration; behaviour-preserving, every existing test still passes). Option Structure
is then built as the *first consumer* of that platform. This prevents per-engine duplication across the
ten-engine horizon. *Gate:* Price Structure registered against the shared Engine contract; its full
suite green; parity intact.

## Reordered build order (owner amendment)

Platform ✅ → Primary Facts ✅ → Dynamics ✅ → Archetypes ✅ → Conditions ✅ → Namespace Dispatch ✅ →
Temporal Alignment ✅ → Cross-engine Tests ✅ → Canonical Pipeline ✅ → Cross-engine Backtest≡Forward ✅ →
Backfill CLI + live hook ✅ → **Production validation at scale → freeze Platform v1** → Automation. The
entire engine is built, tested, and validated on real data: `CaptureProcessor` + `option-structure:
backfill` + the config-gated live hook in `OptionChainCaptureService` all drive the ONE canonical
`OptionStructurePipeline` (live vs backfill differ only in where the capture ordinal comes from). Rules
20/21/22 govern the layers (`08 §5b`); the fact graph is an API contract locked by
`FactSnapshotRegressionTest` (see `FACT_CATALOG.md`).

**Production validation (2026-07-05).** Backfilled real captures through the pipeline: FINNIFTY/2026-06-30
(321 captures, 0 failures, 13.8 captures/s) produced the full graph — 2885 primary + 21 wall_migration +
321 archetype facts, 2927 provenance edges — with a meaningful real archetype mix (diffuse 282 /
compression 34 / resistance_roof 5), and a re-run wrote 0 new facts (idempotent). Per the owner: after
full-dataset validation, **freeze Platform v1 before Engine #3**; every new engine then plugs into this
platform rather than extending it.

## Phase 0 · Foundations (mostly reuse)
1. Adopt the shared substrate for an `option.*` partition (fact table already generic, or an
   `option_structure_facts` sibling on the same schema — decide at build time, `03`).
2. Fact-type registry entries for the `option.*` primary + derived types (`01`).
*Gate:* an option fact writes idempotently and reads as-of-T (the substrate already does this for price).

## Phase 1 · Detection (wrap existing math)
3. **Capture Normalizer** — ordered capture stream (thin; the capture pipeline exists).
4. **Layer 1 Primitive Detector** — wrap `PrimitiveBuilder`; split `PrimitiveSet` → individual
   `option.*` facts with ids + versions.
5. **Layer 2 Dynamics Detector** — wall migration / spot-cross / wall-broken (small; gap-trend + intent
   already computed).
6. **Layer 3 Archetype Classifier** — wrap the MK-1 archetype cascade → `option.archetype` fact.
7. Backfill over captured sessions; a `option-structure:build` command + `:stats`.
*Gate:* facts backfilled + queryable for ≥1 underlying/expiry over the dense captured sessions.

## Phase 2 · Validation (reuse the Lab)
8. Point the **Validation Lab** at the option engine (it is fact-id-keyed and engine-agnostic by
   design) — inspect / review / stats / compare option facts. Little new UI.
*Gate:* option facts human-validatable; archetype/wall accuracy measurable.

## Phase 3 · Cross-engine strategy (the milestone)
9. **Option condition schema + evaluators** (`04 §2`).
10. **Evaluator namespace dispatch** — `Price.*` vs `Option.*` conditions resolve to their engine
    (`04 §6.1`).
11. **Temporal-alignment resolver** — capture clock ↔ bar clock (`04 §4`).
12. Cross-engine strategies in the existing Strategy Builder; backtest + forward + parity (reused).
*Gate:* a cross-engine strategy (Price + Option) backtests and forward-tests with parity, zero new
strategy engine.

## Phase 4 · After
- Automation routing (now a contained execution integration, per the owner's roadmap).
- AI Coach cross-engine explanations ("price broke structure into a demand zone *and* the chain is
  defending support").
- Future fact families: greeks/dealer-gamma, term structure — only when capture + use-cases earn them.

## Hard gate across all phases
**MSC-0 capture continuity.** Design and Phases 0–2 proceed on whatever is captured; the *value* of
Phase 3 cross-engine backtests scales with capture coverage. Widen as continuity lands.

## Reuse vs New

| Reused (already built) | New (this engine) |
|---|---|
| Fact substrate, envelope, two clocks, event sourcing | `option.*` fact types + payloads |
| Store, Query Engine, as-of-T, graph | Capture normalizer; Layer-2 dynamics; archetype-as-fact |
| Validation Lab (fact-id-keyed) | Option condition schema + evaluators |
| Strategy Builder (family-driven) | Evaluator namespace dispatch |
| FactBacktester / ForwardEvaluator / **parity** | Temporal-alignment resolver |
| `PrimitiveBuilder` math, MK-1 archetype cascade | (wrapped as fact emitters) |

The ratio is the point: the second engine is mostly assembly, because the first engine was built as a
platform.
