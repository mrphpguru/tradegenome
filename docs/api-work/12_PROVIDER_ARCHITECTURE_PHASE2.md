# 12 · Provider / Data-Source Architecture — Phase 2 Inventory & Proposal

**Status: INVENTORY COMPLETE. No implementation. Awaiting approval of the proposed minimum change.**
All findings verified against current code and live production on 2026-08-06.

---

## 1 · Headline

**The architecture is closer to the target than expected.** Three of the six layers the brief
demands already exist and are provider-neutral. The gap is not a missing framework — it is that
**the canonical bars path bypasses the provider-neutral contract that already sits beside it**, and
that a second, parallel provider stack (Forex/Twelve Data) grew up alongside the first.

The minimum change is therefore **convergence, not construction**. Building a second provider
framework would be the wrong answer, and §24 already forbids it.

---

## 2 · What already exists and is correct

| Layer (brief §2) | Exists? | Where | Verdict |
|---|---|---|---|
| collection_policies (WHAT to collect) | ✅ | `collection_policies` | Correct; sole authority since 2026-08-05 cutover |
| Canonical identity | ✅ | `instruments`, `underlyings`, `products`, `CanonicalKeyBuilder` | Correct; venue-aware, provider-free |
| provider_capabilities (WHAT a provider supplies) | ✅ | `provider_capabilities` | **Already the brief's matrix** |
| provider_instrument_map (HOW it names it) | ✅ | `provider_instrument_map` | **Already generic** |
| Provider router (WHICH provider) | ❌ | — | Only failover exists |
| Provider adapter (HOW to talk) | ⚠️ | `CandleAcquisition` + 3 rivals | Contract exists, canonical path bypasses it |
| Canonical writer | ✅ | `BarWriter` → `instrument_bars` | Correct; conflict invariant enforced |

### 2.1 `provider_capabilities` is already right

```
provider · venue_code · fact_type · is_supported · is_verified · max_history_days · notes
```

This is the brief's §4 capability inventory, including the **SUPPORTED vs VERIFIED** distinction
(§4) and per-venue scoping via `venue_code` (with `*` wildcard). Live rows already encode real
provider demerits (§15) in exactly the way §15 asks:

- `smartapi/open_interest` — *"quote only — getCandleData carries no OI"*
- `kotak/bars` — `is_supported = 0`, *"no historical candle endpoint exists"*
- `fyers/bars` — `is_supported = 1`, **`is_verified = 0`**, *"history API documented; not wired"*
- `bhavcopy/settlement` MCX — `is_supported = 0`, *"exchange blocks automated download"*

**No redesign needed.** It needs rows for Twelve Data, more `fact_type` values, and a couple of
columns (§6.3).

### 2.2 `provider_instrument_map` is already generic

```
instrument_id · parent_tg_id · provider · provider_token · provider_symbol · provider_segment · raw_meta_json
```

It carries a numeric token **and** a provider symbol **and** a segment **and** a JSON escape hatch —
so it already models §6's "token OR symbol OR exchange:symbol OR FIGI OR pair". A Twelve Data
`AAPL`+`NASDAQ`, a Binance `BTCUSDT`, or a Polygon ticker all fit without schema change.

### 2.3 A provider-neutral acquisition contract already exists

`app/Domain/MarketData/Acquisition/Contracts/CandleAcquisition`:

```php
public function provider(): string;
public function supports(Instrument $instrument, Granularity $granularity): bool;
public function acquire(Instrument $instrument, Granularity $granularity, TimeWindow $window): SyncCounts;
```

Its own docblock states the engine *"depends ONLY on this interface — it never names a provider"*.
That is precisely the §2 adapter boundary. It has two implementations (`SmartApiCandleAcquisition`,
`CsvCandleAcquisition`) and a `CandleAcquisitionRegistry`.

---

## 3 · The bypasses (§24.7)

### 3.1 BYPASS A — the canonical bars path hardcodes one provider

`InstrumentBarSync` — the service that fills canonical `instrument_bars` — does **not** use
`CandleAcquisition`. It injects `SmartApiMarketDataProvider` concretely:

```php
public function __construct(
    private readonly SmartApiMarketDataProvider $smartApi,   // ← names a provider
    private readonly BarWriter $writer,
    private readonly ActiveCollectionCatalog $collection,
) {}
```

So the provider-neutral contract is used by the **retired** legacy `CandleSyncService`, while the
**live canonical** path is single-provider. This is the single most important finding: it is why
`provider_precedence` can only ever be failover, and why Fyers cannot serve a bar today.

### 3.2 BYPASS B — Twelve Data is a parallel universe (§19)

`app/Domain/Forex/` references **none** of: `instrument_bars`, `BarWriter`, `collection_policies`,
`provider_instrument_map`, `Instrument::`. It has its own contract (`ForexCandleProvider`), its own
registry (`ForexProviderRegistry`), its own command, and its own fact table:

