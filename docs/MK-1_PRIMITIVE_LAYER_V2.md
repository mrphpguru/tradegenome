# TradeGenome — Primitive Layer v2 (MSC)

> **Canonical, build-ready spec for the option-chain primitives the Archetype Engine consumes.**
> Read before building the registry, the classifier, or execution stamping. Supersedes the
> primitive definitions sketched in `MK-1_ARCHETYPE_ENGINE.md` §3, which
> `MK-1_ARCHETYPE_VALIDATION.md` proved were mis-scaled (full-chain concentration, global-max
> walls → 100% false `diffuse`). No code; this is the design the implementation must satisfy.
>
> All primitives are **pure, derive-on-read functions of a single immutable
> `OptionChainCapture` (+ that day's frozen baseline for ΔOI)**, honoring the analytics
> read-only invariant. Everything is a deterministic function of *(capture, primitives_version,
> band_config_version)* → backfillable and re-derivable.

---

## 0 · The evidence this design is built on (2026-06-12 corpus)

| Underlying | spot | strikes | modal step | strikes ±2% | strikes ±5% |
|---|---|---|---|---|---|
| NIFTY | 23,686 | 230 | 50 | 19 | 47 |
| BANKNIFTY | 56,899 | 406 | 100 | 23 | 57 |
| SENSEX | 75,700 | 186 | 100 | 31 | 75 |
| FINNIFTY | 25,962 | 261 | 50 | 21 | 52 |
| NATURALGAS | 291.6 | 91 | 5 | **2** | 6 |
| CRUDEOIL | 7,998 | 202 | 50 | 7 | 16 |

**The two facts that drive everything below:** (1) full-chain concentration is structurally
tiny (top-2 / hundreds of strikes) → the §3 `0.40` cutoff fired for every board; (2) a fixed
±K-strike band spans a different moneyness per instrument (±5 strikes ≈ ±1% for NIFTY but
≈ ±8.5% for NATGAS), while a fixed moneyness band yields 2 strikes for NATGAS — too few to
hold a wall on each side. **Neither pure approach works → the band must be hybrid.**

---

## Shared model

- **`primitives_version`** — one monotonic constant gating the whole layer. Any formula change
  bumps it; archetype stamps record it so history is never silently reinterpreted.
- **`band_config_version`** — separate constant for the per-instrument band parameters
  (§7), because bands will be re-tuned far more often than the formulas. Stamp both.
- **Inputs available on every capture:** ordered `strikes[]` (`strike, ce_oi, pe_oi, ce_ltp,
  pe_ltp`), `future_ref` (spot), `atm_strike`, `expiry_date`, `captured_at`, plus the day's
  frozen-open baseline (`OptionChainDailyBaseline`) for ΔOI.
- **Universal failure contract:** a primitive that cannot be computed returns an explicit
  `null` + reason code — never a fabricated value, never a throw. A null primitive propagates
  to a `diffuse` (honest-null) classification, never a wrong archetype.

---

## 1 · Directional Wall Detection

**Purpose.** A wall is a *barrier relative to price* — resistance lives **above** spot,
support **below**. The v1 global-max ignored direction and picked far-OTM round strikes
(CRUDEOIL callWall 9000 @ spot 7998 = +12.5%). Direction is the first correction.

**Formula.**
```
callWall = argmax_{K ≥ spot, K in band}  ce_oi(K)      # resistance, above
putWall  = argmax_{K ≤ spot, K in band}  pe_oi(K)      # support, below
```
ATM strike (nearest to spot) is eligible to **both** sides. Ties → strike nearest spot
(closer barrier is the binding one).

**Inputs.** `strikes[]`, `spot`, band bounds from §2.
**Outputs.** `callWall`, `putWall` (strike prices) + their OI; `null` if no qualifying strike
on a side.
**Failure modes.** Spot above every banded call strike (deep ITM/illiquid far month) →
`callWall = null` → side-undefined → contributes to `diffuse`. CE/PE max collapsing on the
same ATM strike is *prevented* by the directional split (call uses `K ≥ spot`, put `K ≤ spot`;
only the shared ATM can coincide, and §5 handles `gap = 0`).
**Calibration.** None of its own — inherits the band (§7).
**Versioning.** Part of `primitives_version`; the directional rule is structural, rarely
changes.

## 2 · Band-Relative Wall Detection

**Purpose.** Confine wall search to the **structurally relevant neighbourhood of spot** so
far-OTM OI accumulation can't masquerade as a wall, and so concentration (§3) is measured over
a comparable population across instruments.

**Formula.** Given band half-width `b` (§7, in price terms, instrument-specific):
```
band = [spot − b, spot + b]   (snapped to the strike grid; see §7 floor rule)
callWall/putWall = directional argmax within band   (§1)
```
**Inputs.** `strikes[]`, `spot`, `b` from §7.
**Outputs.** the banded strike subset + `callWall`/`putWall`.
**Failure modes.** Band too narrow for a sparse grid → fewer than 1 strike per side → walls
null (the NATGAS ±2% = 2-strike trap). Mitigated by the §7 **strike-count floor**: widen `b`
until each side has ≥ `min_side_strikes`. Band too wide → reverts toward full-chain dilution
(the v1 bug); §7 caps it.
**Calibration.** `b` per instrument — the central calibration target (§7).
**Versioning.** `band_config_version`.

> **Empirical check (06-12, banded):** ±5 lifted put-side concentration to NIFTY 0.52,
> BANKNIFTY 0.60, NATGAS 0.34, CRUDE 0.52 — meaningful where full-chain was 0.10–0.25.

## 3 · Band-Relative Concentration (wall clarity)

**Purpose.** "Is there a *sharp* wall or smeared OI?" — the `diffuse` discriminator. Must be
measured over the band, not the chain.

**Formula.**
```
concentration_call = (Σ top-2 ce_oi in band) / (Σ ce_oi in band)      ∈ (0,1]
concentration_put  = (Σ top-2 pe_oi in band) / (Σ pe_oi in band)
clarity            = max(concentration_call, concentration_put)
```
top-**2** (not top-1) tolerates an adjacent twin-strike wall; revisit at calibration.
**Inputs.** banded strikes (§2).
**Outputs.** `concentration_call`, `concentration_put`, `clarity` ∈ (0,1], or `null` if band
OI = 0.
**Failure modes.** Band OI zero (dead series) → null → `diffuse`. Single-strike band → trivially
1.0 → guard by the §7 min-side-strikes floor.
**Calibration requirements.** **The `diffuse` cutoff (v1 `0.40`) must be re-derived from the
observed band-concentration distribution** (§7 / `MK-1_ARCHETYPE_VALIDATION.md` §7, 5-day
stage) — it is currently a proven-wrong guess.
**Versioning.** Formula in `primitives_version`; cutoff in the registry's thresholds version.

## 4 · Spot Position Calculation

**Purpose.** Where price sits in the wall channel: 0 = on support, 1 = on resistance, ~0.5 =
mid. Drives the zone tests (`zone_res`/`zone_sup`).

**Formula.** `spotPos = (spot − putWall) / (callWall − putWall)`, **only when `gap > 0`**.
Clamp to `[−0.25, 1.25]` for reporting (spot can sit just outside the channel); flag
out-of-band.
**Inputs.** `spot`, `callWall`, `putWall` (§1–2).
**Outputs.** `spotPos` ∈ ℝ (typically [0,1]) or `null` when `gap ≤ 0` or a wall is null.
**Failure modes.** `gap = 0` (walls coincide) → null, **never divide-by-zero** (the
BANKNIFTY/CRUDE ±5 collapse). Wall instability between captures → jumpy spotPos; §1–2 fixes the
cause, and consumer-side hysteresis (`θ_persist`) absorbs residual jitter.
**Calibration.** Zone cutoffs `0.75 / 0.25` are untested guesses — set from the observed
spotPos occupancy distribution (5-day stage).
**Versioning.** `primitives_version`.

## 5 · Gap Width Calculation

**Purpose.** Channel width — the raw input to compression/expansion and the spotPos
denominator.

**Formula.** `gap = callWall − putWall` (price). Also expose **`gapMoneyness = gap / spot`** so
gaps are comparable across instruments and over time (a 600-pt NIFTY gap ≠ a 30-pt NATGAS gap;
as % they're comparable). `gapTrend` (narrowing/widening) is **intraday-only today** (vs frozen
open); the §3-engine's "bottom-30th-percentile of trailing-20-session gaps" is a **multi-session
primitive that is NOT computable until ≥20 days exist** (validation §5) — expose it as `null`
with reason `insufficient_history` until then.
**Inputs.** `callWall`, `putWall`, `spot`; baseline/ trailing captures for the trend.
**Outputs.** `gap`, `gapMoneyness`, `gapTrendIntraday` ∈ {narrow,widen,flat}, `gapPercentile`
(null until 20 sessions).
**Failure modes.** Walls null → gap null. Single-day corpus → `gapPercentile` null (do not fake
a percentile from one observation — the validation's core lesson).
**Calibration.** The "compressed" percentile band (bottom 30%) needs the 20-day window.
**Versioning.** `primitives_version`.

## 6 · Defending vs Covering Detection

**Purpose.** Direction of intent at a wall — OI **building** (defending) vs **unwinding**
(covering) — the ingredient that splits intact (`resistance_roof`) from breaking
(`roof_breaking`). This was v1's **strongest, cleanest signal** (NATGAS putΔ +72%, CRUDE
putΔ +125% intraday).

**Formula.** Against the **frozen daily-open baseline** at the *same strike*:
```
wallΔOI_rel = (oi_now(wall) − oi_open(wall)) / oi_open(wall)
defending if wallΔOI_rel > +θ_defend
covering  if wallΔOI_rel < −θ_cover
neutral   otherwise
```
Baseline is the immutable session-open capture (`OptionChainDailyBaseline`), so the signal is
deterministic and re-derivable.
**Inputs.** current wall OI, baseline wall OI at the same strike.
**Outputs.** `{defending|covering|neutral}` + the relative magnitude (for salience ordering).
**Failure modes.** No baseline yet (first capture of session) → `neutral` + reason. Wall strike
migrated since open (different strike) → compare at the *current* wall strike vs its own open
value, not the old wall (record migration separately). Pre-open / illiquid open → baseline OI
near zero inflates the ratio → floor `oi_open` at a min-OI guard, else return neutral.
**Calibration requirements.** `θ_defend`/`θ_cover` (v1 `±15%`) are guesses; the observed
magnitudes (commodities reach +70–125% intraday, indices stay <15%) show **the threshold must
be per-segment** — calibrate from the 10-day distribution.
**Versioning.** Thresholds in `band_config_version`/registry thresholds; formula in
`primitives_version`.

## 7 · Instrument-Specific Band Calibration

**Purpose.** Resolve `b` (band half-width, §2) per instrument so the band spans a comparable
*structural* neighbourhood despite radically different grids (§0).

**Formula — hybrid (the answer to "how should bands be defined"):**
```
b_target   = m · spot                       # m = moneyness fraction (primary, instrument-class)
b          = clamp(b_target, to grid) but WIDEN until
             (#call strikes in [spot, spot+b] ≥ min_side) AND
             (#put  strikes in [spot−b, spot] ≥ min_side)     # strike-count FLOOR
             then CAP at b_max = m_max · spot                  # ceiling vs dilution
```
i.e. **% moneyness primary, strike-count floor, grid-snapped, moneyness-capped.** ATR is the
Phase-2 refinement: scale `m` by realized vol so the band breathes with regime
(`m_eff = m · ATR/ATR̄`) — deferred until a vol series exists.
**Inputs.** `spot`, the strike grid, params `{m, m_max, min_side}` per instrument class.
**Outputs.** `b` and the resolved banded subset; a `band_reason` flag when the floor or cap bound.
**Failure modes.** Sparse grid (NATGAS) → floor dominates and `b` widens well past `m·spot`
(acceptable — record `band_reason=floor`). Ultra-dense future stocks → cap binds. Spot between
strikes → snap to nearest grid lines symmetrically.
**Calibration requirements.** Set `m`, `m_max`, `min_side` from the 5-day band-concentration
sweep (validation §7). **Starting proposals (to be confirmed, not frozen):**

| Class | `m` (target) | `min_side` | `m_max` (cap) | Rationale |
|---|---|---|---|---|
| Index (NIFTY/FINNIFTY) | ±3% | 4 | ±6% | dense grid; 3% ≈ 14 NIFTY strikes |
| Index (BANKNIFTY/SENSEX) | ±3% | 4 | ±6% | 100-pt grid; 3% ≈ 17–22 strikes |
| Commodity (CRUDEOIL) | ±5% | 4 | ±8% | 50-pt grid; ±5% ≈ 16 strikes |
| Commodity (NATURALGAS) | ±5% | 6 | ±10% | 5-pt grid but only 6 strikes in ±5% → **floor governs** |

**Versioning.** `band_config_version` — expected to change most often.

## 8 · Commodity vs Index Differences

**Purpose.** Make the index/commodity split explicit so one config doesn't silently misfit both.

| Dimension | Indices (NIFTY/BANKNIFTY/SENSEX/FINNIFTY) | Commodities (NATURALGAS/CRUDEOIL) |
|---|---|---|
| Grid density | Dense in moneyness (±2% = 19–31 strikes) | Sparse (NATGAS ±2% = 2, CRUDE = 7) |
| Band governed by | **moneyness target** (`m`) | **strike-count floor** (`min_side`) |
| ΔOI magnitude regime | small (<±15% intraday) | large (+70–125% intraday) → higher `θ_defend/cover` |
| PCR baseline | ~1.0–1.7 | ~0.5–0.7 (structurally lower) — never compare cross-segment |
| Max-pain pinning | weekly/monthly expiry cycles | strong near MCX expiry (NATGAS mpDist→0.1 observed) |
| Session | NSE/BSE hours | MCX hours (longer, into evening) — affects baseline-open timing |

**Implication:** band params, ΔOI thresholds, and the `diffuse`/PCR cutoffs are **per-segment
config**, not global. Same formulas, different calibrated constants — exactly what
`band_config_version` is for.

---

## Answers to the brief's direct questions

**How should bands be defined?** → **Hybrid**: % moneyness as the primary target, with a
strike-count floor (to survive sparse commodity grids and prevent the ATM-collapse) and a
moneyness cap (to prevent full-chain dilution), grid-snapped. ATR-scaling is the Phase-2
volatility-adaptive layer on top, deferred until a realized-vol series exists. Pure
strike-count and pure moneyness are both rejected by §0's numbers.

**How should NIFTY/BANKNIFTY/SENSEX/NATURALGAS differ?** → See §7–8. Indices are
moneyness-bound (`m`≈3%); BANKNIFTY/SENSEX share the 100-pt-grid index profile; NATURALGAS is
the extreme sparse case where the strike-count floor governs and the band widens to ±5–10%;
ΔOI and PCR thresholds are per-segment.

**Frozen in Phase 1** (formulas stable, only constants tune):
`Directional Wall Detection` (§1), `Band-Relative Wall Detection` (§2), `Band-Relative
Concentration` (§3), `Spot Position` (§4), `Gap Width` (intraday) (§5), `Defending vs
Covering` (§6). These are computable and validatable on the existing corpus.

**Remain experimental** (registered, computed in shadow, NOT surfaced until data exists):
`gapPercentile` / multi-session `gapTrend` (needs ≥20 sessions), `wall migration` (multi-
session), `ATR-scaled bands` (needs vol series), and the precise per-segment **constants** for
band width, `diffuse` cutoff, zone bounds, and `θ_defend/θ_cover` — all carried as versioned
config and calibrated per `MK-1_ARCHETYPE_VALIDATION.md` §7.

---

## Build sequencing (no code here — the order to implement in)

1. Implement §1–6 as pure functions returning a `PrimitiveSet` DTO off a single capture +
   baseline, stamped with `primitives_version` + `band_config_version`.
2. Seed §7 band config with the proposed starting constants; run the 5-day calibration sweep to
   replace them with evidence-set values **before** freezing the registry thresholds.
3. Only then build the Archetype Registry on top (validation §10: Registry GO, Stamping GO,
   Events/Salience gated on MSC-0 capture continuity).
