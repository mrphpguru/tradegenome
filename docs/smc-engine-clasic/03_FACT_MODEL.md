# 03 · Fact Model — the universal envelope

Everything the platform produces is a **Fact**. This is the single most load-bearing abstraction:
every detector emits Facts, the store holds Facts, the query engine returns Facts, Lenses interpret
Facts. Get this right and the rest is mechanical.

## 1 · What a Fact is

An immutable statement that **a specific structure was observed on a specific instrument at a
specific place in time, and became knowable at a specific bar**. Not a drawing, not a signal — a
record of *what happened*, with enough metadata to be reproduced, ordered, joined and audited.

## 2 · The envelope (fields common to every fact type)

| Field | Meaning |
|---|---|
| `fact_id` | Stable, deterministic identity (see §4) — same input always yields the same id |
| `fact_type` | Registered type, e.g. `swing.high`, `structure.bos`, `orderflow.order_block` |
| `symbol` | Instrument (e.g. `NIFTY`) |
| `timeframe` | e.g. `m1`, `m5`, `h1` |
| `formed_at_index` / `formed_at_ts` | The bar the structure *is anchored to* (where the pivot/gap/block sits) |
| `confirmed_at_index` / `confirmed_at_ts` | The bar at which it first became **knowable** (no look-ahead key) |
| `price_ref` | The canonical price(s): a level, or a `{top, bottom}` zone, or a `{from, to}` span |
| `direction` | `bullish` / `bearish` / `neutral` / `null` where applicable |
| `attributes` | Type-specific payload (typed per fact type in the Fact Registry) |
| `derived_from` | Ids of the lower-layer facts this fact was built from (the Structure Graph edges) |
| `layer` | 1–5 |
| `detector` | Detector name |
| `detector_version` · `params_version` · `schema_version` | The three version stamps (`14`) |
| `derivation_run_id` | The run that produced it |
| `lifecycle_of` | For lifecycle facts only: the id of the fact whose state this fact advances (`05`) |

There is **no** mutable state field (no `mitigated`, `invalidated`, `swept` boolean on the fact).
State is derived from the presence of lifecycle facts — see `05`. This is what makes facts truly
immutable.

## 3 · The two clocks (why there are two "at" timestamps)

Every fact carries **where it sits** (`formed_at`) and **when you could know it** (`confirmed_at`).
They differ because structure needs future bars to confirm — a swing high anchored at bar *i* is
only knowable after *k* bars close (`confirmed_at = i + k`).

- **Rendering / meaning** uses `formed_at` (draw the order block where it actually is).
- **Backtest honesty** uses `confirmed_at` (a strategy as-of bar *T* may only see facts with
  `confirmed_at_index ≤ T`).

This single pair of clocks is what makes the whole platform non-repainting and look-ahead-free. It
is enforced by the query engine (`07`), so no consumer can get it wrong.

## 4 · Identity & determinism

`fact_id` is a deterministic hash of the **identifying tuple**: `(fact_type, symbol, timeframe,
formed_at_index, direction, price_ref, detector_version, params_version)`. Consequences:

- Re-running the same detector at the same versions over the same bars produces **byte-identical
  ids** → idempotent writes, safe re-runs, trivial dedup.
- Changing a version changes the id → the new fact **coexists** with the old rather than overwriting
  it (A/B, migration, audit).
- Two detectors can never collide on an id (type is part of the tuple).

## 5 · Fact types & the Fact Registry

A **fact type** is a registered, versioned schema: its `attributes` shape, its `price_ref` shape
(level | zone | span), its allowed `direction`, its layer, and its producing detector. The **Fact
Registry** is the catalog (the same code-as-config pattern as the Strategy Factory's provider
registries and the MSC archetype registry).

Adding a fact type = registering one entry + one detector. Nothing else in the platform changes —
the store, query engine, graph, versioning and Lens framework are all generic over fact types. This
is the platform's **horizontal expandability**.

Fact types are namespaced by layer: `swing.*`, `structure.*`, `liquidity.*`, `imbalance.*`,
`orderflow.*`. Future engines get their own roots (`option.*`, `behavior.*`) on the shared substrate
(`24`).

## 6 · price_ref shapes

Three canonical shapes cover every structure:

- **level** — a single price (a swing, an equal high, a round number).
- **zone** — `{top, bottom}` (an order block, an FVG, a balanced range).
- **span** — `{from_index, to_index}` plus optional prices (a trend leg, a sweep move).

Consumers switch on shape, not on type, for generic rendering and geometry.

## 7 · What a Fact must never carry

- **No interpretation.** No "strong/weak", no "buy/avoid", no score that encodes a methodology's
  opinion. Deterministic, defined *measures* are allowed (e.g. swing strength = confirmation bars;
  gap size in points); learned or judgmental weights are not. Meaning lives in Lenses.
- **No mutable lifecycle flag** (see §2, `05`).
- **No wall-clock or randomness.** Determinism forbids both.

## 8 · Example (illustrative envelope, not a schema)

```
fact_type:          orderflow.order_block
symbol/timeframe:   NIFTY / m5
formed_at_index:    418          formed_at_ts: 2026-06-12 11:05
confirmed_at_index: 423          confirmed_at_ts: 2026-06-12 11:30
price_ref:          zone { top: 22_075, bottom: 22_050 }
direction:          bullish
attributes:         { origin_leg_len: 3, displacement_atr: 1.8 }
derived_from:       [ structure.bos#…, swing.low#… ]
detector:           order_block            versions: d=2 p=1 s=1
derivation_run_id:  run_…
```

Its "mitigated" status is **not** here — it is answered by asking the store whether a
`orderflow.mitigation` lifecycle fact with `lifecycle_of = this id` exists as of the query bar.
