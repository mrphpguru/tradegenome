# MSE-1 · Market State Engine — Architecture & Design

> **Canonical for MSE-1 · Market State Engine (design complete, no code).** Read
> before adding any market-state classification, before extending
> `RegimeClassifier`, or before wiring a cockpit card to "what is the market
> doing right now". This document is **design first — no implementation.**
>
> **Scope note:** MSE-1 supersedes the two ad-hoc classifiers that exist today
> (`Services/RegimeClassifier` — coarse, EOD, 5 session regimes; and the
> `MarketStructure.classification` string). They remain in place until MSE-1
> ships behind the same seam; §12 covers the cutover.

---

## 0. Why this exists (the one-line job)

> **Given an instrument and a moment in time, name the market's structural state,
> say how confident we are, and show the evidence — without making a call.**

Four cockpit surfaces currently each infer "what kind of market is this?"
independently and inconsistently:

| Consumer | What it asks the engine | Today's (wrong) source |
|---|---|---|
| **Current Opportunity** (Card 1) | "Is the environment one where this setup belongs?" | hard-coded `Environment: Trending` string |
| **Setup Journey** (Card 2) | "Has the state changed since the setup formed?" | not wired |
| **Other Opportunities** (Card 4) | "Which latent setups fit the current state?" | not wired |
| **Position Coach** (Card 5) | "Did the state shift against an open position?" | not wired |

MSE-1 makes the state a **single, shared, versioned read** all four consume. One
engine, one vocabulary, one confidence scale.

### Non-goals (hard guardrails)

- **It is not a prediction.** Two of the six states are explicitly named
  `*_CANDIDATE` — the engine reports *conditions are present*, never *it will
  happen*. This is the same descriptive-only stance enforced across the analytics
  and cockpit layers (`docs/MARKETS_INSTRUMENT_COCKPIT.md` §0).
- **It issues no advice.** No "buy", "sell", "favorable", "good". State labels are
  structural facts; the personal layer (Match Score, Position Coach) interprets
  them *for the user*, separately.
- **It is not a trade manager or signal generator.** It classifies; it never acts.
- **It does not own data.** It is a pure derive-on-read consumer of the
  `MarketDataProvider` seam + option-chain warehouse. No new market data tables
  (one optional, additive *snapshot* table for replay — §6.4).

---

## 1. Business Architecture

### 1.1 Output states (the canonical six)

| # | State | Plain-English meaning | One-word feel |
|---|---|---|---|
| 1 | `TRENDING` | Price is making sustained directional progress; one side is in control. | Directional |
| 2 | `RANGE_BOUND` | Price oscillates between two boundaries with no net progress. | Contained |
| 3 | `EXPANSION` | Volatility and range are increasing; the market is moving wider/faster than its own recent baseline. | Opening up |
| 4 | `COMPRESSION` | Volatility and range are contracting; the market is coiling into a tighter band. | Coiling |
| 5 | `REVERSAL_CANDIDATE` | A prior directional move shows structural + momentum conditions associated with a turn; not yet confirmed. | Turning? |
| 6 | `EXHAUSTION_CANDIDATE` | A directional move is extended and decelerating; conditions associated with the move running out of fuel. | Tiring |

**Direction** is an *attribute*, not a separate state: `TRENDING` and the two
`*_CANDIDATE` states carry a `direction ∈ {UP, DOWN}`. `RANGE_BOUND`,
`EXPANSION`, `COMPRESSION` carry `direction = NONE` (expansion/compression are
about *volatility*, which is directionless — direction, if any, lives in the
secondary state, §4.4).

Two reserved sentinels (not in the canonical six, but the engine must be able to
emit them honestly):
- `UNKNOWN` — inputs insufficient to classify (warmup, data gap).
- `UNDEFINED` — instrument not supported / no profile.

### 1.2 The states are two orthogonal axes

A common design error is treating these six as mutually exclusive peers. They are
not. They live on two axes, which is what makes a clean state machine possible:

```
            VOLATILITY AXIS
   COMPRESSION  ←──────────────→  EXPANSION
                     │
   ─────────────────┼─────────────────  DIRECTION AXIS
                     │
   RANGE_BOUND  ←──────────────→  TRENDING
```

- **Direction axis:** `RANGE_BOUND` (no net progress) ↔ `TRENDING` (net progress).
- **Volatility axis:** `COMPRESSION` (contracting) ↔ `EXPANSION` (expanding).
- The two **`*_CANDIDATE`** states are *transition markers* layered on top: they
  only have meaning relative to an existing `TRENDING` state (you can only reverse
  or exhaust a trend). They are the engine's way of flagging the leading edge of a
  probable axis move **before** it completes.

The engine therefore emits a **primary state** (the dominant read) and an optional
**secondary state** (the other axis), e.g. `TRENDING_UP` + `EXPANSION`. Consumers
that want one label use the primary; richer cards (Setup Journey) use both.

### 1.3 Where it lives

```
app/Domain/MarketData/
  Services/
    MarketStateEngine.php              ← NEW · the orchestrator (pure, derive-on-read)
    StateDetectors/                    ← NEW · one detector per state (strategy pattern)
      TrendingDetector.php
      RangeBoundDetector.php
      ExpansionDetector.php
      CompressionDetector.php
      ReversalCandidateDetector.php
      ExhaustionCandidateDetector.php
    MarketFeatureSet.php               ← NEW · derives the normalized feature vector
    InstrumentProfileRegistry.php      ← NEW · per-instrument calibration
  DTOs/
    MarketStateResult.php              ← NEW
    MarketStateReading.php             ← NEW (one state's score + evidence)
    MarketFeatures.php                 ← NEW
    InstrumentProfile.php              ← NEW
  Enums/
    MarketState.php                    ← NEW
    StateDirection.php                 ← NEW
    StateConfidenceTier.php            ← NEW
  Contracts/
    StateDetector.php                  ← NEW (interface every detector implements)
```

