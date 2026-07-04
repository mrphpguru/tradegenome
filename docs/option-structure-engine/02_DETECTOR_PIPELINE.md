# 02 · Detector Pipeline

Answers **Q2 (the detector pipeline)**. The shape mirrors Price Structure's; the input is a capture
stream instead of a candle stream, and Layer-1/2 detection is **already written** (`PrimitiveBuilder`).

## 1 · The pipeline

```
OptionChainCapture stream        one snapshot per cadence tick (5-min), + that day's frozen-open baseline
(+ daily baseline)
        │  the only component that reads raw chain data (the "BarNormalizer" analogue)
        ▼
Capture Normalizer  ─►  ordered capture stream for (underlying, series, cadence)
        │
        ▼
Layer 1 · Primitive Detector      wraps the EXISTING PrimitiveBuilder → emits option.call_wall /
        │  emits primary facts     put_wall / band / concentration / spot_position / gap / max_pain /
        ▼                          pcr / dte facts (one set per capture)
Layer 2 · Dynamics Detector       reads consecutive Primitive facts + baseline → emits
        │  emits derived facts     option.wall_migration / wall_intent / gap_trend / spot_cross /
        ▼                          wall_broken
Layer 3 · Archetype Classifier    reads Primitive + Dynamics facts → emits option.archetype (regime),
        │  emits regime fact        MK-1 archetype engine / Primitive Layer v2 cascade
        ▼
Option Structure Store            append-only facts + graph edges (shared substrate)
        │  temporal, as-of-T
        ▼
UTQL provider: Option.*           consumed by the Strategy Factory, AI Coach, cockpit, backtest
```

## 2 · Reuse, don't rewrite

- **Layer 1 = `PrimitiveBuilder` wrapped.** It already produces a `PrimitiveSet` per capture with the
  frozen Primitive-Layer-v2 definitions. The detector's only job is to **split that set into individual
  facts** with deterministic ids + versions and write them. Zero new primitive math.
- **Layer 3 = the MK-1 archetype cascade wrapped.** The classifier already turns primitives into an
  archetype; the detector emits it as an `option.archetype` fact (version-tagged, re-derivable).
- **Layer 2** is the mostly-new piece: cross-capture dynamics. Some of it exists inside PrimitiveBuilder
  (gap-trend, wall intent vs baseline); the rest (wall migration, spot-cross, wall-broken) is small and
  derives from consecutive Primitive facts.

## 3 · Determinism, versions, no look-ahead

Identical to Price Structure:
- **Deterministic** — same capture(s) + same `primitives_version`/`band_config_version` → identical
  facts (the `PrimitiveSet` already carries these versions; they become the fact `params_version`).
- **Idempotent** — content-hash fact ids; re-running a capture range is a no-op.
- **No look-ahead** — a dynamics fact confirms only at the later capture that revealed it.
- **Null over fabrication** — `PrimitiveSet` already returns nulls with reason codes; those become
  *absent facts with a reason*, never fabricated values.

## 4 · Cadence & incrementality

- **Cadence = capture** (currently 5-min via the `*/5` scheduler). One detection pass per new capture:
  Layer 1 over the new capture, Layer 2 over (new capture, previous), Layer 3 over the new primitives.
- **Backfill** = run the pipeline over historical captures (bounded by what MSC-0 has captured).
- **Incremental** = the steady state, triggered when a new capture lands.

## 5 · Placement (proposed)

`app/Domain/MarketData/OptionStructure/` — a sibling of the Price Structure engine, on the same
substrate. `PrimitiveBuilder` stays where it is (`MarketData/Services`) and is *consumed* by the
Layer-1 detector. Fact types live under `option.*`; the store is the shared substrate's option
partition (`03`).

## 6 · What does NOT belong in the pipeline

- Capture acquisition / supervision (that is MSC-0 / the capture pipeline — upstream).
- Salience / cockpit rendering (downstream Lens/consumers).
- Any consumer knowledge — detectors emit facts and know nothing about strategies or the cockpit
  (the same detection≠interpretation boundary as Price Structure, `docs/smc-engine-clasic/02`).

## 7 · Reuse vs New

- **Reuse:** the pipeline *shape* (normalizer → layered detectors → store) and every determinism/
  version/no-look-ahead property from Price Structure; **the primitive math** (`PrimitiveBuilder`) and
  **the archetype cascade** (MK-1) wholesale — wrapped, not rewritten.
- **New:** the Capture Normalizer (thin), the Layer-2 dynamics detectors (wall migration / spot-cross /
  wall-broken — small, since gap-trend + intent already exist), and the thin adapters that split a
  `PrimitiveSet` / an archetype into individual facts. New *plumbing*, no new *detection math*.
