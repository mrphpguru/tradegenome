# 07 · Final Market Data Architecture Gate

> **Date:** 2026-08-02 · **Status:** REVIEW ONLY — no migrations, no backfills, no production change,
> no modification to option-chain capture.
> **Question:** is the frozen model sufficient for *arbitrary future research*, or does some strategy
> require a **new market-data architecture** rather than a new calculation?
>
> **Governing invariant under test:**
> *"A new strategy idea may require a new calculation, indicator, model, feature or engine, but it
> must not require a new market-data architecture."*
>
> All volumes measured read-only against production 2026-08-02. Companion to
> `06_OPTION_CHAIN_CANONICAL_IDENTITY_REVIEW.md`.

---

## 0 · Measured baseline

| Fact | Measured |
|---|---:|
| `option_chain_strikes` | 19,841,252 rows · 2,313 MB · **122 B/row** (91 data + 31 index) |
| `option_chain_captures` | 108,037 rows · 36 trading days (2026-06-12 → 07-31) |
| **Strike rows / trading day (last 5 sessions)** | **1,097,187 – 1,172,876 · mean ≈ 1.147 M** |
| `market_candles` | 101,187 rows · m1 only since **2026-07-08** · `instrument_id` 64% NULL |
| `instruments` | 31 (2 index, 27 future, 2 retired) · **0 options** |
| `instrument_bars` / `instrument_quotes` / `observations` | exist, **0 rows** |
| Disk (`/`, holds `/var/lib/mysql`) | 38 G total · **19 G available** |

**Tables specified by the frozen schema that do not exist in production:**
`instrument_settlements` · `corporate_actions` · `instrument_depth` · `reference_series` ·
`session_schedules` / `trading_days` (a differently-shaped `trading_calendar` exists instead).

**Built but dormant:** Slice-01 futures acquisition (`InstrumentBarSync`, `InstrumentQuotePoll`,
`FrontMonthResolver`) — gated off, so **zero per-expiry futures bars or quotes exist.**

---

## 1 · Workload stress test

Format: **question → canonical instruments → primitive facts → physical source → time alignment →
as-of/roll → provenance → query**. Verdict per workload.

### 1.1 · Single-asset-class workloads

| # | Workload | Canonical instruments | Primitive facts | Physical source | As-of / roll | Verdict |
|---|---|---|---|---|---|---|
| 1 | **Spot/index only** — NIFTY m15 mean-reversion | `NIFTY` `kind=index` | OHLCV m1 | `market_candles` → `instrument_bars` | none needed | **Model OK.** Data: m1 from 07-08 only |
| 2 | **Equity only** — RELIANCE gap-fill | `RELIANCE-EQ` `kind=equity` | OHLCV, **corporate actions** | — | split/bonus adjust on read | **MODEL GAP** — no asset, no `corporate_actions` table |
| 3 | **Futures only** — CRUDEOIL breakout on the front contract | `MCX:CRUDEOIL:FUT:<date>` ×N | OHLCV + OI | `instrument_bars` + `instrument_quotes` | `FrontMonthResolver(as_of)` | **Model OK.** Data: none — Slice-01 dormant |
| 4 | **Options only** — short-straddle decay | ~2 option instruments/strike | LTP, OI, volume | `option_chain_strikes` | expiry is instrument identity | **Model OK** after review-06 migration |

### 1.2 · Combination workloads

| # | Workload | Instruments | Facts | Alignment | Verdict |
|---|---|---|---|---|---|
| 5 | **Spot + future** — basis/carry | index + dated FUT | both closes, same instant | join on `ts_utc` | **Model OK.** Data pending Slice-01 |
| 6 | **Spot + options** — index vs chain skew | index + CE/PE legs | spot LTP, leg LTP/OI | `captures.captured_at` ↔ bar `ts_utc`, both UTC | **Model OK.** `spot_ref` already stamped (MF-15) |
| 7 | **Futures + options** — synthetic vs actual future | dated FUT + legs | FUT LTP/OI, leg LTP | same | **Model OK.** `future_ref`/`future_oi` present as compat |
| 8 | **Spot + future + options** — full surface | index + FUT + legs | all three | one UTC timebase | **Model OK** — this is why F2 mattered |
| 9 | **Front/next/far futures** — calendar spread | 3 dated FUTs | OHLCV + OI each | `FrontMonthResolver(product, as_of)` | **Model OK** (MS-2 honoured). Data pending |
| 10 | **Historical contract rollover** | all dated FUTs of a product | bars + expiry dates | roll rule applied on read | **Model OK** — `continuous_future` correctly retired to a derived projection |
| 11 | **Futures basis** (5) + **term structure** (9) | dated FUT ladder | closes by expiry at T | as-of expiry ladder | **Model OK.** Data pending |
| 12 | **Per-expiry OI** | dated FUT | OI per contract | `instrument_quotes.open_interest` | **Model OK.** Today OI exists *only* for the front contract, on the chain row (defect C3) |

