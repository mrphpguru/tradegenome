# Option Structure — Fact Catalog

The frozen contract for every `option.*` fact. Documented once, here. Conditions and consumers read
this, never the detectors' internals. Every fact carries the universal envelope (id, two clocks,
versions, `derived_from`); this catalog records each fact's **layer · producer · payload · provenance**.

Frozen dependency graph (`08 §5b`): `Capture → PrimitiveBuilder → Primary → Dynamics → Classifier →
Archetype → Conditions → UTQL`. A fact's `derived_from` never points below its own layer − 1.

## Layer 1 · Primary Facts — producer: `PrimitiveFactEmission` (wraps PrimitiveBuilder, Rule 19)

| fact_type | price_ref | payload (attributes) | emitted when |
|---|---|---|---|
| `option.call_wall` | level (strike) | `oi, intent, delta_oi_rel` | call wall present |
| `option.put_wall` | level (strike) | `oi, intent, delta_oi_rel` | put wall present |
| `option.band` | zone (top/bottom) | `call_strikes, put_strikes, reason` | always |
| `option.concentration` | — | `call, put, clarity` | any concentration present |
| `option.spot_position` | level (spot) | `spot_pos, out_of_band` | always |
| `option.gap` | — | `gap, moneyness, trend` | gap present |
| `option.max_pain` | level | `distance` | max pain present |
| `option.pcr` | — | `pcr` | pcr present |
| `option.dte` | — | `dte` | dte present |

Primary facts are `derived_from` nothing (they are the wrap of PrimitiveBuilder). `formed_at =
confirmed_at = capture`.

## Layer 2 · Dynamics — producer: `DynamicsDetector` (Primary Facts only, Rule 20)

| fact_type | direction | price_ref | payload | derived_from |
|---|---|---|---|---|
| `option.wall_migration` | — | level (new strike) | `side, from, to, moved(up/down)` | the two `option.{call,put}_wall` facts across captures |
| `option.spot_cross` | bullish/bearish | level (wall) | `wall, way(above/below), level` | the two `option.spot_position` + the `option.{call,put}_wall` fact |

`formed_at = confirmed_at = the later capture` (look-ahead-free).

## Layer 3 · Archetype — producer: `ArchetypeDetector` (wraps MK-1 `ArchetypeClassifier`, Rule 22)

| fact_type | payload | derived_from |
|---|---|---|
| `option.archetype` | `archetype_id, surface_id, surfaced, matched_order, matched_rule, tags, classification_reason, registry_version, thresholds_version` | every Primary Fact of the capture (the classifier's reconstructed `PrimitiveSet` input) |

Exactly one per capture. No salience in the payload (salience is a Lens concern, not a fact).

## Version axes (every fact)

`primitives_version · band_config_version · schema_version` (+ archetype facts record
`registry_version · thresholds_version` in the payload). Same input × same versions ⇒ byte-identical
facts (enforced by `FactSnapshotRegressionTest`).

## Contract stability

This catalog is an **API contract for the reasoning engine**. A change to any fact's shape or meaning
is a versioned change: it must be reflected here, and `FactSnapshotRegressionTest`'s golden snapshot
must be explicitly regenerated and reviewed. Silent drift fails CI.
