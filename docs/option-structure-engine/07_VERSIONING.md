# 07 · Versioning

OSE-1 Rule 9 — every derived value must be reproducible forever. The engine inherits the substrate's
versioning model (`docs/smc-engine-clasic/14`) and instantiates the specific version axes the option
pipeline needs.

## 1 · The six version axes

Every `option.*` fact carries the versions that produced it, so any historical result is reproducible:

| Axis | Governs | Changes when |
|---|---|---|
| **primitives_version** | the Layer-1 primitive math (walls, band, concentration, gap…) | the `PrimitiveBuilder` definitions change (it already carries this) |
| **band_config_version** | the per-instrument band calibration | the band constants are re-swept/re-frozen (it already carries this) |
| **detector_version** | a Layer-2 dynamics detector's rule (migration, spot-cross, wall-broken) | that rule changes |
| **classifier_version** | the Layer-3 archetype cascade | the archetype registry / thresholds change |
| **fact_type_version** | a fact type's payload/schema shape | a fact type gains/changes attributes |
| **schema_version** | the physical store schema | a store migration lands |

The first two **already exist** on `PrimitiveSet` — they become fact stamps unchanged. The rest are the
substrate's standard stamps (`detector_version`, `params_version` ≈ the version bundle, `schema_version`)
mapped to option concerns.

## 2 · How versions bind to identity

`fact_id` is a content hash that includes the producing versions (substrate rule, `03 §4`). Therefore:

- Recomputing at the same versions over the same captures → **byte-identical facts** (idempotent).
- Changing any version → a **new id** → the new fact **coexists** with the old (A/B, migration window,
  audit). History is never overwritten (Rule 8).

## 3 · Coexistence, cutover, comparison

- Two `classifier_version`s of an archetype can coexist for the same captures — enabling a **Detector
  Comparison** (the Validation Lab's version-diff, reused as-is) to measure whether a new archetype
  cascade improved accuracy against the reviewed dataset before cutover.
- Active-version selection (which version projections and queries serve) is config, per the substrate.

## 4 · Reproducibility guarantee

> Given the captures and the six versions, an `option.*` fact is reconstructible identically, forever.

A cross-engine backtest is therefore reproducible: its result is a pure function of (both stores'
facts, provider versions, the strategy version). A strategy created from an option-aware playbook
records the option **classifier/primitives versions** in its provenance, exactly as Price Structure
strategies record their detector versions.

## 5 · Reuse vs New

- **Reuse:** the entire versioning *mechanism* — content-hash identity, coexistence, active-version
  selection, the version-comparison tool — from the substrate + Validation Lab. Nothing is rebuilt.
- **New:** only the *naming* of two option-specific axes (`primitives_version`, `band_config_version`)
  — and those already exist on `PrimitiveSet`, so even they are adopted, not invented.
