# Strategy OS — Convergence (documentation artifact)

> **What this is:** a documentation artifact describing how the strategy systems that *already exist*
> in TradeGenome relate, and a **proposed** convergence path toward a single canonical "Strategy OS"
> authoring model. **What this is NOT:** a new architecture proposal or a product redesign. The
> "Existing" sections describe only what is in the code today (with file/table evidence). "Proposed"
> and "Future" sections are clearly separated and are non-binding direction for a later product review.
>
> Verified 2026-07-12 against the codebase. No code was changed.

---

## 0. TL;DR

- There are **three** strategy-related surfaces today. Two are backed by **independent, load-bearing
  database lineages** that never reference each other; the third is a new read-only slice.
  - **Strategy Lab / `StrategyDefinition`** — the *authoring & research* aggregate (build, backtest,
    forward-test, library, clone). Already multi-representation.
  - **Strategies module / `Strategy` + `StrategyVersion`** — the *execution-linkage* record. Every
    journaled trade (`strategy_executions.strategy_version_id`) hangs off it. **Not retireable.**
  - **Strategy Compiler (Labs) / `Slice`** — the new MVP-001 read-only slice (compiles one sentence
    into a canonical AST). Not yet wired to either lineage.
- Convergence is **not** "three systems → one by deletion." It is: make `StrategyDefinition` the
  canonical **authoring** aggregate (it already hosts multiple representations via a capability
  registry), let the Compiler **feed** it, and — much later, additively — **bridge** authored
  strategies to executed ones. `StrategyVersion` stays.

---

## 1. Existing — Current systems inventory

| # | Surface | Route(s) | Backing model / table | Role today | Maturity |
| :--- | :--- | :--- | :--- | :--- | :--- |
| A | **Strategy Lab** (+ Library) | `/admin/lab`, `/admin/library` | `StrategyDefinition` (`strategy_definitions`), `StrategyDraft` (`strategy_drafts`) | Author, codify, backtest, forward-test, clone, learn | Shipped, substantial (`StrategyBuilder` 711 LOC + 375-LOC blade; wizard; structure builder) |
| B | **Strategies module** | `/admin/strategies` | `Strategy` (`strategies`) + `StrategyVersion` (`strategy_versions`) | The strategy a **real trade** was executed against (journaling/analytics linkage) | Shipped, load-bearing; simpler UI (`StrategyForm`, `PublishVersionForm`) |
| C | **Strategy Compiler (Labs)** | `/admin/labs/strategy-compiler` | `App\Domain\StrategyCompiler\Slice\*` (no table) | Compile one typed sentence → canonical AST + projections (read-only) | New (MVP-001); one strategy only |

**Evidence:** routes in `routes/web.php`; models under `app/Domain/Validation/Models/`,
`app/Domain/Strategy/Models/`, `app/Domain/StrategyCompiler/Slice/`.

---

## 2. Existing — Current data flow (two disjoint lineages)

The two persistent lineages are **completely independent** — there is no foreign key or reference
between `strategy_definitions`/`strategy_drafts` and `strategies`/`strategy_versions` (verified).

```
AUTHORING / RESEARCH lineage (A)                 EXECUTION / JOURNAL lineage (B)
────────────────────────────────                ────────────────────────────────
 trader → Strategy Lab builder/wizard            trader logs / imports a trade
        → StrategyDraft (wizard steps)                  → StrategyExecution
        → StrategyDefinition                              .strategy_version_id ─┐
             .ruleset (JSON DSL)                                                │ FK
             .process_json (StrategyProcess)          Strategy → StrategyVersion◀┘
             .position_plan / metadata                     .entry_rules (text)
                    │                                        .exit_rules  (text)
        CapabilityResolver → tier                            .risk_rules  (text)
                    │                                              │
        Backtest · ForwardTest · Library · Clone      Analytics · Review · Behavior ·
        · Narrate · Verdict/Ledger                    Preparation · Broker Import

 Strategy Compiler (C): sentence → StrategyAst → CanonicalProjection   (not persisted; not linked)
```

**Key point:** lineage A answers *"what is the codified strategy and does it work?"*; lineage B
answers *"what strategy was this real trade against?"*. They are not two encodings of the same thing.

---

## 3. Existing — the `StrategyDefinition` aggregate

