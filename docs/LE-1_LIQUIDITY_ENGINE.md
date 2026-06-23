# LE-1 · Liquidity Engine — Design (architecture + build sequence, **no code**)

> **Canonical design for the third foundational engine in TradeGenome.** Read with
> `docs/MSE-1A_MVP_SCOPE.md` (environment, below) and `docs/OE-1_OPPORTUNITY_ENGINE.md`
> (opportunity, the consumer). This document defines LE-1 **before any code is
> written**: business architecture, liquidity taxonomy, detection + scoring framework,
> DTOs, public contract, the exact Current Opportunity field mapping, test strategy,
> build sequence, and phase fence. **No implementation code, no migrations** — design
> only, per `docs/task.md`. Same philosophy as MSE and OE: deterministic, explainable,
> instrument-agnostic, descriptive — no advice, no predictions.

---

## 0. Where LE-1 sits (the three-engine stack)

```
  MSE-1A  Market State Engine  (SHIPPED)  → environment: Trending / Range / Expansion / Compression
            │ MarketStateResult
            ▼
  OE-1    Opportunity Engine   (SHIPPED)  → what setup, what stage, how reliable for YOU
            │ consumes MarketStateResult; accepts ?LiquidityContext (reserved seam)
            ▼
  LE-1    Liquidity Engine     (THIS DOC) → Barriers · Next Event · Market Context · Liquidity Map
```

**Contract between layers (one-directional, already seamed):**
- LE **reads price** (candles, via the existing `MarketDataProvider`) and **reads the
  option chain** (the existing `OptionChainAnalytics` / `OiMigrationView` stack). It
  computes **where liquidity sits and how significant it is** — nothing about market
  state or setups.
- MSE never becomes liquidity-aware (it stays a pure price classifier). The empty
  `DTOs/LiquidityContext` already exists **reserved for exactly this engine** — LE-1
  fills it.
- LE **powers the LE-owned Card 1 fields directly** (Barrier Above/Below, Next Event,
  Market Context, Liquidity Map) — the composer calls it the same way it calls MSE and
  OE. LE also exposes a `toLiquidityContext()` so **OE-1 can later fuse liquidity into
  its setup scoring** (the `?LiquidityContext` param OE already accepts) — that fusion
  is a follow-on, OE-1 stays unchanged in this slice.

**The two questions LE-1 answers** (and only these):
1. *"Where is the market likely attracted next?"* → Barriers + Next Event (the nearest
   significant liquidity above and below, stated factually — an attraction, never a
   prediction of arrival).
2. *"What liquidity is most relevant right now?"* → Market Context + Liquidity Map
   (where price sits in the liquidity field, and the ranked map of Major / Nearest /
   Swept zones).

---

## 1. Scope — the four OE→LE-owned Card 1 fields (and the Map)

From the Current Opportunity audit, these were hard-coded placeholders explicitly
reserved for LE:

| Field (Card 1) | Today | LE-1 owns |
|---|---|---|
| **Barrier Above** ("25,000") | hard-coded | ✅ |
| **Barrier Below** ("24,800") | hard-coded | ✅ |
| **Next Event** ("Call wall at 25,000") | hard-coded | ✅ |
| **Market Context** ("Closer to support") | hard-coded | ✅ |
| **Liquidity Map** (the price ladder, Major/Nearest/Swept) | hard-coded | ✅ |
| Opportunity Name / Pattern / Evidence / Reliability / Lifecycle / Thesis | **OE (wired)** | ❌ |
| Environment / Confidence / Contributors | **MSE (wired)** | ❌ |

**Out of LE-1 scope** (deferred — see §10): Setup Journey, Position Coach, and the
future Liquidity Radar card. LE-1 wires **Card 1 only**, the same fence MSE-1A and OE-1
held.

