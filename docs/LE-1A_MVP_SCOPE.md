# LE-1A · Liquidity Engine — MVP Scope (execution-ready, **no code**)

> **Canonical for the *buildable* slice of the Liquidity Engine.** Read with
> `docs/LE-1_LIQUIDITY_ENGINE.md` (the full architecture). LE-1A is the Chief-Architect
> trim of LE-1: the minimum that powers all five LE-owned Card 1 fields for **NIFTY and
> Natural Gas**, with the heavier sources phased to *activate later* — **never removed**.
> Still **no implementation code, no migrations** — this is the execution-ready spec the
> build follows.
>
> **CTO decision folded in:** all 15 liquidity sources stay in the architecture
> (enum cases, detector interface, DTO, toggle). LE-1A only decides **build order,
> activation order, and implementation complexity** — Equal Highs/Lows, Gap Areas,
> Round Numbers and OI Migration are all retained. Liquidity is a core differentiator
> for advanced NIFTY/NG traders; the goal is phased implementation, not simplification.

---

## 1. What LE-1A is (and is not)

**Is:** a deterministic, explainable, instrument-agnostic liquidity model that, given an
instrument's candles + latest option chain, returns **where significant liquidity sits,
how strong and how fresh it is**, and turns that into Card 1's Barriers, Next Thing To
Watch, Market Context, and Liquidity Map.

**Is not (deferred to later phases — see §3):** the engineered Equal-High/Low pools,
Gap Areas, Weekly pools, multi-timeframe liquidity, the Liquidity Radar card, OE↔LE
scoring fusion, and any snapshot/replay store. **Every one of these
remains a first-class part of the LE-1 architecture** — they are toggled off in LE-1A,
not deleted, and activate by flipping `LiquidityProfile.enabledSources` once their
detector lands. Zero architecture change between phases.

**The whole 15-source taxonomy ships in LE-1A's enums + DTO + detector interface from
day one.** What's phased is only *which detectors are implemented and switched on*.

---

## 2. The activation model (how "phased, not removed" works)

```
LiquiditySourceType   — ALL 15 enum cases exist in LE-1A (append-only contract)
LiquiditySourceDetector — the strategy interface exists in LE-1A
LiquidityProfile.enabledSources[] — the per-instrument toggle (data, not code)

Phase 1  → 10 detectors implemented + enabled by default
Phase 2  → 3 detectors implemented; enabled per-instrument when validated
Phase 3  → 2 detectors implemented; enabled when tuned

A Phase-2/3 source is a known enum case with a toggle slot whose detector is not yet
wired. Turning it on later needs NO change to the engine, DTO, scorer, barriers, map,
or Card 1 wiring — the orchestrator simply iterates one more enabled detector.
```

This is the same discipline MSE used (four states now, candidates later) and OE used
(catalog grows by data) — the contract is stable; capability grows by activation.

---

## 3. Phase Breakdown (all 15 sources placed — none removed)

### Phase 1 — **Must Build Now** (10 sources · ~6 detector groups)

Highest value for **both** NIFTY and Natural Gas, deterministic from data already on
hand, lowest tuning risk. These alone produce meaningful Barriers + Map + Context +
Next-Thing-To-Watch on day one.

| Source | Category | Why Phase 1 | Complexity |
|---|---|---|---|
| Previous Day High | Structural | trivial from candles; universal reference both instruments | Low |
| Previous Day Low | Structural | " | Low |
| Session High | Structural | trivial; the day's working range | Low |
| Session Low | Structural | " | Low |
| Round Numbers | Psychological | trivial from strike/round grid; strong for NIFTY *and* NG | Low |
| Swing Highs | Structural | core liquidity (pivots); universal | Medium (pivot rule) |
| Swing Lows | Structural | " | Medium |
| OI Call Walls | Derivative | **NIFTY differentiator**; reuse `OiMigrationView.resistanceByOi` (already computed) | Low (reuse) |
| OI Put Walls | Derivative | reuse `OiMigrationView.supportByOi` | Low (reuse) |
| OI Migration Zones | Derivative | **one of the highest-value liquidity signals for advanced NIFTY traders** — a wall *moving* is among the strongest reads; reuse `WallMigration.shift`; freshness co-ships in Phase 1 | Medium |

