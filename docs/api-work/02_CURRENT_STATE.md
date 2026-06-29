# 02 · Current State (as of 2026-06-28)

What is actually built, what's covered, and the bugs found/fixed today.

---

## What exists

### Stores
- **`market_candles`** (`app/Domain/Dataset/Models/MarketCandle.php`) — OHLCV history.
  Key: `(instrument, granularity, source, contract_expiry, ts)`. `contract_expiry=''`
  for index/spot. Cast: decimals 4dp, `oi`/`volume` integer.
- **`option_chain_captures`** (`app/Domain/MarketData/Models/OptionChainCapture.php`) —
  live option-chain snapshots from the 5-min capture.
- **`datasets`** — catalog/coverage rows, written only by `DatasetRegistrar` (derived).

### The candle pipeline
```
dataset:backfill-history          (BackfillHistoryCommand)
   └─ spawns one SUBPROCESS per window  ← memory-safety
        dataset:ingest-candles      (IngestCandlesCommand)
           └─ CandleIngestor.ingest()        ← the ONLY writer of market_candles
                ├─ SmartApiHistoricalProvider → SmartApiMarketDataProvider
                │     → SmartApiClient.getCandleData()   (Historical Data app key)
                └─ DatasetRegistrar.register() → CoverageScanner.scan()
```

### Providers
- **`SmartApiMarketDataProvider`** — historical candles via `getCandleData`. Logs in
  with the **Historical Data app key** (separate from feeds/trading keys). Memoized jwt,
  retry/backoff on auth + rate-limit.
- **Kotak Neo (sidecar)** — live positions/quotes/option-chain. **No historical candles.**
- **Bhavcopy** — EOD daily (commodity d1 likely sourced here).

### Schedule (`routes/console.php`, gated by `marketdata.capture.enabled`)
- `08:45` `kotak:connect` · `08:50` `feed:ensure` (warm sessions)
- every 5 min `market:capture-chains` (option chains)
- every 15 min `market:snapshot-commentary`
- `23:50` `market:detect-patterns` · `23:58` `capture:completeness`
- `16:00` `forward:refresh-feed` (rolling candle re-pull for active forward tests)

> Note: there is **no general daily candle-sync job yet** — only `forward:refresh-feed`,
> scoped to forward-test instruments. Generalizing this to the WatchSet is the main
> build item (`market:sync-candles`, see `01_DATA_SYNC_ARCHITECTURE.md §6`).

---

## Coverage snapshot (2026-06-28)

| Instrument | Granularity | Rows | Range | Notes |
|---|---|---|---|---|
| NIFTY | d1 | 1,278 | 2021-06 → 2026-06-25 | ✅ |
| NIFTY | **m1** | **453,642** | **2021-06-01 → 2026-06-25** | ✅ hole-checked, 61/61 months full |
| BANKNIFTY | d1 | 1,239 | 2021-06 → 2026-06-25 | ✅ |
| BANKNIFTY | **m1** | **449,446** | **2021-06-28 → 2026-06-25** | ✅ hole-checked (2021-06 partial = boundary, not a hole) |
| CRUDEOIL | d1 | 1,189 | 2021-06 → 2026-06-26 | ✅ (likely bhavcopy) |
| CRUDEOIL | m1 | ~11,475 | 2023-08 → 2026-06 | ⚠️ **mislabeled** — probe data, all stamped `2026-07-20`, spans years |
| NATURALGAS | d1 | 1,314 | 2021-01 → 2026-06-26 | ✅ |
| NATURALGAS | m1 | 0 | — | ❌ none |

m1 verification = monthly bar counts ≈ 375 bars × trading days per month, no LOW months
except the start boundary.

---

## Bugs found & fixed today (2026-06-28)

### 1. CoverageScanner OOM — the resume blocker (FIXED)
`CoverageScanner::scanCandles()` loaded the **entire** candle history into PHP and
mapped every row to a Carbon object. On NIFTY's 418k m1 rows it **OOM'd at 512 MB →
exit 255**, silently aborting the post-ingest catalog refresh. That's why NIFTY m1 was
frozen at its last run date and **could not be extended at all** (BANKNIFTY at 88k was
under the threshold, so it kept working).

**Fix:** rewrote `scanCandles` to aggregate in **SQL** (`COUNT/MIN/MAX` + a per-day
`GROUP BY`). Peak memory **512 MB → 46 MB**. Added `candleGaps()` for the
date⇒count form. All 6 coverage tests pass.

### 2. Backfill not resumable (FIXED)
Added `--resume` to `dataset:backfill-history`: fetches only the windows **outside**
the stored `[min,max]` coverage (fills both ends, skips the dense core) and **prints
every empty window** (`∅ no data: …`) so gaps are visible, never silent. Interrupt-safe.
Caveat: `--resume` extends *ends* only; interior holes need a full (non-resume) pass.

### 3. Commodity m1 mislabeling (IDENTIFIED, not yet fixed)
SmartAPI returns a **continuous multi-year series** under the front-month FUTCOM token,
but `CandleIngestor` stamps every bar with the single **resolved contract's expiry**.
Result: 2023→2026 crude bars all labeled `contract_expiry=2026-07-20`. **Fix pending** —
`--continuous` mode stamping `'front'` vs `--contract` mode stamping the real expiry
(see `01_DATA_SYNC_ARCHITECTURE.md §5`).

---

## Hard constraint discovered: no retroactive per-expiry for commodities

Angel's scrip master is a **current snapshot**. Only **6 FUTCOM contracts per
commodity** exist in it (Jun→Nov 2026). All 2021–2025 contracts have dropped off and
Angel exposes **no historical/expired-contract endpoint**. → Retroactive 5-year
expiry-wise commodity data is **impossible from SmartAPI**; it needs a licensed vendor.
The continuous series (one front token, ~3y+ confirmed) is the achievable depth today.
