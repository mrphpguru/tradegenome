# Dataset Explorer — Phase 5 Candle Storage

> Source: `docs/archive/backfronttest.md` (owner reply). **STATUS: SHIPPED & live-verified 2026-06-13**
> (the sections below were the design review; the achievement is recorded at the top).
> Companion to `DATASET_EXPLORER_DESIGN.md` / `_ROADMAP.md` / `_DEPENDENCY_GRAPH.md`.
> Focus: **MCX commodities · NIFTY-family indices · option-backtesting requirements.**

## ✅ Achievement (what shipped)

Built behind the existing `DatasetGateway` seam — **no consumer rework**; `read(candle)` is
now real. 11 small commits (`24320ad`…`830e87c`), **51 Dataset tests green**, all live-verified.

**Core pipeline**
- `market_candles` — canonical OHLCV store, append-only, never purged; identity mirrors
  `DatasetId`; `contract_expiry` dimension (`''`=spot, `'front'`=continuous, else the contract).
- `CandleReader` — boring projection → `Bar[]`, filtered by granularity / source / contract.
- `SmartApiHistoricalProvider` — fetch + normalize, wrapping the MFE-2 provider's historical-key
  login. SmartAPI **Historical access confirmed** (the "Invalid API Key" wall was a probe bug:
  the candle call's `X-PrivateKey` must match the login app key).
- `CandleIngestor` (single writer) + `dataset:ingest-candles` — idempotent upsert + catalog refresh.
- `CoverageScanner` candle branch — real bar-count completeness (vs the per_capture heuristic).

**MCX made first-class** (owner priority)
- Candles live on the dated **FUTCOM** contract; the `COMDTY`/continuous token has no history.
- `--front-month` resolves the **active** contract by *data recency* — nearest-expiry rolls off
  early on MCX (CRUDEOIL's JUN data ended a month before its expiry).
- `contractExpiry` pins one contract on read (no interleaving).
- **Continuous front-month** series (`contractExpiry='front'`, owner chose front-month roll):
  per timestamp, the nearest-expiry contract that still has data → real prices, natural roll.
- `dataset:backfill-futures {underlying} --months=N` — loops all listed contracts + builds
  continuous; each fetch **chunked** under SmartAPI per-interval caps (m1≈30d…d1≈2000d).
- **Long-backfill resilience:** re-login on jwt expiry; backoff on rate-limit (429/403).
- **Exchange normalization:** centralized on `Segment::fromExchange()`/`sessionKey()` (incl. CDS
  09:00–17:00); unknown exchange is rejected, never silently mapped to NSE hours.

**Verified live:** NIFTY/RELIANCE daily 100% fresh; CRUDEOIL 6 contracts → 128 continuous bars.

**Deferred (designed, not blocking):** option-*price* candles (needs an expired-options vendor);
deep multi-year depth (bounded by listed contracts → run backfill periodically); optional
roll-offset knob; candle-driven historical regime in `RegimeClassifier`.

---

_The design review that produced the above follows._

## 0. Premise

Phases 1–4 made `DatasetGateway` the enforced single source of truth over *existing* storage
(option-chain / OI / future). Phase 5 adds the **one missing store — historical candles — so
`read(candle)` becomes real**, slotting in behind the same seam with **zero consumer rework**
(the guard already forbids consumers from touching storage; they only see `DatasetKind::Candle`
appear). Candles are the gate for *price* backtesting and the MD-4 chart in replay.

What already exists (MFE-2): a `MarketDataProvider` interface with `SmartApiMarketDataProvider`
(on-demand `getCandleData`, **fetch-but-don't-store**) and `FakeMarketDataProvider`, switched by
`config('marketdata.candle.provider')`. **Phase 5 turns that on-demand fetch into a caching
ingest** and exposes the cache as a dataset.

---

## 1. Candle storage architecture

One canonical table, `market_candles` — append-only, **never purged** (historical data is a
strategic asset). It holds raw exchange bars; it does not interpret them.

```
market_candles
  id
  instrument     (e.g. NIFTY, CRUDEOIL)         ── DatasetId.instrument
  segment        (nse_fo | bse_fo | mcx_fo)
  source         (smartapi_historical | …)       ── DatasetId.source
  granularity    (m1 | m5 | m15 | d1)             ── DatasetId.granularity
  contract_expiry (date, nullable)               ── null for index spot; set for a futures contract
  ts             (UTC, indexed)
  open high low close
  volume  oi (nullable)
  UNIQUE(instrument, granularity, source, contract_expiry, ts)   -- idempotent ingest
  INDEX(instrument, granularity, ts)                             -- the read path
```

Design points:
- **Identity aligns with `DatasetId`** (kind=candle), so a candle dataset registers in the
  catalog exactly like the others. `contract_expiry` is the new dimension that lets one
  instrument hold many futures contracts (see §5).
- **Global** (no `user_id`), like all market data.
- **Written only by the ingest provider** — mirrors the rule that catalog rows are written only
  by the registrar. Reads go through `CandleReader → DatasetGateway`.
- **Partitioning** by `instrument` (or monthly `ts` range) is a scale lever, not needed at the
  sizing in §6 — note for later, don't pre-optimise.

## 2. SmartAPI historical ingest

- A new `SmartApiHistoricalProvider implements DatasetProvider` (the Phase-1 ingest seam) that
  **wraps the existing MFE-2 `SmartApiMarketDataProvider`** and *persists* each fetched bar into
  `market_candles` via an idempotent upsert on the unique key. On-demand fetch → caching ingest.
- **Auth:** the global Historical-Data app session (`config('brokerfeed.smartapi.historical_api_key')`),
  not per-user — already how MFE-2 logs in.
- **Token resolution:** instrument → SmartAPI `symboltoken` via `instrument_master` (exists). For
  futures, resolve the specific contract token per `contract_expiry`.
- **API constraints (must design around):** `getCandleData` caps the date range per request by
  interval (e.g. ~per-month/quarter for fine intervals) and is rate-limited (~3 req/s). Ingest
  therefore **chunks** by (contract, granularity, date-range) and backs off — a backfill job, not
  a request-time call.
- **Command (design):** `dataset:ingest-candles {instrument} {from} {to} {granularity}` →
  resolves contracts in range, fetches, upserts, then triggers `dataset:scan` so the catalog
  reflects the new coverage.
- **Gate:** until the Historical-Data key is provisioned, the provider stays `fake`/null →
  candle datasets read empty; **no code path changes when the key lands** (same MFE-2 gate).

## 3. CandleReader

- `CandleReader implements DatasetReader`, `kind() = Candle`. `read(query)` → `market_candles`
  filtered by instrument / source / granularity / window (+ optional `contract_expiry`) →
  `Bar[]`, ordered by `ts`, gaps in series meta.
- **A boring reader** (Reader Rule): pure projection of stored bars. No adjustment, no roll, no
  indicators. One-line registration into the gateway reader map — `read(candle)` simply starts
  working; no consumer changes.

## 4. Coverage implications

- `CoverageScanner` gains a **candle branch** where completeness is a *real bar-count* ratio
  (unlike `per_capture`'s density heuristic): `expected = bars_per_session(granularity) ×
  observed_sessions`, `actual = count(market_candles)`. Fixed cadence makes this exact.
- **Sessions are defined by the data itself** (days with ≥1 bar), still sidestepping the missing
  holiday calendar — and exchange historical implicitly excludes holidays, so it's cleaner than
  the live path.
- **Resolves the Phase-2 "regime is live-only" risk.** With historical candle OHLC, regime can be
  classified *historically* (not just from live kotak captures) — unlocking regime-conditioned
  validation over the full archive. (A `RegimeClassifier` source-switch is a follow-on, not
  Phase 5 itself.)
- `DatasetPrecondition` / `has(candle, …)` becomes meaningful → price backtests gate on real
  candle coverage.

## 5. Continuous-futures strategy (the key open decision)

Indices (NIFTY family) have a continuous **spot** series — no expiry, simplest. **MCX commodities
(CRUDEOIL, NATURALGAS) are futures-only** — every contract expires monthly, so a multi-month
backtest needs a *stitched* series. Three policies:

| Policy | What it does | Good for | Cost |
|---|---|---|---|
| **Front-month roll** | Use near contract, roll at (or N days before) expiry | Realistic traded prices | Price gaps at each roll |
| **Back-adjusted (continuous)** | Shift history to remove roll gaps | Indicator/return continuity | Absolute prices become synthetic |
| **Ratio-adjusted** | Multiplicative version of the above | Long-horizon % studies | Same synthetic-level caveat |

**Recommendation (keeps readers boring):**
- Store **raw per-contract candles** as truth (`contract_expiry` set). `CandleReader` returns
  raw bars — it never stitches.
- Produce a **continuous series as a separate dataset** (e.g. `source = continuous_front` or a
  `roll_policy` dimension), **materialised at ingest** with an explicit roll rule — *not* computed
  in the reader. Stitching is a derivation/ingest concern, so the data layer stays free of that
  business logic.
- **NIFTY family:** default to the **spot index** candle series for backtests (no roll); offer
  the continuous front-future as an alternative dataset. **MCX:** continuous front-month is
  mandatory (no spot).
- This is the same open decision flagged in `marketdataarchitecture.md`; record front-month +
  configurable roll-offset as the **recommended default**, back-adjusted as opt-in.

## 6. Storage sizing estimates

Assumptions: ~250 trading days/yr. NSE/BSE session 375 min; MCX session 870 min (09:00–23:30).
Granularities stored: 1m / 5m / 15m / 1d.

**Per instrument-year (underlyings):**

| Segment | 1m | 5m | 15m | 1d | ≈ total/yr |
|---|---|---|---|---|---|
| NSE/BSE (375 min) | 93,750 | 18,750 | 6,250 | 250 | **≈ 119k** |
| MCX (870 min) | 217,500 | 43,500 | 14,500 | 250 | **≈ 276k** |

**Watch set (underlyings only):** NIFTY, BANKNIFTY, FINNIFTY, SENSEX (≈4 NSE-like) + CRUDEOIL,
NATURALGAS (2 MCX) → `4×119k + 2×276k ≈ 1.03M bars/yr`. **3 years ≈ 3.1M rows ≈ ~370 MB** with
indexes (~60–80 B/row). **Trivial for MySQL** — no partitioning needed at this scale.

**Option candles are the explosion — and largely blocked.** Per-strike option bars for one near
expiry at 5m: `~50 strikes × 2 (CE/PE) × 75 bars/day × 250 ≈ 1.9M bars / instrument / year` for a
*single* expiry and granularity → tens of millions across expiries/underlyings (GB-scale).
Moreover, **MFE-2 found SmartAPI does not reliably serve *expired*-option historical candles** —
so option-price backtesting is **data-blocked, not just storage-heavy**.

> **Recommendation:** Phase 5 stores **underlying** candles (indices + commodity futures) only.
> Option-level backtesting uses the **existing OI warehouse** (`option_chain` snapshots, 5-min)
> for *OI-structure* strategies. True **option-price** backtesting is deferred pending a
> historical options-data vendor.

## 7. Replay compatibility

- `CandleReader` makes `candle` a gateway-readable kind, so `ReplayFrameStream` **merges candles
  into replay frames automatically** — no replay-side change (the design's whole point).
- **Timestamp alignment:** 5m candles align 1:1 with 5m kotak option-chain captures → clean
  merge. Finer candles (1m) produce frames where the chain/OI is present only every 5m (the dumb
  merge leaves the off-beat kinds null — correct, never fabricated).
- Unlocks the convergence surface: MD-4 `lightweight-charts` candle chart + MD-3 OI panels on one
  replay timeline.

## 8. Backtest compatibility

- `has(candle, instrument, window, source)` + `DatasetPrecondition` → **price-strategy backtests
  become runnable and gated** (refuse on thin candle coverage; no garbage equity curves).
- The backtest engine consumes candles **via the gateway** (SSOT) through the `MarketDataProvider`/
  `DatasetProvider` seam that already exists — **no engine rework** when candles land.
- **Determinism:** `market_candles` append-only + immutable history → reproducible runs (pairs
  with the deterministic-clock seed).
- **Option strategies:** OI-structure backtests runnable now (option_chain dataset); option-price
  strategies blocked on §6 vendor.
- §5 continuous-futures decision is the prerequisite for multi-month MCX/futures backtests.

---

## Reconciliation & recommended sequencing (when Phase 5 is built)

1. `market_candles` + `CandleReader` + CoverageScanner candle branch (slots into the context;
   `read(candle)` real but empty until ingest).
2. `SmartApiHistoricalProvider` ingest + `dataset:ingest-candles` (unblocks once the
   Historical-Data key is provisioned — the standing gate).
3. Continuous-futures derivation as a **separate dataset** (front-month default, back-adjust
   opt-in) — the §5 decision.
4. **Blocked:** option-price candles pending a vendor (§6); OI-structure backtests fill the gap
   meanwhile.

**Two standing open decisions** (both pre-existing in `marketdataarchitecture.md`):
the **roll policy** for continuous futures, and the **options historical-data vendor**.

> Design review only — **no code, no migrations, no implementation.** The deliverable is the
> shape of the candle store and the confirmation that it lands behind the existing seam with no
> consumer or guard changes.