> NG note: the option chain is thinner/less reliable for NG/Crude (per the MSE phase
> notes). LE-1A's price tier (PDH/PDL, session, swing, round) carries NG fully; the OI
> tier enriches NIFTY. The toggle handles this per `LiquidityProfile` — OI detectors
> auto-no-op when `latestView()` is null, so NG simply runs the 7 price sources.

### Phase 2 — **Enable Later** (3 sources)

Moderate complexity; high value but safe to follow Phase 1.

| Source | Category | Why Phase 2 | Complexity |
|---|---|---|---|
| Weekly High | Structural | slower-TF pool; multi-day aggregation; less intraday-critical day 1 | Low–Med |
| Weekly Low | Structural | " | Low–Med |
| Gap Areas | Structural (imbalance) | needs gap-detection + fill tracking; valuable for NG (gappy) | Medium |

### Phase 3 — **Future Enhancements** (2 sources + architecture extensions)

Engineered/clustering sources with the highest tuning + false-positive risk, plus the
LE-1 §12 enhancements. Retained in architecture, activated when tuned.

| Source | Category | Why Phase 3 | Complexity |
|---|---|---|---|
| Equal Highs | Structural (engineered) | ICT-style cluster within an ATR tolerance; tuning-heavy, false-positive-prone | High |
| Equal Lows | Structural (engineered) | " | High |

Plus (architecture extensions, not Card 1): multi-timeframe liquidity, volume-profile
(HVN/LVN/VWAP) zones, ML-discovered zones, **OE↔LE fusion** (OE reading
`LiquidityContext` in setup scoring), the **Liquidity Radar** card (consumes the
`Latent` zones LE-1A already produces), and a `liquidity_snapshots` store for replay.

**Tally:** 10 (P1) + 3 (P2) + 2 (P3) = **15 sources, all retained.**

---

## 4. Liquidity Freshness Design (new in LE-1A)

Freshness is liquidity's **lifecycle stage** — distinct from the strength `recency`
factor (which is "recently *touched*") and from the `age` field (raw bars old).
Freshness answers *"has this pool just formed, is it going stale, or has it been
taken?"* — the dimension that separates a wall that **just appeared** from an old
untouched line.

### 4.1 Freshness states

| State | Meaning | Example triggers |
|---|---|---|
| **Fresh** | formed or changed very recently | new call wall formed · OI migrated to this strike since the prior capture · new equal-high cluster printed · a swing just confirmed |
| **Aging** | formed a while ago, untouched since | an old previous-day level price hasn't revisited · a stale swing pivot |
| **Consumed** | recently swept (price traded through it) | a level taken out this session · a wall that price has cleared |

`enum LiquidityFreshness: Fresh, Aging, Consumed` — a system token the presenter
translates ("New", "Older", "Taken") and the Map uses for the Swept role.

### 4.2 Freshness **score** (continuous, 0–1)

```
freshnessScore = decay(ageSinceFormedOrChanged, halfLife_byTier)      // 1.0 at formation → →0 with age
                 then, if swept:  freshnessScore = min(freshnessScore, consumedFloor)   // hard demote
```

- `ageSinceFormedOrChanged` is derived **on read** from candle/chain history — a swing's
  confirmation bar, a wall's first appearance / migration in the capture series, a
  level's last-touch bar. No store needed (derive-on-read, like everything else).
- `halfLife_byTier` lives in `LiquidityProfile`: **OI/migration decays fast** (a wall is
  a *now* signal), **price pivots decay slow** (a weekly high stays relevant for days).
  Instrument-agnostic because half-life is in bars/sessions, not points.

### 4.3 Freshness **impact** (how it changes the read)

Freshness is a **multiplier on effective strength**, not another additive term — it
modulates how loudly an already-significant level speaks *right now*:

```
strengthEffective = strengthIntrinsic × freshnessMultiplier
   Fresh    → ×1.0 … 1.2   (a brand-new wall outranks an equally-large stale one)
   Aging    → ×0.6 … 0.9   (tapers but never zero — an old level still matters)
   Consumed → ×consumedFloor (~0.1) AND role = Swept (shown struck-through, not a barrier)
```

- **Barriers:** Consumed zones are excluded from barrier selection (a swept level is no
  longer overhead). Fresh confluence can make a slightly-farther pool the chosen barrier.
- **Next Thing To Watch:** a Fresh change *is* the event — "New call wall formed at
  25,000" / "Previous day high recently swept" are freshness-driven, descriptive labels.
- **Map:** freshness sets the Swept role and orders Major/Nearest within a price cluster.

