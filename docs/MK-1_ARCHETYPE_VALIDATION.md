# TradeGenome — MSC Archetype Validation Against Real Warehouse Data

> **Canonical empirical check on the Archetype Engine before any MSC code.** Read before
> fixing cascade thresholds, building the registry, or committing to the 8-archetype set.
> Companion to `MK-1_ARCHETYPE_ENGINE.md` (theory) and `MK-1_PHASE1_READINESS_REVIEW.md`
> (data state). This doc replaces theory with measurement.
>
> Corpus: the 2026-06-12 Kotak capture session — the only dense intraday data in the
> warehouse (CRUDEOIL n=34, NATURALGAS n=42; NIFTY/BANKNIFTY/FINNIFTY/SENSEX n=4 each), plus
> the 5-day bhavcopy EOD series. Method: computed every §3 primitive on every capture and ran
> the §5 cascade. Re-run when more sessions exist.

---

## Headline

**The archetypes are not yet observable — but the blocker is two primitive-definition bugs,
not the market or the data.** Run against the approved §3 primitives, **all 132 captures
classified `diffuse`**. Diagnosis proved this is an artifact of (a) computing `concentration`
over the *full chain* and (b) detecting walls by *global max OI*. Both are fixable on the
existing corpus, and fixing them surfaces a third decision — **band-relative, directional
wall definitions with a calibrated band width** — that must be set from evidence before the
registry is frozen.

Net: **the engine design is salvageable and mostly right; the primitive layer underneath it
needs one revision pass and a calibration window. Do not fix thresholds blind.**

---

## 1 · Which primitives are computable from current captures?

| Primitive | Computable? | Evidence |
|---|---|---|
| **PCR** | ✅ Reliable | NIFTY 1.67–1.75, BANKNIFTY 1.09, NATGAS 0.56→0.67 — stable, sensible |
| **max pain / maxPainDistance** | ✅ Reliable | `ChainMath::maxPain` works; NATGAS mpDist 3.4→0.1 (real convergence), NIFTY ~186–215 |
| **ΔOI at a strike (vs daily-open baseline)** | ✅ **Strongest signal** | NATGAS putΔ **+0.72**, CRUDEOIL putΔ **+1.25**, NIFTY callΔ −0.11 by 10:00 — clean, large, directional |
| **DTE** | ✅ (sign-correct) | NIFTY 4, BANKNIFTY 18, FINNIFTY 18, SENSEX 6, NATGAS 11, CRUDEOIL 4 |
| **gap width / intraday gapTrend** | ⚠️ Computable but unstable | Depends entirely on wall detection (see §2) |
| **support wall / resistance wall** | ⚠️ Computable, **not trustworthy as defined** | Global-max picks far-OTM round strikes — CRUDEOIL callWall 9000 @ spot 7998 (+12.5%), BANKNIFTY 60000 @ 56899 |
| **wall concentration (clarity)** | ⚠️ Computable, **mis-scaled** | Full-chain: 0.10–0.31 everywhere (< 0.40). Band ±5: 0.49–0.61 — only meaningful band-relative |
| **spotPos** | ❌ Artifact today | NIFTY moved 0.477→0.81 with price ~flat, purely because callWall jumped 24000→25500 |
| **wall migration (multi-session)** | ❌ Not available | One session only |
| **multi-session gapTrend / gap percentile** | ❌ Not available | Needs trailing ~20 sessions |

## 2 · Which primitives are weak or unreliable?

1. **Wall detection (root cause).** "Dominant CE/PE strike" implemented as global-max OI
   selects far-OTM round-number strikes that hold large static OI, not the adjacent
   structural wall. Fix: define walls **directionally and band-relative** — `callWall` = max
   CE-OI strike in `[spot, spot+band]`, `putWall` = max PE-OI strike in `[spot−band, spot]`.
2. **Concentration.** A full-chain ratio is structurally tiny (hundreds of strikes dilute the
   top-2 share). The 0.40 `diffuse` threshold therefore fires for *every* board. Band ±5
   restores discrimination (0.49–0.61). **Concentration is only meaningful over an ATM band.**