Mirrors the existing seam style (`Contracts/`, `DTOs/`, `Enums/`, `Services/`). No
new top-level structure; it extends `app/Domain/MarketData/`.

### 1.4 Design principles

1. **Instrument-agnostic by construction.** No detector ever sees a raw price or a
   raw point value. They see a **normalized feature vector** (ATR-relative,
   percent-of-price, percentile ranks). NIFTY and Natural Gas differ only in their
   `InstrumentProfile` (thresholds + which inputs exist), never in detector logic.
2. **Derive-on-read.** State is computed from candles + the option-chain warehouse
   on demand. Nothing is precomputed or cached as a primary record (the binding
   analytics invariant). Optional snapshotting is *additive history for replay*,
   never the source of truth (§6.4).
3. **Graceful degradation by input tier.** The richest read uses candles + option
   chain + breadth. With only candles, the engine still classifies all six states.
   With neither (cold provider), it returns `UNKNOWN` with a reason — never a fake
   label. (§3.1)
4. **Confidence is first-class, never hidden.** Every result carries a 0–1 score, a
   0–10 display value, and a tier (`HIGH`/`MEDIUM`/`LOW`/`INSUFFICIENT`). A
   low-confidence `TRENDING` and a high-confidence `TRENDING` are different facts.
5. **Hysteresis over flapping.** The state machine resists single-bar flips
   (dwell + margin rules, §5) so the cockpit doesn't strobe between states.
6. **Candidate ≠ prediction.** `*_CANDIDATE` describes present, observable
   conditions. The copy and the DTO field names both encode this.

---

## 2. Detection Framework

### 2.1 Required inputs

The engine reads from **three input tiers**. Each tier is independently optional;
the engine declares which tiers were available in the result.

| Tier | Source (all exist today) | Provides | Required? |
|---|---|---|---|
| **T1 · Price/Candles** | `MarketDataProvider::getCandles()` (+ live `MarketQuoteProvider` for the forming bar) | OHLC(V) series on the working timeframe | **Yes** — the spine. No candles ⇒ `UNKNOWN`. |
| **T2 · Option structure** | `OptionChainAnalytics`, `OptionChainHistory`, `WallMigration`, `PcrCalculator` (Kotak captures) | walls, wall migration, PCR + ΔPCR, max-pain distance, ATM OI build-up | Optional — boosts confidence, enables stronger `REVERSAL`/`EXHAUSTION` evidence |
| **T3 · Breadth** | `IndexBreadthService` (indices only) | advancers/decliners, % above VWAP | Optional — index-only; breadth divergence is a reversal input |

> **Working timeframe** is per-instrument (profile, §2.4). Default 5m intraday,
> with a 15m "context" timeframe for slope/regime stability. The engine computes
> on the working TF and uses the context TF only as a confirmation gate.

### 2.2 The normalization layer (this is what makes it instrument-agnostic)

`MarketFeatureSet` turns raw candles into a **dimensionless feature vector**. Every
feature is expressed in one of three normalized units so a threshold means the same
thing for NIFTY (~0.5% ATR) and Natural Gas (~2–3% ATR):

- **ATR-relative (`/ATR`):** distances and moves divided by current ATR(n).
  e.g. `net_move_atr = (close − close[n]) / ATR`.
- **Percent-of-price (`%`):** `(value / close) × 100`.
- **Percentile rank (`pctile`):** where today's value sits in its own trailing
  distribution (e.g. ATR(14) vs its 60-session range → "volatility percentile").
  Percentiles are *inherently* instrument-agnostic — 0.9 means "wider than 90% of
  this instrument's own recent history" regardless of absolute scale.

#### Core derived features (computed, never stored — per `marketdataarchitecture.md`)

| Feature | Definition (normalized) | Feeds |
|---|---|---|
| `atr` | Wilder ATR(profile.atrPeriod) on working TF | normalization base |
| `atr_pctile` | percentile of `atr` vs trailing N sessions | Expansion / Compression |
| `net_move_atr` | net close-to-close move over `trendLookback`, in ATR units | Trending |
| `trend_slope_r2` | R² of linear regression of close over `trendLookback` | Trending quality |
| `directional_ratio` | \|net move\| ÷ sum of \|bar moves\| (a.k.a. efficiency ratio, 0–1) | Trending vs choppy |
| `range_containment` | fraction of last N closes inside the [boundary_lo, boundary_hi] band | Range Bound |
| `boundary_touches` | count of swings tagged at each boundary | Range Bound |
| `range_expansion_ratio` | current bar TR ÷ ATR, and `range(N) ÷ range(2N)` | Expansion |
| `squeeze_ratio` | Keltner/Bollinger band-width percentile (low = squeeze) | Compression |
| `inside_bar_run` | consecutive inside/narrowing-range bars | Compression |
| `momentum` | RSI(profile.rsiPeriod) and its slope | Reversal / Exhaustion |
| `momentum_divergence` | price higher-high while momentum lower-high (or mirror) | Reversal candidate |
| `extension_z` | z-score of close vs mean (distance from VWAP/MA in σ) | Exhaustion candidate |
| `move_age` | bars since the current directional leg began | Exhaustion candidate |
| `failed_break` | a close back inside a level within K bars of breaking it | Reversal candidate |
| `wall_flip` (T2) | call/put wall migration direction (`WallMigration`) | Reversal / Exhaustion |
| `pcr_reversal` (T2) | sign change / extreme in ΔPCR (`PcrCalculator`) | Reversal candidate |
| `maxpain_dist` (T2) | distance to max pain in ATR units | Exhaustion candidate |
| `breadth_div` (T3) | new price extreme not confirmed by breadth | Reversal candidate |

