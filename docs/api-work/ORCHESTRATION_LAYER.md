# Multi-Provider Data Orchestration Layer (design — define before code)

> Increment 4, reframed: not just "failover" but a **provider orchestration layer**. Consumers ask
> for a **capability**; the layer returns the best **healthy** provider by **config priority**, fails
> over on failure, avoids flapping, and stamps **provenance** on every record. Adding a 3rd/4th
> provider (Dhan, Zerodha, Polygon, TwelveData, CME vendor) = **adapter + config**, never an engine change.
>
> Status: **DESIGN — to build after agreement** (per "define before writing code").

## 1. Provider Capability Matrix

Capabilities (the things a provider can supply):
`HistoricalCandles · LiveQuote · OptionChain · OpenInterest · InstrumentMaster · TradingCalendar · CorporateActions`

| Capability | smartapi | kotak | bhavcopy | csv | vendor (future) |
|---|---|---|---|---|---|
| HistoricalCandles | ✅ NSE/MCX (d1 ~5y, m1 partial) | ❌ (no history) | ❌ (close-only → not candles) | ✅ file | ✅ Polygon/CME/TrueData |
| LiveQuote | ✅ | ✅ (primary) | ❌ | ❌ | ✅ TwelveData |
| OptionChain | ⚠️ limited | ✅ (primary) | ❌ | ❌ | — |
| OpenInterest | ❌ | ✅ (live) | ✅ (EOD) | ❌ | — |
| InstrumentMaster | ✅ | ✅ | ❌ | ❌ | ✅ |
| TradingCalendar | derived (internal, observed + curated) | | | | vendor (curated) |
| CorporateActions | ❌ | ❌ | ❌ | ❌ | ✅ vendor |

**Reality the matrix makes explicit:** for **HistoricalCandles** only SmartAPI (+CSV) exists today, so
candle failover has no live partner until a vendor — the layer is *ready* (config+adapter) but
operationally single-source for candles now. **Failover is live** for **LiveQuote / OptionChain**
(Kotak ↔ SmartAPI). A provider declares its capabilities; the matrix is data, not code.

## 2. Capability-specific provider priorities (config-driven)

`config/marketdata.php → orchestration.priorities`: per capability (optionally per segment), an
ordered provider list. The orchestrator picks the first **usable** (healthy/recovering) provider.

```php
'orchestration' => [
  'priorities' => [
    'historical_candles' => ['smartapi', 'csv'],            // + 'polygon' when licensed
    'live_quote'         => ['kotak', 'smartapi'],
    'option_chain'       => ['kotak'],
    'open_interest'      => ['kotak', 'bhavcopy'],
    'instrument_master'  => ['smartapi', 'kotak'],
  ],
  // optional per-segment override: 'historical_candles@MCX_FUT' => ['smartapi','vendorx'],
],
```

`watch_set.provider` becomes the **preferred** pin; the orchestration chain is the fallback. Adding a
provider to a capability = one array entry (+ its adapter + token map). **No engine change.**

## 3. Health-state machine (extends ProviderHealthService)

States: `healthy · degraded · rate_limited · down · recovering`.

```
            errors↑ (≥20%)                 all recent fail
   healthy ───────────────► degraded ───────────────────► down
      ▲  ▲                     │                            │
      │  │ rate-limit signs    │ rate-limit signs           │ a success after being down
      │  └─────────────► rate_limited ◄────────────────┐    ▼
      │                        │  cooldown elapsed      │  recovering
      │  M consecutive healthy │  + a success           │    │
      └────────────────────────┴────────────────────────────┘  M consecutive healthy → healthy
```

`recovering` is new: a provider that *was* down/rate-limited and is now succeeding again but **not yet
trusted as primary**. It is usable as a *last resort* but not promoted until it proves stable
(anti-flap, §4).

## 4. Recovery policy (anti-flapping)

Hysteresis + cooldown so a provider doesn't oscillate primary↔backup on transient blips:

- **Demote** to `down` only after **K=3 consecutive failed** assessments (a single error → `degraded`, not failover).
- **Rate-limited** → enter a **cooldown** (`backoff_minutes`, e.g. 15); no requests routed there until it elapses.
- **Recover**: after cooldown/first success → `recovering`; promote to `healthy` (eligible as primary)
  only after **M=3 consecutive healthy** assessments **or** a `recover_after_minutes` window of success.
- The orchestrator **prefers `healthy` over `recovering`**; uses `recovering`/`degraded` only if no
  healthy provider exists for the capability (never drop to zero providers — best-available always).

Thresholds live in `config/marketdata.php → orchestration` (`demote_after`, `promote_after`,
`backoff_minutes`). Config, not code.

## 5. Per-record provenance

Every stored record already carries `source` (the provider key). The orchestration layer **guarantees**
it: the writer stamps the **actual serving provider** (not the preferred), and `sync_runs.provider` /
`option_chain_captures.source` record which provider produced each batch. So for any candle or snapshot
we can always answer **"which provider supplied this, and when?"** — essential when multiple providers
feed the same series (failover/vendor backfill). *(The D8 "one canonical bar" decision governs which
provider wins when two supply the same `(instrument,timeframe,ts)`; provenance records the winner.)*

## 6. The orchestrator (engine)

```
ProviderOrchestrator
  providersFor(Capability, ?segment): string[]   // usable providers, healthiest-first by config priority
  primaryFor(Capability, ?segment): ?string
```
- Built from: the **capability priorities** (config) + the live **health states** (ProviderHealthService).
- **Candle sync** (`CandleSyncService`) asks `providersFor(HistoricalCandles, segment)` and tries each
  adapter in order until one succeeds → automatic failover; records the serving provider.
- **Live capture** asks `providersFor(OptionChain)` / `providersFor(LiveQuote)` similarly.
- Adding a provider: implement the capability port(s) (`CandleAcquisition` and/or future
  `QuoteProvider`/`OptionChainProvider`), register the adapter, add it to the config priority list,
  map its tokens. **The orchestrator and engines are untouched.**

## 7. Build plan (after agreement)
1. `ProviderCapability` enum + `orchestration` config (matrix priorities + recovery thresholds).
2. Extend `ProviderHealthService` with the `recovering` state + consecutive-result hysteresis.
3. `ProviderOrchestrator` (capability+segment → ordered usable providers).
4. `CandleSyncService` consumes the orchestrator (try-next-on-failure); provenance = serving provider.
5. Tests: failover order, anti-flap (no oscillation), recovering-not-promoted-early, provenance stamped,
   add-a-fake-provider-by-config-only.

## 8. Sequencing after orchestration (per CTO)
- **Market Snapshot Platform** — one-minute *synchronized* captures (option chain + OI + PCR + Max Pain
  + IV + Greeks + breadth + VIX) as one snapshot, not isolated option-chain polling. (Builds on capture +
  the 1-min cadence from Increment 5, after rate-limit validation.)
- **Market Data Certification** — a continuous integrity gate that *certifies* the warehouse (no gaps
  beyond policy, provenance complete, freshness) before product teams depend on it.
- **Exit gate:** observe **live data through a full Mon–Fri week** (opens, lunch lulls, close, weekly +
  monthly expiry, provider reconnects, overnight resume, weekend transition) with **zero permanent loss**
  → then declare **Market Data Platform v1.0 complete** and return to product development.