3. **spotPos.** Inherits all wall instability; only becomes usable once walls are fixed.
4. **Band width is itself a guess that changes the answer.** NIFTY ±5 → spotPos 0.62 (zone
   = resistance); ±8 → 0.477 (mid). With heterogeneous strike spacing (NIFTY 50/100pt, NATGAS
   10pt, CRUDE 100pt) a fixed ±K-strikes band is a different moneyness width per instrument →
   the band must be **moneyness-% or ATR-relative, not a strike count.**
5. **A new failure mode:** at tight bands the call and put wall collapse onto ATM
   (BANKNIFTY/CRUDEOIL ±5 → gap 0 → spotPos undefined). The directional definition in §2.1
   plus a minimum band width is mandatory.

## 3 · Per-archetype assessment

| Archetype | Definition (approved) | Required primitives | Confidence **today** | Data dependency |
|---|---|---|---|---|
| `pinned` | dte≤1, max-pain magnet, static walls | dte, maxPainDistance, wall stability | **Untestable** — no dte≤1 captures in corpus (though NATGAS mpDist→0.1 shows the magnet signal is real) | Near-expiry intraday sessions |
| `resistance_roof` | at resistance, call wall defending, sharp | spotPos, callWallΔOI, concentration | **Low→Medium after primitive fix** — FINNIFTY sat at spotPos~0.96 (at resistance); needs band-fixed walls | Days with price parked at resistance |
| `support_shelf` | at support, put wall defending, sharp | spotPos, putWallΔOI, concentration | **Best candidate** — CRUDEOIL spotPos~0 **and** putΔ +1.25 (textbook defending) once walls fixed | A few support-touch sessions |
| `roof_breaking` | at resistance, call wall **covering** | spotPos, callWallΔOI<0 | **Untestable** — no covering-at-resistance instance observed | Sessions with covering at a touched wall |
| `shelf_breaking` | at support, put wall **covering** | spotPos, putWallΔOI<0 | **Untestable** — observed the opposite (puts *building*, not covering) | Sessions with covering at support |
| `compression` | gap in bottom-30th-pct of trailing 20 sessions AND narrowing ≥2 sessions, spot mid | gap percentile, multi-session gapTrend | **Untestable** — needs ~20 sessions; 1 day cannot establish a percentile | 20+ trading days |
| `expansion` | both walls migrate same direction ≥N sessions, gap wide/stable | multi-session migration | **Untestable** — needs multi-session migration | 20–40 trading days |
| `diffuse` | no concentrated walls | concentration | **Over-fires (false 100%)** — real frequency unknown until band concentration is calibrated | Recalibrated threshold |

## 4 · Validatable immediately (on existing corpus, after the §2 primitive fix)

