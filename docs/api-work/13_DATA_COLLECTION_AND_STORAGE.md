# Data Collection & Storage — how TradeGenome acquires and keeps market data

**Status:** current as of 2026-08-10 · **Supersedes** the collection/storage sections of
`02_CURRENT_STATE.md` · Read with `12_PROVIDER_ARCHITECTURE_PHASE2.md` (provider architecture,
frozen) and `11_CLEAN_DATA_RESET_PLAN.md` (why the legacy store is frozen).

This is the reference for *how data gets in and where it lives*. If you are adding a market, a
provider, or a research feature, start here.

---

## 1 · The governing rule: three independent concepts

Everything below follows from one principle, and most past mistakes came from mixing these up:

| Concept | Answers | Owned by | Cost |
|---|---|---|---|
| **Identity** | What exists | `instruments` + `provider_instrument_map` | Tiny — rows are ~100 bytes |
| **Collection** | What we collect | `collection_policies` | Expensive — API quota, storage, latency |
| **Research** | What we choose to use | The strategy | Free — it's a query |

**They must never depend on each other.** Identity is granted to everything we have observed, whether
or not we collect it and whether or not anyone researches it. Collection is authorised only by
policy. A research filter (ATM ±10, front-4 expiries) belongs in the strategy, never in the identity
or collection layer — bake it lower and tomorrow's iron condor cannot be researched on contracts the
platform demonstrably captured.

---

## 2 · Canonical stores

These are the only stores research may read. Production counts as of 2026-08-10:

| Table | Rows | Grain | What it holds |
|---|---|---|---|
| `instrument_bars` | 195,138 | `(instrument_id, granularity, ts_utc)` | OHLCV **+ open_interest**, provider, grade, revision |
| `instrument_quotes` | 53,820 | `(instrument_id, ts_utc, provider)` | LTP, **bid/ask + sizes**, OI, circuit band, full depth JSON |
| `option_chain_captures` | 146,336 | `(underlying, expiry, captured_at)` | Board header: spot/future ref, ATM, circuit band, future depth |
| `option_chain_strikes` | 25,664,874 | `(capture_id, strike)` | Per strike: CE/PE OI, LTP, volume, **bid/ask + sizes** |
| `instruments` | 16,854 | `canonical_key` | Canonical identity (27 futures, 16,810 options, 5 indices, 4 continuous, 6 equity, 2 spot) |
| `provider_instrument_map` | 31,227 | `(instrument_id, provider)` | Provider symbology — the **only** place it may live |
| `collection_policies` | 39 | `(scope, fact_type, granularity)` | Collection authority |
| `provider_capabilities` | 41 | `(provider, fact_type, venue)` | What each source can serve |
| `provider_health_events` | 26,443 | append-only | Every routing decision |

**Coverage:** bars `2025-02-06 → now`; option chains `2026-06-12 → now`.

### Frozen, not read
`market_candles` (111,963 rows) is the pre-canonical store. Frozen since 2026-08-05, carries a known
timebase defect (+330/+660 minute shifts), and is **never read** unless
`DATASET_LEGACY_CANDLE_MODE=true` — a migration/debug switch, off by default. `LegacyCandleWriteGuard`
blocks writes to it.

---

## 3 · Identity plane

```
exchanges → exchange_segments → underlyings → products → instruments
                                                              ↓
                                                  provider_instrument_map
```

`canonical_key` is the identity. Grammar (`CanonicalKeyBuilder`):

```
NSE:NIFTY:INDEX                       index
NSE:NIFTY:FUT:20260825                dated future
MCX:CRUDEOIL:CONT                     continuous (identity only — holds no bars)
NASDAQ:AAPL:EQ                        equity
FX:EURUSD:SPOT                        spot
NSE:NIFTY:OPT:20260828:24650:CE       option
```

### How option identity is created

**Source of truth is observation, never the exchange master.** A contract earns identity because we
captured it, not because an exchange lists it. `instrument_master` is a provider staging table used
only to *resolve tokens for contracts we already observed*.

Two paths, one validated implementation (`OptionIdentityRegistrar::registerObservedContracts()`):

1. **Live (normal operation)** — `OptionChainCaptureService` registers any newly-seen contract as it
   captures it. One indexed `canonical_key` lookup per capture; returns nothing once a board is
   known. Runs outside the capture transaction and **swallows every error**: option data is
   non-backfillable, identity is fully recoverable, so if they conflict the capture wins.
2. **Recovery/backfill** — `php artisan market:seed-option-identity [--dry] [--underlying=X]`.
   Reads one representative capture per `(underlying, expiry, day)` and accumulates the union.

Validation applied by both (reject and log — **never repair**, because a guessed correction becomes a
contract that looks real forever):