`app/Domain/Validation/Models/StrategyDefinition.php` + migrations
(`create_strategy_definitions_table`, `add_position_plan_to_…`, `add_process_to_…`,
`add_cloned_from_id_to_…`).

Fillable / cast fields (as they exist today):

| Field | Type | Meaning |
| :--- | :--- | :--- |
| `name` | string | strategy name |
| `instrument_scope` | json | instruments it applies to |
| `timeframe`, `style` | string | e.g. `m5`; `intraday\|swing\|positional\|options` |
| **`ruleset`** | json (`array` cast) | structured DSL — *"entries/exits/risk as data only"* |
| **`process_json`** | json (`array` cast) | the sequence-canvas `StrategyProcess` (ordered step-cards) |
| `position_plan` | json | sizing / position plan |
| `status` | string | `draft` … lifecycle status |
| `metadata_json` | json | includes `library.family` (execution family) when set |
| `cloned_from_id` | fk(self) | clone lineage |
| `influencer_id`, `created_by`, `source_url` | fk/string | provenance |

**This aggregate already holds *two* structured representations** (`ruleset` **and** `process_json`)
in one row. That is the important precedent for convergence: adding representations to one aggregate
is an established pattern here, not a new idea.

Related tables in the same lineage: `strategy_drafts` (the wizard's working draft — identity/claim,
market scope, thesis, capital plan, confidence), `strategy_theses`, `strategy_backtests`,
`forward_tests`, `strategy_learning_assets`, `reference_backtests`.

---

## 4. Existing — the `CapabilityResolver` architecture

`app/Domain/Validation/Library/Capability/` (docs: `docs/strategy-lab/strategy-factory/02 §4, ADR-003`).

- **`CapabilityProvider`** (interface): `family(): ExecutionFamily`, `evaluate(StrategyDefinition):
  CapabilityVerdict`.
- **`CapabilityProviderRegistry`**: `for(ExecutionFamily): ?CapabilityProvider`.
- **`CapabilityResolver`**: `resolve(StrategyDefinition): LibraryTier` and `verdict(...)`. Its
  docblock states the governing rule: *"Tier is COMPUTED every read, never stored — so an entry
  promotes automatically as engines/data grow."*
- **Family inference:** taken from `metadata_json.library.family` when present, else **inferred from
  shape** — `process_json` present ⇒ `ExecutionFamily::SequentialProcess`, else the ruleset family.
- **Providers today:** `SequentialProcessCapabilityProvider`, `SystematicSingleCapabilityProvider`.

This is, in effect, an **adapter layer that already unifies multiple representations behind one
"is-it-runnable" interface** shared by the Library and the Lab. It is the natural extension point for
convergence.

---

## 5. Existing — representation formats

1. **Ruleset DSL** (`strategy_definitions.ruleset`, JSON) — parsed by
   `app/Domain/Validation/Strategy/RulesetParser.php` into typed structures: `IndicatorSpec[]`,
   entry `ConditionGroup` (any/all trees), `Direction`, `ExitSpec` (signal / stop / target / time).
   Consumed by `StrategyEvaluator` (Mode-A). *Structured data.*
2. **Process** (`strategy_definitions.process_json`, JSON) — the `StrategyProcess` of ordered
   `ProcessStep`s (Wait-for · Mark · Enter-when + risk). Compiled by `ProcessCompiler`, evaluated by
   `SequenceEvaluator`. This is what the current `StrategyBuilder` saves. *Structured data.*
3. **Free-text rules** (`strategy_versions.entry_rules / exit_rules / risk_rules`, `text`) — plain
   prose labels attached to a versioned strategy for journaling. *Not machine-structured.*
4. **Canonical AST** (`App\Domain\StrategyCompiler\Slice\...`, in memory) — the compiler's
   deterministic, content-addressed tree + `CanonicalProjection` payload. *Structured; not persisted.*

---

## 6. Existing — consumers (who depends on what)

**Depend on `StrategyDefinition` (lineage A) — ~52 files.** Strategy Lab Livewire (`StrategyBuilder`,
`StrategyWizard`, `StrategyDetail`, `BacktestWorkspace`, `ForwardTestPanel`, `VerdictPanel`,
`StructureStrategyBuilder`, `StrategyLabHome`), the whole `Validation\Library` (capability, cloning,
catalog, learning), backtest/forward services (`LabBacktestService`, `ForwardTestDeployer`,
`StrategyEvaluator`, `SignalExplorer`), Ledger verdicts, and Lab console commands
(`StrategyBacktest/Evaluate/Signals/Simulate`, `LibrarySeed`, `ForwardDeploy`).