> **Non-negotiable (shared engine philosophy):** every LE output is either a **factual
> market observation** ("Highest call OI on the chain", "Price is 0.4 ATR below the
> previous-day high") or a **descriptive position statement** ("Closer to support").
> LE makes **no market calls** ("resistance will hold"), **no advice** ("exit here"),
> **no predictions** ("price will reach 25,000"). The forbidden-vocabulary guard that
> protects MSE/OE/analytics copy extends verbatim to every LE string.

---

## 2. Business Architecture

LE-1 is a **read-only, derive-on-read liquidity model** assembled from two input tiers
and exposed through one engine, mirroring MSE/OE structure exactly.

```
        ┌─────────────── INPUTS (reused, not built) ───────────────┐
        │  Price tier  : MarketDataProvider → Candle[]             │  always available, instrument-agnostic
        │  Order tier  : OptionChainAnalytics::latestView() +      │  options instruments only;
        │                OiMigrationView (walls, migration)        │  auto-disabled when absent
        └──────────────────────────┬──────────────────────────────┘
                                    ▼
   LiquidityInputs  (the ONLY place level math lives — candles+chain → normalized levels + ATR base)
                                    ▼
   Source Detectors  (one per liquidity source, toggleable)  →  raw LiquidityZone[]
                                    ▼
   Confluence Merger  (cluster zones at the same price → one zone, boosted strength/confidence)
                                    ▼
   Liquidity Scorer  (Liquidity Strength: recency·touches·reaction·OI·distance)
                                    ▼
   Field Builders   →  BarrierResolver · NextEventBuilder · MarketContextBuilder · LiquidityMapBuilder
                                    ▼
            LiquidityResult  →  LiquidityPresenter  →  Card 1 (Barriers/Event/Context/Map)
                                    └─ toLiquidityContext() → OE-1 seam (future fusion)
```

**Boundaries honoured:** candle access stays behind `MarketDataProvider`; OI access
stays behind the existing chain services (LE never re-queries `OptionChainStrike`
directly — facade-style, like OE only touching `AnalyticsService`). No new tables,
no migrations — LE derives everything from the live candle feed + the latest chain
snapshot on read.

---

## 3. Liquidity Taxonomy (the 15 sources, classified + toggleable)

Every source is one `LiquiditySourceType` enum case, grouped into three **categories**
by what makes it significant. Each is **independently enable/disable-able** via a
per-instrument `LiquidityProfile` (the LE analogue of MSE's `InstrumentProfile` —
data, not code), so an instrument with no option chain simply runs the price tier.

| # | Source | Category | Tier | Default | Direction basis |
|---|---|---|---|---|---|
| 1 | Previous Day High | Structural | price | on | factual above/below spot |
| 2 | Previous Day Low | Structural | price | on | " |
| 3 | Weekly High | Structural | price | on | " |
| 4 | Weekly Low | Structural | price | on | " |
| 5 | Session High | Structural | price | on | " |
| 6 | Session Low | Structural | price | on | " |
| 7 | Swing Highs | Structural | price | on | " |
| 8 | Swing Lows | Structural | price | on | " |
| 9 | Equal Highs | Structural (engineered) | price | on | " |
| 10 | Equal Lows | Structural (engineered) | price | on | " |
| 11 | Round Numbers | Psychological | price | on | " |
| 12 | Gap Areas | Structural (imbalance) | price | on | " |
| 13 | OI Call Walls | Derivative | oi | on (if chain) | resistance (above-lean) |
| 14 | OI Put Walls | Derivative | oi | on (if chain) | support (below-lean) |
| 15 | OI Migration Zones | Derivative | oi | on (if chain) | factual (wall shift) |

- **Category** drives which scoring factors apply (§5): Structural zones score on
  recency/touches/reaction; Psychological on roundness/proximity; Derivative on OI
  size/migration. A factor that does not apply contributes 0 with its weight
  redistributed — explicit, never a silent default.
- **Direction is factual** — `Above` / `Below` / `At` relative to current price. LE
  never labels a zone "resistance that favours shorts"; OI walls carry a *lean* tag
  (call wall = overhead, put wall = underfoot) but the trader-facing direction is the
  factual relation to spot.
- **Toggle model:** `LiquidityProfile.enabledSources: LiquiditySourceType[]` +
  `config('liquidity.sources')` defaults. Disabled source ⇒ its detector is skipped ⇒
  zero zones from it (tested). OI sources auto-skip when `latestView()` is null.

---

## 4. Detection Framework

Mirrors MSE's `StateDetector[]` and OE's catalog: **one detector per source**, pure,
strategy-interface, instrument-agnostic.

```
interface LiquiditySourceDetector {
    detect(LiquidityInputs $inputs): LiquidityZone[];   // raw, pre-merge, pre-score
    source(): LiquiditySourceType;
    isEnabled(LiquidityProfile $profile): bool;         // honours the toggle + data availability
}
```

**`LiquidityInputs`** — the single place level math lives (the LE analogue of
`MarketFeatureSet`). Built once per `analyze()` call, it carries:
- `currentPrice`, `atr` (Wilder, the **normalization base** — every distance is ATR-
  relative so thresholds are instrument-agnostic), `tickSize` / `strikeStep`.
- Pre-computed price anchors: prev-day H/L, weekly H/L, session H/L, swing pivots,
  detected equal-high/low clusters, gap ranges, the round-number grid for the band.
- `?chain: OiMigrationView` (walls by OI + by addition, `WallMigration`,
  `nearestSupport/Resistance` as `LevelDistance`) when the instrument has a chain.

**Detector families** (built in two groups so the price tier ships before the OI tier):
- **Price-structure detectors** (1–12): read candles only. Swing detector uses a
  fractal/pivot rule (N-bar high/low); Equal-Highs/Lows clusters pivots within an ATR
  tolerance (≥2 touches at ~the same price = an *engineered liquidity pool*); Round-
  Numbers snaps to the strike/round grid; Gap-Areas detects unfilled open-gaps.
- **OI detectors** (13–15): read `OiMigrationView`. Call/Put-Wall detectors lift the
  highest-OI strikes (`resistanceByOi` / `supportByOi`); Migration-Zone detector reads
  `WallMigration.shift` to mark a strike a wall is *moving toward* (rising OI).

The engine runs every enabled detector, concatenates the raw zones, and hands them to
the **Confluence Merger** before scoring.

### Confluence (the explainability multiplier)

When zones from different sources cluster within `mergeTolerance` (an ATR fraction),
they collapse into **one** `LiquidityZone` whose `contributingSources[]` lists each
origin, with boosted `strength` and `confidence`. This is what lets a barrier explain
itself: *"Significant because: round number 25,000 + highest call OI + previous-day
high."* Confluence count is itself a strength factor — three sources at one price is a
stronger pool than any one alone.

---

## 5. Scoring Framework — **Liquidity Strength**

A transparent weighted blend of the five required factors, each normalized to 0–1 and
**instrument-agnostic**. Weights live in `LiquidityProfile` (data, not code), per
category so inapplicable factors redistribute rather than mislead.

```
strength = w_recency  · recency        // newer / more-recently-touched = stronger (time-decay)
         + w_touches  · touches        // more swing touches at the level = stronger (saturating, ≥2 matters)
         + w_reaction · reaction       // size of the price rejection that formed it, in ATR units
         + w_oi       · oiSize         // OI as a percentile of the chain (Derivative zones only)
         + w_distance · proximity      // closeness to current price, in ATR units (relevance term)
         + w_confluence · confluence   // count of contributing sources (saturating) — the merge bonus
```

- **Two readings, one number.** `strength` blends *structural significance* (recency,
  touches, reaction, OI, confluence) with a *current-relevance* term (proximity). For
  ranking the **Map's "Major"** role we use the significance sub-score (proximity
  removed) so a far-but-huge level still reads Major; for **Barriers** we use the full
  blend (nearest *significant*). Both are derived from the same factors — explainable.