### 1.3 · Option-specific workloads

| # | Workload | Verdict | Note |
|---|---|---|---|
| 13 | **Per-strike option history** — 24000 CE OI all week | **Model OK after review-06** | Needs `ce_/pe_instrument_id` + index. Impossible today without string matching |
| 14 | **Complete historical chain reconstruction at T** | **SUPPORTED NOW** | `capture_id → strikes` — the cross-section is already the right shape |
| 15 | **Option OI change / migration** | **SUPPORTED NOW** | `OiMigrationProjector` ships; ΔOI derived across captures |
| 16 | **IV / skew / Greeks** | **SUPPORTED NOW (derived)** | `OptionGreeksCalculator` solves IV from `ce_ltp`/`pe_ltp` + strike + expiry + spot/future ref. **Caveat:** `risk_free_rate` is a config *scalar* (0.065), not a time series — historical IV silently uses today's rate. Minor, additive fix |
| 17 | **Max pain / PCR / walls** | **SUPPORTED NOW** | Pure derivations over stored OI. Correctly *not* stored |
| 18 | **Per-leg bid/ask spread, liquidity, slippage modelling** | **FAILING TO COLLECT** | `option_chain_strikes` has no bid/ask. SmartAPI already returns it and `foldStrikes()` discards it. **Non-backfillable** → Conclusion C |

### 1.4 · Context, cross-market, and lifecycle workloads

| # | Workload | Verdict | Note |
|---|---|---|---|
| 19 | **VIX-conditioned strategy** | **AFTER COLLECTION** | INDIAVIX is an ordinary `kind=index` instrument. 1,485 m1 rows since 07-28 |
| 20 | **Breadth-conditioned** | **AFTER COLLECTION** | `index_breadth_snapshots` = 216 rows. Model treats breadth as genuinely non-instrument — correct |
| 21 | **Commodities without cash index** (NATURALGAS) | **SUPPORTED — sparsity is normal** | No spot row exists and none is implied. Exactly the model's design intent |
| 22 | **Single-stock F&O** | **MODEL GAP (small)** | 5 underlyings capturing with no asset/product/instrument. Additive, not architectural |
| 23 | **Multi-timeframe** (m1 + m15 + d1) | **Model OK; implementation drift** | m1 is SSOT and higher TFs should derive — but `market_candles` holds hand-maintained m5/m15/h1/h4 fragments (NIFTY m15 stops 07-21 while m1 continues). The frozen schema names this exact defect |
| 24 | **Cross-market** (NIFTY vs CRUDEOIL) | **Model OK** | One timebase, one identity plane, `market_group` on venue |
| 25 | **Cross-venue asset** (MCX GOLD vs COMEX GC) | **Model OK** | Asset is global; the venue-local unique key was already fixed. Data: no global venue onboarded |
| 26 | **Forex / crypto** | **Model OK** | `venues.kind ∈ exchange\|otc\|vendor`, `is_continuous` schedules. D12 correctly retired `forex_candles`; TwelveData client retained |
| 27 | **Expired instruments** | **SUPPORTED** | Review-06 proved canonical identity is 100% reconstructable independent of provider token |
| 28 | **Replay** | **Model OK, contract gap** | `FrontMonthResolver` honours MS-2. But `DatasetGateway` is string-keyed — see §8 |
| 29 | **Backtest** | **AFTER COLLECTION** | Schema fine; ~3.5 weeks of m1 and 30 rows of d1 is not a backtest corpus |
| 30 | **Forward test** | **SUPPORTED NOW** | Backtest≡Forward parity already shipped |
| 31 | **AI training datasets** | **Model OK** | Needs stable named read models + provenance. `DatasetGateway` is the right seam; §8 lists what it needs |