All indicator periods, lookbacks and thresholds come from the `InstrumentProfile`
(§2.4) — the detectors hold **no literals**.

### 2.3 Detection logic — per state

Each detector is a pure function `(MarketFeatures, InstrumentProfile) → MarketStateReading`
returning a **raw fit score in [0,1]** plus the evidence list that produced it.
Scores are **soft** (weighted, saturating sub-scores), not hard booleans, so
confidence is continuous. The full per-state spec — human explanation, exact
detection logic, transition rules, and example DTO — is in **§7**. Summary of the
dominant signals:

| State | Fires when (normalized) |
|---|---|
| `TRENDING` | `directional_ratio` high **and** `\|net_move_atr\|` ≥ profile.trendMoveAtr **and** `trend_slope_r2` high; context-TF slope agrees |
| `RANGE_BOUND` | `range_containment` high **and** `\|net_move_atr\|` low **and** ≥2 touches each boundary **and** `directional_ratio` low |
| `EXPANSION` | `atr_pctile` high **and** rising **and** `range_expansion_ratio` > 1 (current range > recent baseline) |
| `COMPRESSION` | `squeeze_ratio` low (band-width percentile low) **and** `atr_pctile` low and falling **and** `inside_bar_run` ≥ profile.minInsideBars |
| `REVERSAL_CANDIDATE` | a prior `TRENDING` leg **and** (`momentum_divergence` ∨ `failed_break`) **and** ≥1 of {`wall_flip`, `pcr_reversal`, `breadth_div`} confirming |
| `EXHAUSTION_CANDIDATE` | a prior `TRENDING` leg **and** `move_age` high **and** `\|extension_z\|` high **and** `momentum` decelerating (slope toward 0) **and** optional climactic `range_expansion_ratio` spike |

### 2.4 Per-instrument calibration (`InstrumentProfile`)

The **only** place instrument-specific knowledge lives. NIFTY/BANKNIFTY are
low-ATR, chain-rich index instruments; Natural Gas/Crude are high-ATR,
news-driven MCX commodity futures (chain present but thinner, longer session to
23:30, gappy on global cues). Detectors never branch on instrument — they read
this profile.

```
InstrumentProfile {
  symbol:            "NIFTY" | "BANKNIFTY" | "NATURALGAS" | "CRUDEOIL" | ...
  assetClass:        INDEX | COMMODITY_FUT
  workingTimeframe:  5m   | 5m       | 5m         | 5m
  contextTimeframe:  15m
  atrPeriod:         14
  atrPctileLookback: 60 (sessions)
  trendLookback:     20 (bars)
  trendMoveAtr:      1.5  | 1.5      | 2.0        | 2.0     // commodities need a bigger move to call a trend
  trendR2Min:        0.55
  rangeContainMin:   0.80
  squeezePctileMax:  0.20
  minInsideBars:     3
  rsiPeriod:         14
  extensionZTrigger: 2.0  | 2.0      | 2.5        | 2.5
  hasOptionChain:    true | true     | true(thin) | true(thin)
  hasBreadth:        true | true     | false      | false
  sessionWindow:     09:15–15:30    | ...        | 09:00–23:30 (MCX)
  gapAware:          false| false    | true       | true    // commodities gap on overnight global moves
}
```

A default `COMMODITY_FUT` and default `INDEX` profile cover any unconfigured
instrument so the engine degrades to sensible behavior rather than `UNDEFINED`.

---

## 3. Confidence Framework

### 3.1 Data-availability gate (runs first)

```
available_tiers = {T1?, T2?, T3?}
if T1 missing                          → MarketStateResult(UNKNOWN, reason: NO_PRICE_DATA)
if bars < profile.warmupBars           → MarketStateResult(UNKNOWN, reason: WARMUP)
```

`dataQuality ∈ [0,1]` = weighted coverage of the tiers the chosen state *wanted*
(e.g. a `REVERSAL_CANDIDATE` that had T2+T3 confirmation scores higher
`dataQuality` than one resting on price alone). This is **not** the same as the fit
score — a state can fit the price perfectly yet have low `dataQuality` because its
corroborating tiers were absent.

### 3.2 Confidence composition

For the winning state, confidence blends three independent things:

```
confidence (0–1) =
      0.50 · fit            // how cleanly the features matched the detector
    + 0.30 · margin         // separation from the 2nd-best state's fit (decisiveness)
    + 0.20 · dataQuality    // how many of the desired corroborating tiers were present

displayScore = round(confidence × 10, 1)        // 0.0–10.0 (cockpit "8.2 / 10")
```

`margin = clamp((fit_top − fit_second) / fit_top, 0, 1)` — a market that is clearly
trending *and* nothing-else scores high; a market split 0.55/0.50 between
`RANGE_BOUND` and `COMPRESSION` is correctly low-confidence even if fit is decent.

### 3.3 Tiers

| Tier | confidence | Cockpit treatment |
|---|---|---|
| `HIGH` | ≥ 0.70 | shown plainly, drives setup gating |
| `MEDIUM` | 0.45–0.69 | shown with a "developing" qualifier |
| `LOW` | 0.25–0.44 | shown as "unclear / mixed", setups not gated on it |
| `INSUFFICIENT` | < 0.25 **or** `dataQuality < 0.3` | treated like `UNKNOWN` for gating; honest "not enough signal yet" |

These mirror the existing `IntelligenceScorecard` High/Medium/Low trust vocabulary,
so the cockpit shows one consistent confidence language across signals and states.

### 3.4 Persistence boosts confidence (anti-flap)

A state that has held for ≥ `profile.dwellBars` carries a small `persistenceBonus`
(capped, e.g. +0.05) — a state confirmed over several bars is more trustworthy than
one true for a single bar. This couples confidence to the state machine (§5).

---

## 4. State Machine

