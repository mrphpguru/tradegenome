# MSE-1A · Market State Engine — MVP Scope (execution-ready)

> **Canonical for the *buildable* slice of the Market State Engine.** Read with
> `docs/MSE-1_MARKET_STATE_ENGINE.md` (the full design). MSE-1A is the Chief-Architect
> trim of MSE-1: the minimum that powers all four cockpit cards, with everything that
> needs stronger candle history or liquidity deferred. **Still no implementation code —
> this is the execution-ready spec the build follows.**
>
> **CTO review folded in (the three concerns):**
> 1. **Four states for MVP**, not six. `REVERSAL_CANDIDATE` / `EXHAUSTION_CANDIDATE` → Phase 2.
> 2. **Price structure is primary. Option chain is supporting evidence only** — and not
>    needed at all for the four MVP states, so MVP is **price-only (T1)**.
> 3. **Liquidity is the biggest gap → owned by LE-1, not MSE.** MSE-1A only reserves the
>    *seam* (§7); it computes no liquidity itself.

---

## 1. What MSE-1A is (and is not)

**Is:** a pure, deterministic, **price-only** service that, given an instrument and a
candle series, returns one of **four** structural states with a confidence and the
evidence behind it — enough to drive Current Opportunity, Setup Journey, Other
Opportunities, and Position Coach.

**Is not (cut from MSE-1 for MVP — see §8):** the two `*_CANDIDATE` states, the
secondary-axis emission, all option-chain (T2) and breadth (T3) inputs, the
context-timeframe gate, the `dataQuality` confidence term, candidate TTL machinery,
the snapshot table, and auto-calibration. Every cut is a Phase 2/3 line item, not a
deletion.

### The four MVP states

| State | Plain meaning | Direction |
|---|---|---|
| `TRENDING` | sustained, efficient directional progress | `UP` / `DOWN` |
| `RANGE_BOUND` | oscillating between two boundaries, no net progress | `NONE` |
| `EXPANSION` | range/volatility rising vs the instrument's own recent baseline | `NONE` |
| `COMPRESSION` | range/volatility contracting; coiling | `NONE` |

Plus the honest sentinel `UNKNOWN` (warmup / stale / too few bars). These four are
the two axes of MSE-1 (direction × volatility) with the transition-marker layer
removed — they cover, per the CTO note, "almost all cockpit cards".

---

## 2. Minimum feature set (requirement #2)

The smallest normalized vector that classifies the four states. **All price-only,
all instrument-agnostic** (ATR-relative / percentile / efficiency — never raw
points). Each row notes the single state it primarily serves.

| Feature | Definition (normalized) | Serves |
|---|---|---|
| `atr` | Wilder ATR(profile.atrPeriod) on the working TF | normalization base |
| `atr_pctile` | percentile of `atr` vs trailing `atrPctileLookback` sessions | Expansion ↑ / Compression ↓ |
| `atr_slope` | sign of ATR change over last k bars (rising/falling) | Expansion / Compression |
| `net_move_atr` | net close-to-close move over `trendLookback`, in ATR units | Trending ↑ / Range ↓ |
| `directional_ratio` | \|net move\| ÷ Σ\|bar moves\| (efficiency ratio, 0–1) | Trending ↑ / Range ↓ |
| `range_containment` | fraction of last N closes inside [boundary_lo, boundary_hi] | Range Bound |
| `boundary_touches` | swing touches at each boundary | Range Bound |
| `squeeze_ratio` | band-width percentile (Bollinger/Keltner); low = squeeze | Compression |
| `inside_bar_run` | consecutive narrowing-range bars | Compression |
| `range_expansion_ratio` | current bar TR ÷ ATR; `range(N) ÷ range(2N)` | Expansion |

**Dropped from MSE-1 for MVP** (all were for candidates/T2/T3): `trend_slope_r2`
(efficiency + net move is sufficient for MVP; R² returns in Phase 2 as a confidence
refinement), `momentum`, `momentum_divergence`, `extension_z`, `move_age`,
`failed_break`, `wall_flip`, `pcr_reversal`, `maxpain_dist`, `breadth_div`.

---

## 3. Detection logic (the four detectors, price-only)

Each detector is a pure `(MarketFeatures, InstrumentProfile) → MarketStateReading`
returning a soft fit in [0,1] + descriptive evidence. The engine takes the argmax.

```
TRENDING        fit = w1·sat(|net_move_atr|/profile.trendMoveAtr) + w2·directional_ratio
                direction = sign(net_move)
RANGE_BOUND     fit = w1·range_containment + w2·(1 − sat(|net_move_atr|/trendMoveAtr))
                    + w3·sat(min(touches)/2) + w4·(1 − directional_ratio)
EXPANSION       fit = w1·atr_pctile + w2·sat(atr_slope>0) + w3·sat(range_expansion_ratio − 1)
COMPRESSION     fit = w1·(1 − squeeze_ratio) + w2·(1 − atr_pctile) + w3·sat(inside_bar_run/minInsideBars)
```