### 1.5 · Does any workload require a NEW ARCHITECTURE?

**No.** Every gap found is one of four kinds, and none requires redesigning canonical identity or
primitive fact storage:

| Kind | Examples | Nature |
|---|---|---|
| **Specified-but-unbuilt table** | `corporate_actions`, `instrument_settlements`, `instrument_depth` | **Additive.** Already designed in the frozen schema |
| **Missing dataset (history)** | bars, per-expiry futures, VIX, breadth | **Collection, not schema.** Do not confuse with a defect |
| **Missing collection decision** | per-leg bid/ask, per-strike depth | **Additive columns or `instrument_quotes`.** Non-backfillable — decide soon |
| **Source-data impossible** | aggressor-tagged order flow | No Indian broker supplies it. Already a recorded gap |

**One deficiency is real but is not a model defect — it is a physical-storage defect, and it is the
reason this gate does not pass cleanly. See §7.**

---

## 2 · Primitive-data sufficiency audit

### 2.1 · Classification

| Class | Contents | Reconstructable later? | Retain |
|---|---|---|---|
| **1 · Identity / reference** | assets, venues, products, instruments, capabilities, provider maps, calendars, corporate actions | **No** — expired contracts vanish from scrip masters | **Forever.** Tiny (<1 GB at 10 yr) |
| **2 · Primitive historical facts** | bars OHLCV, volume, OI, settlement prices | **No** for derivatives (P4: expired tokens unfetchable); partly for indices | **Forever** |
| **3 · Expensive/high-volume primitives** | option chain observations + strikes, quotes, bid/ask, depth | **Never** — no vendor sells our minute-level chain history | **Retain, but tiered** (§7) |
| **4 · Derived / recomputable** | EMA, PCR, max pain, walls, archetypes, primitives, market state, continuous series, IV/Greeks, breadth aggregates | **Yes**, from class 2+3 | **Do not retain as truth.** Materialise only for performance/versioning |
| **5 · Operational metadata** | observations, sync runs, data gaps, health checks, completeness | Partly | **Retain ~2 years**, then summarise |

### 2.2 · Retention decisions

| Fact | Decision | Rationale |
|---|---|---|
| **Bars (m1)** | **Permanent, never rolled up** | m1 is SSOT; every higher TF derives from it. Tiny — 27 futures ≈ 2.5 M rows/yr |
| **Bars (m5/m15/h1/d1)** | **Do not store.** Derive on read | Storing them is how NIFTY m15 came to stop 6 days before m1 |
| **Volume** | Permanent, on the bar | Free |
| **Open interest** | **Permanent** | Non-backfillable, and the core of every option/futures thesis |
| **Quotes (LTP)** | Permanent for collected instruments | Modest volume |
| **Bid / ask** | **Collect (currently not) — then permanent** | Non-backfillable. The only way to model slippage honestly |
| **Depth (book)** | **Collect front-of-curve only; 90-day hot, then discard** | Shortest-value, highest-volume fact. Full history is not worth 10× the warehouse |
| **Option chain observations + strikes** | **Permanent identity + OI/LTP; tiered physical storage** | The moat. But see §7 — this is the capacity problem |
| **Settlements** | **Permanent. Build the table** | Small, exchange-published, and the only *independent* certifier of the bar store |
| **Corporate actions** | **Permanent. Build the table** | Without it every equity backtest across a split is silently wrong |
| **Calendars** | Permanent | Tiny |
| **Provider provenance** | Permanent, on the fact row + observation | Cheap; makes every number auditable |
| **Derived facts** | Disposable, version-stamped | `option_structure_facts` is the reference shape |

> **Applied deliberately:** nothing in class 4 is proposed for storage. PCR, walls, market state and
> EMAs stay derived. The 508k-row / 160 MB `option_chain_pattern_occurrences` table is class-4 data
> materialised for performance — legitimate, but it must carry a version stamp and be droppable.

---

## 3 · Provider independence — VALIDATED, with one leak

