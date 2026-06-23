# TradeGenome — Archetype Engine (MSC)

> **Canonical for the Market Structure Coach archetype classifier.** Read before adding,
> removing, reordering, or retuning an archetype, or before touching the classifier
> cascade. Companion to `MK-1_MARKET_STRUCTURE_COACH.md` and `MK-1_SALIENCE_ENGINE.md`.
> Implementation shape lives in `MK-1_PHASE1_BUILD_PACKAGE.md` §2.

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
   it's declared active; otherwise retain the prior. Kills 10-minute flicker that would
   whipsaw the card and the edge match. *Hysteresis lives in the consumer (the cockpit),
   not the classifier — classification stays a pure function.*

## 3. Primitives (all derivable today)

| Symbol | Meaning |
|---|---|
| `spot` | underlying price (`future_ref` / quote) |
| `callWall` / `putWall` | nearest dominant CE-OI strike above / PE-OI strike below spot |
| `gap` | `callWall − putWall` — channel width in points |
| `gapTrend` | gap change over last N sessions (narrowing / widening / stable) |
| `spotPos` | `(spot − putWall) / gap` → 0 = on support, 1 = on resistance, ~0.5 = mid |
| `callWallΔOI` / `putWallΔOI` | today's OI change at each wall (+ = defending, − = covering) |
| `concentration` | share of CE (or PE) OI in its top-2 strikes — wall **clarity** |
| `migration` | wall strike movement over sessions (`WallMigration`) |
| `dte` | days to expiry of the active series |
| `maxPainDistance` | `|spot − maxPain|` |
| `pcr` | put/call OI ratio |

Thresholds are **named parameters with relative/percentile defaults** (so they generalise
across NIFTY / BANKNIFTY / stocks), resolved from a versioned thresholds config:

`zone_res = spotPos > 0.75` · `zone_sup = spotPos < 0.25` · `compressed = gap in bottom
30th pct of trailing 20-session gaps AND narrowing ≥2 sessions` · `covering = ΔOI < −15%
of that wall's OI` · `defending = ΔOI > +15%` · `diffuse = concentration < 40%` ·
`pinned = dte ≤ 1 AND maxPainDistance < θ_pin AND walls static`.

> These exact values are **open calibration targets** — tune against a few weeks of real
> captures, do not hardcode blind. They are config, versioned, post-launch tunable.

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

## 5. The classifier — ordered cascade (guarantees determinism + MECE)

First condition that matches wins. Order is by decision-criticality, not frequency:

```
1. pinned          if dte ≤ 1 AND maxPainDistance < θ_pin AND walls static AND compressed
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
