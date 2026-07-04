# 02 · Architecture

Component decomposition, boundaries and dependency rules. The *what-happened* side (detection) and
the *what-it-means* side (interpretation) are two different worlds joined by one thing: the Fact
Store. Nothing crosses that seam except facts.

## 1 · The four planes

```
┌─ INGESTION PLANE ─────────────────────────────────────────────────────────────┐
│  Candle source (existing warehouse) → normalized Bar stream (symbol, timeframe)│
└───────────────────────────────────────────────┬───────────────────────────────┘
                                                 ▼
┌─ DETECTION PLANE  (deterministic, methodology-neutral, knows nothing downstream)┐
│  Detector Registry ─► Layer 1..5 detectors ─► Fact emissions                    │
│  each detector: (bars + lower-layer facts, params@version) → Fact[]             │
└───────────────────────────────────────────────┬───────────────────────────────┘
                                                 ▼  (write facts only)
┌─ STORAGE PLANE ───────────────────────────────────────────────────────────────┐
│  Fact Log (append-only, immutable)  ├─ Projections (materialized current-state) │
│  Fact Registry · Derivation Runs · Versions · Structure Graph edges             │
└───────────────────────────────────────────────┬───────────────────────────────┘
                                                 ▼  (read via one contract)
┌─ INTERPRETATION PLANE  (consumers; never touch candles or detectors)────────────┐
│  Structure Query Engine ─► Lenses (SMC, ICT, …) ─► Strategy Factory · AI · Chart │
│                                                    · Backtest · Automation       │
└─────────────────────────────────────────────────────────────────────────────────┘
```

The **Storage Plane is the only channel between detection and interpretation.** Detection writes
facts; interpretation reads facts. There is no other call path. This is the architectural expression
of *detection ≠ interpretation*.

## 2 · Components

**Detection plane**
- **Bar Normalizer** — turns the candle warehouse into a uniform, ordered `Bar` stream per
  `(symbol, timeframe)`. The only component that touches raw candles.
- **Detector** — one per fact-producing rule. Pure function of `(bars, lower-layer facts, params)`
  at pinned versions. Emits `Fact[]`. Never queries projections, never knows a consumer.
- **Detector Registry** — declares which detectors exist, their layer, their inputs, their versions
  (mirrors the Strategy Factory's provider registries). Adding a detector = registering it.
- **Detection Orchestrator** — runs detectors in layer order over a range for a `(symbol, timeframe,
  version-set)`, producing a **Derivation Run**. Handles incremental (new bars only) and full
  (backfill/rebuild) modes.

**Storage plane**
- **Fact Log** — append-only, immutable store of every emitted fact (`06`).
- **Projections** — materialized read models over the log (e.g. current trend, open order blocks).
- **Fact Registry** — the catalog of fact *types* and their schemas/versions (`03`).
- **Structure Graph** — the edges: which facts derive from which (`04`).
- **Derivation Run ledger** — every run's range, versions, and the facts it produced (`14`).

**Interpretation plane**
- **Structure Query Engine** — the sole read API; temporal, no-look-ahead (`07`).
- **Lens Registry / Lenses** — methodologies as registered interpreters (`08`).
- **Consumers** — Strategy Factory, AI Coach, Chart Overlay, Backtest/Forward/Automation, Research.

## 3 · Dependency rules (enforced, not aspirational)

1. **Down-only detection.** A Layer-N detector may read Layer-<N facts and bars. It may **not** read
   Layer-≥N facts, projections, or anything in the interpretation plane. No layer is bypassed.
2. **Facts flow up, never down.** An order-block fact references the BOS fact it came from; a BOS
   never references an order block.
3. **No detector imports a consumer.** Detectors have zero knowledge of Strategy Factory, AI,
   automation, chart. (Test-guarded — a detector namespace importing a consumer namespace fails CI.)
4. **Consumers read only through the Query Engine.** No consumer imports a detector, the Bar
   Normalizer, or a candle model. (Also test-guarded.)
5. **One `(symbol, timeframe)` per detection run.** Cross-symbol / cross-timeframe is a *query* concern
   (`16`), never a detector concern.

## 4 · Data flow (one increment)

1. New bars close for `(symbol, timeframe)`.
2. Orchestrator runs Layer 1 over the new bars → new Swing facts (only those now *confirmed*).
3. Layer 2 runs over new swings → Structure facts; Layer 3 over new structure/liquidity inputs; and
   so on up the chain. Each layer emits only newly-confirmed facts.
4. Facts append to the log under the active Derivation Run; projections update; graph edges record.
5. Consumers, on their own cadence, query the store as-of whatever bar they care about.

Detection and consumption are **decoupled in time** — a backtest three months later reads the same
facts a live signal read at the moment they confirmed.

## 5 · Why this decomposition

- **Testability** — every detector is a pure function with golden fixtures; every layer in isolation.
- **Replaceability** — improving a detector is a new version + a rebuild, never a schema break.
- **Reuse** — the same facts serve six consumers; the same substrate serves five engines (`24`).
- **Honesty** — look-ahead cannot leak, because the seam (the store + query engine) enforces
  `confirmed_at ≤ as-of` centrally, independent of any consumer's care.