- **Normalization keeps it instrument-agnostic:** distances in ATR units, OI in chain
  percentile, reaction in ATR — never raw points. The ×100-price agnosticism test
  (inherited from MSE) guards against leakage.
- **`confidence`** is a separate axis from `strength`: it measures *how trustworthy the
  detection is* (enough candle history? fresh chain snapshot? single weak touch vs.
  clean triple touch?), so a low-confidence zone is shown honestly rather than hidden.
- **Tiers** reuse the shared High/Medium/Low ladder by strength percentile, so LE
  speaks the same confidence language as MSE/OE.

Every factor is recorded on the zone (`StrengthBreakdown`) so the card/tooltip can
state *why* a level scored as it did — "explainable to a trader" is a hard requirement.

---

## 6. DTO Design

All readonly, system-language (the `LiquidityPresenter` translates to card copy).
Reuses `LevelDistance`, `OiMigrationView`, `Candle`, `Timeframe` from MarketData.

```
enum LiquiditySourceType: string { PrevDayHigh, PrevDayLow, WeeklyHigh, WeeklyLow,
    SessionHigh, SessionLow, SwingHigh, SwingLow, EqualHighs, EqualLows, RoundNumber,
    GapArea, OiCallWall, OiPutWall, OiMigrationZone }              // append-only

enum LiquidityCategory: string { Structural, Psychological, Derivative }
enum ZoneDirection:    string { Above, Below, At }                 // factual vs current price
enum ZoneRole:         string { Major, Nearest, Swept, Latent }    // Liquidity-Map role
enum LiquidityTier:    string { High, Medium, Low }                // strength tier

// ── the required output ──────────────────────────────────────────────────────
final readonly class LiquidityZone {
    string             $id;            // deterministic: hash(source, priceBucket, tradingDate)
    LiquiditySourceType $type;
    float              $price;
    float              $strength;      // 0..1 composite (Liquidity Strength, §5)
    ZoneDirection      $direction;     // Above / Below / At — factual
    LiquidityCategory  $source;        // tier/category the zone came from
    float              $confidence;    // 0..1 detection trust (separate from strength)
    int                $age;           // bars (or minutes) since formed / last touched
    // explainability + map support (beyond the required minimum):
    bool               $swept;         // price has traded through it since formation
    int                $touches;
    LiquidityTier      $tier;
    ZoneRole           $role;          // assigned by the Map builder
    array              $contributingSources;  // LiquiditySourceType[] when merged by confluence
    StrengthBreakdown  $breakdown;     // per-factor scores → the "why significant" reason
}

final readonly class Barrier {
    ?LiquidityZone $zone;              // null when no significant zone on that side
    ?string        $reason;            // factual "why significant" (from breakdown + sources)
    float          $confidence;
    ?float         $distanceAtr;       // signed distance to price, ATR units
}

final readonly class LiquidityEvent {                   // Next Event — descriptive only
    string  $label;                    // "Approaching major call wall", "Entering a liquidity gap"
    ?LiquidityZone $reference;         // the zone the event is about (null for vacuum)
    string  $kind;                     // Approaching | Testing | Vacuum | Between  (enum-backed)
}

final readonly class MarketContext {                    // descriptive position-in-field
    string  $label;                    // "Closer to support", "Balanced between liquidity pools"
    float   $balance;                  // 0..1: 0 = at below-barrier, 1 = at above-barrier
}

final readonly class LiquidityMap {                     // Major / Nearest / Swept (+ Latent)
    LiquidityZone[] $zones;            // ordered by price (desc), each tagged with a ZoneRole
}

final readonly class LiquidityResult {                  // the engine's public output
    string         $instrument;
    CarbonImmutable $asOf;
    Timeframe      $timeframe;
    LiquidityZone[] $zones;            // all scored zones (the substrate)
    Barrier        $barrierAbove;
    Barrier        $barrierBelow;
    LiquidityEvent $nextEvent;
    MarketContext  $marketContext;
    LiquidityMap   $map;
    ?string        $reason;            // set when degraded (NO_PRICE_DATA / WARMUP / NO_CHAIN-for-OI-only asks)
    string         $engineVersion;     // 'le-1'
    function toLiquidityContext(): LiquidityContext;  // fills the OE-1 seam (future fusion)
}

final readonly class StrengthBreakdown { float $recency, $touches, $reaction, $oiSize, $proximity, $confluence; }
final readonly class LiquidityProfile  { /* symbol, enabledSources[], factor weights, ATR/swing/merge/round thresholds, dwell for "swept" */ }
```