- Underlying must be onboarded
- Expiry within `OPTION_IDENTITY_HORIZON_DAYS` (default 400)
- Strike numeric and > 0
- CE/PE only
- Ambiguous provider token → **create the identity, leave the mapping empty**. Identity is allowed to
  exist without a provider (~18% currently do).
- **Never** creates a collection policy.

---

## 4 · Collection

`collection_policies` is the **sole** collection authority. Config is seed metadata only.

| Column | Meaning |
|---|---|
| `scope_type` / `scope_id` | `product` (whole family) or `instrument` (one) |
| `fact_type` | `bars` · `quotes` · `option_chain` |
| `cadence_seconds` | Minimum interval — **enforced at runtime** |
| `provider_precedence` | JSON array, most preferred first |
| `is_active` / `live_enabled` | Authorisation |
| `backfill_enabled`, `history_depth_days` | History |
| `last_attempted_at` | When the policy was last swept |

Active today: **bars** 13 policies @60s · **option_chain** 9 @60s · **quotes** 9 @60s.

### Cadence is authoritative
`CollectionCadence` skips a policy until its own cadence is due. The scheduler's tick and a policy's
cadence are different things. Two subtleties that matter:

- The stamp is taken when a sweep **begins**, so a slow run cannot stretch its own cadence.
- A tick firing **5s early still counts as due**. Without that tolerance, a cadence equal to the
  scheduler interval silently *halves* collection — every run looks successful, there are simply
  fewer of them. This codebase has lost non-backfillable intraday data to exactly that.

---

## 5 · Acquisition paths

### 5a · Bars → `instrument_bars`

```
collection_policy → ProviderRouter → CandleAcquisition adapter → BarWriter → instrument_bars
```

`futures:sync-bars` every 2 min, 09:00–23:35 IST. `ProviderRouter` walks `provider_precedence`,
skips any provider that lacks capability/mapping/availability, tries the first eligible, falls back
on failure, and **records every decision** to `provider_health_events`. Deliberately no scoring, no
load balancing, no quota forecasting.

**Open interest** is attached from `instrument_quotes` for the same minute *before the first write* —
it must be, because `BarWriter` treats stored-NULL vs incoming-value as a conflict. A minute with no
quote keeps NULL rather than borrowing a neighbour's value. m1 only.

### 5b · Quotes → `instrument_quotes`

`futures:poll-quotes` every minute. Stores LTP, OI, circuit band, full best-5 depth JSON, **and**
top-of-book flattened into `bid`/`ask`/`bid_qty`/`ask_qty` (via `BookLevels::topOfBook()`) so it is
queryable — you cannot ask "where was the spread wider than X" of a JSON blob.

### 5c · Option chains → `option_chain_captures` + `option_chain_strikes`

`market:capture-chains --session=X --provider=Y` every minute, 09:00–23:35 IST, split per session so
no serial cycle exceeds the 1-minute budget. Sessions → providers in
`marketdata.capture.session_providers`: `nifty`/`nse` → kotak, `nse_sa`/`mcx` → smartapi.

Executable prices come from the depth the batch quote **already returns** — no extra API call.
`BookLevels::topOfBook()` picks best bid/ask **by price, not position**, and drops zero-padded levels:
feeds pad the book to five levels with `price=0`, and taking the minimum sell price off that padding
reports an **ask of zero** — an option that looks free, on exactly the illiquid far strikes a condor
is built from.

---

## 6 · Write invariants (`BarWriter`)

The canonical bar store has exactly one writer, and it enforces:

1. **Identical duplicates collapse** — re-running a window inserts nothing.
2. **Conflicting observations are REFUSED**, both sides, and logged. Last-write-wins is not a
   precedence rule, it is an accident of ordering.
3. **Bounded restatement** — inside the finalization window (bar length + 3 min grace) a correction
   is accepted and `revision` increments. Outside it, the stored bar is final.
4. `ts_utc` is **true UTC**. The +5:30 double-conversion defect that made candles and chains
   unjoinable came from writing local wall-clock.

---

## 7 · Reading: the point-in-time service

`PointInTimeMarketData` is the single read surface for replay, backtesting, validation, AI and
notebooks. **Never build a second one** — the moment the backtester's data source and the research
data source differ, they drift, and the backtest proves things about a dataset production never sees.

Contract — a fact is visible only if **its own timestamp** is at or before `asOf`:

```
bars           ts_utc      <= asOf
quotes         ts_utc      <= asOf
option chains  captured_at <= asOf
identities     not expired at asOf
```

Event time, not ingestion time: most history arrives by backfill, so filtering on when we collected
it would make every historical window empty. A contract not yet listed needs no rule — it has no
observations at or before `asOf`, so it returns nothing.

Windows are **clamped**, not rejected. `optionLeg()` is the multi-leg primitive: every leg of a
spread/condor prices from one board at one instant.