```
forex_candles: id, instrument, instrument_id, source_instrument_id, segment, source,
               granularity, contract_expiry, ts, open, high, low, close, volume, oi
```

That is a **clone of the legacy `market_candles` shape** — instrument-as-string, and critically
**no `ts_utc`**, so it reproduces the exact timebase ambiguity removed from the canonical plane on
2026-08-05. It is the `twelvedata_bars` that §7 forbids.

**Mitigating fact: `forex_candles` holds 0 rows in production.** The lane is dormant. Convergence
is therefore cheap now and expensive later.

### 3.3 Three rival provider contracts

| Contract | Keyed on | Used by |
|---|---|---|
| `CandleAcquisition` | canonical `Instrument` | legacy `CandleSyncService` (retired) |
| `ForexCandleProvider` | `string $symbol` | Forex/Twelve Data lane |
| `DatasetProvider` | `string $instrument` | legacy Dataset lane |

Only the first is canonical-identity-keyed. The other two take provider-ish strings, which is what
lets them drift away from canonical identity.

---

## 4 · Per-provider inventory (verified 2026-08-06)

| | SmartAPI | Kotak Neo | Fyers | Twelve Data |
|---|---|---|---|---|
| Type | broker + IN data | broker + IN data | broker + IN data | global data vendor |
| Auth | TOTP, server-side | TOTP+MPIN via sidecar | **TOTP via sidecar** | API key |
| Auth state | working | working | **fixed today** (see §5) | key configured |
| Historical bars | ✅ verified | ❌ none exists | ✅ **verified today** | ⚠️ unknown |
| Live quotes | ✅ | ✅ + websocket | ✅ via chain | ⚠️ unknown |
| Option chains | ✅ | ✅ | ✅ | ✗ |
| Open interest | ✅ quotes only | ✅ | ✅ chain only | ✗ |
| Depth | ✅ best-5 | ✅ unverified | ✗ | ✗ |
| In canonical plane | ✅ | chains only | ✗ not wired | ✗ **bypasses entirely** |
| capability rows | 5 | 4 | 4 | **0** |

### 4.1 Kotak's unique asset

The Neo sidecar ships `candle_aggregator.py` — a tick→1-minute OHLC aggregator with frozen rules
(exchange-timestamp keyed windows, cumulative-volume delta, out-of-order safe) plus
`/stream/subscribe`. Kotak has **no history endpoint and never will**, but it can produce *live*
canonical bars by aggregation, push-based, at zero REST cost. That is the long-term answer to the
rate-limit pressure, not more polling.

---

## 5 · Fyers: §20 evidence

**Auth (§21) — three stacked faults, all fixed today:**

1. `pyotp` was never installed in `sidecar-fyers/.venv` — the TOTP code shipped 2026-07-24 but its
   dependency did not. The pre-TOTP process kept running until restarted.
2. `FYERS_VAGATOR_BASE` defaulted to `api-t1.fyers.in`, which now returns **404 with an empty body**.
   The live host is **`api-t2.fyers.in`**.
3. `FYERS_FY_ID` and `FYERS_AUTO_LOGIN` were absent from `.env`. `fy_id = FAK20542` was recovered
   from the stored token's JWT claims.

Result: `{"logged_in":true,"via":"totp","connected":true}`.

**Auth remains UNVERIFIED** per §21 — a real unattended 08:40 IST cycle has not yet been observed.

**Mapping (§20) — VERIFIED, and my earlier claim was wrong.** `provider_instrument_map` already
stores Fyers-native symbols. Probed live against `/history`:

| Stored `provider_symbol` | Result |
|---|---|
| `NSE:BANKNIFTY26AUGFUT` | **OK — 151 candles** |
| `MCX:CRUDEOIL26AUGFUT` | **OK — 166 candles** |
| `NSE:NIFTY50-INDEX` | **OK — 151 candles** |
| `BSE:SENSEX26AUGFUT` | **OK — 151 candles** |

I previously reported Fyers MCX as ineligible on unverified mapping. **That was my error** — I
probed a symbol I invented (`CRUDEOIL25AUGFUT`, wrong year) instead of the stored one. NSE, BSE and
MCX are all mapped and working. Fyers needs no mapping work — only a Laravel-side adapter.

---

## 6 · Remaining gaps

### 6.1 No router (§12)
Selection is `first capable-and-mapped in precedence` — pure failover. No capacity, health, cost or
specialisation input. Consequence measured today: SmartAPI served 8 chain streams + all bars + all
quotes while Fyers sat idle, producing **184 HTTP 403s in one session**.

### 6.2 Rate limits are hardcoded, not declared (§11)
`grep` finds no rate-limit keys in any config file. Limits live as class constants
(`MIN_REQUEST_INTERVAL_US`, `MAX_ATTEMPTS`, `BACKOFF_BASE_MS`) inside `SmartApiMarketDataProvider` —
including the 350ms pacing I added today. Exactly what §11 forbids. No quota, no credit model, no
concurrency cap, no plan/tier — which Twelve Data will need immediately.