`LiquidityContext` (today an empty seam) gains a minimal shape — the barriers + a
thinned zone list — **only when LE-1 ships**, exactly as its docblock instructs.

---

## 7. Public Engine Contract

```
final class LiquidityEngine {
    // Full path: fetch candles + chain, build inputs, detect → merge → score → build fields.
    analyze(string $instrument, ?CarbonImmutable $asOf = null): LiquidityResult;

    // Pure core — drive from fixtures (no provider, no chain query). Deterministic.
    analyzeFromInputs(LiquidityInputs $inputs, LiquidityProfile $profile, CarbonImmutable $asOf): LiquidityResult;
}
```

- **Deterministic & derive-on-read** — `analyze` is a pure function of (candles, chain
  snapshot, asOf, profile). No clock except injected `asOf`, no caching, no snapshot
  table. Same inputs ⇒ byte-identical `LiquidityResult` (the determinism guard).
- **Honest degradation** — no candles ⇒ `reason = NO_PRICE_DATA` and empty
  barriers/map (never a fabricated level). No chain ⇒ OI sources contribute nothing;
  price-tier liquidity still ships.
- Resolved in `DomainServiceProvider` alongside MSE/OE: the detector array + profile
  registry + the four field builders, the same wiring pattern.

---

## 8. Card 1 Field Mapping

