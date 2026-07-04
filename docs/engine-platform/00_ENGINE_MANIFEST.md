# 00 · Engine Manifest

*What is this engine?* Every deterministic engine declares a Manifest — a complete, static description
of its identity and shape. The Manifest is how the platform (and UTQL, the Validation Lab, the Strategy
Builder) knows an engine exists without knowing its internals. Freezing the Manifest's *fields* is what
makes engines uniform.

## 1 · The Manifest fields (every engine declares all of these)

| Field | Meaning | Price Structure | Option Structure |
|---|---|---|---|
| **namespace** | the UTQL prefix + fact-type root | `price` (`Price.*`) | `option` (`Option.*`) |
| **input** | the single raw source it reads | market candles | option-chain captures |
| **atom** | the unit of time / detection | a bar | a capture |
| **cadence / clock** | how atoms tick | timeframe (m1…d1) | capture cadence (5-min) |
| **scope key** | how facts are partitioned | `(symbol, timeframe)` | `(underlying, series, cadence)` |
| **layers** | the ordered detection layers | Swing→Structure→Liquidity→Imbalance→OrderFlow | Primitive→Dynamics→Archetype |
| **fact types** | the namespaced facts it emits | `swing.*`, `structure.*`, … | `option.call_wall`, `option.archetype`, … |
| **detectors** | one per fact-producing rule | SwingDetector, StructureDetector, … | PrimitiveDetector, DynamicsDetector, ArchetypeClassifier |
| **version axes** | the versions its facts carry | detector · params · schema | primitives · band-config · detector · classifier · fact-type · schema |
| **store partition** | where its facts live on the substrate | `(symbol,timeframe)` partition | `(underlying,series,cadence)` partition |
| **published conditions** | the UTQL conditions consumers may query | `Price.BOS()`, `Price.PriceInOrderBlock()`, … | `Option.AtSupport()`, `Option.CallWallBuilding()`, … |

## 2 · What the Manifest is NOT

- Not the detection logic (that is the detectors, private to the engine).
- Not a list of consumers (an engine knows none — the Manifest is a declaration, read *by* consumers).
- Not versioned data — the Manifest describes the engine's *shape*; its facts carry the versions.

## 3 · Why a Manifest (not just "some classes")

- **Discoverability** — UTQL registers a provider from its Manifest (namespace + published conditions);
  the Validation Lab lists an engine's fact types; the Strategy Builder resolves an engine's condition
  schema. All read the Manifest, not the engine's guts.
- **Uniformity** — every engine answers the same twelve questions. Adding engine #N is "fill in the
  Manifest", not "invent a new shape".
- **Reviewability** — a Manifest is what an architecture review approves before implementation.

## 4 · Freeze

The Manifest's **field set is frozen**. A new engine may add values, never new field *kinds*, without
a platform-level change. If an engine needs a field the Manifest lacks, that is a platform decision
(and a signal the abstraction is incomplete), not an engine decision.

## 5 · Reuse vs New

- **Reuse:** the concept is the generalisation of what Price Structure and Option Structure already
  declare informally across their doc packages.
- **New:** making the declaration *explicit and uniform* — a single frozen field set every engine fills.
  No new mechanism; a formalisation.