- `support_shelf` — CRUDEOIL is a near-textbook instance (at support + strong put defending).
- `resistance_roof` — FINNIFTY sat at resistance; band-fixed walls should confirm.
- `diffuse` — once concentration is band-relative and the threshold recalibrated, its *true*
  frequency becomes measurable (today's 100% is meaningless).

These are **existence proofs**, not frequency/edge validation — n is tiny.

## 5 · Require additional weeks of captures

- `compression` and `expansion` — structurally depend on a **multi-session** baseline (gap
  percentile, migration). No single day can validate them.
- `pinned` — needs **near-expiry intraday** sessions (dte ≤ 1), which the corpus lacks.
- `roof_breaking` / `shelf_breaking` — need sessions exhibiting OI *covering* at a touched
  wall; none present.

## 6 · Thresholds that are currently guesses, not evidence

Every numeric threshold in `MK-1_ARCHETYPE_ENGINE.md` §3 is presently a guess; the data
shows two are already **wrong** as written:

- ❌ **`diffuse: concentration < 0.40`** — wrong scale for full-chain; produced 100% false
  diffuse. Must be re-derived band-relative.
- ❌ **Band width** (implicit) — undefined today; proven to change the archetype. Needs an
  evidence-set moneyness-relative value.
- ⚠️ `zone_res > 0.75` / `zone_sup < 0.25` — untested (spotPos was corrupted).
- ⚠️ `covering < −15%` / `defending > +15%` — ΔOI magnitudes seen (+72%, +125%) suggest ±15%
  may be too low for commodities; needs per-segment distribution.
- ⚠️ `compressed = bottom-30th-pct of trailing 20 sessions` — uncomputable yet.
- ⚠️ `θ_pin`, `θ_persist` — untested.

## 7 · Calibration plan

Each stage is a *measurement*, not a build. Capture must be continuous (MSC-0) for the clock
to run; bhavcopy EOD can seed the multi-session primitives in parallel.

- **5 trading days** — Fix the §2 primitives. Establish: per-instrument band width
  (moneyness-relative), the **distribution of band-concentration** → set the real `diffuse`
  cutoff, zone-occupancy frequency (how often spot sits in res/sup/mid). Confirm
  `support_shelf` / `resistance_roof` existence with corrected walls.
- **10 trading days** — Calibrate `covering`/`defending` ΔOI thresholds from the observed
  distribution (per segment — commodities vs indices differ). First `roof_breaking` /
  `shelf_breaking` instances expected to appear. Begin per-archetype frequency counts.
- **20 trading days** — Trailing-20 gap percentile becomes meaningful → **`compression`
  activates and is validated** for the first time. Wall-migration baseline begins.
- **40 trading days** — `expansion` validatable (multi-session migration). Per-archetype
  frequency stable enough to test the Mirror **n-gate feasibility** (do buckets reach n≥8?).
  Decide the final prune (the doc's own "4 archetypes explain 90%" hypothesis).

`pinned` is calibrated opportunistically whenever an expiry-day session is captured,
independent of this day-count clock.

## 8 · Remove / merge / rename before implementation

- **Merge the breaking/intact pairs for Phase 1.** `roof_breaking`+`resistance_roof` →
  **`at_resistance`**; `shelf_breaking`+`support_shelf` → **`at_support`**. The
  covering-vs-defending ΔOI sign is real but its threshold is uncalibrated and no breaking
  instance exists yet — carry it as a **context tag**, not a separate archetype, until the
  data earns the split. (8 → 6.)
- **Defer `expansion`** to shadow-log only until ≥40-day migration data exists; it is the
  weakest-defined and least data-supported.
- **Keep `diffuse`** as the honest terminal null, with a recalibrated band-relative cutoff.
- **No renames** beyond the merges above. No archetype should be hard-removed — register all
  eight (append-only ids), but **activate** only the validated subset.

## 9 · Minimum Viable Archetype Set (Phase 1)

Activate **four**; shadow-log the rest:

| MVA (active) | Status | Basis |
|---|---|---|
| `diffuse` | active | recalibrated band concentration |
| `at_support` | active | validatable now (CRUDEOIL), ΔOI sign as tag |
| `at_resistance` | active | validatable now (FINNIFTY), ΔOI sign as tag |
| `compression` | **shadow-log → activate at 20 days** | structurally sound, needs percentile baseline |

Shadow-logged (registered, classified, logged, **not surfaced**): `pinned`, `expansion`, and
the breaking/defending split — so the salience/event logs accumulate the evidence to promote
them without a code change (the registry's whole point).

## 10 · Go / No-Go

| Build item | Verdict | Condition |
|---|---|---|
| **Archetype Registry** | ✅ **GO** | With the §2 revised primitives (band-relative, directional walls), the §9 MVA active-set, and all 8 ids registered. Build as code-config; classify on every capture; surface only the active four. |
| **Execution Stamping** | ✅ **GO (priority)** | Non-backfillable → build early. Always stamp **primitives + `entry_capture_id`** (raw, version-independent); stamp the archetype **label** as version-tagged so it is re-derivable when the registry recalibrates. Re-derivation from the capture is the safety net. |
| **Structure Events** | ⛔ **NO-GO (yet)** | Requires consecutive dense captures across instruments; only one instrument-session exists. Build the recorder skeleton if desired, but it cannot be validated until MSC-0 delivers capture continuity. |
| **Salience Logging** | ⛔ **NO-GO (yet)** | Depends on the event stream; same blocker. Sequence after Structure Events. |

This is consistent with `MK-1_PHASE1_READINESS_REVIEW.md`'s build order, now evidence-backed:
**fix primitives → Registry + Stamping go first → capture continuity (MSC-0) → then Events →
Salience.**

---

## Appendix · Reproduction

Validation scripts (scratchpad, not committed): `validate_archetypes.php` (full cascade over
06-12), `validate_banded.php` (full-chain vs ±K-band wall/concentration comparison). Re-point
the date and re-run via `artisan tinker <script>` as the corpus grows.
