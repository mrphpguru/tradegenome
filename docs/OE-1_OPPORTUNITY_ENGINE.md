# OE-1 · Opportunity Engine — Design (architecture + build sequence, **no code**)

> **Canonical design for the second foundational engine in TradeGenome.** Read with
> `docs/MSE-1A_MVP_SCOPE.md` + `docs/MSE-1A_IMPLEMENTATION_PLAN.md` (the layer below
> — environment) and `docs/MARKETS_INSTRUMENT_COCKPIT.md` §11 (the "personal
> annotation or it doesn't ship" principle). This document defines OE-1 **before any
> code is written**: what it owns, its domain model, scoring, stage machine, DTO
> output, the exact Current Opportunity field mapping, and the test + build sequence.
> **No implementation code** — architecture only, per `docs/task.md`.

---

## 0. Where OE-1 sits (the three-engine stack)

```
  LE-1  Liquidity Engine     (FUTURE)  → Barriers / Liquidity Map / Next Event
          │  supplies LiquidityContext (seam already reserved)
          ▼
  OE-1  Opportunity Engine   (THIS DOC) → what setup is present, where in its life,
          │  consumes MSE state            how reliable for THIS trader
          ▼
  MSE-1A Market State Engine (SHIPPED) → the environment: Trending / RangeBound /
                                          Expansion / Compression + confidence
```

**The contract between layers is one-directional and already established:**
- MSE answers *"what is the market doing structurally?"* — OE **reads** `MarketStateResult`, never recomputes state.
- OE answers *"what tradeable setup exists here, what stage is it in, and what is the
  trader's own record with it?"*
- LE will answer *"where is liquidity / what are the barriers?"* — OE **accepts** an
  optional `LiquidityContext` (the seam MSE already reserved), uses it when present,
  and degrades gracefully to price-only when it's `null`. OE never computes liquidity
  levels itself. The Liquidity Map / Barrier Above / Barrier Below / Next Event /
  Market Context fields stay LE-owned placeholders and are **out of OE-1 scope**.

**OE-1 is the engine that owns the Current Opportunity card's identity, lifecycle, and
reliability** — exactly the five fields `task.md` lists, and nothing else on the card.

---

## 1. Scope — the five OE-owned fields (and only these)

From the Current Opportunity audit, OE-1 powers exactly five hard-coded fields. The
rest of the card belongs to MSE (already wired) or LE (future):

| Field (card) | Today | OE-1 owns | Concern |
|---|---|---|---|
| **Opportunity Name** ("Pullback Continuation") | hard-coded | ✅ | Identity |
| **Pattern** ("Pullback Continuation") | hard-coded | ✅ | Identity |
| **Evidence Bullets** (3 "why" lines) | hard-coded | ✅ | Quality |
| **Reliability** ("71% (84)") | hard-coded | ✅ | Quality (personal) |
| **Setup Lifecycle** (Forming→…→Invalidated) | hard-coded `$current='Active'` | ✅ | Lifecycle |
| Environment / Confidence / Contributors | **MSE (wired)** | ❌ | environment |
| Barrier Above/Below · Next Event · Market Context · Liquidity Map | hard-coded | ❌ → **LE** | liquidity |

The five OE fields collapse into **three concerns**, which become the engine's three
internal stages:

1. **Identity** — *what* it is → Opportunity Name + Pattern.
2. **Lifecycle** — *where in its life* it is → the five-stage bar.
3. **Quality** — *why it's firing* (Evidence) + *how it's worked for you* (Reliability).

> **Non-negotiable (MK-1 §11 principle):** every OE output line is either a **factual
> market observation** (Evidence) or a **descriptive personal-record annotation**
> (Reliability). OE makes **no market calls** ("longs favorable"), **no advice**
> ("you should enter"), and **no grade** ("good setup"). The forbidden-vocabulary
> guard that protects MSE/analytics/replay copy extends verbatim to every OE string.

---

## 2. Reuse map — what OE-1 stands on (build nothing that exists)

OE-1 is largely **composition** of shipped services. The genuinely new code is the
catalog + lifecycle machine + the result DTO/orchestrator.

| Need | Reuse (shipped) | New in OE-1 |
|---|---|---|
| Environment / regime | `MarketStateEngine::classify()` → `MarketStateResult` | — (consume only) |
| Price feature vector | `MarketFeatureSet` → `MarketFeatures` (already instrument-agnostic) | — |
| Candle access | `MarketDataProvider` (existing seam) + `FakeMarketDataProvider` (tests) | — |
| Pattern-definition shape | `Patterns/PatternDefinition` (name + direction + matcher + conditions) — the proven closure-matcher idiom | `OpportunitySetup` (state-gated analogue) |
| Pattern occurrence history | `PatternStats` / `PatternDetection::record()` (occurrence counts, trust tiers) | reliability reads the trader's **own** record instead (see below) |
| "Your edge × regime" spine | `MarketMatchService::forToday()` → `MarketMatchScore`, `CockpitSetup` (name+direction+tier+occurrences) | OE generalizes this into per-opportunity reliability |
| **Trader's own outcomes** (the personal annotation) | `AnalyticsService::instrumentOutcomes()` / `outcomeBaseline()` / `planAdherence()` — n≥5 gated, descriptive, derive-on-read | — (consume only) |
| Liquidity (future) | `DTOs/LiquidityContext` seam (already exists) | accept + degrade; never compute |
| System→trader translation | `MarketStatePresenter` pattern (vocab-guarded translator) | `OpportunityPresenter` (same shape) |

**Decision — the OE catalog is separate from the OI `PatternLibrary`.** The existing
`PatternLibrary` matches `OiMigrationView` (option-chain flow) and is a research/OI
tool. OE setups are **price-structure + MSE-state gated** ("Pullback Continuation" is
a trend-pullback, not an OI migration). OE introduces its own `OpportunityCatalog`
reusing the *idiom* (closure matcher, human-readable conditions, category) but keyed
off `(MarketStateResult, MarketFeatures, ?LiquidityContext)`. When LE ships, OI/flow
signals can be folded in as additional matcher inputs without changing the contract.

---

## 3. The four-MVP catalog (mirrors MSE's "four states", not more)

Keep OE-1 deliberately small — the four opportunities already rendered on the card,
each gated by the MSE state it can only exist in. This is the OE analogue of "four
states, not six".

| Opportunity (Name = Pattern key) | Valid MSE state(s) | Direction | Plain meaning |
|---|---|---|---|
| **Pullback Continuation** | `Trending` | with-trend | counter-trend pause inside a trend, then resumption |
| **Breakdown Test** | `RangeBound`, `Trending(Down)` | bear | price pressing a lower boundary that may fail |
| **Range Expansion** | `Compression` → `Expansion` | neutral→breakout | a coil resolving into a directional move |
| **Trend Exhaustion** | `Trending` (late) | counter-trend | a mature trend losing efficiency |

Plus the honest sentinel **`NoOpportunity`** (no setup clears the floor / MSE is
`Unknown` / warmup) — the OE equivalent of MSE's `Unknown`. The card already has a
"Not enough data yet" empty state to render it.

> Every catalog entry is **data, not code branches** — a definition object with a
> matcher closure and a weight map, exactly like `PatternDefinition`. Adding a fifth
> opportunity later is a catalog entry, not an engine change. Phase-2 candidates
> (e.g. `Reversal Candidate`) wait for MSE Phase-2 candidate states.

---

## 4. Per-field design (the `task.md` deliverable, field-by-field)

For each OE-owned field: **source data · domain model · scoring model · stage machine
· DTO output · Card 1 mapping · tests.**

### 4.1 — Opportunity Name & Pattern (Identity)

- **Source data:** `MarketStateResult` (which state we're in → gates the catalog) +
  `MarketFeatures` (the matcher inputs) + the matched `OpportunitySetup` definition.
  No external data.
- **Domain model:** `OpportunitySetup` (readonly): `key` (canonical Pattern, e.g.
  `pullback_continuation`), `displayName` (Opportunity Name, e.g. "Pullback
  Continuation"), `direction` (`OpportunityDirection`), `validStates: MarketState[]`,
  `matcher: Closure(MarketStateResult, MarketFeatures, ?LiquidityContext): float`
  returning a 0–1 fit, `conditions: string[]` (factual confirmation predicates, reused
  as Evidence seeds), `weights` (per-setup weight map → no literals in the detector).
- **Scoring model:** Name/Pattern are **not** independently scored — they are the
  identity of the **winning** setup, chosen by the OE scorer (§5). Pattern = `key`;
  Name = `displayName`. They may diverge when a setup has variants (e.g.
  `pullback_continuation` key → "Pullback Continuation" name); on the current card they
  coincide.
- **Stage machine:** n/a (identity is stable for the life of an opportunity instance;
  it's the *stage* that moves, §4.3).
- **DTO output:** `OpportunityResult.primary.name`, `.pattern`, `.direction`.
- **Card 1 mapping:** line 55 `<h2>` ← `primary.name`; line 144 `Pattern:` ←
  `primary.name`. (Same string today; both read one source.)
- **Tests:** catalog unit tests — each fixture state+features → the expected winning
  `key`/`displayName`; a non-matching environment → `NoOpportunity`; state-gate test
  (a Pullback setup never fires outside `Trending`).

### 4.2 — Evidence Bullets (Quality — factual "why")

- **Source data:** the matched setup's satisfied `conditions` + the relevant
  `MarketFeatures` values + (optionally) MSE's own `StateEvidence`. **Price/structure
  facts only.** Liquidity-flavored bullets ("Liquidity remains above price at 25,000")
  are **LE-owned** and stay placeholders until LE supplies `LiquidityContext` — OE
  emits the price-structure subset for MVP.
- **Domain model:** reuse `DTOs/StateEvidence` (`label` + `weight`) — the same
  vocab-guarded, factual line MSE already uses. OE builds an `OpportunityEvidence[]`
  list (type-alias of the same shape) so the Evidence and Contributors lists render
  identically and share the guard.
- **Scoring model:** evidence lines are **derived, not scored** — each satisfied
  matcher condition templates one factual label ("Counter-trend pullback retraced to
  the 20-bar mean", "Prior swing high reclaimed", "Directional efficiency 0.71").
  Labels are **templated, never free-form** (R5 in MSE risk table — keeps the vocab
  guard enforceable). Ordered by the condition's weight.
- **Stage machine:** evidence is recomputed each tick; lines drop off as their
  predicate stops holding (this is also what *feeds* the lifecycle invalidation, §4.3).
- **DTO output:** `OpportunityResult.primary.evidence: StateEvidence[]`.
- **Card 1 mapping:** lines 78–89 `<ul>` ← `@forelse primary.evidence` (replaces the 3
  hard-coded `<li>`s), with a "Not enough data yet" empty state (already the pattern
  used for Contributors).
- **Tests:** evidence unit test — a known fixture produces the expected ordered labels;
  **vocabulary guard** over every produced label (no advice/causal/judgmental words);
  empty-when-`NoOpportunity` test.

### 4.3 — Setup Lifecycle (the stage machine)

- **Source data:** `MarketFeatures` over the working timeframe (confirmation +
  invalidation predicates), `asOf` (for dwell/age), and the previous committed
  `OpportunityResult` (for hysteresis). No external data.
- **Domain model:** `enum OpportunityStage: Forming, Confirmed, Active, Expiring,
  Invalidated` (+ `NoOpportunity` sentinel handled at engine level). Each
  `OpportunitySetup` declares **stage predicates**: `confirms(features): bool`,
  `activates(features): bool`, `expires(features, age): bool`, `invalidates(features):
  bool` (closures, same idiom as the matcher).
- **Scoring model:** the stage itself is categorical, not a score — but the engine
  exposes `stageProgress: float` (0–1 within the current stage, the OE analogue of
  MSE's `transitionProgress`) so the lifecycle bar can show "advancing toward
  Confirmed". Progress = dwell-bars-in-predicate ÷ `confirmDwell`.
- **Stage machine (the core of OE-1):**

  ```
  Forming ──confirms()&dwell──▶ Confirmed ──activates()──▶ Active
     │                              │                          │
     │                              └────────expires()─────────┤
     ▼ invalidates() (from any stage)                          ▼
  Invalidated ◀───────────────────────────────────────── Expiring ──TTL──▶ Invalidated
  ```

  - Forward transitions require the predicate to hold for `confirmDwell` bars
    (**hysteresis — reuse MSE's dwell idea verbatim** so the card neither flaps nor
    lags), mirroring `MarketStateEngine` hysteresis.
  - `invalidates()` is checked **every tick from every stage** and short-circuits to
    `Invalidated` (e.g. trend structure broke → a Pullback Continuation is dead).
  - `Expiring` is entered when the opportunity is `Active` but its driving features
    decay below the activation floor; a TTL (`expiryBars` in the setup) then commits
    `Invalidated`.
  - MSE-state change is a hard invalidator: if the opportunity's `validStates` no
    longer contains `primary.state`, it goes `Invalidated` regardless of price.
- **DTO output:** `OpportunityResult.primary.stage: OpportunityStage`,
  `.stageProgress: float`, `.stageSince: CarbonImmutable`.
- **Card 1 mapping:** lines 105–140 lifecycle bar ← `primary.stage` (replaces
  `$current='Active'`); the inter-node fill uses `stageProgress`. The pattern metadata
  bar's implicit "Active" reads the same enum.
- **Tests:** `OpportunityLifecycleTest` — Forming→Confirmed only after `confirmDwell`
  (a 1-bar confirmation blip does **not** advance); `invalidates()` short-circuits from
  every stage; MSE-state change forces `Invalidated`; `Expiring`→`Invalidated` on TTL;
  determinism (same inputs ⇒ same stage).

### 4.4 — Reliability (Quality — the personal annotation)

- **Source data:** **the trader's own closed-trade history**, read **only** through
  `AnalyticsService` (load-bearing invariant — never bypass to queries/models):
  `instrumentOutcomes()` / `outcomeBaseline()` scoped to this user + the opportunity's
  pattern/instrument. This is the line that satisfies MK-1 §11 — the market signal
  (the setup) carries a personal record or it doesn't ship.
- **Domain model:** `OpportunityReliability` (readonly): `winRate: ?float`,
  `sampleSize: int`, `avgR: ?float`, `tier: ReliabilityTier`
  (`High/Medium/Low/Validating`), `sufficient: bool`.
- **Scoring model:** **cohort split, never correlation** (analytics invariant). Win%
  and sample come straight from `AnalyticsService`. **n≥5 gate** (the analytics
  insufficient-sample rule): below the floor, `tier=Validating`, `sufficient=false`,
  and the card shows the explicit "Not enough data yet (n=X, need 5)" copy — never a
  fabricated number. Tier from sample + win%, reusing `CockpitSetup`'s trust-tier
  ladder so language is consistent with MK-1.
- **Stage machine:** n/a (reliability is a backward-looking record, independent of the
  live stage).
- **DTO output:** `OpportunityResult.primary.reliability: OpportunityReliability`.
- **Card 1 mapping:** line 146 `Reliability: 71% (84)` ←
  `reliability.winRate` + `reliability.sampleSize` (or the insufficient-sample copy when
  `!sufficient`).
- **Tests:** `OpportunityReliabilityTest` against a seeded `AnalyticsService` —
  n≥5 → win%+sample rendered; n<5 → "Not enough data yet (n=X, need 5)"; **vocabulary
  guard** (descriptive only); **user-scoping test** (single-tenant invariant — never
  reads another user's record).

---

## 5. Opportunity scoring (which setup wins, and the 0–10 strength)

The card shows one **primary** opportunity (plus the "Other Opportunities" rail).
Selection mirrors MSE's argmax + the `MarketMatchService` "edge × regime" idea:

```
setupFit       = matcher(MarketStateResult, MarketFeatures, ?LiquidityContext)   // 0..1, per catalog entry
environmentFit = MarketStateResult.primary.confidence                            // MSE — gates by regime quality
personalEdge   = reliability.sufficient ? normalize(reliability.winRate, avgR) : 0.5  // neutral prior when n<5

opportunityScore = 0.50·setupFit + 0.30·environmentFit + 0.20·personalEdge
primary          = argmax(opportunityScore) over the catalog, if ≥ floor else NoOpportunity
displayStrength  = round(opportunityScore × 10, 1)        // the "/10" on the card
```

- **Weights live in config/catalog**, not in the scorer body — same discipline as
  `InstrumentProfile` weights in MSE (no literals in logic).
- **`personalEdge` uses a neutral 0.5 prior when n<5** so a brand-new trader still gets
  a setup ranked by market structure, while the Reliability field honestly says
  "Validating". The score never *invents* an edge.
- **MSE gates first:** if `MarketStateResult.primary.state == Unknown` (warmup/stale),
  OE short-circuits to `NoOpportunity` — OE never asserts an opportunity the
  environment engine can't stand behind.

> This scorer is also what powers the **Other Opportunities** rail (the non-winning
> catalog entries, ranked) and the **Worth Watching** list — but those are *follow-on
> cards*, out of this slice. OE-1 wires **Card 1 (Current Opportunity) only**, exactly
> as MSE-1A wired Card 1 only.

---

## 6. Public DTO (the engine's output contract)

```
final readonly class OpportunityResult {
    string                 $instrument;
    CarbonImmutable        $asOf;
    Timeframe              $timeframe;
    OpportunityReading     $primary;        // the winning setup (or NoOpportunity sentinel)
    OpportunityReading[]   $others;         // ranked rest of catalog — feeds Other Opportunities (later card)
    string                 $marketStateRef; // MarketStateResult.engineVersion it was built on (provenance)
    ?string                $reason;          // set when NoOpportunity (NO_SETUP / MSE_UNKNOWN / WARMUP)
    string                 $engineVersion;  // 'oe-1'
}

final readonly class OpportunityReading {
    string                 $pattern;        // catalog key   → Card "Pattern"
    string                 $name;           // display label → Card "Opportunity Name"
    OpportunityDirection   $direction;
    OpportunityStage       $stage;          // → lifecycle bar
    float                  $stageProgress;  // 0..1 within stage
    CarbonImmutable        $stageSince;
    float                  $fit;            // setupFit
    float                  $score;          // opportunityScore 0..1
    float                  $displayStrength;// round(score×10,1) → "/10"
    StateEvidence[]        $evidence;       // → Evidence bullets (factual)
    OpportunityReliability $reliability;    // → Reliability (personal, n≥5 gated)
}

enum OpportunityStage:     Forming, Confirmed, Active, Expiring, Invalidated;
enum OpportunityDirection: WithTrend, CounterTrend, Bull, Bear, Neutral;
enum ReliabilityTier:      High, Medium, Low, Validating;

final readonly class OpportunityReliability { ?float $winRate; int $sampleSize; ?float $avgR; ReliabilityTier $tier; bool $sufficient; }
final readonly class OpportunitySetup { /* §4.1: key, displayName, direction, validStates[], matcher, stage predicates, conditions[], weights */ }
```

`StateEvidence`, `MarketState`, `MarketStateResult`, `MarketFeatures`, `Timeframe`,
`LiquidityContext` are **reused** from MSE/MarketData (no duplication).

---

## 7. Architecture — classes & file structure (no migrations)

```
app/Domain/MarketData/Opportunity/         (new sub-namespace under the existing context)
  Enums/
    OpportunityStage.php
    OpportunityDirection.php
    ReliabilityTier.php
  DTOs/
    OpportunityResult.php
    OpportunityReading.php
    OpportunityReliability.php
    OpportunitySetup.php
  Catalog/
    OpportunityCatalog.php          (the 4 definitions; ::all() / ::find(key) — mirrors PatternLibrary)
  Services/
    OpportunityDetector.php         (catalog × features × MSE → scored candidates)   [§5]
    OpportunityLifecycle.php        (stage machine + hysteresis)                     [§4.3]
    OpportunityReliabilityService.php (AnalyticsService → per-setup record)          [§4.4]
    OpportunityEngine.php           (orchestrator: MSE → detect → stage → score → reliability → OpportunityResult)

app/Livewire/Market/Support/
  OpportunityPresenter.php          (system→trader translator; vocab-guarded; mirrors MarketStatePresenter)
  (edit) TraderCockpitComposer.php  (already composes MSE; add OE reads — Card 1 only)
  (edit) trader-cockpit/index.blade.php (replace the 5 hard-coded OE fields)

tests/Feature/Domain/MarketData/Opportunity/
  OpportunityCatalogTest.php
  OpportunityDetectorTest.php
  OpportunityLifecycleTest.php
  OpportunityReliabilityServiceTest.php
  OpportunityEngineTest.php
  OpportunityDeterminismTest.php
  OpportunityVocabularyTest.php
tests/Feature/Admin/
  (extend) TraderCockpitStateTest.php   (Card 1 OE wiring proof)
tests/Support/MarketData/
  (reuse) CandleSeriesFactory, InstrumentProfileFixtures  +  OpportunityScenarioFactory (seeds AnalyticsService records)
```

Binds in `DomainServiceProvider` alongside `MarketStateEngine`: the `OpportunityCatalog`,
the three services, and `OpportunityEngine`. **No new tables, no migrations** — OE is
derive-on-read (state from MSE, candles via the provider, record via AnalyticsService),
consistent with MSE-1A and the analytics "no snapshots" invariant.

---

## 8. Build sequence (each step green before the next)

| Step | Deliverable | Gate to pass |
|---|---|---|
| 1 | **Enums + DTOs** (`OpportunityStage/Direction`, `ReliabilityTier`, `OpportunityResult/Reading/Reliability/Setup`) | construction + helper unit tests green |
| 2 | **`OpportunityCatalog`** — the 4 state-gated setup definitions (matchers + stage predicates + weights) | catalog unit tests: state-gating + matcher fit per fixture |
| 3 | **`OpportunityDetector`** + scorer (§5) | argmax + `displayStrength` + `NoOpportunity` floor + MSE-Unknown short-circuit |
| 4 | **`OpportunityLifecycle`** (stage machine + hysteresis) | Forming→…→Invalidated transitions; dwell blip-guard; state-change invalidation; determinism |
| 5 | **`OpportunityReliabilityService`** (AnalyticsService read) | n≥5 gate; user-scoping; "Not enough data yet" path; vocab guard |
| 6 | **`OpportunityEngine`** orchestrator | end-to-end on fixtures: MSE result → full `OpportunityResult`; determinism + vocabulary guards green |
| 7 | **`OpportunityPresenter`** + **wire Current Opportunity (Card 1 only)** | `TraderCockpitStateTest` green: card shows dynamic Name/Pattern/Evidence/Reliability/Stage; old hard-coded strings gone — **then stop** |

> Bottom-up, identical philosophy to MSE-1A: pure data → catalog → scoring → stage
> machine → reliability → orchestration → Card-1 wiring. Stop at Step 7 — Other
> Opportunities, Worth Watching, Setup Journey, and Position Coach are **separate
> follow-on slices**, not part of OE-1's first build (same fence MSE-1A held at Card 1).

---

## 9. Test coverage plan

| Layer | Test type | Covers |
|---|---|---|
| Enums/DTOs | unit | construction, `displayStrength` math, stage/tier helpers |
| `OpportunityCatalog` | unit | each setup's matcher fit on matching/non-matching fixtures; **state-gating** (no setup fires outside `validStates`) |
| `OpportunityDetector` | unit | argmax selection; floor → `NoOpportunity`; MSE-`Unknown` short-circuit; score = weighted blend |
| `OpportunityLifecycle` | unit | every transition; **dwell hysteresis** (1-bar blip no advance); invalidate-from-any-stage; TTL expiry; MSE-state-change invalidation |
| `OpportunityReliabilityService` | integration | n≥5 render vs n<5 "Not enough data yet"; **user-scoped** (single-tenant); descriptive-only |
| `OpportunityEngine` | unit | per-fixture full `OpportunityResult`; provenance (`marketStateRef`); determinism |
| vocabulary | unit | every Evidence/Reliability/Presenter string passes the **forbidden-vocabulary guard** |
| Card 1 | **integration (Livewire)** | trending fixture + seeded record ⇒ "Pullback Continuation", a real evidence line, "Active", "71% (84)"; old hard-coded `Trend aligned`-era strings gone |

Determinism, instrument-agnosticism (inherited via MSE/`MarketFeatures`), and the
vocab guard are the three cross-cutting guarantees — same as MSE-1A.

---

## 10. Phase fence (what OE-1 deliberately does NOT do)

| Deferred | Why | Returns in |
|---|---|---|
| Liquidity-flavored evidence / Barriers / Liquidity Map / Next Event / Market Context | belong to **LE-1**; OE accepts `LiquidityContext` and degrades to price-only | LE-1 (OE reads it, no contract change) |
| `Reversal Candidate` / `Exhaustion Candidate` opportunities | depend on MSE Phase-2 candidate states | after MSE Phase 2 |
| Other Opportunities rail / Worth Watching / Setup Journey / Position Coach wiring | follow-on cards; OE-1 wires **Card 1 only** | OE-1 follow-on slices |
| `opportunity_snapshots` table / history | no replay/DEBRIEF consumer yet; derive-on-read for now | when a DEBRIEF consumer exists (mirrors MSE Phase-2 snapshot) |
| OI/flow signals folded into matchers | OE-1 is price-structure + MSE-state gated; OI library stays a separate research tool | when LE/flow fusion is designed |

**Recommended program order is unchanged:** MSE (done) → **design OE-1 (this doc)** →
implement OE-1 → design LE-1 → implement LE-1. OE stays a pure composition of
environment (MSE) + setup catalog + the trader's own record; it never becomes
state-aware-from-scratch or liquidity-computing — that keeps each engine's
responsibility single and its tests deterministic.

---

## 11. Definition of done (OE-1 design slice)

This document is the deliverable: **no implementation code**. It defines, for every
OE-owned Current Opportunity field, its source data, domain model, scoring model,
stage machine, DTO output, Card-1 mapping, and required tests; a four-entry catalog;
the engine's public DTO; the file structure with no migrations; a 7-step build
sequence; the test plan; and the LE/MSE phase fence. Implementation begins at Step 1
only on approval.
