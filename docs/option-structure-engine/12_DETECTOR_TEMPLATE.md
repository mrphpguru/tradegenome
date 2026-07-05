# 12 · Detector Template — Facts → Facts

Every option detector (Layer 2 and above) has the same pure shape. This is what makes replay,
backfill, and regression trivial, and it is what keeps Rules 20/21/22 true by construction.

## The shape

```
Detector
  Input:  the immutable facts it is allowed to read (its layer − 1 and below)
  Output: List<Fact>
```

Nothing else. A detector:
- reads **only facts** (never the raw chain, never `PrimitiveBuilder`, never IV/greeks recomputation);
- performs **no calculation of primitives** — it classifies, compares, labels;
- holds **no hidden state** between calls, and no mutable state within one;
- calls **no service, no network, no cache**;
- is **deterministic**: same input facts × same versions ⇒ same output facts, forever.

## Reading facts

A detector reads facts through the fact store (the as-of-T view) or from an in-memory fact set. The
store read is the *input boundary* — it is `Facts → Facts` with the store standing in for "the facts
known so far." A detector must never reach past the store to a lower layer's *source* (that is the
Rule 21 layer-skip guard, verified by an import test per detector).

## Provenance is mandatory

Every derived fact records `derived_from` → the exact facts it read. This is the evidence that the
detector stayed within its layer, and it is what the Fact Catalog and the Structure Graph render.

## Why this matters

- **Replay** — re-run any detector over the same facts and get the same facts.
- **Backfill** — one pass over history produces the complete fact graph, no special-casing.
- **Regression** — `FactSnapshotRegressionTest` can serialise the whole graph and assert it never
  changes silently.
- **Cross-engine** — because every engine's detectors are `Facts → Facts`, strategies consume a single
  uniform fact model across Price + Option (and future engines).

## Reuse vs New

- **Reuse:** the shape is the price-structure detector shape, generalised; the determinism/immutability
  guarantees are the substrate's.
- **New:** stating it as a frozen template so every future detector (Liquidity, Behavior, …) is built
  the same way.