**Canonical identity is provider-independent.** Review-06 proved it empirically: canonical option
identity was reconstructed for 100% of legs from `(underlying, venue, expiry, strike, side)` — all
market facts — while provider tokens were recoverable for only 70.3%. Swapping SmartAPI → Dhan/Upstox
changes `provider_instrument_map` rows and nothing else. Historical identity is untouched.

**Two leaks found:**

| Leak | Location | Severity |
|---|---|---|
| `DataSource` enum is **provider-flavoured** — `smartapi_historical`, `kotak_live`, `twelvedata` | `app/Domain/Dataset/Enums/DataSource.php` | **Medium.** This enum is part of the *consumer-facing* dataset contract, so a provider change alters a public read API. Should be `live`/`historical`/`eod`/`derived` with provider as provenance metadata |
| Per-provider symbology in domain code | `spotExchangeFor()`, `spotInstrumentType()`, `Spot\KotakSpotStrategy` | Known, already logged (Q4 of the domain review) |

Neither requires a new architecture. Both are additive corrections.

---

## 4 · Dated derivatives immutable — VALIDATED

- `instruments` carries `expiry_date`, `strike`, `option_type`, unique `canonical_key`. Identity is
  dated and immutable.
- **`continuous_future` was correctly retired** (migration `2026_07_29_110000`) precisely because it
  borrowed the front contract's token and would step at every roll. Rows deactivated, not deleted —
  ~24k candles still reference them.
- `FrontMonthResolver` exists at `app/Domain/MarketData/MarketServices/FrontMonthResolver.php` and
  resolves front/next/far as **as-of roles**.
- No `front`/`current`/`next` value appears in `instruments`.

**One residual encoding:** `market_candles.contract_expiry` still uses `''` = spot, `'front'` =
continuous, date = per-expiry — the exact encoding the model rejects. Confirmed live: all four MCX
commodities carry `contract_expiry='front'`. This is legacy storage awaiting the candle cutover, not
a model defect, but it must not survive the freeze unqualified.

---

## 5 · Historical / as-of resolution — VALIDATED in the service layer, NOT enforced

| Requirement | Status |
|---|---|
| Contracts valid at T | **OK** — `FrontMonthResolver` takes explicit `as_of` (MS-2) |
| Calendar valid at T | **Partial** — `trading_calendar` + `TradingCalendar` service exist; bootstrapped from *observed* dates, so a holiday we simply failed to capture is indistinguishable from a market holiday. Known scorer gap |
| Corporate state at T | **MISSING** — no `corporate_actions` table |
| Observations available at T | **OK** — captures are immutable and timestamped |
| No service silently uses today's state | **Not enforced** — MS-2 is honoured by `FrontMonthResolver` but there is no test or lint preventing the next service from calling `now()` |

**Recommendation (additive):** a single architecture test asserting no class under
`app/Domain/MarketData/MarketServices/` references `now()`/`today()`/`CarbonImmutable::now()`. Cheap,
and it makes MS-2 structural instead of aspirational.

---

## 6 · Option-chain dual query shape — VALIDATED

| Required shape | Served by | Cost |
|---|---|---|
| **product + expiry + observation → complete simultaneous chain** | `capture_id → option_chain_strikes` on the existing `(capture_id, strike)` index | **Unchanged.** Already the natural write shape |
| **option instrument_id → historical price/OI** | `ce_instrument_id` / `pe_instrument_id` + two new indexes | New, additive |

**No physical explosion is required, and the measurement proves it** (review-06 §I.1): additive costs
~0.9 GB against ~9.3 GB and a 19.8M-row rewrite. The frozen model's own instruction — *"keep the
cross-section, derive the series"* — is confirmed by measurement rather than assumed.

---

## 7 · Storage economics — **the finding that blocks a clean freeze**

### 7.1 · Measured projection

Basis: **1.147 M strike rows/trading day**, **122 B/row measured**, 250 trading days/yr.