> **The one exception.** `PointInTimeMarketData` guarantees point-in-time correctness **except for
> revisions that overwrite historical values**. Only the current revision is stored, so a bar
> restated after `asOf` is served **corrected**. Research requiring revision-perfect reconstruction
> is **not supported** and would need bitemporal storage. Use `restatementsAfter()` to assert a
> window is unaffected.

Series addressing (`InstrumentRegistry::legacyStorageKey`): index/spot → `''`; continuous →
`'front'` (stitched point-in-time from dated contracts, roll seams left visible, never
back-adjusted); dated future → `'YYYY-MM-DD'`.

---

## 8 · Provider capability matrix

All rows probe-verified 2026-08-07. **No UNKNOWN remains.**

| | bars | quotes | OI | depth (sized book) | option chain | settlement |
|---|---|---|---|---|---|---|
| **smartapi** | ✅ | ✅ | ✅ | ✅ | ✅ | ❌ |
| **kotak** | ❌ *no history API* | ✅ | ✅ | ✅ | ✅ | ❌ |
| **fyers** | ✅ | ✅ | ✅ *+ prev_oi, ΔOI* | ❌ *bid/ask without sizes* | ✅ | ❌ |
| **twelvedata** | ✅ *(not NSE/BSE/MCX)* | ✅ | ❌ | ❌ | ❌ | ❌ |
| **bhavcopy** | ❌ | ❌ | ✅ | ❌ | ❌ | ✅ NSE/BSE |
| **csv** | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ |

`depth` means **a book with sizes**. Rebuild with `php artisan marketdata:verify-provider-capabilities`.

**Kotak gotchas:** quote type is `depth`, *not* `market_depth` (the SDK docstring lies; REST returns
`Invalid type`). Circuit band fields are `low_price_range`/`high_price_range`. Depth arrives in the
same `all` response capture already requests.

---

## 9 · Known gaps and data defects

| Item | Detail |
|---|---|
| **Crossed books** | 1,464 rows (0.29% of two-sided), **all Kotak** — `bid > ask`, impossible in a real book. A strategy could "arbitrage" a spread that never existed. Unresolved. |
| **2036 expiries** | CRUDEOIL/NATURALGAS captures stamped 2036-06-16/23, observed only 12–17 Jun 2026, stopping when their **2026** counterparts expired. A misparsed year. Identity refuses them (293 rejections); the capture rows remain. |
| **Index OI** | NULL and correct — an index is not a tradeable contract. |
| **Bars OI trailing edge** | The newest minute is briefly NULL (bar fetched before that minute's quote) and **self-heals** on the next sync inside the finalization window. |
| **Unmapped identities** | ~18% of option identities have no provider token. Addressable and replayable from captured history, but **not fetchable live**. |
| **Canonical coverage gaps** | BANKNIFTY/FINNIFTY/MIDCPNIFTY indices and INDIAVIX have no canonical bars → those series return **empty**. A data-population task, not a reader bug. |
| **No fill model** | Deliberate. The service answers *what was observable*; bid vs mid vs no-fill is a strategy decision. |

---

## 10 · Operations

```bash
# capture (scheduled — these are what the scheduler runs)
php artisan market:capture-chains --session=nifty --provider=kotak
php artisan futures:sync-bars [--force] [--dry]
php artisan futures:poll-quotes

# identity
php artisan market:seed-option-identity --dry --underlying=NIFTY   # recovery only
php artisan marketdata:onboard-global-test-universe [--live]

# provider state
php artisan marketdata:verify-provider-capabilities [--dry]
php artisan kotak:connect / fyers:connect            # unattended TOTP login
```

**Config flags**

| Flag | Default | Effect |
|---|---|---|
| `DATASET_LEGACY_CANDLE_MODE` | `false` | Read frozen `market_candles` (debug/migration only) |
| `OPTION_REGISTER_IDENTITY_ON_CAPTURE` | `true` | Live identity registration |
| `OPTION_IDENTITY_HORIZON_DAYS` | `400` | Expiry sanity bound |
| `MARKETDATA_FUTURES_ACQUISITION_ENABLED` | — | Bars + quotes lanes |

---

## 11 · Rules for future work

1. **Never add a second market-data read path.** Extend `PointInTimeMarketData`.
2. **Never let a research assumption into identity or collection.** Filters belong in the strategy.
3. **Never repair suspect data.** Reject, count, log. A guessed correction is indistinguishable from
   a real value forever after.
4. **Absence is a fact.** NULL means unobserved; 0 means observed-as-zero. Collapsing them turns
   "unknown" into "worthless".
5. **Capture beats everything.** Option/intraday data is non-backfillable. Anything that could fail
   a capture must be outside its transaction and must swallow its own errors.
6. **Provider symbology lives only in `provider_instrument_map`.** No provider name belongs in the
   engine, the router, or a strategy.
