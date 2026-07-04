# 05 · Event Sourcing & Fact Lifecycle

This document resolves the hardest tension in the requirements:

> *Facts are immutable. Never mutate historical facts. Create new facts.*
> …but an order block gets **mitigated** later, a liquidity pool gets **swept**, an FVG gets
> **filled**, structure gets **invalidated**.

The resolution: the store is **event-sourced**. A structure's *existence* and each *change to its
state* are separate immutable facts. Current state is never stored on the fact — it is a
**projection** computed by asking whether the relevant lifecycle facts exist as of a given bar.

## 1 · Two kinds of fact

- **Structure facts** — a thing came into existence: `orderflow.order_block`, `imbalance.fvg`,
  `liquidity.pool`, `structure.bos`.
- **Lifecycle facts** — a thing's state advanced: `orderflow.mitigation`, `imbalance.fill`,
  `liquidity.sweep`, `structure.invalidation`. Each carries `lifecycle_of = <structure fact id>`
  and its own `confirmed_at` (the bar the transition became knowable).

A lifecycle fact is still just a Fact (same envelope, `03`). It is immutable too. Nothing is ever
updated in place — new information only ever *appends*.

## 2 · State is a projection, not a column

"Is this order block still valid as of bar T?" is answered by a **projection**:

```
state(order_block OB, as_of T):
    if ∃ invalidation fact F where F.lifecycle_of = OB and F.confirmed_at ≤ T   → invalidated
    elif ∃ mitigation  fact F where F.lifecycle_of = OB and F.confirmed_at ≤ T  → mitigated
    else                                                                        → live
```

Because the projection is parameterized by `T`, the **same** order block is `live` at one bar and
`mitigated` at a later bar **without any fact changing**. This is exactly what backtest honesty
requires: as-of bar 500 the block is live; as-of bar 600 it is mitigated; both are true, both are
derived from the same immutable facts.

## 3 · Why not just flip a boolean?

A mutable `mitigated` flag would destroy three properties at once:

- **Backtest honesty** — a backtest as-of an earlier bar would see the *final* state, i.e. look-ahead.
- **Auditability** — you lose *when* and *why* it was mitigated.
- **Reproducibility** — a rebuild would have to reconstruct mutable state in exactly the right order.

Event sourcing gives all three for free: the transition's own `confirmed_at` timestamps the *when*;
its `derived_from` (the candle/swing that mitigated it) records the *why*; and a rebuild simply
re-emits the same append-only facts.

## 4 · The lifecycle detector pattern

Lifecycle facts are produced by ordinary detectors, one per transition, obeying the same layer
rules. Example: the **Mitigation detector** (Layer 5) consumes open `order_block` facts and bars,
and emits a `mitigation` fact the first time price trades back into a block's zone. It does not
mutate the block; it emits a new fact pointing at it. It is deterministic and confirmation-lagged
like any other.

Idempotency: because `fact_id` is a deterministic hash (`03 §4`) including `formed_at_index`, the
mitigation of a given block at a given bar has a stable id — re-running never double-emits.

## 5 · The fact timeline (the Structure Timeline)

Ordered by `confirmed_at`, the fact log is a **timeline of everything the market did, as it became
knowable**:

```
… swing.low  →  structure.bos(bull)  →  orderflow.order_block(bull)  →
   liquidity.sweep(above)  →  orderflow.mitigation(of block)  →  structure.choch(bear)  …
```

Replaying the timeline up to bar T *is* the market's structural state at T. This is the basis for
Replay, Historical Reconstruction and Audit (`15`), and it is what the AI Coach reads to narrate a
trade (`21`).

## 6 · Consequences for the store

- The **Fact Log** is append-only and never issues `UPDATE`/`DELETE` in normal operation (`06`).
- **Projections** (current trend, open order blocks, unswept liquidity) are derived, disposable
  caches — always rebuildable from the log, never a source of truth.
- A **rebuild** under a new detector version writes a new run's facts alongside the old; projections
  are recomputed for the active version (`14`, `15`).

## 7 · Invariants (test-guarded)

1. No structure fact carries a mutable state field.
2. Every lifecycle fact has a valid `lifecycle_of` pointing at an existing structure fact of a
   compatible type.
3. A lifecycle fact's `confirmed_at` is ≥ its target's `confirmed_at` (you cannot mitigate a block
   before it exists).
4. State projections are pure functions of `(fact log, as_of T)` — no hidden state, no wall-clock.