### 4.1 Diagram

```
                          ┌───────────────────────────────────────────┐
                          │                  UNKNOWN                    │
                          │            (warmup / data gap)              │
                          └───────────────┬─────────────────────────────┘
                                          │ enough bars + dataQuality
                                          ▼
        ┌───────────── volatility axis ──────────────┐
        │                                             │
        ▼                                             ▼
  ┌───────────────┐   range builds      ┌───────────────┐
  │  COMPRESSION  │ ──────────────────► │   EXPANSION   │
  │   (coiling)   │ ◄────────────────── │ (opening up)  │
  └──────┬────────┘   range contracts   └───────┬───────┘
         │ break with direction                 │ directional follow-through
         │                                       │
         ▼                                       ▼
  ┌───────────────┐  net progress, eff. high  ┌─────────────────────────┐
  │  RANGE_BOUND  │ ◄───────────────────────► │       TRENDING          │
  │  (contained)  │  loses direction / chop   │      (UP / DOWN)        │
  └───────────────┘                           └───────┬─────────┬───────┘
                                                       │         │
                            momentum div / failed break│         │ extended + decelerating
                                                       ▼         ▼
                                       ┌────────────────────┐  ┌────────────────────────┐
                                       │ REVERSAL_CANDIDATE │  │ EXHAUSTION_CANDIDATE   │
                                       └─────────┬──────────┘  └───────────┬────────────┘
                                  confirmed (new │ trend opposite)         │ trend resumes  → TRENDING
                                  TRENDING(opp.) │ / invalidated → TRENDING│ stalls          → RANGE_BOUND
                                                 ▼                         ▼
                                            TRENDING(opp.) / RANGE_BOUND
```

### 4.2 Legal transitions