| Fact class | Rows/yr | 1 yr | 5 yr | 10 yr |
|---|---:|---:|---:|---:|
| **`option_chain_strikes` (current shape)** | **287 M** | **35 GB** | **175 GB** | **350 GB** |
| …**with canonical refs** (+16 B data, +2 indexes ≈ +60 B → 198 B/row) | 287 M | **57 GB** | **284 GB** | **568 GB** |
| `option_chain_captures` | 1.5 M | 0.4 GB | 2 GB | 4 GB |
| `instrument_bars` (27 futures + 10 indices, m1) | ~3.5 M | 0.4 GB | 2 GB | 4 GB |
| `instrument_quotes` (37 instruments, 1/min) | ~3.5 M | 0.6 GB | 3 GB | 6 GB |
| Identity + reference + operational | — | <0.5 GB | ~1 GB | ~2 GB |

One-time backfill cost of the canonical refs on the existing 19.84 M rows: **~1.5 GB**.

### 7.2 · The problem

> **Disk available: 19 GB. Annual growth at current cadence: 35 GB — rising to 57 GB with the
> canonical references.**
>
> **Runway ≈ 6.5 months as-is, ≈ 4 months after the identity migration.**

This is **not** a model defect — the domain model is explicitly agnostic to physical storage, and its
own §7 says the hard storage decisions "remain open." But it means the schema **cannot be frozen as a
physical design**, because the fix changes the physical schema.

### 7.3 · Why this is urgent rather than merely important

To range-partition `option_chain_strikes` by time, MySQL requires the partition column to be **in the
table and in every unique key**. Today that table has:

```
PRIMARY KEY (id)                       -- no time column at all
KEY (capture_id, strike)
```

There is **no date column on `option_chain_strikes`** — time lives on the parent capture. So
partitioning requires **adding a time column and changing the primary key** on a table that grows
**1.15 M rows every trading day**. That operation is ~4× cheaper today than it will be in six months,
and it only ever gets worse.

**It is the same class of change as the identity migration, and it should be sequenced with it —
one rewrite of that table, not two.**

### 7.4 · Recommended physical strategy (for decision, not implementation)

| Lever | Effect | Note |
|---|---|---|
| **Monthly `RANGE COLUMNS` partitioning** | `DROP PARTITION` is instant; `DELETE` at this scale is not | Requires §7.3 key change |
| **InnoDB page compression** | ~40–55% on this data (many repeated/zero OI and volume values) | Largest single win, no logic change |
| **Column narrowing** | ~22 B/row (≈18%) | `ce_oi`/`pe_oi`/volumes `BIGINT`→`INT UNSIGNED` (max 4.29 B — real OI is in millions); `DECIMAL(16,4)`→`DECIMAL(12,2)` |
| **Hot/warm/cold tiering** | 1-min hot 90 days → 5-min warm → daily-close cold | Preserves research value at ~5–10× reduction |
| **Cadence by moneyness** | far-OTM strikes at 5-min instead of 1-min | Biggest volume lever; a collection-policy row, not code |

> Per the brief: **do not discard research-relevant information to save cheap storage.** The
> recommendation is compression + partitioning + tiering — all of which preserve the facts — before
> any proposal to drop them.

---

## 8 · Unified dataset-access contract — EXISTS, needs three corrections

`DatasetGateway` is the right seam and is already enforced (a boundary guard test exists). Readers:
`CandleReader`, `FutureReader`, `OptionChainReader`, `OiDerivedReader`.

| Gap | Detail | Severity |
|---|---|---|
| **String-keyed, not instrument-keyed** | `DatasetQuery { string $instrument; ?string $contractExpiry }` — the unified contract is keyed on exactly the legacy identity this whole programme is retiring | **High.** Every consumer inherits the string coupling |
| **Provider-flavoured `DataSource`** | `smartapi_historical`, `kotak_live`, `twelvedata` in a consumer-facing enum | Medium (§3) |
| **`Quote` / `Tick` declared but unwired** | Consumers cannot request quotes/depth through the gateway | Medium — will push consumers to raw SQL, defeating the seam |

`FutureReader` reading `future_ref`/`future_oi` **off the chain capture**, and
`DeriveCandlesFromCapturesCommand` mining `future_ref` into candles, are the C3 wrong-owner defect
with live consumers. They work; they must be re-pointed at `instrument_quotes` once Slice-01
populates it.

**Verdict:** one contract exists and consumers do not each implement roll/alignment logic. It needs
to become instrument-keyed and provider-neutral — **additive, no redesign.**

