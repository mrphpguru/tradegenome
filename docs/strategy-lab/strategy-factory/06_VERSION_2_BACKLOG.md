# 06 · Version 2 Backlog — evolving the Library into a knowledge platform

> Source: the CTO review in `todo.md` (2026-07-03). Verdict adopted: **accept the V1 architecture
> (00–05) as-is, do not rewrite, capture enhancements here.** Each item below records the ruling,
> *why it is deferred* (so we don't gold-plate a pre-PMF catalog of 12), and the **V1 seam** that
> already exists so the item is cheap to add — not a rewrite. This is the roadmap from "Strategy
> Library" toward "TradeGenome Knowledge Base."

## Sequencing principle

Nothing here blocks V1. Items are ordered by *unlock-per-unit-cost* given the V1 seams. Versioning
+ Editorial are coupled (do together); Genome + Knowledge Graph are both projections over the
controlled-vocabulary content (cheap once there are enough strategies to matter); AI + Analytics
consume all of the above.

| Order | Item | Tier | Depends on |
|---|---|---|---|
| 1 | Strategy Genome (similarity) | V2 | controlled-vocab content (✅ shipped in V1 refinement) |
| 2 | Knowledge Graph (projection) | V2 | structured content (✅ V1) |
| 3 | Usage Analytics | V2 | clone event + `cloned_from_id` (✅ V1 seam) |
| 4 | Versioning + Editorial Workflow | V2 | profile-as-aggregate (✅ V1 seam) — do together |
| 5 | Learning Paths | V2 | catalog + genome |
| 6 | AI Layer | V2/V3 | content + genome + graph |
| 7 | Knowledge Base ontology | V2+/vision | enough strategies to justify extraction |

---

## 1 · Strategy Genome / DNA (similarity)  — the differentiator

**Goal:** *"Show me strategies 80% similar to EMA Pullback."* No competitor does this.

- **Ruling:** principle adopted in V1; engine in V2.
- **V1 seam (already in place):** genome dimensions are controlled vocabularies (`01` §3.2) — family,
  category, edge, regime, indicators, price-action, entry/exit type, risk model, style.
- **V2 build:** a `StrategyGenome` value object = a feature vector projected from those fields, plus
  a similarity function (weighted Jaccard/cosine over the vector). Derive-on-read; no new storage
  needed initially. Powers "similar strategies," genome chips on the Detail page, and cluster views.
- **Why deferred:** meaningless at 12 strategies; valuable at 50+. Costs nothing to wait because the
  vocabulary is already controlled.

## 2 · Knowledge Graph (indicator → used-by → strategies)

**Goal:** navigate EMA20 → all strategies using it; VWAP → its family; pattern → setups.

- **Ruling:** V2 as a **projection**, not a new store.
- **V1 seam:** `required_indicators`, `required_price_action`, `tags`, `relationships` are already
  structured fields on every profile.
- **V2 build:** an index/read-model (`KnowledgeGraphQuery`) that inverts those fields into
  node→edges (Indicator/Pattern/Setup nodes, "used-by" edges). No graph DB — a derived index over
  MySQL is sufficient at this scale; revisit a graph store only if traversal depth demands it.
- **Why deferred:** it's a browse/discovery enhancement; the data to build it is already captured, so
  there is zero rearchitecture risk in waiting.

## 3 · Usage Analytics (most cloned / deployed / abandoned / improved)

**Goal:** surface catalog-level signal — what traders actually start from and stick with.

- **Ruling:** V2; derive-on-read over instrumentation.
- **V1 seam:** `cloned_from_id` (✅ shipped) + the optional `strategy.cloned_from_library` workflow
  event (`03` §7). Deploy/abandon signals ride existing forward-test + execution events.
- **V2 build:** aggregation queries → "Most cloned," "Trending," "Most deployed." All computed from
  existing event streams; consistent with the house derive-on-read discipline (no vanity counters
  stored on the catalog row).
- **Why deferred:** needs a population of clones/usage to be non-trivial; the events must exist first.

## 4 · Versioning + Editorial Workflow (coupled)

**Goal:** version history (EMA Pullback v1/v2/v3) and a publish lifecycle
(Draft → Review → Verified → Published → Archived).

- **Ruling:** V2, done **together** — versioning without a lifecycle is half a feature.
- **V1 seam:** the profile is a self-contained aggregate with `schema_version`/`content_version`
  (`01` §3.3), promotable to a `library_profiles` table (own PK, `strategy_definition_id`,
  `content_version`, `editorial_status`) with no data reshaping.
- **V2 build:** promote the profile to its own table; add an immutable version chain + an
  `editorial_status` enum. Clones record which profile version they forked (extends `cloned_from_id`
  with `cloned_from_version`).
- **Why deferred (and why Editorial is deferred *hardest*):** V1 is single-tenant, single-author
  (house = owner) with idempotent re-seeding — there is no reviewer/approver/publisher distinction to
  model, and "Verified = a clean computed reference backtest" (`04`) already covers verification.
  A multi-role publishing pipeline earns its place only with multiple contributors or community
  submission. Building it now would be the clearest over-engineering in this backlog.

## 5 · Learning Paths (curated sequences)

**Goal:** *Beginner → EMA → VWAP → Breakout → Momentum → Options*, instead of raw search.

- **Ruling:** V2, low-complexity content feature.
- **V1 seam:** every entry has `difficulty`, `category`, `family`, `relationships`.
- **V2 build:** a `LearningPath` = an ordered list of library slugs + a blurb. A small table or even
  config. No architectural weight.
- **Why deferred:** pure curation; needs a fuller catalog to sequence.

## 6 · AI Layer (Summary / Coach / Improve / Similar / Risk / ELI5 / Compare)

**Goal:** the AI-first surfaces the product vision promises.

- **Ruling:** V2/V3 implementation; **the architecture already enables it** — this is not a gap in
  V1, it is a consumer of V1.
- **V1 enabling substrate (by design):** content is *typed and structured*, not free-form prose;
  the genome (1) and graph (2) give AI a navigable model; the FastAPI AI sidecar (planned, not built)
  is the execution home.
- **V2/V3 build:** each AI feature is a projection: *Similar* = genome (1); *Compare* = genome diff;
  *Risk/Coach/Improve/ELI5/Summary* = LLM over the structured profile + reference backtest + the
  trader's own analytics. Use the latest Claude models via the sidecar.
- **Why deferred:** the sidecar doesn't exist yet; and AI over *unstructured* content would be weak —
  V1's structured model is precisely what makes the later AI layer strong.

## 7 · Knowledge Base ontology (the north-star)

**Goal:** model Indicator / Pattern / Setup / Entry / Exit / Risk-Model / Psychology / Regime /
Instrument / Session as first-class entities; **Strategy Library becomes one projection** of the
Knowledge Base.

- **Ruling:** vision / V2+; **defer hard**, adopt as directional north-star.
- **Boundary that stays fixed:** at the **execution** layer we still reject a second block-graph
  engine — `StrategyProcess` (steps/anchors/glossary/risk) is the reusable-block composer, and
  duplicating it would be waste (`00` §9). This item lives at the **knowledge/content** layer only.
- **Migration path (not a rewrite):** the controlled-vocabulary dimensions (`01` §3.2) are already
  the shared entities in embryo. When the catalog is large enough that indicators/patterns/setups are
  reused across dozens of strategies, *extract* them into their own tables and re-point the profile's
  vocabulary fields at them. The profile becomes a composition of references; the Library becomes one
  projection — exactly the reviewer's model, reached by extraction rather than up-front ontology.
- **Why deferred:** building an ontology for 12 strategies inverts cost and value. Extraction is only
  justified once reuse is real and measured.

---

## What changed in V1 because of this review

Two refinements only (both cheap, both future-de-risking) — everything else is pure backlog:

1. **Genome dimensions are now controlled vocabularies** (`01` §3.2) — makes the V2 similarity engine
   and knowledge graph *projections* rather than rebuilds.
2. **The content profile is documented as a promotable aggregate** with a `content_version` (`01`
   §3.3) — makes Versioning + Editorial a table-move, not a reshape, and pins down why
   `StrategyDefinition` never becomes a 300-column god object.

No V1 code path, tier logic, clone bridge, or seed plan changed. The V1 architecture (00–05) stands.
