# 17 · Performance & Scaling

## 1 · Purpose

Keep the platform fast and affordable as fact volume grows across symbols, timeframes, versions and
years — without compromising determinism or honesty.

## 2 · Why this exists

Swings on m1 over years × many symbols × coexisting versions is a large, growing dataset. Naïve
"scan everything" reads and unbounded storage would make the platform slow and expensive. This doc
sets the posture that keeps it viable for a decade.

## 3 · What belongs here

- **Incremental detection** — steady state processes only new bars/facts, never full re-scans (`15`).
- **Projections for the hot path** — current trend, open OBs, unswept liquidity served from
  materialized read models, not the raw log (`06 §2`).
- **Partitioning** — the log partitioned by `(symbol, timeframe)` and time, so reads/rebuilds touch
  bounded slices (`18`).
- **Batch reads for backtests** — stream facts by `confirmed_at` once per range, not per bar (`23`).
- **Parallelism** — detection parallelized across independent `(symbol, timeframe)` partitions.
- **Retention/compaction** — retire superseded version runs; optionally down-sample very old low-
  timeframe facts.

## 4 · What explicitly does NOT belong here

- Concrete schema/index DDL (`18`).
- Query semantics (`07`) or version semantics (`14`).
- Micro-optimizing detectors before they exist — premature.

## 5 · MVP implementation

- Incremental steady state + projections + `(symbol,timeframe)` partitioning + `confirmed_at` index.
  Single-node, database-backed (the product's existing stack). No sharding, no columnar store yet.

## 6 · Future evolution

- **Phase 2:** parallel backfill workers; projection rebuild jobs; retention of retired runs.
- **Future:** columnar/analytical store for research-scale scans; sharding by symbol — addable behind
  the store interface without changing facts or queries (CTO rule → Future).

## 7 · Dependencies

`06` Store · `18` DB Design · `15` Rebuild · `14` Versioning.

## 8 · Risks

- **Storage growth** from coexisting versions + low timeframes. Mitigation: retention/compaction;
  facts are recomputable, so cold history can be dropped and rebuilt on demand.
- **Projection staleness/skew** vs the log. Mitigation: projections are derived + rebuildable; the log
  is authoritative; periodic reconciliation.
- **Hot backfill contending with live** detection. Mitigation: partition isolation; off-peak backfill.

## 9 · Acceptance criteria

- Steady-state per-bar detection touches only new facts (measured: no full-history scan).
- Common as-of-now queries hit projections, not the log.
- A single `(symbol, timeframe)` can be rebuilt without touching others.
- Storage has a defined retention path; cold facts are recomputable to identical ids.
