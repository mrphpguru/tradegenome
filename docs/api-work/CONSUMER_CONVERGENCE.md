# Consumer Convergence — the roadmap to one canonical read door

> **Phase: Consumer Convergence (stabilization), not Platform Redesign.** The platform
> architecture is **stable** (validated across V0–V3). Findings #2/#3 are *consumer
> divergence + performance opportunities*, not platform failure. The work now is to bring
> every market-data consumer onto the single canonical read door — never to redesign the
> platform underneath them.
>
> **Standing rule:** do not redesign the platform unless *multiple independent validation
> cycles* demonstrate a platform limitation. Consumer defects are solved by converging the
> consumer onto the platform.

## The canonical read door

```
            ┌──────────────────────────┐
 consumers ─►   MarketDataRepository    │  ← the ONE door (Consumption layer)
            └────────────┬─────────────┘
                         │ delegates (internal)
            ┌────────────▼─────────────┐
            │      DatasetGateway       │  ← SSOT engine (now an implementation detail)
            └────────────┬─────────────┘
                CandleReader → market_candles
```

**Target state:** no consumer injects `DatasetGateway`, `MarketDataProvider`, or
`MarketCandle` directly. Every historical-candle read goes `Instrument → MarketDataRepository`.
`DatasetGateway` becomes an internal engine of the repository, not a consumer-facing API.

Three read paths exist today:
- **Path A — `DatasetGateway`** (SSOT seam): ~1 step from canonical — swap to `MarketDataRepository`.
- **Path B — `MarketDataProvider`** (on-demand SmartAPI): bypass — splits into *historical* (must
  converge to the warehouse) and *live/real-time* (a separate lane, see below).
- **Path C — raw `MarketCandle::`**: bypasses even the gateway — swap to `MarketDataRepository`.

---

## Candle consumers (convergence targets)