### 4.4 Freshness **decay**

A monotonic decay (linear or exponential, parameter in profile) of `freshnessScore` from
1.0 at formation toward 0, reset to 1.0 on a *change* (wall OI re-grows, level re-tested),
hard-floored on sweep. Decay is **per tier** so OI freshness fades in minutes and price
freshness over sessions. Fully deterministic from the input history + injected `asOf`.

---

## 5. Confluence Model (retained — the explainability spine)

Worked example — **25,000**:

```
Sources merged at 25,000 (within mergeTolerance ATR):
  • Round Number          (Psychological)
  • Previous Day High     (Structural)
  • Call Wall             (Derivative)
  • Equal High cluster    (Structural, engineered — Phase 3; joins automatically when active)
→ one LiquidityZone, contributingSources = [those present this phase]
```

- **Strength:** confluence is both a **factor** (`w_confluence · saturate(count)`) and an
  amplifier — N independent sources at one price is a stronger pool than the max of any
  one. The merged zone's `strengthIntrinsic` rises with confluence count; freshness then
  multiplies it.
- **Barriers:** a confluent zone clears the significance floor easily and can win
  "nearest significant" even at slightly greater distance than a lone weak level — the
  barrier's `reason` then lists the **top** contributing sources.
- **Next Thing To Watch:** a confluent zone is labelled by its **most recognizable**
  source (e.g. "Approaching major call wall"), with the confluence surfaced only in the
  "Why Significant" detail — not in the headline.
- **Phase-safe:** as Phase-2/3 sources activate, they *join existing clusters* — 25,000
  simply accumulates "Equal High cluster" when that detector turns on. No re-architecture.

---

## 6. UI Philosophy — advanced engine, simple card

The engine computes every source, every score, every freshness multiplier, every
confluence factor. **Card 1 exposes almost none of it.** It shows the *conclusion*, not
the math:

```
Barrier Above
  25,000
  Why Significant
    • Highest Call OI
    • Previous Day High
    • Round Number
```

Card 1 **shows:** the barrier price, ≤3 "Why Significant" bullets (top contributing
sources, ordered by factor weight), a one-line Next Thing To Watch, a one-line Market
Context, and the Liquidity Map ladder (Major / Nearest / Swept by role). It **hides:**
raw strength numbers, freshness scores, the full source list, every confluence factor,
and all `Latent` zones (those feed the future Liquidity Radar). The `LiquidityPresenter`
is the throttle — it caps bullets, drops numerics, and speaks the descriptive,
vocab-guarded vocabulary.

---

## 7. DTO Impact Analysis (vs. the LE-1 architecture)

LE-1A is **additive** to the LE-1 DTOs — no breaking changes, the eight required
`LiquidityZone` fields are unchanged.

| DTO | Change for LE-1A | Reason |
|---|---|---|
| `LiquidityZone` | **+`LiquidityFreshness $freshness`**, **+`float $freshnessScore`**, **+`?CarbonImmutable $formedAt` / `$lastChangedAt`** | the freshness dimension (§4); `age` stays as raw bars, freshness is the lifecycle read |
| `LiquiditySourceType` | all 15 cases present; no change | architecture keeps every source |
| `StrengthBreakdown` | `strength` split into `strengthIntrinsic` and `strengthEffective` (= intrinsic × freshnessMultiplier) | makes the freshness impact explainable/testable |
| `Barrier` | `reason` now drawn from top `contributingSources` (≤3) | the "Why Significant" bullets |
| `LiquidityEvent` | `kind` enum gains freshness-driven kinds (`Formed`, `Swept`) alongside Approaching/Testing/Vacuum/Between | freshness *is* an event |
| `LiquidityProfile` | **+freshness half-lives per tier, consumedFloor, freshness multipliers**; `enabledSources` defaults = the 9 Phase-1 sources | the phase toggle + freshness params (data, not code) |
| `LiquidityResult`, `MarketContext`, `LiquidityMap` | unchanged | already sufficient |

No new tables (derive-on-read). `LiquidityContext` still gains its minimal fill
(barriers + thinned zones) when LE-1A ships, per its reserved-seam docblock.

---

## 8. Card 1 Mapping (field → DTO source · engine source · liquidity source)

