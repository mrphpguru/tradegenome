# Dataset Explorer — Dependency Graph (boundary artifact)

> Written **before Phase 2 grows**, per `docs/archive/backfronttest.md`. This is the binding
> dependency boundary for the `app/Domain/Dataset/` context. It is enforced by the
> Phase 4 architectural guard test — a violation fails the build.

## The graph

```
                          ┌──────────────────────────────┐
                          │      Dataset  context        │
                          │   (app/Domain/Dataset/)      │
                          └──────────────────────────────┘
                                       │
   ── MAY DEPEND ON ───────────────────┼───────────────────────────────────
                                       │
        ▸ MarketSession                │   (market-hours / freshness)
        ▸ RegimeClassifier             │   (4D — regime sessions in coverage)
        ▸ Existing MarketData          │   storage MODELS only (read):
          storage models               │     OptionChainCapture
                                       │     OptionChainStrike
                                       │     OptionChainDailyBaseline + MD-3 tables
                                       │
   ── READS (storage, never writes) ───┼───────────────────────────────────
                                       │
        OptionChainCapture · OptionChainStrike · MD-3 baseline/commentary/
        pattern tables  →  via readers (Phase 3) and the coverage scanner (Phase 2)
                                       │
   ── MUST NOT DEPEND ON ──────────────┼───────────────────────────────────
                                       │
        ✗ Analytics        ✗ Replay        ✗ Backtest
        ✗ Validation       ✗ AI            ✗ Research
                                       │
                          (these are CONSUMERS — the arrow points the other way)
```

## Direction of dependency (the rule that matters)

```
   Analytics ─┐
   Replay ────┤
   Backtest ──┼──►  Dataset  ──►  MarketSession · RegimeClassifier · MarketData models
   Validation ┤      (SSOT)
   AI ────────┤
   Research ──┘
```

- **Consumers depend on Dataset. Dataset never depends on a consumer.** This is what makes
  Dataset the single source of truth — it sits *below* every feature that reads market data.
- A dependency from Dataset → {Replay, Backtest, Validation, AI, Research, Analytics} would
  invert the SSOT and create a cycle. **Forbidden.**

## Allowed dependencies, with rationale

| Dependency | Why it's allowed | Used in |
|---|---|---|
| `MarketSession` | Market-hours math for freshness + expected-points (5-min cadence vs EOD) | CoverageScanner (P2) |
| `RegimeClassifier` (4D) | Coverage reports sessions-per-regime → ties data coverage to validation-readiness | CoverageScanner (P2) |
| MarketData storage **models** (`OptionChainCapture`, `OptionChainStrike`, MD-3 tables) | Dataset is the *read facade over* this storage; counting + reading is its whole job | CoverageScanner (P2), Readers (P3) |

> Note: Dataset depends on these storage **models** (the persistence layer), not on the MD-3
> *analytics services* where avoidable. `OiDerivedReader` (P3) is the one allowed exception — it
> may call `OptionChainMigration` to derive OI frames, since that derivation logic is not
> duplicated elsewhere. No other MD-3 service is a dependency.

## Forbidden dependencies, with rationale

| Forbidden | Why |
|---|---|
| `Analytics` | Trader-behavioral analytics is a *peer/consumer* layer, not below Dataset. |
| `Replay`, `Backtest`, `Validation`, `Research` | These **consume** Dataset; depending back = cycle + SSOT inversion. |
| `AI` | The AI layer reads Dataset via the gateway/HTTP API; Dataset knows nothing of it. |

## Enforcement

- **Phase 4 guard test** asserts no class under `app/Domain/Dataset/` imports a consumer
  namespace (`App\Domain\{Analytics,Replay,Backtest,Validation,Research}` / AI), and — the
  inverse — that consumer namespaces reach market data only via `DatasetGateway`, never the raw
  models. Grep-style, mirroring the forbidden-vocabulary guards already in the suite.
- Until Phase 4, this document is the boundary of record. Any PR adding a `use` statement that
  crosses a "must not" edge is a design regression, not a feature.

## Phase 2 constraints recorded (from the owner reply)

1. A dependency graph (this doc) precedes implementation. ✔
2. May depend on: `MarketSession`, `RegimeClassifier`, existing MarketData storage models.
3. Must NOT depend on: Replay, Backtest, Validation, AI, Research (and Analytics).
4. **`CoverageScanner` must be deterministic and testable** — pure function of (storage rows,
   injected clock); no randomness, no hidden `now()`.
5. **Catalog rows are derived artifacts only** — never hand-edited; the `DatasetRegistrar` (fed
   by a scan) is the *only* writer; **storage remains the source of truth**.
6. **`dataset_coverage_segments` is NOT implemented in Phase 2** — gaps live in `metadata_json`;
   Phase 2 stays minimal.
7. After Phase 2: stop and present schema, dependency graph, tests, coverage examples, risks.
