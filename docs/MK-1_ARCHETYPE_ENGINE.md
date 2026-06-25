# TradeGenome — Archetype Engine (MSC)

> **Canonical for the Market Structure Coach archetype classifier.** Read before adding,
> removing, reordering, or retuning an archetype, or before touching the classifier
> cascade. Companion to `MK-1_MARKET_STRUCTURE_COACH.md` and `MK-1_SALIENCE_ENGINE.md`.
> Implementation shape lives in `MK-1_PHASE1_BUILD_PACKAGE.md` §2.
>
> **⚠ Reconciled 2026-06-23 (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`).** Primitive definitions
> and threshold values in §3 are **superseded by `MK-1_PRIMITIVE_LAYER_V2.md`**; Phase-1
> archetype activation follows the MVA set in `MK-1_ARCHETYPE_VALIDATION.md` §9. Original
> intent (the why, the cascade shape, the configurable-registry stance) is preserved. See the
> change log at the foot of this doc.

---

## 1. Why archetypes exist

"How do I perform in *similar* structures?" (the Mirror's job) rests on the word
*similar*. Matching raw structure (infinite dimensions — gap width × which wall moves ×
regime × DTE × day-of-week) produces n=2 buckets everywhere → cold-start forever. The
fix is to **collapse the continuous structure space into 5–8 named, discrete archetypes**.
Buckets become large enough that "your edge here, n=14" is real. This one move solves both
the moat (job #6) and the cold-start problem simultaneously.

## 2. Design constraints (what makes this honest *and* useful)

1. **MECE by construction** — every board resolves to exactly one archetype, including an
   honest "no structure" state. We never force a label.
2. **Deterministic** — same chain snapshot → same archetype, every time. An ordered
   cascade (first match wins), not a scoring beauty contest.
3. **Large buckets** — archetype is the *final* edge bucket in v1. We do **not** subdivide
   by DTE × clarity × regime (that re-explodes into cold-start). Those ride along as
   **context tags**, not sub-buckets, until each archetype has enough n to survive a second
   split — at which point DTE is the first allowed sub-split.
4. **Computable from the existing warehouse** — only `OptionChainAnalytics` /
   `WallMigration` / `OptionChainHistory` primitives over immutable `OptionChainCapture`s.
   No new data.
5. **Stable** — an archetype must hold `θ_persist` consecutive snapshots (default 2) before
   it's declared active; otherwise retain the prior. Kills 5-minute flicker that would
   whipsaw the card and the edge match. *Hysteresis lives in the consumer (the cockpit),
   not the classifier — classification stays a pure function.*

## 3. Primitives

> **Superseded by `MK-1_PRIMITIVE_LAYER_V2.md`** for all definitions, formulas, band rules,
> and thresholds. PL-v2 became authoritative after `MK-1_ARCHETYPE_VALIDATION.md` showed the
> original definitions here (full-chain `concentration`, global-max walls) misclassified
> **100% of the real 2026-06-12 corpus as `diffuse`**. The symbol vocabulary below is kept
> only for reading the cascade in §5; the *meaning* of each symbol is whatever PL-v2 defines.

| Symbol | Meaning (authoritative def in PL-v2) | Availability |
|---|---|---|
| `spot` | underlying price (`future_ref` / quote) | derivable now |
| `callWall` / `putWall` | **directional, band-relative** dominant CE/PE strike (PL-v2 §1–2) | derivable now |
| `gap` / `gapMoneyness` | `callWall − putWall`, plus `/spot` (PL-v2 §5) | derivable now |
| `spotPos` | position in channel, `gap=0`-safe (PL-v2 §4) | derivable now |
| `callWallΔOI` / `putWallΔOI` | OI change vs frozen daily-open baseline (PL-v2 §6) | derivable now |
| `concentration` | **band-relative** top-2 OI share — wall clarity (PL-v2 §3) | derivable now |
| `dte` | days to expiry of the active series | derivable now |
| `maxPainDistance` | `|spot − maxPain|` | derivable now |
| `pcr` | put/call OI ratio | derivable now |
| `gapTrend` / `gapPercentile` | gap trend / percentile over sessions | **🧪 experimental — needs ≥20 sessions** |
| `migration` | wall strike movement over sessions (`WallMigration`) | **🧪 experimental — needs multi-session history** |

**Thresholds live in versioned config (`band_config_version`), never hardcoded:**

- ❌ **Removed as proven-wrong:** `diffuse = concentration < 40%` (wrong scale on the full
  chain) and the implicit single band width — both re-derived band-relative in PL-v2 §3/§7.
- 🧪 **Experimental / uncalibrated** (set from the sweep in `MK-1_ARCHETYPE_VALIDATION.md` §7,
  do **not** hardcode): `zone_res` / `zone_sup` bounds (was `0.75` / `0.25`), `covering` /
  `defending` ΔOI magnitudes (was `±15%` — now **per-segment**, commodities run far larger
  than indices), the `compressed` gap-percentile band, `θ_pin`, `θ_persist`.

> Every value above is config, versioned, post-launch tunable, and **shadow-logged before it
> is ever surfaced** (the architecture-review surfacing gate).

## 4. The eight archetypes

| # | id | Plain meaning | Trader question |
|---|---|---|---|
| 1 | `pinned` | Near expiry, max-pain magnet, tight static walls | "Is price being nailed to a strike?" |
| 2 | `roof_breaking` | Price at resistance, call wall **covering** | "Is the ceiling dissolving?" |
| 3 | `shelf_breaking` | Price at support, put wall **covering** | "Is the floor giving way?" |
| 4 | `resistance_roof` | Price at resistance, call wall **defending** (sharp) | "Am I capped here?" |
| 5 | `support_shelf` | Price at support, put wall **defending** (sharp) | "Am I floored here?" |
| 6 | `compression` | Both walls present, gap narrowing, spot mid | "Is range tightening — energy building?" |
| 7 | `expansion` | Both walls migrating same direction, gap stable/wide | "Is structure drifting directionally?" |
| 8 | `diffuse` | No concentrated walls — OI smeared | "Is there even a structure right now?" (honest null) |

> **Phase-1 activation (per `MK-1_ARCHETYPE_VALIDATION.md` §9).** All eight ids are
> *registered* (append-only), but Phase 1 *activates* only the **MVA set**: `diffuse`;
> **`at_support`** (= `support_shelf` + `shelf_breaking` merged — the covering/defending sign
> becomes a context **tag**, not a separate archetype, until calibrated); **`at_resistance`**
> (= `resistance_roof` + `roof_breaking` merged); and `compression` (**shadow-logged until
> ≥20 sessions**, then activated). `expansion` and `pinned` are registered but shadow-only
> until the data supports them. The breaking/intact split and `expansion` surface only after
> calibration — exactly the "config prune, not rewrite" path §10 anticipated.

## 5. The classifier — ordered cascade (guarantees determinism + MECE)

First condition that matches wins. Order is by decision-criticality, not frequency:

```
1. pinned          if dte ≤ 1 AND maxPainDistance < θ_pin AND walls static
                   (Phase-1: the `AND compressed` clause is dropped — gap-percentile is a
                    multi-session primitive not computable in Phase 1; pinned is shadow-only
                    regardless until near-expiry sessions are captured)
2. roof_breaking   else if zone_res AND callWall covering
3. shelf_breaking  else if zone_sup AND putWall  covering
4. resistance_roof else if zone_res AND callWall defending AND concentration_call ≥ 40%
5. support_shelf   else if zone_sup AND putWall  defending AND concentration_put  ≥ 40%
6. compression     else if compressed AND spot mid AND both walls present
7. expansion       else if both walls migrated same direction ≥ N sessions AND gap stable/widening
8. diffuse         else  (terminal fallback — never forced)
```

Two deliberate choices: **expiry overrides everything** (Pinned first — its dynamics
dominate), and **breaking states rank above intact states** (a failing level is more
decision-relevant than a holding one, so `roof_breaking` precedes `resistance_roof`).

> **Phase-1 active cascade (MVA).** Rules 2–5 collapse to two *active* outcomes —
> `at_resistance` (zone_res) and `at_support` (zone_sup), with covering/defending carried as a
> tag — plus `compression` (shadow) and the `diffuse` terminal. The full 8-rule cascade above
> still *runs* (so all ids classify and shadow-log), but only the MVA outcomes are surfaced
> until calibration. This is a config/activation change, not a cascade rewrite.

## 6. The registry — configurable, not hardcoded

Owner's hard constraint: archetypes must **not be hardcoded in 50 places**. The classifier
is a *generic cascade evaluator* over a central registry; adding an archetype is a registry
edit, zero classifier code change.

**Phase 1 = code-as-config** (a versioned `ArchetypeRegistry` returning immutable
definition objects), not a DB table — because it must be version-controlled, PR-reviewable,
and identical across environments, and we don't yet know the archetypes are stable enough
to warrant runtime editing (the owner's own "you'll know in 3 months" point). DB-backed
runtime editing is deferred to Phase 3.

Each definition: `{id, label, gloss, order, conditions (declarative predicates over named
primitives + threshold refs), thresholds, tags, terminal}`. `classify(primitives) →
{id, version, tags}` is a **pure function** — deterministic, stateless.

Full data-model + lifecycle in `MK-1_PHASE1_BUILD_PACKAGE.md` §2.

## 7. How the Mirror attaches

Current archetype → the trader's outcome distribution conditioned on that archetype,
`user_id`-scoped, n-gated, via `AnalyticsService` (the facade-only invariant — never a raw
execution query; mirrors how `MarketMatchService` already buckets by stored `market_regime`).

```
Your record in {compression}:
  Long  +0.8R avg   n=12   ✓ shown
  Short −0.3R avg   n=5    "thin (n=5, need 8)"
```

v1 buckets on **archetype alone**. DTE-tag and clarity-tag are displayed as context
("Compression · 4 DTE · sharp") but do not split the edge stat until that archetype's cell
crosses the n-gate.

## 8. Versioning (the cardinal rules)

- Registry carries a monotonic `version`. **Any** change to conditions/thresholds/order/
  id-set bumps it. Threshold tuning = minor (analytics may pool across minors); structural
  change (new archetype, reorder) = major (analytics must split).
- **`id`s are append-only and never repurposed.** You may deprecate an archetype (stop
  matching it) but never reuse its slug for a different meaning — else historical execution
  stamps corrupt.
- Because classification is a pure function of (immutable capture, registry version), any
  historical execution can be **re-classified under a new version from its stored
  `entry_capture_id` without new market data** — the clean re-bucketing migration path when
  the taxonomy is overhauled.

## 9. Failure modes

- No primitives (no capture) → returns terminal `diffuse` with a reason; never throws.
- Overlapping conditions → impossible by construction (ordered cascade + terminal fallback
  = MECE). A **CI config-lint** asserts: exactly one terminal, strictly ordered, every
  referenced primitive/threshold exists.
- Misconfigured threshold reference → boot-time validation fails fast, not a silent runtime
  mismatch.
- Registry/stamp version drift → analytics filters by version; an unknown/retired version
  is shown as "definition retired", never silently rebucketed.

## 10. Treat archetypes as theory until the data speaks

The eight are elegant but unproven. We do not yet know which occur frequently, are stable,
or matter to the trader. The registry is configurable precisely so that the likely outcome
— "after 3 months, four archetypes (`compression`, `support_shelf`, `resistance_roof`,
`pinned`) explain 90% of cases" — is a **config prune, not a rewrite**. The structure-event
and salience logs (Phase 1) are what will eventually answer "which archetypes earn their
keep".

---

## Change log — 2026-06-23 reconciliation (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`)

- **§3 primitives** — definitions superseded by `MK-1_PRIMITIVE_LAYER_V2.md`; symbol table
  re-pointed to PL-v2 and split into *derivable-now* vs *🧪 experimental* (multi-session);
  the "all derivable today" claim removed.
- **§3 thresholds** — removed the proven-wrong `diffuse = concentration < 40%` and the
  implicit single band width; marked the remaining thresholds (`zone_*`, `±15%` cover/defend,
  `compressed`, `θ_pin`, `θ_persist`) experimental and **per-segment**.
- **§4 archetypes** — added the Phase-1 **MVA activation** note (4 active: `diffuse`,
  `at_support`, `at_resistance`, `compression`-shadow; `expansion`/`pinned` shadow-only).
- **§5 cascade** — dropped the Phase-1-uncomputable `compressed` clause from the `pinned`
  rule; added the MVA active-cascade note (full cascade still runs + shadow-logs).
- **Intent preserved:** §1, §2, §6–§10 (why archetypes exist, MECE/determinism, registry
  stance, Mirror attach, versioning rules, "theory until the data speaks") are unchanged.