| Card 1 field | DTO source | Engine source | Liquidity source(s) — Phase 1 |
|---|---|---|---|
| **Barrier Above** | `LiquidityResult.barrierAbove` (`Barrier.zone.price`) | `BarrierResolver` | nearest significant `Above` zone — Call Wall / Round / PDH / Session High / Swing High |
| **Barrier Below** | `LiquidityResult.barrierBelow` | `BarrierResolver` | Put Wall / Round / PDL / Session Low / Swing Low |
| **Why Significant** (≤3 bullets) | `Barrier.reason` ← `zone.contributingSources` + `StrengthBreakdown` | `BarrierResolver` + Confluence Merger | the merged sources at that price |
| **Next Thing To Watch** | `LiquidityResult.nextEvent.label` (`LiquidityEvent`) | `NextEventBuilder` | the referenced nearest/fresh zone |
| **Market Context** | `LiquidityResult.marketContext.label` | `MarketContextBuilder` | barrier-above vs barrier-below geometry |
| **Liquidity Map** (ladder) | `LiquidityResult.map.zones[]` (`ZoneRole` per zone) | `LiquidityMapBuilder` | all enabled Phase-1 zones; `Swept` from freshness=Consumed |

MSE fields (Environment/Confidence/Contributors) and OE fields (Name/Pattern/Evidence/
Reliability/Lifecycle/Thesis) are **untouched** — LE-1A replaces only the five LE
placeholders.

---

## 9. Build Sequence (Phase 1 only — each step green before the next)

| Step | Deliverable | Gate |
|---|---|---|
| 1 | **Enums (all 15 + Freshness/Category/Role/Tier) + DTOs + `LiquidityProfile`** (Phase-1 defaults) | construction + helper tests |
| 2 | **`LiquidityInputs` builder** (candles + chain → levels + ATR) + `LiquiditySeriesFactory` | every Phase-1 level hand-verified |
| 3 | **Price-structure detectors** (PDH/PDL, Session H/L, Round, Swing H/L) | per-detector + toggle tests |
| 4 | **OI detectors** (Call/Put Walls **+ Migration Zones**) over `OiMigrationView` / `WallMigration` | per-detector + migration-zone detection + no-chain no-op (NG path) |
| 5 | **Confluence Merger + Liquidity Scorer + Freshness** (score · multiplier · decay) | merge + per-factor + freshness decay/sweep + ×100 agnosticism |
| 6 | **Field builders** — BarrierResolver, NextEventBuilder, MarketContextBuilder, LiquidityMapBuilder | per-builder + vocabulary tests |
| 7 | **`LiquidityEngine`** orchestrator (+ `toLiquidityContext`) | full-result + determinism + degraded-reason |
| 8 | **`LiquidityPresenter` + wire Card 1** (Barriers / Why-Significant / Next Thing To Watch / Market Context / Liquidity Map) | Livewire test green — **then stop** |

Phase 2/3 each add their detector(s) + tests behind the toggle — no step here repeats.

---

## 10. Test Strategy

Same philosophy as MSE/OE — pure unit tests on synthetic fixtures + one Livewire proof.

| Layer | Type | Asserts |
|---|---|---|
| `LiquidityInputs` | unit | each Phase-1 level on hand-checked candles + ATR base |
| Phase-1 detectors | unit | fires on its level, ignores others; **toggle off ⇒ 0 zones**; OI **no-op without chain** (NG); **OI Migration zone read from `WallMigration.shift`** (the strike a wall moved toward) |
| Confluence | unit | coincident sources merge → one zone + `contributingSources` + boosted strength |
| Scorer + **Freshness** | unit | each factor moves strength; Fresh boosts / Aging tapers / **Consumed→Swept floor**; decay over `asOf`; ×100 price ⇒ identical |
| Barriers | unit | nearest-significant per side; **Consumed excluded**; floor → null; reason = factual top sources |
| NextEvent / MarketContext | unit | each band/freshness → expected template; **vocabulary guard** |
| Map | unit | Major/Nearest/Swept roles; sweep detection |
| `LiquidityEngine` | unit (`analyzeFromInputs`) | per-fixture full result; NO_PRICE_DATA / WARMUP; **determinism (byte-identical)** |
| vocabulary | unit | every presenter/event/context/reason string passes the forbidden-vocab guard |
| Card 1 | **integration (Livewire)** | barriers/why/map render from fixture (NIFTY w/ chain + NG price-only); old hard-coded "25,000"/"24,800"/"Call wall at 25,000" gone |

---