| Field (blade region) | Reads | Presenter output |
|---|---|---|
| **Barrier Above** (What To Watch) | `result.barrierAbove.zone.price` | formatted price, "—" when null |
| **Barrier Below** | `result.barrierBelow.zone.price` | formatted price |
| **Next Event** | `result.nextEvent.label` | descriptive string |
| **Market Context** | `result.marketContext.label` | descriptive string |
| **Liquidity Map** (the price ladder, lines 178–212) | `result.map.zones[]` | per zone: price, `ZoneRole` label (Major/Nearest/Swept), strength → bar width, `direction` → colour side, `swept` → line-through |
| Barrier "why significant" (tooltip/subtext) | `barrierAbove.reason` | factual reason from `StrengthBreakdown` + `contributingSources` |

The existing blade already renders the ladder with rose/amber/emerald bars + Major /
Nearest / Swept labels + a struck-through swept row — the `LiquidityMap` DTO maps onto
it 1:1, so wiring replaces literals with `@foreach ($map->zones ...)` and nothing else
on the card changes. MSE and OE fields are untouched.

---

## 9. Field-builder designs (Barriers · Next Event · Market Context · Map)

### Barriers — "nearest significant liquidity, with a reason + confidence"
- **Barrier Above** = among zones with `direction = Above` and `strength ≥ profile.barrierFloor`,
  the one with the **smallest ATR distance** (nearest significant). **Barrier Below** =
  the mirror among `Below` zones.
- `reason` is built factually from the zone's `breakdown` + `contributingSources`:
  *"Highest call OI on the chain"*, *"Held 3 times this week"*, *"Previous-day high +
  round number"*. No causal/▲advice language.
- `confidence` = the zone's detection confidence. Null barrier (and "—" on the card)
  when nothing clears the floor on that side — honest, not fabricated.

### Next Event — descriptive event model (no prediction)
A factual statement of price's **current relationship** to the nearest significant
zone, chosen by ATR distance bands on the `LiquidityProfile`:

| `kind` | Trigger | Example label |
|---|---|---|
| `Testing` | nearest zone ≤ `testBand` ATR | "Testing previous day high" |
| `Approaching` | ≤ `approachBand` ATR | "Approaching major call wall" |
| `Between` | a significant zone both sides within `approachBand` | "Balanced between liquidity pools" |
| `Vacuum` | nearest zone > `vacuumBand` ATR away | "Entering a liquidity vacuum" |

Templates are **descriptive present-tense, no `will`/`should`/causal words**, generated
from the referenced zone's type — vocab-guarded. Never "price will reach…".

### Market Context — descriptive position-in-field
- `balance = distanceToBelowBarrier / (distanceToBelowBarrier + distanceToAboveBarrier)`
  ∈ [0,1]. Banded into factual labels:
  - `< 0.35` → "Closer to support"
  - `0.35–0.65` → "Balanced between liquidity pools"
  - `> 0.65` → "Closer to overhead liquidity"
  - one side missing → "In open space {above|below}".
- Pure restatement of geometry — no judgment.

### Liquidity Map — Major / Nearest / Swept (+ Latent)
- **Nearest** = the first significant zone immediately above and immediately below price.
- **Major** = top-N zones by the *significance* sub-score (proximity removed) — the
  structurally important levels regardless of distance.
- **Swept** = zones whose price has been traded through since formation (`swept = true`)
  — shown struck-through, factual "already taken".
- **Latent** = scored-but-minor zones (feed the **future Liquidity Radar**, not Card 1).
- Roles are assigned by the Map builder after scoring; a zone can be both Major and
  Nearest. The DTO is ordered by price so it renders straight into the ladder.

---

## 10. Test Strategy

Same philosophy as MSE/OE — mostly pure unit tests on synthetic fixtures + one Livewire
proof at Card 1. Fixtures: a `LiquiditySeriesFactory` (candle shapes with known prev-day
/ session / swing / gap / equal-high levels) and a `FakeChainView` (known walls/OI).