---

## 9 · Research question matrix (34)

`NOW` = supported today · `DATA` = supported after collection, schema fine · `MODEL` = additive model/table gap · `IMPOSSIBLE` = source data does not exist

| # | Question | Verdict |
|---|---|---|
| 1 | Complete NIFTY chain at 2026-07-15 10:15? | **NOW** |
| 2 | 24000 CE OI through the session? | **MODEL** (review-06 migration) |
| 3 | Where did OI migrate after a 200-pt move? | **NOW** |
| 4 | PCR vs forward return? | **NOW** |
| 5 | Max-pain accuracy at expiry? | **NOW** |
| 6 | Call/put wall behaviour into expiry? | **NOW** |
| 7 | IV skew before a trend day? | **NOW** (derived) |
| 8 | Term structure of IV across expiries? | **NOW** (4 NIFTY expiries captured) |
| 9 | Do my entries cluster at wall strikes? | **NOW** (`StampEntryStructureAction`) |
| 10 | NIFTY futures basis vs spot? | **DATA** (Slice-01 dormant) |
| 11 | Futures term structure (front/next/far)? | **DATA** |
| 12 | Rollover % across expiry week? | **DATA** — needs same-observation OI, which `observations` provides |
| 13 | Long/short buildup by Δprice × ΔOI? | **DATA** (front only today) |
| 14 | Continuous back-adjusted series for a 5-yr backtest? | **DATA** — model correct, no history |
| 15 | Multi-timeframe m1+m15+d1 strategy? | **DATA** — derive higher TFs; stop storing fragments |
| 16 | VIX-conditioned regime filter? | **DATA** (4 days) |
| 17 | Breadth-conditioned entry? | **DATA** (216 rows) |
| 18 | GOLD MCX vs COMEX correlation? | **DATA** — model supports, no global venue |
| 19 | EURUSD / BTC strategy? | **DATA** — model supports |
| 20 | RELIANCE gap-fill across a split? | **MODEL** — no `corporate_actions` |
| 21 | Single-stock F&O OI vs cash? | **MODEL** — 5 unowned underlyings |
| 22 | Certify the bar store independently? | **MODEL** — no `instrument_settlements` |
| 23 | Slippage/spread modelling on option legs? | **MODEL** — no bid/ask **(non-backfillable)** |
| 24 | Depth imbalance at a strike? | **MODEL** — front-future only, JSON on capture |
| 25 | Order-flow / aggressor imbalance? | **IMPOSSIBLE** |
| 26 | Replay a session exactly as it appeared? | **NOW** |
| 27 | Backtest over 5 years of m1? | **DATA** — ~3.5 weeks exist |
| 28 | Forward test with backtest parity? | **NOW** |
| 29 | Export an AI training set with provenance? | **DATA** — seam exists (§8) |
| 30 | Did my edge decay after a regime change? | **NOW** |
| 31 | Which archetype precedes my best trades? | **NOW** |
| 32 | Reconstruct an expired weekly's full chain? | **NOW** (rows) + **MODEL** (canonical ids) |
| 33 | Same strategy on NSE and BSE (SENSEX)? | **NOW** — both captured, BSE venue exists |
| 34 | Add a new broker without touching history? | **NOW** — proven by design; 3 providers already mapped |

**Tally:** NOW 14 · DATA 12 · MODEL 7 · IMPOSSIBLE 1.
**Every MODEL item is additive.** None requires redesigning identity or primitive fact storage.

---

## Five conclusions

### A · Is the canonical market model sufficient for arbitrary future strategy composition?

**Yes.** Across 34 research questions and 31 workloads spanning index, equity, commodity, futures,
options, forex, crypto, cross-venue, expired instruments, replay, backtest, forward test and AI
datasets, **not one requires a new market-data architecture.** Every gap is a missing table, a
missing dataset, or a missing collection decision — all additive.

The three properties that carry the weight are each empirically validated, not asserted:
provider-independent identity (proven at 100% canonical recovery vs 70.3% token recovery), immutable
dated instruments with roles resolved as-of, and one fact / one owner.

### B · Are the physical fact tables sufficient and efficient?

**Sufficient in shape — not yet efficient at scale, and not ready to be frozen.**

