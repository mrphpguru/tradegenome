# 00 · Strategy Library — Architecture Overview

## 1 · What it is

The Strategy Library is TradeGenome's **catalog and clone layer** — a curated shelf of
professionally-researched trading strategies that a trader can browse, study in depth, and
**clone into the existing Strategy Lab** to modify, backtest, forward-test, and deploy.

It answers one question: *"What proven strategy can I start from?"* — **not** *"How do I build a
strategy?"* (that remains Strategy Lab's job). The user journey **ends at Clone**; everything after
is existing machinery.

```
Strategy Library                         Strategy Lab (already built)
──────────────────                       ─────────────────────────────
Browse → Study → See reference   ─Clone→ Modify → Backtest → Forward → Deploy
        performance
```

## 2 · Why it exists (product rationale)

The current cold-start is *"Create your strategy"* — a blank canvas that a non-technical retail
trader cannot cross. The Library replaces that with *"Pick a proven starting point and make it
yours."* Think **GitHub for repositories, TradingView for indicators** — but for *executable,
backtestable* trading strategies, honestly labeled by what the platform can actually run.

## 3 · Design principles (inherited from the TradeGenome doctrine)

These are not new rules; they are the house doctrine applied to a catalog surface. Breaking them
would contradict invariants enforced elsewhere in the codebase.

1. **Descriptive, never promotional.** No "★★★★★", no curated "61% win rate" on a card. A number is
   shown only if the *house engine computed it on the real warehouse* and it is labeled as such
   (see `04`, decision A→B). Forbidden-vocabulary discipline applies to all authored copy.
2. **Honest capability.** A "Clone → Backtest" affordance appears only when the engine can actually
   run the strategy *and* data exists. Otherwise the entry is clearly Reference or Encyclopedia.
   No dead-end buttons.
3. **Reuse the spine.** The executable substrate is the existing `StrategyDefinition` +
   `StrategyProcess` + `StrategyThesis` + backtest engine + `StrategyExpressibility` /
   `StrategyCoverageProbe`. The Library adds a catalog, not an engine.
4. **Seam-first extensibility.** Build the capability seam now so new strategy families plug in
   later without catalog rework (see `02`). Concrete providers for options/SMC/futures are
   *deferred until their engines exist* — the interface is not.
5. **Additive to the schema.** One new nullable column (`cloned_from_id`) is the only migration the
   MVP requires. Content rides on existing `metadata_json`.

## 4 · The three tiers (the honest taxonomy)

Every catalog entry resolves — **at read time, computed, never hand-set** — into exactly one tier:

| Tier | Definition | Clone affordance | Example |
|---|---|---|---|
| **Deployable** | An engine can express it **and** the warehouse has candles | Full clone → Lab → backtest → forward → deploy | EMA 20/50 Crossover (NIFTY m5) |
| **Reference** | An engine can express it, but **no data** yet | Clone allowed → lands on the Lab's existing "awaiting data" state | NatGas EMA Trend (no NG candles) |
| **Encyclopedia** | **No engine** can run it yet (SMC, options multi-leg, futures spreads, event-driven) | Learn-only; **no** clone button; "not yet runnable in Lab" | Break of Structure; Iron Condor |

Tiering is produced by the **Capability Resolver** (`02`). As engines gain features, entries
migrate *upward* automatically — the catalog row never changes, only the computed verdict does.

## 5 · Anatomy of a library entry

A library entry is **two orthogonal halves**:

```
LibraryEntry
├── Content half   (universal, family-agnostic)   → 01_CONTENT_MODEL.md
│     the LibraryProfile: overview, market logic, rules-as-prose, regime fit,
│     risk template, "when NOT to trade", examples, FAQs, tags, relationships …
│
└── Execution half (family-specific, pluggable)   → 02_EXECUTION_CAPABILITY_MODEL.md
      the family + its executable binding (ruleset / process_json / leg-plan / …)
      + the capability verdict that decides the tier
```

The content half is **identical in shape** for an EMA crossover and an Iron Condor — that is what
makes "all types" tractable. Only the execution half differs, and it is resolved through a
registry, not a switch statement sprinkled through the UI.

## 6 · Bounded context & placement

Per the house rule *"prefer extending existing bounded contexts"*, the Library lives as a
**sub-namespace of the Validation context**, not a new top-level domain:

```
app/Domain/Validation/Library/
├── DTOs/               LibraryProfile, LibraryEntry, CapabilityVerdict, LibraryTier
├── Catalog/            CatalogQuery (read model over StrategyDefinition), filters
├── Capability/         CapabilityResolver, ExecutionFamily, family CapabilityProviders
├── Cloning/            CloneLibraryStrategyAction, family Cloners
└── Seeding/            the idempotent house-catalog seeder (LibrarySeedCommand)

app/Livewire/Library/   StrategyLibraryIndex, StrategyLibraryDetail
routes:                 /admin/library, /admin/library/{strategy}
```

Promote to a standalone `app/Domain/StrategyLibrary/` context **only if** it grows past catalog +
clone (e.g. gains community submission, moderation, licensing). Not now.

### Why not a new engine / new context now

- The clone *target* already exists (`StrategyBuilder` builds `StrategyDefinition` +
  `StrategyProcess` + `StrategyThesis`; `DefinitionToDraft` already turns a definition into an
  editable draft).
- `StrategyLabHome` **already** renders global strategies (`created_by = null`) beside a user's own,
  gated by the exact probes the Library needs.
- A separate context would duplicate ownership scoping, coverage, expressibility, and the backtest
  hand-off for no benefit at this stage.

## 7 · Storage strategy

- **Executable + Reference entries** are `StrategyDefinition` rows with `created_by = null` (the
  established "house/global" pattern, same as `lab:seed-strategies`). Their `ruleset` /
  `process_json` carry the executable binding; `metadata_json` carries the `LibraryProfile`.
- **Encyclopedia entries** are also `StrategyDefinition` rows (`created_by = null`, `status =
  draft`, empty/partial `ruleset`, `metadata_json.library.family` set to the not-yet-supported
  family). They render from content alone. **No second table** — one `CatalogQuery` covers all
  three tiers. (A dedicated `library_articles` table was considered and **rejected** for MVP: it
  would fork the catalog query and the clone path for no gain while entries are strategy-shaped.)

The single migration the MVP adds:

```
strategy_definitions.cloned_from_id  (nullable, FK → strategy_definitions.id)
```

## 8 · How it reuses the existing engine (integration map)

| Library need | Existing surface reused | Change |
|---|---|---|
| Is it runnable? | `StrategyExpressibility`, `StrategyCoverageProbe` | Generalized behind `CapabilityResolver` (`02`) — the existing check becomes the `systematic`/`sequential` family's provider |
| Render rules as prose | `StrategyNarrator`, `ProcessNarrator` | Reused unchanged on Detail |
| Clone into an editable strategy | `DefinitionToDraft`, `StrategyBuilder` model | Wrapped by `CloneLibraryStrategyAction` (`03`) |
| Backtest a cloned strategy | `BacktestWorkspace`, `LabBacktestService` | Unchanged |
| Reference backtest (decision B) | the same backtest engine, run house-side | New seeder step (`04`), no engine change |
| Pre-registered hypothesis | `StrategyThesis::record()` | Carried through the clone |

## 9 · Non-goals & explicit rejections

| Idea (from the brief) | Verdict | Reason |
|---|---|---|
| 40–60 section rich content per strategy | **Accept** — as a typed, versioned `LibraryProfile`, not free-form docs | Structured, renderable, family-agnostic |
| "Graph of reusable building blocks" composed visually | **Reject / already exists** | `StrategyProcess` (steps + anchors + glossary + risk) *is* the reusable-block model; `StrategyBuilder` is the composer. A second block engine is pure duplication pre-PMF |
| Star ratings | **Reject** | No rating population exists; would be fabricated |
| Curated "Win Rate / PF / CAGR / Sharpe" on cards | **Reject** | Doctrine violation; replaced by computed reference backtests (A→B) |
| "Verified" editorial badge | **Reframe** | "Verified" = *the house ran a clean reference backtest that produced ≥N trades* — a computed state, not an editorial seal |
| A new `library_articles` table | **Defer** | One `StrategyDefinition`-backed catalog query serves all three tiers today |
| Community submission / marketplace / licensing | **Defer** | Post-PMF; would justify a standalone context |

## 10 · Build phases (see per-doc detail)

1. **P1 — Catalog surface (read-only):** `/admin/library` index + detail over house
   `StrategyDefinition`s, tiered by the `CapabilityResolver`. Descriptive cards. No clone. (`05`)
2. **P2 — Clone bridge:** `CloneLibraryStrategyAction` + `cloned_from_id` + redirect into Lab. (`03`)
3. **P3 — LibraryProfile content:** the full metadata schema + Detail rendering. (`01`)
4. **P4 — Reference backtests (decision B):** house-side backtest pipeline → labeled metrics +
   computed "Verified" state. (`04`)
5. **P5+ — Family expansion:** register capability providers/cloners for SMC, options, futures —
   each lights up its catalog entries. (`02`)
