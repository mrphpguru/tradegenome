# 18 · Database Design

## 1 · Purpose

The concrete storage schema for the fact log, graph, projections and registries — the physical
realization of `03`–`07`.

## 2 · Why this exists

The kernel docs define the *model*; implementation needs *tables, keys and indexes*. This doc is the
single source for the schema, so migrations and queries are written against one design.

## 3 · What belongs here

Proposed tables (MySQL 8, the product's stack; additive migrations):

- **`structure_facts`** — the append-only log. Columns per the envelope (`03 §2`): `id` (PK),
  `fact_id` (unique content hash), `fact_type`, `symbol`, `timeframe`, `formed_at_index`,
  `formed_at_ts`, `confirmed_at_index`, `confirmed_at_ts`, `direction`, `price_ref` (JSON:
  level/zone/span), `attributes` (JSON), `layer`, `detector`, `detector_version`, `params_version`,
  `schema_version`, `derivation_run_id`, `lifecycle_of` (nullable FK → `structure_facts`).
  Indexes: `(symbol, timeframe, confirmed_at_index)`, `(fact_type, symbol, timeframe)`, `lifecycle_of`,
  unique `fact_id`. Partition by `(symbol, timeframe)` + time range.
- **`structure_fact_edges`** — the graph (`04`): `from_fact_id`, `to_fact_id`, `role`. Indexed both
  directions.
- **`structure_projections`** — materialized read models (or per-projection tables): e.g.
  `open_order_blocks`, `current_trend`, `unswept_liquidity`, keyed by `(symbol, timeframe, version)`.
- **`structure_derivation_runs`** — the run ledger (`14`): range, version-set, status, counts.
- **`structure_fact_types`** — the Fact Registry (`03 §5`): type, layer, `price_ref` shape, schema
  version, producing detector.

## 4 · What explicitly does NOT belong here

- ORM/model code (no PHP — design only).
- Query semantics (`07`) or performance strategy narrative (`17`).
- Cross-engine tables — each engine owns its storage (`24`); no shared fact table.

## 5 · MVP implementation

- `structure_facts` + `structure_fact_edges` + `structure_derivation_runs` + `structure_fact_types`,
  with the indexes above and `(symbol, timeframe)` partitioning. Projections start as a **few
  purpose-built tables** for the hot questions, not a generic engine.

## 6 · Future evolution

- **Phase 2:** more projection tables as consumers demand; range partitioning tuned by volume.
- **Future:** move the log to a columnar/append-optimized store behind the same logical schema — the
  store interface (`06`) hides it, so no consumer changes (CTO rule → Future).

## 7 · Dependencies

`03`/`04`/`05`/`06` (model) · `14` (versions) · `17` (partitioning). Aligns with the product's
existing DB conventions (`docs/DATABASE_DESIGN.md`).

## 8 · Risks

- **JSON columns** (`price_ref`, `attributes`) limit indexing. Mitigation: promote hot query keys
  (e.g. zone top/bottom) to generated/real columns when a query needs them.
- **Partition management** overhead. Mitigation: partition only by `(symbol, timeframe)` + coarse time
  first; refine when volume warrants.
- **Unique-id contention** on bulk backfill. Mitigation: batch inserts, `INSERT … IGNORE` on `fact_id`
  for idempotency.

## 9 · Acceptance criteria

- Schema realizes every envelope field and both graph directions.
- `fact_id` uniqueness enforces idempotent writes.
- As-of-T queries use the `(symbol, timeframe, confirmed_at_index)` index (no full scans).
- A `(symbol, timeframe)` slice is independently truncatable/rebuildable.
- Projections are reconstructable purely from `structure_facts`.
