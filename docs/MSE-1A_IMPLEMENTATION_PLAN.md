# MSE-1A · Implementation Plan (execution plan, no code)

> **The build playbook for MSE-1A.** Read with `docs/MSE-1A_MVP_SCOPE.md` (what to
> build) and `docs/MSE-1_TRADER_LANGUAGE.md` (how it's spoken). This document is the
> *how to build it* layer: per-class responsibility / methods / dependencies / tests,
> plus build sequence, effort, risk, file structure, and a coverage plan. **No
> implementation code.** Build ends at **Step 10 — wire Card 1 only**, then stop.

---

## 1. Per-class specification

Each class lists: **Responsibility · Public methods · Dependencies · Unit tests ·
Integration tests.** Pure value/logic classes have unit tests only; classes that
touch the provider or Livewire get integration tests.

### Layer A — Enums (no dependencies, no behavior)

#### `Enums/MarketState`
- **Responsibility:** the canonical system tokens — `Trending`, `RangeBound`,
  `Expansion`, `Compression`, `Unknown`. Append-only contract.
- **Public methods:** backed enum; optional `isClassified(): bool` (false for
  `Unknown`).
- **Dependencies:** none.
- **Unit:** `isClassified()` truth table; case count locked (guards accidental
  additions). **Integration:** none.

#### `Enums/StateDirection`
- **Responsibility:** `Up` / `Down` / `None`.
- **Public methods:** `opposite(): self` (used by Phase-2 candidates; harmless now),
  `isDirectional(): bool`.
- **Dependencies:** none. **Unit:** `opposite`/`isDirectional` truth table. **Integration:** none.

#### `Enums/StateConfidenceTier`
- **Responsibility:** `High` / `Medium` / `Low` / `Insufficient`.
- **Public methods:** `static fromConfidence(float $c): self` (the §MVP thresholds:
  ≥.70 / ≥.45 / ≥.25 / else), `gatesSetups(): bool` (true only for High/Medium).
- **Dependencies:** none.
- **Unit:** boundary tests at 0.24/0.25/0.44/0.45/0.69/0.70; `gatesSetups` map. **Integration:** none.

### Layer B — DTOs (immutable readonly value objects)

#### `DTOs/InstrumentProfile`
- **Responsibility:** all per-instrument thresholds + detector weights (the only
  place instrument knowledge lives). Carries `symbol`, `assetClass`, periods,
  lookbacks, `trendMoveAtr`, `rangeContainMin`, `squeezePctileMax`, `minInsideBars`,
  `dwellBars`, `switchMargin`, `warmupBars`, `staleAfterMinutes`, per-detector weight
  maps, `workingTimeframe`.
- **Public methods:** readonly props; named constructors `index(string $symbol)` /
  `commodityFut(string $symbol)` are **in the Registry**, not here.
- **Dependencies:** `Timeframe`. **Unit:** construction + immutability. **Integration:** none.

#### `DTOs/MarketFeatures`
- **Responsibility:** the §2 normalized feature vector (internal). All
  dimensionless: `atr`, `atrPctile`, `atrSlope`, `netMoveAtr`, `directionalRatio`,
  `rangeContainment`, `boundaryTouchesLo/Hi`, `squeezeRatio`, `insideBarRun`,
  `rangeExpansionRatio`, plus `barCount`, `lastBarAt`, derived `boundaryLo/Hi`.
- **Public methods:** readonly props; `toArray(): array` (test/audit).
- **Dependencies:** none. **Unit:** `toArray` round-trip. **Integration:** none.

#### `DTOs/StateEvidence`
- **Responsibility:** one factual, vocab-guarded evidence line — `label`, `weight`.
- **Public methods:** readonly props.
- **Dependencies:** none. **Unit:** construction. **Integration:** none (vocabulary
  is tested at the engine/presenter level where strings are produced).

#### `DTOs/MarketStateReading`
- **Responsibility:** one state's verdict — `state`, `direction`, `fit`,
  `confidence`, `displayScore`, `tier`, `evidence[]`.
- **Public methods:** readonly props; `static empty(MarketState): self` (zero-fit
  helper for detectors that don't fire).
- **Dependencies:** `MarketState`, `StateDirection`, `StateConfidenceTier`,
  `StateEvidence`. **Unit:** `empty()` shape; displayScore = round(confidence×10,1). **Integration:** none.

#### `DTOs/MarketStateResult`
- **Responsibility:** the engine's public output (§6 of MSE-1A) — `primary`,
  `pendingState`, `transitionProgress`, `previousState`, `stateSince`, `reason`,
  `instrument`, `asOf`, `timeframe`, `engineVersion`.
- **Public methods:** readonly props; `static unknown(reason, …): self`.
- **Dependencies:** `MarketStateReading`, `MarketState`, `Timeframe`. **Unit:**
  `unknown()` produces an `Unknown` primary + reason. **Integration:** none.

#### `DTOs/LiquidityContext` (placeholder)
- **Responsibility:** **reserved seam for LE-1** — empty/minimal shape so
  `classify()`'s signature is stable. MVP never reads it.
- **Public methods:** none meaningful yet. **Dependencies:** none. **Unit:** existence
  only. **Integration:** none.

### Layer C — Contract

#### `Contracts/StateDetector`
- **Responsibility:** the strategy interface every detector implements.
- **Public methods:** `detect(MarketFeatures $f, InstrumentProfile $p): MarketStateReading`;
  `state(): MarketState` (which state this detector owns).
- **Dependencies:** the two DTOs + `MarketState`. **Unit:** n/a (interface).
  **Integration:** a contract test asserting all four detectors honor `state()` and
  return a reading for that state.

### Layer D — Services

#### `Services/InstrumentProfileRegistry`
- **Responsibility:** map a symbol → `InstrumentProfile`; supply `INDEX` /
  `COMMODITY_FUT` defaults so unconfigured-but-known symbols still classify.
- **Public methods:** `for(string $symbol): InstrumentProfile`; `has(string): bool`.
- **Dependencies:** `InstrumentProfile`, `Timeframe`.
- **Unit:** NIFTY/BANKNIFTY → index profile; NATURALGAS/CRUDEOIL → commodity profile;
  unknown symbol → asset-class default; values match the documented table. **Integration:** none.

#### `Services/MarketFeatureSet`
- **Responsibility:** **the only place math lives** — candles → `MarketFeatures`.
  Computes ATR, percentiles, efficiency ratio, containment/boundaries, squeeze ratio,
  inside-bar run, expansion ratio. Pure; no I/O, no clock (takes `asOf`).
- **Public methods:** `build(Collection<Candle> $candles, InstrumentProfile $p, CarbonImmutable $asOf): MarketFeatures`.
- **Dependencies:** `Candle`, `InstrumentProfile`, `MarketFeatures`. bcmath/`PnlCalculator`
  conventions for any truncation.
- **Unit (heaviest):** each feature on hand-checked candle arrays — ATR vs Wilder
  reference, efficiency ratio on a straight line (=1) vs zigzag (→0), containment on a
  known band, squeeze percentile on a shrinking series, inside-bar run counting,
  expansion ratio on a burst. Edge: <warmup bars, flat/zero-range bars (no div-by-zero).
- **Integration:** none (operates on in-memory candle collections).

#### `Services/StateDetectors/TrendingDetector`
- **Responsibility:** trend fit + direction from `netMoveAtr` × `directionalRatio`
  (MSE-1A §3); emits evidence ("Net move 1.9× ATR over 20 bars", "Directional
  efficiency 0.71").
- **Public methods:** `detect(...)`, `state()`.
- **Dependencies:** DTOs, profile weights. **Unit:** cleanUptrend ⇒ high fit + `Up`;
  cleanDowntrend ⇒ `Down`; choppy ⇒ low fit; flat ⇒ ~0. **Integration:** via the
  contract test + engine tests.

#### `Services/StateDetectors/RangeBoundDetector`
- **Responsibility:** containment × low-net-move × boundary touches × low efficiency.
- **Unit:** tightRange ⇒ high fit/`None`; trend ⇒ low; one-sided touches ⇒ reduced fit.
- (methods/deps/integration as Trending.)

#### `Services/StateDetectors/ExpansionDetector`
- **Responsibility:** `atrPctile` high + rising + `rangeExpansionRatio` > 1.
- **Unit:** volatilityBurst ⇒ high fit; coil ⇒ low; steady ⇒ mid/low.

#### `Services/StateDetectors/CompressionDetector`
- **Responsibility:** low squeeze percentile + low/falling ATR + inside-bar run.
- **Unit:** coilingSqueeze ⇒ high fit; burst ⇒ ~0; trend ⇒ low.

#### `Services/MarketStateEngine` (the orchestrator)
- **Responsibility:** glue — resolve profile, fetch candles via the provider, build
  features, run the four detectors, pick argmax, compose confidence (§4 MVP formula),
  apply hysteresis (dwell + switch-margin) using the prior committed state, assemble
  `MarketStateResult`. Honors the data-availability gate (warmup/stale ⇒ `Unknown`).
- **Public methods:**
  - `classify(string $instrument, ?CarbonImmutable $asOf = null, ?LiquidityContext $liquidity = null): MarketStateResult`
    (the `$liquidity` seam is accepted and ignored — §7 MSE-1A).
  - `classifyFromCandles(Collection<Candle>, InstrumentProfile, ?MarketStateResult $previous, CarbonImmutable $asOf): MarketStateResult`
    — the pure core (no provider), so tests drive it with fixtures and **determinism
    is provable**.
- **Dependencies:** `MarketDataProvider` (existing seam), `InstrumentProfileRegistry`,
  `MarketFeatureSet`, the four detectors (injected as `StateDetector[]`),
  `InstrumentResolver` (existing, to turn a symbol into the provider's instrument).
- **Unit (on `classifyFromCandles`):** each canonical fixture → expected state + tier;
  argmax + confidence + margin; warmup/stale ⇒ `Unknown(reason)`; agnosticism (×100
  price ⇒ identical); determinism (repeat ⇒ identical); hysteresis (1-bar blip no
  flip; sustained shift commits after dwell and exposes `pendingState`/progress first);
  vocabulary guard over all produced evidence labels.
- **Integration:** `classify()` end-to-end against `FakeMarketDataProvider` returning
  a fixture series — proves provider wiring + resolver + profile selection.

### Layer E — Presentation (Step 10 only)

#### `App\Livewire\Market\Support\MarketStatePresenter`
- **Responsibility:** the single system→trader translator (`MSE-1_TRADER_LANGUAGE`).
- **Public methods:** `label()`, `caption()`, `transitionLabel()`, `confidenceWord()`.
- **Dependencies:** `MarketStateResult`, the enums. **Unit:** every enum→string row in
  the mapping table; vocabulary guard over all outputs. **Integration:** none.

#### Current Opportunity card wiring (Card 1)
- **Responsibility:** read `MarketStateEngine::classify()` for the selected instrument;
  replace the hard-coded `Environment: Trending` string with
  `MarketStatePresenter::label(...)` + tier word; render `displayScore`.
- **Dependencies:** engine + presenter (resolved via container).
- **Integration:** Livewire test — mount the cockpit with a `FakeMarketDataProvider`
  bound to a trending fixture; assert the card shows "Trend Day Up" and not the old
  static string; toggle to a range fixture ⇒ "Range Day". **Stop here** (Steps for
  the other three cards are Phase-1 follow-on, not part of this build slice).

---

## 2. Build sequence (requirement #1)

Follows the CTO's recommended order exactly; each step ships green before the next.

| Step | Deliverable | Gate to pass |
|---|---|---|
| 1 | **Enums + DTOs** (Layers A, B, C) | construction + helper unit tests green |
| 2 | **`InstrumentProfileRegistry`** + profiles | registry unit tests green |
| 3 | **`MarketFeatureSet`** | (built; tested in step 4) |
| 4 | **Feature tests** + `CandleSeriesFactory` | every feature hand-verified |
| 5 | **`TrendingDetector`** | detector unit tests green |
| 6 | **`RangeBoundDetector`** | green |
| 7 | **`ExpansionDetector`** | green |
| 8 | **`CompressionDetector`** | green; contract test over all four |
| 9 | **`MarketStateEngine`** | engine + hysteresis + agnosticism + determinism + vocab tests green |
| 10 | **Wire Card 1 only** (presenter + Current Opportunity) | Livewire test green — **then stop** |

> Steps 3 & 4 are intentionally adjacent: write the math, immediately pin it with
> tests, because every detector's correctness rests on the feature layer being right.

## 3. Estimated effort (requirement #2)

Single-developer estimates (design already done; these are *implementation + test*
hours). Ranges reflect threshold-tuning uncertainty.

| Step | Scope | Est. |
|---|---|---|
| 1 | Enums + 6 DTOs + contract (mechanical) | 2–3 h |
| 2 | Registry + 2 profile templates | 1–2 h |
| 3+4 | `MarketFeatureSet` + feature tests + `CandleSeriesFactory` | **5–8 h** (the real work — ATR/percentile/squeeze math + a trustworthy synthetic candle generator) |
| 5–8 | 4 detectors + their unit tests | 4–6 h (≈1–1.5 h each, similar shape) |
| 9 | Engine: argmax + confidence + hysteresis + the cross-cutting tests | **4–6 h** (hysteresis + determinism/agnosticism guards) |
| 10 | Presenter + Card 1 wiring + Livewire test | 2–3 h |
| — | Buffer: threshold tuning against the fixtures | 2–4 h |
| **Total** | MSE-1A through Card 1 | **≈20–32 h (3–4 focused days)** |

Biggest single cost is the feature layer + its fixtures (steps 3–4); everything
downstream is cheap once that is trustworthy.

## 4. Risk analysis (requirement #3)

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| R1 | **Thresholds untunable without real candles** — defaults may mislabel live data | High | Med | Tune against synthetic fixtures now; profiles are data, not code, so live tuning needs no refactor; mark thresholds "provisional" until MSE-1c real candles. |
| R2 | **Percentile features need history** — `atrPctile`/`squeezeRatio` are weak with few sessions | Med | Med | Profile `atrPctileLookback`; when history < lookback, widen confidence band (lower fit) rather than emit a confident wrong label; `UNKNOWN` under warmup. |
| R3 | **Instrument-agnostic leakage** — a raw point/price sneaks into a detector | Low | High | Detectors receive only `MarketFeatures` (never `Candle`); the ×100 agnosticism test fails loudly if anything leaks. |
| R4 | **Hysteresis mis-tuned** — card either flaps or feels laggy | Med | Med | `dwellBars`/`switchMargin` in the profile; dedicated hysteresis test (blip vs sustained); expose `transitionProgress` so "lag" reads as intentional. |
| R5 | **Vocabulary regressions** in dynamic evidence strings | Med | Med (CI) | Vocabulary guard over engine evidence + presenter output; evidence labels are templated, not free-form. |
| R6 | **No live candle key** (current data blocker) | High | Low (for MVP) | MVP is fixture-validated and ships behind the seam; lights up when the candle provider is enabled — no code change. Card 1 can run on `FakeMarketDataProvider` in dev. |
| R7 | **Forming/partial bar** distortions | Med | Low | Out of MVP scope (deferred in MSE-1A); engine consumes closed candles only for now; documented. |
| R8 | **Scope creep into candidates / option chain** mid-build | Med | Med | MSE-1A §8 phase fence is the contract; the `LiquidityContext` seam absorbs the liquidity pull without widening MVP. |

## 5. File structure (requirement #4)

```
app/Domain/MarketData/
  Enums/
    MarketState.php
    StateDirection.php
    StateConfidenceTier.php
  DTOs/
    InstrumentProfile.php
    MarketFeatures.php
    StateEvidence.php
    MarketStateReading.php
    MarketStateResult.php
    LiquidityContext.php            (placeholder for LE-1)
  Contracts/
    StateDetector.php
  Services/
    InstrumentProfileRegistry.php
    MarketFeatureSet.php
    MarketStateEngine.php
    StateDetectors/
      TrendingDetector.php
      RangeBoundDetector.php
      ExpansionDetector.php
      CompressionDetector.php

app/Livewire/Market/Support/
  MarketStatePresenter.php          (Step 10)
  (edit) Current Opportunity component/blade → read the engine via the presenter

tests/Feature/Domain/MarketData/
  MarketFeatureSetTest.php
  StateDetector/
    TrendingDetectorTest.php
    RangeBoundDetectorTest.php
    ExpansionDetectorTest.php
    CompressionDetectorTest.php
    StateDetectorContractTest.php
  MarketStateEngineTest.php
  MarketStateEngineHysteresisTest.php
  MarketStateAgnosticismTest.php
  MarketStateDeterminismTest.php
  MarketStateVocabularyTest.php
  InstrumentProfileRegistryTest.php
tests/Feature/Livewire/Market/
  CurrentOpportunityStateTest.php   (Step 10)
tests/Support/MarketData/
  CandleSeriesFactory.php
  InstrumentProfileFixtures.php
```

Binds in `DomainServiceProvider`: `StateDetector[]` collection + `MarketStateEngine`,
consistent with the existing provider-switch pattern. No migrations in this slice.

## 6. Test coverage plan (requirement #5)

**Philosophy:** the engine is a *deterministic function of candles + profile* — so
the suite is mostly pure unit tests on synthetic fixtures, with one Livewire
integration proof at Card 1. This matches the codebase's "pure unit tests on
Collection fixtures for calculators; Livewire end-to-end for components" pattern.

| Layer | Test type | What's covered | Target |
|---|---|---|---|
| Enums | unit | helper truth tables, case-count lock | 100% |
| DTOs | unit | construction, named ctors, displayScore math | key paths |
| `MarketFeatureSet` | unit | **every feature vs hand-computed values** + edge cases (warmup, flat bars, gaps) | 100% of feature math |
| 4 detectors | unit | matching ⇒ high fit, non-matching ⇒ low, direction correctness | each detector's branches |
| contract | unit | all detectors honor `state()` + return shape | all four |
| `MarketStateEngine` | unit (`classifyFromCandles`) | per-fixture state+tier, argmax, confidence, warmup/stale | all 8 canonical fixtures |
| hysteresis | unit | 1-bar blip = no flip; sustained = commit after dwell + `pendingState` first | both paths |
| agnosticism | unit | ×100 price ⇒ identical result | leakage guard |
| determinism | unit | repeat ⇒ byte-identical result | purity guard |
| vocabulary | unit | engine evidence + presenter strings pass forbidden-vocab guard | all produced strings |
| `MarketStatePresenter` | unit | every mapping-table row | 100% of rows |
| Card 1 | **integration (Livewire)** | trending fixture ⇒ "Trend Day Up"; range fixture ⇒ "Range Day"; old static string gone | the wiring proof |

**Definition of done (this slice):** Steps 1–10 green; `MarketStateEngine` is a
deterministic, instrument-agnostic, vocab-clean classifier for the four states;
Current Opportunity reads it through the presenter; **then stop** — the other three
cards and Phase 2 are separate slices.
</content>
</invoke>