**Depend on `StrategyVersion` / `strategy_versions` (lineage B) — ~40 files.** `StrategyExecution`
(hard FK `strategy_version_id`), `ExecutionGroup`, `ExecutionService`, the Analytics queries/reports
(`ClosedExecutionsInPeriod`, `DailyRollupsInMonth`, `LegsInPeriod`, `ReviewVersionsInPeriod`,
`SignalsInPeriod`, `TradeCardsForDay`, `StrategyEvolutionReport`), Behavior signals, Preparation
(`TradePlan`), Review (`ExecutionReview` + actions), Broker Import, and the Strategy module itself.

**Depend on the Compiler `Slice` — 1 consumer.** The Labs Livewire page only.

---

## 7. Proposed — convergence path

> **Proposed, not built.** Direction for a later product review. Each step is additive and
> individually revertible.

**Canonical model = `StrategyDefinition`** (the authoring aggregate). It already multi-hosts
representations and already has the capability/tier adapter layer. Convergence extends it; it does
**not** introduce a new aggregate and does **not** touch lineage B's execution linkage.

1. **P-1 · Compiler output becomes a representation.** Persist the compiler's canonical payload as a
   new `StrategyDefinition` representation (e.g. `canonical_ast`) and add one
   `ExecutionFamily::CanonicalAst` + `CapabilityProvider`. Compiled strategies then appear in the
   Library / Lab and become backtestable through the *existing* resolver. (Requires the Compiler to
   grow beyond one sentence — the substantive investment.)
2. **P-2 · Lowerings make the AST the shared canonical form.** Add pure functions
   `StrategyProcess → canonical_ast` and `ruleset → canonical_ast`. Every Lab strategy then gains a
   **derived** AST; representations become *author surfaces* that lower into one canonical form
   (aligns with the compiler doctrine "one canonical strategy"). Backtest may optionally run via AST
   behind a parity harness against the current evaluators.
3. **P-3 · Nothing is deleted.** `ruleset` and `process_json` remain valid inputs; old evaluators
   remain as fallback providers. The capability tier is computed-on-read, so no backfill/migration is
   needed for existing rows.

**Why this is non-breaking (mechanisms already in place):** additive representations; family inferred
from shape (a new shape = one new provider, existing providers untouched); tier computed-never-stored
(auto-applies on read); consumers already dispatch through `CapabilityResolver`.

---

## 8. Future — the execution bridge (explicitly deferred)

> **Future, not proposed for now.** Connecting authoring (A) to execution (B).

Today lineage B (`StrategyVersion`) is **load-bearing and cannot be retired** — `strategy_executions`
FKs to `strategy_versions`, and ~40 files across execution/analytics/review/behavior/preparation/
broker-import depend on it. A future, *additive* bridge could let an authored `StrategyDefinition` be
associated with the `StrategyVersion` a trade was executed against (e.g. an optional
`strategy_definition_id`), so "the strategy I codified & backtested" connects to "the strategy I
actually traded." That is a new optional link, **not** a merge and **not** a retirement, and is out
of scope until (a) the compiler is a real producer and (b) a product review calls for it.

---

## 9. What is explicitly NOT proposed

- **Not** retiring or rewriting the Strategies module / `StrategyVersion` (it is the execution
  backbone). See the Decision-#2 verification.
- **Not** merging the two database lineages or re-pointing `strategy_executions`.
- **Not** replacing the Lab's ruleset/process authoring today.
- **Not** a new "Strategy OS" table or aggregate — `StrategyDefinition` is the host.
- **Not** any product/UX redesign.

---

## 10. Summary

The convergence target already exists in the shape of `StrategyDefinition` + the `CapabilityResolver`
family/provider registry, which already unifies two structured representations. "Strategy OS" is the
**authoring** aggregate; the Compiler becomes a producer into it (canonical AST as a derived,
shared form); the execution-side `StrategyVersion` lineage is preserved and only optionally bridged
in the future. Every step is additive and gated behind the existing computed-on-read capability
layer — so existing functionality is not broken by adopting the direction.