Weights `w*` live in the `InstrumentProfile`, so detectors carry **no literals** —
the whole instrument difference (NIFTY low-ATR index vs Natural Gas high-ATR
commodity) is one profile object. Default `INDEX` and `COMMODITY_FUT` profiles cover
the four target instruments (NIFTY, BANKNIFTY, NATURALGAS, CRUDEOIL).

---

## 4. Confidence (MVP-simplified, requirement #1 "cut complexity")

Drop the `dataQuality` term (meaningless when T1 is the only tier). MVP confidence is
two parts + a small persistence bonus:

```
confidence = 0.65·fit + 0.35·margin   (+ persistenceBonus, capped +0.05 after dwellBars)
margin     = clamp((fit_top − fit_second)/fit_top, 0, 1)
displayScore = round(confidence × 10, 1)
```

Tiers unchanged from MSE-1 (`HIGH ≥0.70`, `MEDIUM 0.45–0.69`, `LOW 0.25–0.44`,
`INSUFFICIENT <0.25`) so the cockpit's confidence language is consistent from day 1.

---

## 5. State machine (MVP)

Four states, two free axes, **hysteresis to stop flapping** — no candidate TTL
machinery (there are no candidates).

```
  COMPRESSION ⇄ EXPANSION          (volatility axis)
  RANGE_BOUND ⇄ TRENDING(UP/DOWN)  (direction axis)
  cross-axis transitions all legal; UNKNOWN → any once gated in
```

A transition `A → B` commits only when `B` is argmax for ≥ `profile.dwellBars`
**and** `fit(B) − fit(A) ≥ profile.switchMargin`. Until then the engine keeps
reporting `A` but exposes `pendingState=B` + `transitionProgress` 0–1 — which is
exactly what **Setup Journey** renders as "state is shifting". This is the only
state-machine logic MVP needs.

---

## 6. Minimum DTOs to power the four cards (requirement #2)

```php
enum MarketState: string {           // 4 + sentinel
    case Trending='trending'; case RangeBound='range_bound';
    case Expansion='expansion'; case Compression='compression';
    case Unknown='unknown';
}
enum StateDirection: string { case Up='up'; case Down='down'; case None='none'; }
enum StateConfidenceTier: string { case High='high'; case Medium='medium'; case Low='low'; case Insufficient='insufficient'; }

final readonly class MarketStateResult {
    public string $instrument;
    public CarbonImmutable $asOf;
    public Timeframe $timeframe;
    public MarketStateReading $primary;       // the single dominant state (no secondary in MVP)
    public ?MarketState $pendingState;        // Setup Journey: "shifting toward…"
    public float $transitionProgress;         // 0..1
    public ?MarketState $previousState;       // Position Coach / Setup Journey: "what changed"
    public ?CarbonImmutable $stateSince;      // Position Coach: state-vs-entry comparison
    public ?string $reason;                   // set when Unknown (WARMUP/STALE/NO_PRICE)
    public string $engineVersion;             // 'mse-1a'
}

final readonly class MarketStateReading {
    public MarketState $state;
    public StateDirection $direction;
    public float $fit; public float $confidence; public float $displayScore;
    public StateConfidenceTier $tier;
    public array $evidence;                    // StateEvidence[] — descriptive only
}

final readonly class StateEvidence {          // factual, vocab-guarded
    public string $label;                     // "Net move 1.9× ATR over 20 bars"
    public float $weight;                     // 0..1
}
```

**Card → field mapping (proves the set is sufficient):**

| Card | Reads |
|---|---|
| Current Opportunity | `primary.state` + `primary.direction` + `primary.tier` → the `Environment` line + setup in-context gate |
| Setup Journey | `previousState`, `stateSince`, `pendingState`, `transitionProgress` → the "what changed" timeline |
| Other Opportunities | `primary.state` → rank latent setups (breakout ↑ in `COMPRESSION`, ↓ in `TRENDING`) |
| Position Coach | `stateSince` + `previousState` vs the position's entry-time state → Risk-State + "Next thing to watch" input (still descriptive; never exit/hold) |

No `secondary`, no `dataQuality`, no `availableTiers`, no `features` audit map in the
public DTO for MVP (the feature map can stay internal to the engine for tests).

---

## 7. Liquidity seam (Concern 3 — reserve it, don't build it)

The cockpit already revolves around Liquidity Above / Below / Barriers, and
eventually `TRENDING + liquidity above` should read stronger than `TRENDING +
liquidity overhead`. **That composite is LE-1's job, not MSE's.** MSE-1A only
guarantees LE-1 can plug in without a contract change:

```php
// MVP signature — the param exists, MVP passes null and ignores it.
MarketStateEngine::classify(
    string $instrument,
    ?CarbonImmutable $asOf = null,
    ?LiquidityContext $liquidity = null,   // ← reserved seam; LE-1 fills this, MSE-1A ignores it
): MarketStateResult;
```

MSE stays a **pure price-structure** classifier. When LE-1 ships, it supplies a
`LiquidityContext`, and a *separate* composite (in OE-1, the Opportunity Engine)
combines state × liquidity. MSE itself never becomes liquidity-aware — that keeps the
state definition stable and instrument-agnostic. (Per the recommended build order:
MSE → OE-1 → LE-1.)

---

## 8. Phase separation (requirement #3)

### Phase 1 — must build now (MSE-1A)
- Four states `TRENDING / RANGE_BOUND / EXPANSION / COMPRESSION` + `UNKNOWN`.
- **Price-only (T1)** features (§2), single working timeframe.
- Simplified confidence (§4), hysteresis state machine (§5), the DTOs in §6.
- `LiquidityContext` seam reserved but ignored (§7).
- Wire all four cockpit cards to the engine; remove the hard-coded `Environment` string.

### Phase 2 — can wait
- `REVERSAL_CANDIDATE` + `EXHAUSTION_CANDIDATE` (need momentum/divergence/extension +
  stronger candle history + tuning — exactly the CTO's reason).
- **Option chain as *supporting evidence*** (T2: PCR / wall-flip / max-pain) and
  breadth (T3) — low-weight confirmation that *raises confidence*, never overrides
  price. Honors "price primary, chain supporting".
- Secondary-axis emission (`TRENDING_UP` + `EXPANSION` together).
- `trend_slope_r2` as a confidence refinement; context-timeframe agreement gate.
- `dataQuality` term returns (now that there are multiple tiers).
- `market_state_snapshots` (additive, history-only) for replay/DEBRIEF.
- `RegimeClassifier` / Match Score cutover to the MSE vocabulary (MSE-1 §12).

### Phase 3 — future
- **LE-1 liquidity integration** — the `TRENDING + liquidity above` composite (in OE-1).
- Auto-calibrated per-instrument profiles from each instrument's own distribution.
- Daily + intraday state duality (a daily "context" badge above the intraday state).

---

## 9. Exact Laravel classes to create (requirement #4)

All under `app/Domain/MarketData/`, extending the existing seam style. **Phase 1 only:**

```
Enums/
  MarketState.php                 (Trending, RangeBound, Expansion, Compression, Unknown)
  StateDirection.php              (Up, Down, None)
  StateConfidenceTier.php         (High, Medium, Low, Insufficient)

DTOs/
  MarketStateResult.php           (§6)
  MarketStateReading.php          (§6)
  StateEvidence.php               (§6)
  MarketFeatures.php              (the §2 normalized vector — internal)
  InstrumentProfile.php           (thresholds + detector weights)
  LiquidityContext.php            (empty/placeholder shape — reserved for LE-1)

Contracts/
  StateDetector.php               (interface: detect(MarketFeatures, InstrumentProfile): MarketStateReading)

Services/
  MarketFeatureSet.php            (candles → MarketFeatures; the only place math lives)
  InstrumentProfileRegistry.php   (symbol/asset-class → InstrumentProfile; INDEX + COMMODITY_FUT defaults)
  MarketStateEngine.php           (orchestrator: features → 4 detectors → argmax → confidence → hysteresis → MarketStateResult)
  StateDetectors/
    TrendingDetector.php
    RangeBoundDetector.php
    ExpansionDetector.php
    CompressionDetector.php
```

Consumes the **existing** `Contracts/MarketDataProvider::getCandles()`, `DTOs/Candle`,
`Enums/Timeframe`. No new tables, no migrations in Phase 1 (snapshot table is Phase 2).

**Reused, not created:** `MarketDataProvider`, `Candle`, `Timeframe`,
`FakeMarketDataProvider` (drives tests). **Touched (read-only wiring):** the four
cockpit Livewire components / blades to read `MarketStateResult`.

---

## 10. Test fixtures required (requirement #5)

Determinism is the whole point (the CTO's closing line: "a clean Laravel service with
deterministic tests"). Fixtures are **synthetic candle series** — no live data, no
clock except injected `asOf`.

### Fixture builders
- `CandleSeriesFactory` — a deterministic OHLC generator producing canonical shapes
  from parameters (start price, bar count, drift, noise, gap), so every test states
  the shape it wants in one line. Shapes needed:
  | Fixture | Produces | Expected state |
  |---|---|---|
  | `cleanUptrend()` | high efficiency, net move ≥ trendMoveAtr | `TRENDING` / `UP` (HIGH) |
  | `cleanDowntrend()` | mirror | `TRENDING` / `DOWN` (HIGH) |
  | `tightRange()` | oscillation inside a band, ≥2 touches each edge | `RANGE_BOUND` (HIGH) |
  | `coilingSqueeze()` | shrinking ranges, low ATR percentile, inside-bar run | `COMPRESSION` (HIGH) |
  | `volatilityBurst()` | rising ATR percentile, wide bars after a squeeze | `EXPANSION` (HIGH) |
  | `choppyNoEdge()` | wide but inefficient, no containment | low-confidence / `LOW` tier |
  | `warmup()` | < warmupBars | `UNKNOWN(reason=WARMUP)` |
  | `staleFeed()` | last candle older than staleAfter | `UNKNOWN(reason=STALE_DATA)` |
- `InstrumentProfileFixtures` — a NIFTY (`INDEX`) and a NATURALGAS (`COMMODITY_FUT`)
  profile.

### Tests (deterministic, fixture-driven)
| Test | Asserts |
|---|---|
| `MarketFeatureSetTest` | each feature's math on hand-checked candle arrays (ATR, efficiency, containment, squeeze, atr_pctile) |
| `TrendingDetectorTest` … `CompressionDetectorTest` | each detector's fit/direction on its matching + non-matching fixture |
| `MarketStateEngineTest` | each canonical fixture → expected state + tier; argmax + confidence end-to-end |
| `MarketStateEngineHysteresisTest` | a 1-bar blip does **not** flip the state; a sustained shift commits after `dwellBars` and exposes `pendingState`/`transitionProgress` first |
| `MarketStateAgnosticismTest` | same fixture ×100 price + matching profile ⇒ **identical** state & confidence (proves no raw-point leakage) |
| `MarketStateDeterminismTest` | same inputs ⇒ byte-identical `MarketStateResult` |
| `MarketStateVocabularyTest` | every `StateEvidence.label` passes the forbidden-vocabulary guard (no advice/causal/judgmental words) |

---

## 11. Build order (requirement #6)

Bottom-up: pure data → math → detectors → orchestration → wiring. Each step is green
before the next.

1. **Enums + DTOs** (`MarketState`, `StateDirection`, `StateConfidenceTier`,
   `MarketStateResult`, `MarketStateReading`, `StateEvidence`, `MarketFeatures`,
   `InstrumentProfile`, `LiquidityContext` placeholder). No logic.
2. **`InstrumentProfileRegistry`** + INDEX/COMMODITY_FUT profiles.
3. **`MarketFeatureSet`** (the math) → `MarketFeatureSetTest` + `CandleSeriesFactory`.
4. **`StateDetector` contract + the four detectors** → per-detector tests.
5. **`MarketStateEngine`** (argmax → confidence → hysteresis) → `MarketStateEngineTest`
   + hysteresis + agnosticism + determinism + vocabulary tests.
6. **Wire Current Opportunity** (Card 1) read-only — replace the hard-coded
   `Environment: Trending` string with `primary.state`. (Smallest visible proof.)
7. **Wire Setup Journey, Other Opportunities, Position Coach** to the same result.
8. **Lock** — full suite green; engine is the single source of market state.

**Definition of done (MSE-1A):** given a candle fixture, `MarketStateEngine` returns
a deterministic, instrument-agnostic, vocab-clean `MarketStateResult` for the four
states, the four cockpit cards read it instead of guessing, and the suite is green.
Then — per the recommended program order — **Implement MSE → Design OE-1 → Implement
OE-1 → Design LE-1**.

---

## 12. Complexity explicitly removed for MVP (requirement #1, summary)

| Removed | Why it's safe to defer | Returns in |
|---|---|---|
| `REVERSAL_CANDIDATE`, `EXHAUSTION_CANDIDATE` | need momentum/divergence + candle history + tuning; first four power the cards | Phase 2 |
| Option chain (T2) + breadth (T3) inputs | price structure is primary; chain is unreliable for NG/Crude | Phase 2 (as low-weight *supporting* evidence) |
| Secondary-axis emission | one primary state satisfies every card | Phase 2 |
| `dataQuality` confidence term | only one tier in MVP | Phase 2 |
| context-timeframe gate, `trend_slope_r2` | efficiency + net move classify trend well enough for MVP | Phase 2 (confidence refinement) |
| candidate TTL machinery | no candidates in MVP | Phase 2 |
| `market_state_snapshots` table | no replay consumer yet | Phase 2 |
| Liquidity awareness | belongs to LE-1; MSE stays pure price | Phase 3 (via OE-1) |
| Auto-calibrated profiles | hand-tuned thresholds first | Phase 3 |
</content>
</invoke>