- The option-chain cross-section is the *correct* physical shape and serves both required query
  shapes additively (measured: ~0.9 GB vs ~9.3 GB).
- `instrument_bars` / `instrument_quotes` are correctly keyed and `DATETIME`-safe.
- **But `option_chain_strikes` has no time column and a bare `PRIMARY KEY (id)`, so it cannot be
  partitioned without changing its primary key** — on a table growing 1.15 M rows per trading day,
  against 19 GB of free disk and 35–57 GB/yr of growth. **Runway is 4–6.5 months.**

### C · What primitive facts are we failing to collect that could permanently limit future research?

Ordered by irreversibility:

1. **Per-leg bid/ask on option strikes** — *already fetched and discarded* in `foldStrikes()`.
   Permanently forecloses honest slippage, spread and execution-quality modelling. **Cheapest fix,
   highest permanent cost.**
2. **Per-expiry futures bars and OI** — Slice-01 is built but dormant. Expired contracts are
   unfetchable at any price, so every dormant session is permanently lost.
3. **Per-strike depth** — fetched for SmartAPI legs, discarded. Front-future only today.
4. **Settlement prices** — exchange-published, and the only independent certifier of our own store.
5. **Corporate actions** — not a market observation but a reference fact that expires from free
   sources. Without it, equity research is silently wrong across every split.
6. **A risk-free rate time series** — currently a config scalar, so historical IV uses today's rate.

Items 1–3 are **non-backfillable and the clock is running daily.**

### D · What must happen BEFORE the schema is frozen?

| # | Change | Why it cannot wait |
|---|---|---|
| **D-1** | **Decide the `option_chain_strikes` partition key + PK change, and sequence it with the review-06 identity migration** | Both rewrite the same 19.8 M-row table. Doing them separately means paying the rewrite twice, and the table grows 1.15 M rows/day |
| **D-2** | **Decide retention/compression/tiering policy** | Determines the physical schema (compression, partition granularity). 4–6.5 months of runway |
| **D-3** | **Decide per-leg bid/ask collection** | Non-backfillable; changes `option_chain_strikes` width — must land in the same rewrite as D-1 |
| **D-4** | **Re-key `DatasetQuery` to `instrument_id` and neutralise `DataSource`** | It is the contract every consumer binds to; changing it later is a breaking change across Strategy Lab, Replay, Backtest, Forward Test, MSC and AI |
| **D-5** | **Resolve M-1 from review-06** (one option product per asset, or weekly/monthly split) | Sets `product_id` on 108 k captures |

Deferrable (additive, no rewrite): `corporate_actions`, `instrument_settlements`, `instrument_depth`,
the 5 single-stock assets, the MS-2 architecture test, the risk-free-rate series.

### E · FREEZE or DO NOT FREEZE?

## **FREEZE the canonical model. DO NOT FREEZE the physical fact storage.**

**FREEZE — the domain model** (`MARKET_DOMAIN_MODEL.md` + both sign-offs). It has now survived a
fourth adversarial pass, this one against real research workloads and measured production volumes,
and produced **zero reversals and zero architectural deficiencies**. Under it, the invariant holds:

> **Future strategies may add calculations, features, read models and engines. They must not require
> redesigning canonical market identity or primitive historical fact storage.**

**DO NOT FREEZE — the physical schema of `option_chain_strikes`**, until D-1, D-2 and D-3 are
decided. Freezing it now would either forbid the partition/compression work the capacity numbers
require, or force a second full rewrite of the largest table in the warehouse within months.

This is not a contradiction — it is the frozen model's own caveat honoured:

> *"Freezing the model is not freezing the implementation. This model says nothing about storage
> engines, partitioning, or how 15 million strike rows are physically held."*

That bill has now come due, with numbers: **19 GB free, 35–57 GB/yr, no partition key.**

**Recommended next action** — one combined decision package on `option_chain_strikes` covering
identity references (review-06 §I), the partition key (D-1), retention (D-2) and bid/ask width (D-3),
executed as **a single rewrite of that table**. Everything else in both reviews is additive and can
follow safely.

---

**STOPPED FOR REVIEW.** No migrations, no backfills, no production changes, no modification to
option-chain capture, no changes to Slice-01 futures acquisition.