## 11. Risk Analysis

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| R1 | **Swing-pivot tuning** mislabels minor wiggles as liquidity | Med | Med | pivot strength (N-bar) + min-reaction (ATR) in `LiquidityProfile`; provisional until live-tuned; swings are Phase 1 but parameterised |
| R2 | **Equal-High/Low false positives** (engineered clusters) | High | Med | **deferred to Phase 3** — kept in architecture, activated only once tolerance is tuned; LE-1A never ships them unproven |
| R3 | **OI chain unreliable for NG/Crude** | High | Low | price tier carries NG fully; OI detectors auto-no-op without a chain; per-instrument toggle (documented in §3) |
| R4 | **Freshness decay mis-tuned** (levels fade too fast/slow) | Med | Med | per-tier half-lives in profile (OI fast, price slow); dedicated decay + sweep tests; freshness multiplies, never zeroes a structural level |
| R4b | **OI Migration now Phase 1** needs an intraday capture series (baseline + latest) to read a wall *moving* | Med | Low | reuse the existing `OiMigrationView`/`WallMigration` (already assembled from baseline + latest capture); degrade to a static-wall read when only one capture exists; freshness co-ships in Phase 1 (Step 5), so the migration→freshness dependency is satisfied in-phase |
| R5 | **Confluence over-merging** (distinct levels collapse) | Med | Med | `mergeTolerance` in ATR units + test that two clearly-separate levels stay separate |
| R6 | **No historical store for `formedAt`/sweep** | Med | Low | derive formation/sweep on read from the candle + capture series (no migration); same derive-on-read stance as MSE/OE |
| R7 | **UI leaks engine complexity** (numbers/sources flood the card) | Med | Med | the presenter is the throttle (≤3 bullets, no numerics); UI-philosophy test asserts the card shows conclusions, not scores |
| R8 | **Vocabulary regressions** in event/context labels | Med | Med (CI) | forbidden-vocab guard over all LE strings; labels templated, not free-form; no `will`/`should`/causal words |
| R9 | **Scope creep into Radar / OE-fusion** mid-build | Med | Med | Card-1-only fence (§3 Phase 3); `Latent` zones produced but not surfaced; `toLiquidityContext()` provided but not consumed |

---

## 12. CTO Recommendation

**Build Phase 1 now (10 sources + Freshness + full Card 1), keep all 15 sources in the
architecture, activate Phase 2/3 by toggle after live validation.**

Rationale:
- **Liquidity intelligence is not reduced** — every source, the confluence model, and
  the freshness dimension are designed in LE-1A. Phase 1 ships a genuinely advanced
  read (price pools + OI walls + confluence + freshness), not a stub.
- **Both target traders are served day one** — NIFTY gets the OI-rich read; Natural Gas
  gets the full price-structure + round-number read via the same engine, with OI
  auto-disabled where the chain is thin.
- **Risk is front-loaded onto the safe sources** — the tuning-heavy Equal-High/Low pools
  and the migration/gap sources wait behind a toggle, so LE-1A ships deterministic and
  explainable, then grows by activation with zero re-architecture.
- **Freshness is the differentiator to validate first** — "a wall that *just* formed"
  vs "an old untouched line" is exactly the edge advanced traders feel; freshness and
  **OI Migration co-ship in Phase 1**, so a wall *moving* (one of the highest-value
  NIFTY signals) is read with its freshness from day one rather than waiting.

**Sequencing:** implement LE-1A Phase 1 (incl. OI Migration) → validate
barriers/freshness/migration live on NIFTY + NG for a week → enable Phase 2 (Weekly,
Gaps) per instrument → tune and enable Phase 3 (Equal Highs/Lows) → then design OE↔LE
fusion + the Liquidity Radar.
Program order overall: MSE (done) → OE-1 (done) → **LE-1A Phase 1** → LE Phase 2/3 →
cross-engine fusion.

---

## 13. Definition of done (LE-1A scope)

This document is the deliverable — **no code, no migrations**. It defines: the
activation model that keeps all 15 sources in architecture while phasing build/enable
order; the Phase 1/2/3 breakdown with every source placed; the Liquidity Freshness
design (states, score, impact, decay); the DTO impact analysis; the Card 1 mapping
(field → DTO · engine · liquidity source); the confluence model's effect on strength /
barriers / Next Thing To Watch; the UI-simplicity philosophy; the Phase-1 build
sequence; the test strategy; the risk analysis; and the CTO recommendation.
Implementation begins at Step 1 only on approval.
