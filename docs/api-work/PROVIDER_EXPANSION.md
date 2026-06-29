# Provider Expansion — proving provider-independence

> Sprint goal: prove the acquisition platform supports multiple providers without architectural
> changes. **Result: proven.** Adding a provider is a registry entry + a `watch_set` row — the
> sync engine (`CandleSyncService`) is never touched.

## The provider plane

```
   watch_set.provider ──► CandleAcquisitionRegistry ──► CandleAcquisition (port)
                                                          ├─ SmartApiCandleAcquisition  (API)
                                                          └─ CsvCandleAcquisition        (file)
                                                                    │ Bar[]
                                                                    ▼
                                                          CandleWriter  ──► market_candles
                                                          (one canonical writer, idempotent,
                                                           stamps instrument_id, precise counts)
```

- **`CandleAcquisition`** — the provider port: `provider()`, `supports()`, `acquire(instrument, granularity, window)`.
- **`CandleAcquisitionRegistry`** — resolves the adapter by `watch_set.provider`. The engine asks the
  registry; it never names a provider.
- **`CandleWriter`** — the single canonical storage path. Every provider fetches/normalizes to `Bar[]`
  and hands them here; storage concerns (keys, instrument_id, segment, catalog) live in one place.

## What ships

| Provider | Kind | Status |
|---|---|---|
| SmartAPI (`smartapi`) | API historical OHLCV | ✅ (Milestone A) |
| CSV (`csv`) | file (`{INSTRUMENT}_{tf}.csv`) | ✅ **new** — proves a non-API source plugs in |

## Proof: adding a provider changes no orchestration

- `CsvCandleAcquisition` was added as a class + one line in the registry binding + a `watch_set`
  row with `provider='csv'`. **`CandleSyncService` (the engine) was not modified.**
- Test `CsvProviderTest::test_unchanged_engine_drives_the_csv_provider` registers only the CSV
  adapter and runs the real engine end-to-end: candles land under `source='csv'`, the checkpoint
  advances, a `sync_run` is recorded. The same checkpoints/runs/gap machinery works identically.

## Finding — Bhavcopy is not a candle provider (architectural decision for the PO)

The CTO roadmap listed a **Bhavcopy** provider (priority 3). On inspection, **`BhavcopyRow` carries
only `close` + `oi` + `volume` — no open/high/low.** Bhavcopy is an **EOD close/OI** source, which is
exactly why it already feeds the **option-chain / OI warehouse** (`option_chain_captures`), not candles.

Forcing it as a *candle* provider would write **degenerate OHLC** (`open=high=low=close`), which would
mislead any consumer that reads intraday range (backtests, MFE/MAE). That's worse than not having it.

**Recommendation:** Bhavcopy **stays the OI/close EOD provider** (option-chain warehouse); it is **not**
onboarded as a candle provider. Real d1 OHLC comes from SmartAPI (which has it) or a licensed vendor.
This is itself a win for the abstraction: the platform cleanly distinguishes *candle providers* from
*OI providers* — provider-independence does not mean every provider serves every data shape.

> If the PO still wants close-only d1 bars from Bhavcopy, a `BhavcopyCandleAcquisition` writing
> `o=h=l=c=close` under `source='bhavcopy'` is ~1 day on top of `CandleWriter` — but flagged as
> close-only. Awaiting that decision rather than polluting the candle store speculatively.

## Capability routing (CTO refinement) — verdict: DEFER (documented), post-Market-Expansion

The CTO asked the registry to evolve from *provider routing* to *capability routing* — providers
declaring capabilities (Historical Candles · Live Quotes · Open Interest · Option Chain · Instrument
Master · Trading Calendar · Corporate Actions) and consumers requesting capabilities, not providers.

**Assessment:** the current `CandleAcquisitionRegistry` *already is* capability routing for the
**Historical Candles** capability (consumers/engine ask it; it resolves an adapter). But the other
capabilities are served by providers in **different bounded contexts** with different interfaces:
- Live Quotes → `MarketDataProvider` / `SmartApiMarketDataProvider` (MarketData context)
- Option Chain / OI → `OptionChainCaptureService`, Bhavcopy (capture context)
- Instrument Master → `ScripMasterImporter` / `*ScripMasterSource`
- Trading Calendar → `TradingCalendar` (internal)

Unifying all of these under one `ProviderCapability` enum + capability registry is a **significant
cross-context refactor** (touching BrokerFeed, MarketData, Dataset). Per the CTO rule ("if it requires
significant redesign, document it and defer until after Market Expansion") → **deferred**. Building the
machinery now would also be speculative (no consumer requests cross-capability routing yet).

**Target design (when built):** a `ProviderCapability` enum; each provider declares
`capabilities(): ProviderCapability[]`; a `ProviderCapabilityRegistry` maps capability → provider(s)
with priority; consumers call `registry.for(Capability::HistoricalCandles, segment)`. The existing
candle registry becomes the Historical-Candles facet. Scheduled **after Market Expansion**.

## Capabilities gained
- TradeGenome can now **ingest market data from a non-broker source (CSV) with no code change to the
  engine** — the foundation for Yahoo/Polygon/TwelveData/vendor feeds (each = one adapter).
- There is **one canonical write path** (`CandleWriter`) for every provider — consistent storage,
  provenance, and accounting regardless of source.

## Note / deferred
- `SmartApiCandleAcquisition` still uses the legacy `CandleIngestor` writer (InstrumentMaster-derived
  contract labels) rather than `CandleWriter`, to preserve the existing commodity-continuous keys
  until the P2 `'front'` relabel. Unifying SmartAPI onto `CandleWriter` is a P2 follow-up — not a
  blocker for provider-independence (already proven via CSV).
