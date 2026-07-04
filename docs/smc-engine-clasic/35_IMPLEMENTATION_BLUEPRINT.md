# 35 · Implementation Blueprint (MVP)

## 1 · Purpose

The file-by-file, class-by-class map for building the **MVP** (Phases 0–2 of `27`). This is not new
architecture — it is the concrete realization of `03`–`20` so a build team can start without
re-deciding anything. If a class here isn't traceable to a frozen doc, it doesn't belong.

## 2 · Scope of the MVP

From empty store → a `structure_smc` Playbook strategy that backtests with zero candle scanning.
Fact types in scope: `swing.high/low`, `structure.bos/choch/trend`, `imbalance.fvg` + `fill`,
`orderflow.order_block` + `mitigation`/`invalidation`. Everything else is Phase 2+/Future.

## 3 · File map — `app/Domain/MarketData/Structure/`

**Fact envelope & registry** (`03`)
- `DTOs/Fact.php` — the universal envelope (readonly): all `03 §2` fields + `toArray()`.
- `Enums/FactType.php` — the MVP fact types (namespaced strings) + layer accessor.
- `Enums/Direction.php` — bullish/bearish/neutral.
- `DTOs/PriceRef.php` — level | zone | span (the three `03 §6` shapes).
- `Identity/FactId.php` — deterministic content hash of the identifying tuple (`03 §4`).
- `Registry/FactTypeRegistry.php` — the fact-type catalog (`03 §5`); registered in DomainServiceProvider.

**Detection plane** (`02`, `09`–`13`)
- `Contracts/Detector.php` — `layer(): int`, `emits(): FactType[]`, `detect(DetectionContext): Fact[]`.
- `Detection/DetectionContext.php` — bars (as-of window) + lower-layer facts + params@version.
- `Detection/BarNormalizer.php` — candle warehouse → ordered `Bar` stream (the only candle reader).
- `Detectors/SwingDetector.php` — L1 (the validated spike, rewritten to this spec).
- `Detectors/StructureDetector.php` — L2 (HH/HL/LH/LL, BOS, CHoCH; trend via projection).
- `Detectors/FvgDetector.php` + `Detectors/FvgFillDetector.php` — L4 MVP.
- `Detectors/OrderBlockDetector.php` + `Detectors/OrderBlockMitigationDetector.php` +
  `Detectors/StructureInvalidationDetector.php` — L5 MVP.
- `Registry/DetectorRegistry.php` — declares detectors + layer order; registered in DomainServiceProvider.
- `Detection/DetectionOrchestrator.php` — runs layers 1→5 over a range → a Derivation Run; incremental
  + full modes (`15`).

**Storage plane** (`06`, `18`)
- `Models/StructureFact.php`, `Models/StructureFactEdge.php`, `Models/DerivationRun.php`.
- `Store/FactWriter.php` — idempotent append (INSERT IGNORE on `fact_id`) + edge writes.
- `Store/StructureStore.php` — read façade over facts/edges (used only by the query engine).
- `Projections/OpenOrderBlocksProjection.php`, `Projections/CurrentTrendProjection.php` — MVP
  projections (`06 §2`), rebuildable from the log.

**Query plane** (`07`, `19`)
- `Query/StructureQueryEngine.php` — the sole read API; as-of-T filter; predicate evaluation.
- `Query/StructureQuery.php` (request DTO) + `Query/Predicate.php` — MVP grammar (existence/latest/
  state/windowed/geometric).
- `Query/StateResolver.php` — the `05 §2` projection rules (live/mitigated/invalidated as-of-T).

**CLI**
- `app/Console/Commands/StructureBuildCommand.php` — `structure:build {symbol} {timeframe} [--from --to]`
  (backfill) + incremental hook.

**Strategy Factory integration** (`20`) — under `app/Domain/Validation/Library/`
- `Capability/StructureSmcCapabilityProvider.php` — evaluates whether a structure strategy is
  expressible (registered in the existing `CapabilityProviderRegistry`).
- `Cloning/StructureSmcCloner.php` — registered in the existing `ClonerRegistry`.

## 4 · Wiring

- `DomainServiceProvider::register()` — singletons for `FactTypeRegistry`, `DetectorRegistry` (with the
  MVP detectors), plus the new capability provider + cloner into the **existing** Factory registries
  (same pattern already used for `systematic_single`/`sequential_process`).
- No new provider class; reuse `DomainServiceProvider`.

## 5 · Reuse (do NOT rebuild)

- **Candles** — the existing warehouse + readers (via `BarNormalizer` only).
- **Backtest** — `LabBacktestService` + the sequential-process state machine evaluate structure
  strategies (`20`, `23`); no new execution engine.
- **Library deploy spine** — clone → lab → forward, unchanged; `structure_smc` slots in.
- **Schema-driven SVG** — the shipped setup-diagram renderer seeds the chart overlay (`22`).

## 6 · Responsibilities (one-liners — the "who owns what")

| Component | Owns | Never does |
|---|---|---|
| Detector | emit facts from lower facts + bars | know a consumer; scan across layers |
| Orchestrator | run layers in order → a run | interpret facts |
| FactWriter | idempotent, immutable append | update/delete facts |
| Projections | derived current-state cache | be a source of truth |
| Query Engine | as-of-T reads, no look-ahead | touch candles or detectors |
| Capability/Cloner | expose `structure_smc` to the Factory | detect or store |

## 7 · Definition of Done (per phase, from `27`)

- **Phase 0:** a fact writes idempotently + reads as-of-T on a golden fixture; boundary guards green.
- **Phase 1:** swings + structure + FVG + OB backfilled for ≥1 `(symbol, timeframe)`; queryable;
  overlay MVP renders them.
- **Phase 2:** a house Playbook strategy deploys via the existing spine and backtests with **zero
  candle scanning**; reproducible; no-look-ahead.

## 8 · Dependencies

`03`–`07`, `09`–`13`, `18`–`20`, `24`; existing Strategy Factory + candle warehouse + LabBacktestService.

## 9 · Risks

- **Blueprint drift from docs.** Mitigation: every class cites its doc; changes to behavior require a
  doc/ADR update first.
- **Over-building projections.** Mitigation: only the two MVP projections; add on demand (`17`).
- **Detector determinism.** Mitigation: golden-fixture tests gate each detector (`36`).

## 10 · Acceptance criteria

- Every MVP fact type has a detector, a registry entry, and golden tests.
- The store enforces idempotent, immutable appends; the query engine enforces as-of-T.
- `structure_smc` registers into the existing Factory registries with no new deploy machinery.
- The Phase-2 DoD (backtested Playbook strategy, zero candle scan) is demonstrable.