### 6.3 Health/observability is wired to a retired pipeline (§14)
`ProviderHealthService` derives health from `sync_runs` and enumerates providers from
`WatchSetEntry` — **both legacy and retired**. Production has **0 rows** in `provider_health_checks`
and 0 in `sync_runs`. Provider health is currently blind. Nothing records the §13 failover trail
(requested provider, actual provider, reason, latency).

### 6.4 Feed Master is a connectivity panel, not a master (§16)
`/admin/market-data/feed` → `market.feed-status` shows connect/reconnect for Kotak, SmartAPI and
Fyers. **Twelve Data is absent.** No capabilities, coverage, mapping state, rate/capacity, health,
routing or limitations. No provider readiness state (§17).

### 6.5 Capability vocabulary is too narrow (§4)
`fact_type` currently spans bars/quotes/depth/open_interest/settlement/option_chain. The brief's
inventory needs ~25, including trades/ticks, greeks, IV, corporate actions, fundamentals, macro,
streaming-vs-REST. `is_verified` is boolean where §4 wants five states
(VERIFIED / UNVERIFIED / UNSUPPORTED / DISABLED / DEGRADED).

---

## 7 · Proposed minimum change

Ordered by value. **Nothing here alters canonical identity, collection-policy authority,
`instrument_bars`, the option warehouse, or `BarWriter` invariants** (§24).

### Step 1 — Route the canonical bars path through the existing contract *(closes Bypass A)*
Make `InstrumentBarSync` depend on `CandleAcquisitionRegistry` instead of
`SmartApiMarketDataProvider`. Add `FyersCandleAcquisition` implementing the same interface, wrapping
the already-proven `/history`. **This is the single highest-value change** — it converts precedence
from failover into a real multi-provider seam and makes Fyers usable immediately.

### Step 2 — Declare limits as data *(§11)*
Move rate/quota/concurrency into `config/marketdata.php` per provider, consumed by a shared
throttle. Removes the hardcoded constants and gives Twelve Data's credit model somewhere to live.

### Step 3 — Capacity-aware router *(§12, §13)*
A `ProviderRouter` that answers *"who should serve this capability for this instrument now?"* from:
capability VERIFIED + mapped + venue supported + healthy + enabled + rate budget. Emits an explicit
routing decision record so failover is observable and never silent.

### Step 4 — Point health at the canonical pipeline *(§14)*
Re-target `ProviderHealthService` from `sync_runs`/`watch_set` to canonical telemetry, and record
per-request outcome (success, 403/429, latency, mapping error).

### Step 5 — Provider certification harness *(§18)*
One reusable command: canonical instrument → mapping → adapter → normalize → `BarWriter` →
read-back, per capability, writing the result into `provider_capabilities.is_verified`. Reusable for
any future provider. Fyers becomes its first subject.

### Step 6 — Feed Master *(§16, §17)*
Rebuild `/admin/market-data/feed` from `provider_capabilities` + router + health + limits. Twelve
Data appears the moment it has capability rows — proving the UI is data-driven, not per-provider.

### Step 7 — Twelve Data convergence *(§19)*
**Minimum path, proposed not executed:** keep `forex_candles` as-is for now (0 rows, nothing to
migrate), but give Twelve Data `provider_capabilities` rows and a `TwelveDataCandleAcquisition`
implementing `CandleAcquisition`, so *new* forex/crypto/global bars land in `instrument_bars`
through `BarWriter` like everything else. Retire `forex_candles` once nothing writes it. This is
the brief's global-architecture test, and it costs almost nothing **because the lane is empty
today**.

### Step 8 — Capability vocabulary widening *(§4, §17)*
Extend `fact_type` and replace boolean `is_verified` with the five-state enum. Additive migration.

---

## 8 · Explicitly NOT proposed

- No change to canonical identity, `instruments`, or `CanonicalKeyBuilder`.
- No change to `collection_policies` authority — §22 and §23 already hold: catalogue availability
  ≠ canonical onboarding ≠ collection authorization, and the 2026-08-05 cutover enforces it.
- No second provider framework. `CandleAcquisition` is extended, not replaced.
- No mass onboarding of Twelve Data's catalogue (§23).
- No change to `instrument_bars`, the option warehouse, `DatasetQuery`, or strategy/backtest code.

---

## 9 · Acceptance (§25)

After Steps 1–6, adding a provider is: implement adapter → declare capabilities → configure auth →
import/map identifiers → declare limits → run certification → capabilities become routing-eligible
→ Feed Master shows it → router may use it. No canonical, fact-table, DatasetQuery or strategy
changes. Steps 7–8 prove it globally rather than for Indian brokers.