The candidate states are **only reachable from `TRENDING`** (you cannot reverse or
exhaust a market that isn't trending). All other axis moves are free, subject to
hysteresis.

| From | To (allowed) |
|---|---|
| `UNKNOWN` | any (once gated in) |
| `COMPRESSION` | `EXPANSION`, `TRENDING`, `RANGE_BOUND` |
| `EXPANSION` | `TRENDING`, `RANGE_BOUND`, `COMPRESSION` |
| `RANGE_BOUND` | `EXPANSION`, `COMPRESSION`, `TRENDING` |
| `TRENDING` | `RANGE_BOUND`, `EXPANSION`, `COMPRESSION`, `REVERSAL_CANDIDATE`, `EXHAUSTION_CANDIDATE` |
| `REVERSAL_CANDIDATE` | `TRENDING` (opposite dir = confirmed), `TRENDING` (same dir = invalidated), `RANGE_BOUND` |
| `EXHAUSTION_CANDIDATE` | `RANGE_BOUND`, `TRENDING` (resumes = invalidated), `REVERSAL_CANDIDATE` |

A `*_CANDIDATE` is **never a terminal/persistent** state — it must resolve within
`profile.candidateTtlBars` or it lapses back to its parent (`TRENDING`) or to
`RANGE_BOUND`. This is what stops "Reversal Candidate" from sitting on the cockpit
forever like a stuck prediction.

### 4.3 Hysteresis (anti-flap rules)

A transition `A → B` commits only if **both**:
1. `B` has been the argmax for ≥ `profile.dwellBars` consecutive evaluations, **and**
2. `fit(B) − fit(A) ≥ profile.switchMargin` at commit time.

Until both hold, the engine keeps reporting `A` but exposes `pendingState = B` and a
`transitionProgress` 0–1 (this is exactly what **Setup Journey** renders as "state
is shifting"). Candidate states use a *lower* dwell (they are meant to be early
warnings) but a *strict TTL* (they must resolve).

### 4.4 Primary + secondary emission

After the machine settles, the engine emits:
- **primary** = the winning state on whichever axis dominates (highest fit).
- **secondary** = the best state on the *other* axis if its fit ≥
  `profile.secondaryMinFit` (e.g. `TRENDING_UP` primary + `EXPANSION` secondary).

### 4.5 Invalidation rules (per state)

Invalidation is **separate from transition**: it is the explicit condition that
forces a state's fit toward 0 *this bar*, regardless of dwell. (Full list in §7.)

| State | Invalidated when |
|---|---|
| `TRENDING` | `directional_ratio` collapses **or** a close back through the trend's origin/last higher-low (down-trend: lower-high) |
| `RANGE_BOUND` | a confirmed close + follow-through beyond a boundary by ≥ profile.breakAtr |
| `EXPANSION` | `atr_pctile` falls back below its entry level for ≥ dwellBars |
| `COMPRESSION` | a range-expansion bar (`range_expansion_ratio` > profile.breakoutTr) — the squeeze "fired" |
| `REVERSAL_CANDIDATE` | original trend makes a new extreme (the turn failed) **or** TTL elapses |
| `EXHAUSTION_CANDIDATE` | momentum re-accelerates in the trend direction **or** TTL elapses |

---

## 5. DTO Design

### 5.1 Enums

```php
enum MarketState: string {
    case Trending             = 'trending';
    case RangeBound           = 'range_bound';
    case Expansion            = 'expansion';
    case Compression          = 'compression';
    case ReversalCandidate    = 'reversal_candidate';
    case ExhaustionCandidate  = 'exhaustion_candidate';
    case Unknown              = 'unknown';      // inputs insufficient
    case Undefined            = 'undefined';    // instrument unsupported
}

enum StateDirection: string { case Up = 'up'; case Down = 'down'; case None = 'none'; }

enum StateConfidenceTier: string {
    case High = 'high'; case Medium = 'medium'; case Low = 'low'; case Insufficient = 'insufficient';
}
```

### 5.2 `MarketStateResult` (the engine's public output)

```php
final readonly class MarketStateResult {
    public function __construct(
        public string $instrument,            // "NIFTY"
        public CarbonImmutable $asOf,         // evaluation timestamp (forming-bar aware)
        public Timeframe $timeframe,          // working TF used

        public MarketStateReading $primary,   // dominant state (see 5.3)
        public ?MarketStateReading $secondary,// other-axis state, or null

        public ?MarketState $pendingState,    // a transition in progress (hysteresis), or null
        public float $transitionProgress,     // 0..1 toward $pendingState
        public ?MarketState $previousState,   // last committed state (for "what changed")
        public ?CarbonImmutable $stateSince,  // when current primary committed

        public StateConfidenceTier $tier,     // convenience: primary.tier
        public array $availableTiers,          // ['T1','T2'] — which inputs were present
        public float $dataQuality,            // 0..1
        public ?string $reason,               // set when Unknown/Undefined (NO_PRICE_DATA, WARMUP…)

        public string $engineVersion,         // 'mse-1.0' — every result is versioned
    ) {}
}
```

### 5.3 `MarketStateReading` (one state's score + why)

```php
final readonly class MarketStateReading {
    public function __construct(
        public MarketState $state,
        public StateDirection $direction,     // Up/Down for trending+candidates, else None
        public float $fit,                    // 0..1 raw detector fit
        public float $confidence,             // 0..1 composed (fit·margin·dataQuality + persistence)
        public float $displayScore,           // 0..10
        public StateConfidenceTier $tier,
        /** @var StateEvidence[] ordered, human-readable, descriptive-only */
        public array $evidence,
        /** @var array<string,float> the normalized features that drove it (audit) */
        public array $features,
    ) {}
}

final readonly class StateEvidence {
    public function __construct(
        public string $label,     // "Net move 1.8× ATR over 20 bars"  ← factual, no advice
        public float $weight,     // contribution to fit, 0..1
        public string $tier,      // 'T1' | 'T2' | 'T3'  (where it came from)
    ) {}
}
```

> **Vocabulary guard applies to `StateEvidence.label` and any state copy.** Labels
> are factual measurements ("call wall migrated up one strike", "RSI lower-high
> while price higher-high"), never interpretive ("bulls in control", "should
> fade"). A forbidden-vocabulary test guards these strings, like every other
> cockpit surface.

### 5.4 `MarketFeatures` / `InstrumentProfile`

Plain readonly DTOs carrying the §2.2 feature vector and the §2.4 profile fields
respectively. `MarketFeatures` is the only thing detectors receive besides the
profile — guaranteeing instrument-agnostic logic.

---

## 6. Persistence & integration

### 6.1 Derive-on-read (default)

`MarketStateEngine::classify(instrument, asOf?)` computes everything live from the
provider + warehouse. No caching, no precomputed table — consistent with the
analytics derive-on-read invariant.

### 6.2 Consumers

```
MarketStateEngine::classify(instrument)  →  MarketStateResult
        │
        ├─► Current Opportunity (Card 1): result.primary.state + direction gate the
        │     "Environment" line and whether the setup is shown as in-context.
        ├─► Setup Journey (Card 2): result.previousState + pendingState + transitionProgress
        │     render the "what changed since the setup formed" timeline.
        ├─► Other Opportunities (Card 4): each latent setup is filtered/ranked by fit to
        │     result.primary.state (a breakout setup ranks up in COMPRESSION, down in TRENDING).
        └─► Position Coach (Card 5): compare result.stateSince/previousState against the
              position's entry-time state → "Risk State" + "Next thing to watch" inputs
              (still descriptive; the card never says exit/hold).
```

The engine is the **single source** of the state these four cards previously
guessed independently.

### 6.3 Relationship to `MarketMatchService`

`MarketMatchService` (the personal-edge moat) currently calls
`RegimeClassifier`. MSE-1's primary state is a **richer, intraday** regime than
`RegimeClassifier`'s EOD label. Match Score should migrate to consume
`MarketStateResult.primary.state` (+ direction) so "is this my market?" buckets on
the same vocabulary the cockpit shows — *one* regime definition across the product.
(§12 cutover.)

### 6.4 Optional: `market_state_snapshots` (additive, history-only)

For **replay/DEBRIEF** (`docs/MARKETS_INSTRUMENT_COCKPIT.md` §6) we may want to
answer "what state was NIFTY in at 11:05 when I entered?". A thin, additive,
append-only snapshot table mirrors the existing `OptionChainCommentarySnapshot`
pattern:

```sql
market_state_snapshots (
  id, instrument, captured_at, timeframe,
  primary_state, primary_direction, primary_confidence,
  secondary_state, data_quality, engine_version, created_at
)
```

**Rules:** write-once history, never read as the source of truth for a *live*
classification (always re-derive live), populated by the same scheduled job that
captures option chains. This is *recording what the engine said*, not caching it —
the same distinction MFE/MAE storage draws in `marketdataarchitecture.md`. Defer
until a replay consumer actually needs it.

---

## 7. Per-state full specification

Each state below gives the four required artifacts: **Human explanation**,
**Detection logic** (normalized), **Transition rules** (+ invalidation), and an
**Example output DTO** (illustrative JSON of the `MarketStateResult`).

### 7.1 `TRENDING`

**Human explanation.** Price is making sustained, efficient progress in one
direction — successive bars carry it further from where it started rather than
oscillating. One side is in control; pullbacks are shallow relative to the move.

**Detection logic.**
```
fit =  w1 · sat(|net_move_atr| / profile.trendMoveAtr)        // big enough net move
     + w2 · directional_ratio                                  // efficient (not chop)
     + w3 · sat(trend_slope_r2 / profile.trendR2Min)           // clean slope
     + w4 · contextTF_agrees                                   // 15m slope same sign (gate)
direction = sign(net_move)
```
`contextTF_agrees` is a multiplicative gate (≈0.6 if the higher TF disagrees) — a
5m push against a 15m down-slope is a weaker trend.

**Transition rules.** → `RANGE_BOUND` when `directional_ratio` collapses and net
move decays; → `EXPANSION`/`COMPRESSION` as volatility changes around the trend;
→ `REVERSAL_CANDIDATE` / `EXHAUSTION_CANDIDATE` per §7.5/§7.6. **Invalidated** by a
close back through the trend's last higher-low (up) / lower-high (down).

**Example DTO.**
```json
{
  "instrument": "NIFTY", "asOf": "2026-06-20T11:05:00+05:30", "timeframe": "5m",
  "primary": {
    "state": "trending", "direction": "up",
    "fit": 0.88, "confidence": 0.82, "displayScore": 8.2, "tier": "high",
    "evidence": [
      { "label": "Net move 1.9× ATR over last 20 bars", "weight": 0.34, "tier": "T1" },
      { "label": "Directional efficiency 0.71 (1.0 = straight line)", "weight": 0.28, "tier": "T1" },
      { "label": "15m slope agrees (up)", "weight": 0.20, "tier": "T1" },
      { "label": "Call wall migrated up one strike", "weight": 0.06, "tier": "T2" }
    ]
  },
  "secondary": { "state": "expansion", "direction": "none", "fit": 0.41, "confidence": 0.36, "displayScore": 3.6, "tier": "low", "evidence": [] },
  "pendingState": null, "transitionProgress": 0.0,
  "previousState": "range_bound", "stateSince": "2026-06-20T10:30:00+05:30",
  "tier": "high", "availableTiers": ["T1","T2","T3"], "dataQuality": 0.93,
  "reason": null, "engineVersion": "mse-1.0"
}
```

### 7.2 `RANGE_BOUND`

**Human explanation.** Price is bounded between an upper and lower level and keeps
returning to the middle — no net progress. Each test of an edge is rejected.

**Detection logic.**
```
boundary_hi, boundary_lo = recent swing extremes (clustered)
fit =  w1 · range_containment                                  // % of closes inside band
     + w2 · (1 − sat(|net_move_atr| / profile.trendMoveAtr))   // little net progress
     + w3 · sat(min(touches_hi, touches_lo) / 2)               // both edges respected ≥2×
     + w4 · (1 − directional_ratio)                            // choppy, not efficient
direction = None
```

**Transition rules.** → `TRENDING` on a confirmed boundary break with
follow-through; → `COMPRESSION` if the band narrows (volatility percentile drops);
→ `EXPANSION` if range widens without a clean break. **Invalidated** by a confirmed
close + follow-through beyond a boundary ≥ `profile.breakAtr`.

**Example DTO (excerpt).**
```json
{ "instrument": "BANKNIFTY", "primary": {
    "state": "range_bound", "direction": "none",
    "fit": 0.79, "confidence": 0.71, "displayScore": 7.1, "tier": "high",
    "evidence": [
      { "label": "92% of last 24 closes inside 48,200–48,600", "weight": 0.33, "tier": "T1" },
      { "label": "Net move 0.3× ATR (no progress)", "weight": 0.26, "tier": "T1" },
      { "label": "Upper edge tested 3×, lower edge 2×", "weight": 0.20, "tier": "T1" }
    ] },
  "secondary": { "state": "compression", "fit": 0.52, "tier": "medium" },
  "tier": "high", "engineVersion": "mse-1.0" }
```

### 7.3 `EXPANSION`

**Human explanation.** The market is moving wider and faster than its own recent
norm — bar ranges and ATR are rising. Often follows a compression "release" or
accompanies a strong trend.

**Detection logic.**
```
fit =  w1 · atr_pctile                                  // volatility high vs own history
     + w2 · sat(atr_slope > 0)                          // and rising
     + w3 · sat(range_expansion_ratio − 1)              // recent range > older baseline
direction = None   // expansion is a volatility fact; pair with primary trend if any
```

**Transition rules.** → `TRENDING` if the expansion is directional (high
`directional_ratio`); → `RANGE_BOUND` if wide but non-directional (volatile chop);
→ `COMPRESSION` as ATR percentile mean-reverts down. **Invalidated** when
`atr_pctile` falls back below entry for ≥ `dwellBars`.

### 7.4 `COMPRESSION`

**Human explanation.** The market is coiling — ranges are shrinking, ATR is low and
falling, bars overlap. Energy is building; the resolution direction is unknown.

**Detection logic.**
```
fit =  w1 · (1 − squeeze_ratio)                         // band-width percentile low = squeeze
     + w2 · (1 − atr_pctile)                            // low volatility vs own history
     + w3 · sat(inside_bar_run / profile.minInsideBars) // consecutive narrowing bars
direction = None
```

**Transition rules.** → `EXPANSION` / `TRENDING` when a range-expansion bar fires
(the squeeze "releases", carrying a direction); → `RANGE_BOUND` if it widens
mildly without breaking. **Invalidated** the bar a breakout-range candle prints
(`range_expansion_ratio` > `profile.breakoutTr`).

### 7.5 `REVERSAL_CANDIDATE`

**Human explanation.** A market that has been trending shows conditions often
*preceding* a turn — momentum no longer confirms new price extremes, a breakout
failed back inside, and (where available) option structure or breadth is rotating.
**This is a condition report, not a prediction**; the turn is unconfirmed until a
new trend prints in the opposite direction.

**Detection logic** (requires a recent/active `TRENDING` parent leg).
```
fit =  w1 · sat(momentum_divergence)                    // price HH, momentum LH (or mirror)
     + w2 · sat(failed_break)                           // poked beyond level, closed back in
     + w3 · confirm( wall_flip ∥ pcr_reversal )  (T2)   // structure rotating (if chain present)
     + w4 · confirm( breadth_div )               (T3)   // breadth not confirming (indices)
direction = opposite of parent trend
gate: requires parentTrend within profile.candidateLookbackBars, else fit = 0
```
Confidence is deliberately capped below `HIGH` unless ≥2 independent tiers confirm —
a price-only reversal candidate is `MEDIUM` at most (honest about uncertainty).

**Transition rules.** → `TRENDING` (opposite direction) = **confirmed reversal**;
→ `TRENDING` (same direction, new extreme) = **invalidated** (the turn failed);
→ `RANGE_BOUND` if the move just stalls. **Hard TTL:** lapses to parent after
`profile.candidateTtlBars`.

**Example DTO (excerpt).**
```json
{ "instrument": "CRUDEOIL", "primary": {
    "state": "reversal_candidate", "direction": "down",
    "fit": 0.66, "confidence": 0.54, "displayScore": 5.4, "tier": "medium",
    "evidence": [
      { "label": "Price higher-high while RSI lower-high (divergence)", "weight": 0.30, "tier": "T1" },
      { "label": "Failed break above 6,420, closed back inside", "weight": 0.24, "tier": "T1" },
      { "label": "Call wall migrated down one strike", "weight": 0.12, "tier": "T2" }
    ] },
  "previousState": "trending", "pendingState": null,
  "tier": "medium", "availableTiers": ["T1","T2"], "dataQuality": 0.6,
  "engineVersion": "mse-1.0" }
```

### 7.6 `EXHAUSTION_CANDIDATE`

**Human explanation.** A trend has run a long way and is decelerating — price is
stretched far from its mean, the leg is old, and momentum is flattening even as
price drifts. Conditions associated with a move *running out of fuel* (which may
resolve as a pause/range, not necessarily a reversal). **Condition report, not a
prediction.**

**Detection logic** (requires an active `TRENDING` parent leg).
```
fit =  w1 · sat(move_age / profile.matureMoveBars)      // leg is old
     + w2 · sat(|extension_z| / profile.extensionZTrigger) // stretched from mean
     + w3 · sat(−momentum_slope)                        // momentum flattening/rolling
     + w4 · sat(climax_range)        (optional)          // a climactic wide bar
     + w5 · sat(maxpain_dist)        (T2)                // far from option max pain
direction = same as parent trend (the trend that is tiring)
gate: requires active TRENDING parent, else fit = 0
```

**Transition rules.** → `RANGE_BOUND` (move stalls into balance) — the most common
resolution; → `REVERSAL_CANDIDATE` if turn conditions then appear; → `TRENDING`
(same dir resumes) = **invalidated**. **Hard TTL** as for reversal.

---

## 8. Edge cases (explicit)

| Case | Engine behavior |
|---|---|
| **Session warmup** (first `profile.warmupBars` bars) | `UNKNOWN(reason=WARMUP)` — never classify on <1 ATR worth of data. |
| **Opening gap** (commodities, `gapAware`) | First leg measured from the gap-adjusted open; the gap bar excluded from ATR baseline to avoid a false `EXPANSION` spike. |
| **Data gap / stale feed** | If last candle older than `profile.staleAfter`, `UNKNOWN(reason=STALE_DATA)`; never classify on stale prices. |
| **Forming (incomplete) bar** | The live bar is used for *evidence* but the forming bar's range is annualized/scaled so a half-formed bar doesn't read as `COMPRESSION`. |
| **Expiry day (options/T2)** | T2 inputs (PCR, walls, max-pain) are unreliable near expiry; engine drops T2 weight to ~0 that session and leans on T1, lowering `dataQuality` accordingly. |
| **No option chain** (NaturalGas/Crude thin, or capture missing) | T2 simply absent; all six states still classify on T1(+T3). `REVERSAL`/`EXHAUSTION` confidence caps lower without T2 corroboration. |
| **No historical-candle key** (current live blocker, §11) | Engine runs on whatever candles the provider yields (live self-recorded + EOD bhavcopy); if a session has <warmup bars, `UNKNOWN`. Designed to "light up" automatically when the candle provider is enabled — no code change. |
| **MCX late session (to 23:30)** | `sessionWindow` per profile; ATR percentile baseline uses same-session-window history so a quiet evening isn't compared to a busy morning. |
| **Two states tie** (e.g. range vs compression) | Low `margin` ⇒ low confidence ⇒ `LOW`/`INSUFFICIENT` tier; engine still names the argmax but flags it as mixed. Never fabricates decisiveness. |
| **Candidate never resolves** | Hard TTL (`candidateTtlBars`) forces lapse back to parent/range — no permanently-stuck "Reversal Candidate". |
| **Instrument with no profile** | Falls back to the default `INDEX`/`COMMODITY_FUT` profile (by asset class); only truly unknown asset classes return `UNDEFINED`. |
| **Illiquid / single-print bars** | If `directional_ratio`/range undefined (zero movement), bias toward `COMPRESSION`/`RANGE_BOUND` with low confidence rather than a divide-by-zero. |

---

## 9. Worked example outputs (cross-instrument, proves agnosticism)

The *same thresholds* (because they are normalized) produce sensible reads across a
low-vol index and a high-vol commodity:

**NIFTY, 11:05, trending up** — see §7.1 (net move 1.9× ATR ⇒ `TRENDING_UP`, 8.2/10).

**BANKNIFTY, 13:40, range-bound** — see §7.2 (92% containment ⇒ `RANGE_BOUND`, 7.1/10).

**NATURALGAS, 21:15, compression then release watch**
```json
{ "instrument": "NATURALGAS", "asOf": "2026-06-20T21:15:00+05:30", "timeframe": "5m",
  "primary": { "state": "compression", "direction": "none",
    "fit": 0.81, "confidence": 0.73, "displayScore": 7.3, "tier": "high",
    "evidence": [
      { "label": "Band-width in 11th percentile of last 60 sessions", "weight": 0.34, "tier": "T1" },
      { "label": "ATR in 14th percentile and falling", "weight": 0.27, "tier": "T1" },
      { "label": "4 consecutive narrowing-range bars", "weight": 0.20, "tier": "T1" } ] },
  "secondary": { "state": "range_bound", "fit": 0.58, "tier": "medium" },
  "pendingState": "expansion", "transitionProgress": 0.4,
  "previousState": "range_bound", "availableTiers": ["T1"], "dataQuality": 0.45,
  "tier": "high", "engineVersion": "mse-1.0" }
```
Note `dataQuality` 0.45 (T1 only — Natural Gas chain not captured this evening) and a
`pendingState: expansion` at 40% — the cockpit's Setup Journey would show "coiling,
starting to release".

**CRUDEOIL, 22:30, reversal candidate** — see §7.5 (divergence + failed break +
wall flip ⇒ `REVERSAL_CANDIDATE` down, capped at `MEDIUM`).

---

## 10. Confidence & vocabulary guardrails (CI-enforceable)

- **Descriptive-only test** over every `StateEvidence.label` and every state display
  string — same forbidden-vocabulary guard as analytics/insights/cockpit. No
  `should`, `favorable`, `bullish/bearish` *as advice*, `bulls/bears in control`,
  causal `because`. (Structural `direction: up/down` is a field, not copy.)
- **No-prediction test:** `REVERSAL_CANDIDATE` / `EXHAUSTION_CANDIDATE` copy must
  contain "candidate"/"conditions"-style framing; a test asserts these states never
  emit a label phrased as a forecast.
- **Determinism test:** `classify()` over a fixed candle+chain fixture is pure and
  repeatable (no clock reads except `asOf`); same inputs ⇒ same `MarketStateResult`.
- **Agnosticism test:** the same fixture scaled ×100 in price with a matching profile
  yields the *same* state and confidence (proves nothing leaks raw price/points).
- **Sample/quality honesty:** thin data ⇒ `INSUFFICIENT`/`UNKNOWN`, never a confident
  fake — mirrors the "not enough data yet (n=X, need Y)" invariant.

---

## 11. Data availability & phasing

The engine's *logic* needs only candles (T1). The current live blocker
(`marketdataarchitecture.md`): **no historical-candle key** (SmartAPI Historical
Data tier not enabled; Kotak has no candles). What exists today:

- **Option-chain captures (T2)** — live for Kotak instruments (NIFTY/BANKNIFTY rich;
  NG/Crude thinner).
- **Breadth (T3)** — `IndexBreadthService`, indices only.
- **EOD bhavcopy** — daily OHLC (NSE/MCX) — enough for a *daily-timeframe* state but
  not intraday.
- **Live quotes** — `MarketQuoteProvider` (Kotak) — can self-record forward candles.

**Phasing (no code now — this is the build order when MSE-1 is greenlit):**

| Phase | Scope | Unblocked by |
|---|---|---|
| **MSE-1a** | Engine + detectors + DTOs + profiles, **T1-only**, fake/recorded candles, fully tested against fixtures. Wire **Current Opportunity** `Environment` line. | nothing (build against the seam, like MFE/MAE was) |
| **MSE-1b** | Add T2 (option structure) + T3 (breadth) inputs → stronger reversal/exhaustion; wire Setup Journey transitions + Position Coach risk-state. | already-captured chain/breadth |
| **MSE-1c** | Real intraday candles (enable the candle provider) → live intraday classification; optional `market_state_snapshots` for replay/DEBRIEF. | SmartAPI Historical Data key **or** a data vendor; or accumulate self-recorded candles |

MSE-1a is buildable immediately and is the validation step for the whole engine —
exactly the seam-first discipline `marketdataarchitecture.md` mandates.

---

## 12. Cutover from the existing classifiers (supersede, don't fork)

- **`Services/RegimeClassifier`** (EOD, 5 regimes) → its callers
  (`MarketMatchService`, `IntelligenceScorecard` per-regime breakdown,
  `RegimeClassifierTest`) migrate to `MarketStateEngine` once MSE-1b ships. Keep
  `RegimeClassifier` as a thin adapter over the new engine's *daily-timeframe*
  classification during transition so Match Score buckets don't churn. Map:
  `Trending Up/Down → TRENDING(up/down)`, `Volatile → EXPANSION`,
  `Low Volatility → COMPRESSION`, `Range Bound → RANGE_BOUND`. The two new
  *candidate* states are net-new (no legacy equivalent).
- **`MarketStructure.classification`** (Bullish/Bearish Expansion/Compression…) is a
  one-glance option-structure read, *not* a price-state read. It stays as a T2
  feature feeding the engine; it does not duplicate the state.
- **One regime vocabulary across the product** is the end state — cockpit, Match
  Score, and per-regime accuracy all speak `MarketState`.

---

## 13. Open questions (resolve before MSE-1b)

1. **Working timeframe per asset class** — 5m for all four, or 3m for the faster
   commodities? Needs a look at realized bar counts per session.
2. **Candidate confirmation window** (`candidateLookbackBars` / `candidateTtlBars`)
   — tune against recorded sessions once candle data flows.
3. **Snapshot cadence** (§6.4) — align with the option-chain capture interval
   (1–5 min) and define retention before writing the table.
4. **Daily-vs-intraday duality** — MSE-1a (bhavcopy) can classify a *daily* state
   now; do consumers want the daily state as a "context" badge above the intraday
   one? (Cheap to add; decide before wiring cards.)
5. **Profile authorship** — hand-tuned thresholds first; later, derive
   per-instrument thresholds from that instrument's own historical distribution
   (auto-calibration) once a candle warehouse exists.
</content>
</invoke>