| Layer | Type | Asserts |
|---|---|---|
| `LiquidityInputs` | unit | each level computed correctly (prev-day H/L, swings, equal-highs cluster, round grid, gaps, ATR base) |
| each source detector | unit | fires on its level, ignores others; **toggle off ⇒ zero zones**; OI detectors **no-op without a chain** |
| confluence merger | unit | coincident zones merge into one with `contributingSources` + boosted strength/confidence |
| scorer | unit | each factor moves strength as documented; inapplicable factor redistributes; **×100 price ⇒ identical** (agnosticism) |
| BarrierResolver | unit | nearest-significant per side; floor → null barrier; reason is factual |
| NextEvent / MarketContext | unit | each band → the expected template; **vocabulary guard** over all labels |
| LiquidityMap | unit | Major/Nearest/Swept role assignment; swept detection on a breached level |
| `LiquidityEngine` | unit (`analyzeFromInputs`) | full result per fixture; degraded reasons (NO_PRICE_DATA); determinism (byte-identical repeat) |
| vocabulary | unit | every presenter + event + context + reason string passes the forbidden-vocabulary guard |
| Card 1 | **integration (Livewire)** | barriers/map render from a fixture; old hard-coded "25,000"/"24,800"/"Call wall at 25,000" gone |

---

## 11. Build Sequence (each step green before the next)

| Step | Deliverable | Gate |
|---|---|---|
| 1 | **Enums + DTOs + `LiquidityProfile`** (§3, §6) | construction + helper unit tests |
| 2 | **`LiquidityInputs` builder** (candles + chain → levels + ATR) + `LiquiditySeriesFactory` | every level hand-verified |
| 3 | **Price-structure detectors** (sources 1–12) | per-detector unit tests + toggle test |
| 4 | **OI detectors** (sources 13–15) over `OiMigrationView` | per-detector + no-chain no-op |
| 5 | **Confluence merger + Liquidity Scorer** (§5) | merge + per-factor + agnosticism tests |
| 6 | **Field builders** — BarrierResolver, NextEvent, MarketContext, LiquidityMap | per-builder + vocabulary tests |
| 7 | **`LiquidityEngine`** orchestrator (+ `toLiquidityContext`) | full-result + determinism + degraded-reason tests |
| 8 | **`LiquidityPresenter` + wire Card 1** (Barriers / Next Event / Market Context / Liquidity Map only) | Livewire test green — **then stop** |

Bottom-up, identical to MSE/OE: pure data → level math → detectors → scoring →
builders → orchestration → Card-1 wiring. Stop at Step 8.

---

## 12. Phase Fence (what LE-1 deliberately does NOT do)

| Deferred | Why | Returns in |
|---|---|---|
| Setup Journey / Position Coach wiring | follow-on cards; LE-1 is Card 1 only | LE-1 follow-on slices |
| **Liquidity Radar** card | LE-1 produces `Latent` zones for it but does not build the surface | next LE slice |
| **OE↔LE fusion** (OE reads `LiquidityContext` in its setup scoring) | keeps OE-1 unchanged + the contract stable; `toLiquidityContext()` is provided, consumption is opt-in | OE-1 follow-on |
| `liquidity_snapshots` table / historical sweep replay | derive-on-read for now; no DEBRIEF consumer yet | when a replay consumer exists (mirrors MSE/OE snapshot deferral) |
| Multi-timeframe liquidity (daily vs intraday pools) | single working timeframe ships the card | Phase 2 |
| ML-discovered / volume-profile (HVN/LVN, VWAP bands) zones | rule-defined sources first; the detector interface already admits new sources as data | Phase 2 |
| Cross-instrument / correlated liquidity | single-instrument is sufficient for Card 1 | Phase 3 |

**Recommended program order unchanged:** MSE (done) → OE-1 (done) → **design LE-1
(this doc)** → implement LE-1 → then OE↔LE fusion. LE stays a pure
price+chain liquidity model; it never classifies state (MSE) or names setups (OE) —
each engine keeps a single responsibility and a deterministic, explainable, vocab-clean
contract.

---

## 13. Definition of done (LE-1 design slice)

This document is the deliverable — **no implementation code, no migrations**. It
specifies: business architecture; the 15-source taxonomy (categorised + toggleable);
the per-source detection framework and `LiquidityInputs` math seam; the five-factor
Liquidity Strength scoring model with its weighting; the `LiquidityZone` DTO (with the
eight required fields) plus the result/barrier/event/context/map DTOs; the public
engine contract; the exact Card 1 field mapping; the Barriers / Next Event / Market
Context / Liquidity Map builder designs; the test strategy; the 8-step build sequence;
and the phase fence. Implementation begins at Step 1 only on approval.