| Consumer | Current read path | Canonical read path | Status | Priority | Remaining work |
|---|---|---|---|---|---|
| `ComputeExecutionExcursionAction` (MFE/MAE) | `MarketDataRepository` | `MarketDataRepository` | ✅ **DONE 2026-06-29** | — | Reads warehouse via `InstrumentRegistry::primaryForUnderlying` → repo; on-demand `MarketDataProvider` dependency removed. Validated on real NIFTY exec (MFE 45.45 / MAE −172.75, manually verified). Un-onboarded symbols (dated futures/options) → null (retryable on onboarding). |
| `LabBacktestService` (backtest, the canonical pipeline) | `MarketDataRepository` | `MarketDataRepository` | ✅ **DONE 2026-06-29** | — | Resolves scope symbol → `Instrument` (`primaryForUnderlying`) → repo; removed `DatasetGateway` dep + hardcoded `MCX_FUTURES`. Real-data validated (#12 NIFTY: 6,375 bars, 33 trades, unchanged). |
| `ReplayFrameStream` | **A** — `DatasetGateway`, **multi-kind** | n/a (platform reader) | ⛔ **Reclassified** | — | NOT a candle consumer: a generic multi-kind merge (candle+option_chain+future+tick) and a *peer* of the repository at the gateway layer. **No product caller.** Converging to the candle-only repo would break multi-kind / need new architecture — leave on the gateway; revisit only if a multi-kind repository is ever justified. |
| `ForwardTestAdvancer` (forward test) | `MarketDataRepository` | `MarketDataRepository` | ✅ **DONE 2026-06-29** | — | Candle read converged (resolve `Instrument` → repo; removed `DatasetGateway` + `MCX_FUTURES`). Evaluator-selection duplication (Finding #1 · B1) left for Solution B — out of scope for the *read-path* convergence. |
| `TradeInspectorAssembler` (trade inspector) | `MarketDataRepository` | `MarketDataRepository` | ✅ **DONE 2026-06-29** | — | Converged (resolve `Instrument` → repo; removed `DatasetGateway` + `MCX_FUTURES`). |
| `PriceTerminal` (chart UI) | **B** — `MarketDataProvider` on-demand | `MarketDataRepository` for history | ❌ Bypass | MED | Read stored candles for historical ranges; keep live provider only for the live edge. |
| `CandleBrowser` (chart UI) | **C** — raw `MarketCandle::` | `MarketDataRepository` | ❌ Bypass | MED | Swap raw model query → repo. |
| `strategy:simulate` CLI | **A** + legacy evaluator | `MarketDataRepository` via `LabBacktestService` | ❌ Bypass (Finding #1 · B2) | MED | Delegate to the canonical service (same as `strategy:backtest`). |
| `strategy:evaluate` CLI | **A** + legacy evaluator | via `LabBacktestService` | ❌ Bypass (Finding #1 · B3) | MED | Delegate. |
| `strategy:signals` CLI | **A** + legacy evaluator | via `LabBacktestService`/signal facade | ❌ Bypass (Finding #1 · B4) | LOW | Diagnostic; delegate or route through a signal facade. |
| `CallScoringService` | **A** — `DatasetGateway` | `MarketDataRepository` | 🟡 Partial | LOW | Swap. |
| `StrategyCoverageProbe` / `DatasetPrecondition` | **A** — `DatasetGateway` coverage | `MarketDataRepository::coverage()` | 🟡 Partial | LOW | Swap to the repo coverage facade. |

---

## Live / real-time consumers — separate lane (NOT historical-warehouse targets)

These read **live/current** market state (quotes, current-day candles, depth), not historical
bars. The historical warehouse cannot serve them. They are a *different* canonical concern.

`CockpitQuoteAssembler`, `MarketStateEngine`, `MarketClock`, `FuturesCurveAssembler`,
`Liquidity*` (`LiquidityEngine`, `LiquidityChartController`), `OpportunityEngine`.

**Open design question (defer until a consumer forces it):** should `MarketDataRepository` grow a
**live** method (`quote()` / `ltp()`) and become the single door for *both* history and live (the
Amazon-catalogue ideal), or is there a distinct `LiveMarketData` door? Recommend the former when the
first live consumer is converged — but **do not build it speculatively** (no multi-cycle evidence yet).

---

## Option-chain consumers — separate warehouse, separate door (future)

These read `option_chain_captures` (a different canonical store), via `OptionChainReader` (gateway)
or directly: `OptionChainAnalytics`, `OptionChainHistory`, `OptionChainMigration`,
`IntelligenceScorecard`, `RegimeClassifier`, `CaptureHealth`, `DetectPatternsCommand`, MSC services.

Convergence here means an **option-chain read door** (or an `OptionChainRepository` peer to
`MarketDataRepository`). **Out of scope for candle convergence**; tracked here so it isn't forgotten.

---

## Completed migrations (log)

- **2026-06-29 · MFE/MAE** (`ComputeExecutionExcursionAction`). On-demand `MarketDataProvider`
  → canonical `MarketDataRepository` (warehouse, by `Instrument`). Added
  `InstrumentRegistry::primaryForUnderlying` (symbol→canonical instrument) + a Bar→Candle adapter;
  **removed the live-provider dependency from MFE/MAE** (one fewer read path → complexity down).
  Behaviour preserved (graceful null when no data/instrument; idempotent). Real-data validated
  (NIFTY 2026-06-23: MFE 45.45 / MAE −172.75, manually checked vs warehouse high/low). 87 Execution
  + Identity tests green. **Remaining bypass introduced: none.** *Note:* execution timestamps are
  assumed to share the warehouse's local convention; a canonical-UTC normalization (D7) is a future
  cross-cutting item, not MFE/MAE-specific.

- **2026-06-29 · LabBacktestService** (backtest, the canonical pipeline). `DatasetGateway` by
  symbol string → `MarketDataRepository` by canonical `Instrument` (`primaryForUnderlying`).
  Removed the `DatasetGateway` dependency and the hardcoded `MCX_FUTURES` const (contract
  resolution now owned by the repository/identity). Added a shared test helper
  `SeedsCanonicalInstrument` and converged 6 backtest tests onto it. 111 Validation+Lab tests
  green; real-data unchanged (#12 NIFTY 6,375 bars / 33 trades). Complexity down (one read path,
  no per-symbol const).

- **2026-06-29 · ForwardTestAdvancer + TradeInspectorAssembler** (read-path convergence). Both
  `candlePoints`/`loadCandles` moved from `DatasetGateway` (by string + `MCX_FUTURES`) to
  `MarketDataRepository` by canonical `Instrument`; removed two more `MCX_FUTURES` consts. Forward's
  evaluator-selection duplication is tracked separately (Finding #1 · B1). 55 Validation tests green.
- **2026-06-29 · ReplayFrameStream — reclassified, not migrated.** Multi-kind platform reader with no
  product caller; converging to the candle-only repository would require new architecture → skipped
  per the stop-rule.

## Recommended convergence sequence

1. ~~**MFE/MAE → warehouse**~~ ✅ **DONE** (2026-06-29) — Finding #2 closed.
2. ~~**`LabBacktestService` → repo**~~ ✅ **DONE** (2026-06-29) — most-used consumer; reference migration.
3. ~~**Forward · TradeInspector**~~ ✅ **DONE** (2026-06-29). *(Replay = `ReplayFrameStream`, reclassified as multi-kind platform reader — not a candle consumer.)*
4. **Chart UIs** (`PriceTerminal`, `CandleBrowser`) (MED) — visible, self-contained.
5. **Strategy CLIs** (`simulate`/`evaluate`/`signals`) (MED-LOW) — fold onto `LabBacktestService` (also resolves Finding #1 · B2–B4).
6. **CallScoring · CoverageProbe** (LOW) — mop-up.
7. *(Performance, Finding #3)* — optimize the read path **after** consumers converge (per directive: "optimize performance only after consumers converge"). A converged single door is the right place to add chunked/streamed reads once, for everyone.
8. *(Expansion)* — **Gold onboarding** proceeds in parallel using the existing platform (config + backfill); it needs no convergence work.

## Definition of done (per consumer)

- Injects `MarketDataRepository` only — no `DatasetGateway` / `MarketDataProvider` / `MarketCandle`.
- Addresses data by canonical `Instrument`, not a broker symbol string.
- Behaviour unchanged (regression green) — convergence is additive, never a rewrite.

## Definition of done (phase)

The Candle-consumers table is all ✅, `DatasetGateway` has no consumer-level injections, and the
live-lane / option-chain doors have an agreed design (built only when a consumer needs them).
