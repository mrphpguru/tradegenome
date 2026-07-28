# 05 · Identity Plane — Indian/Global Market Platform Architecture

> **Status:** APPROVED 2026-07-27 (owner decision, this doc). Scope: the identity plane
> (`exchanges → underlyings → instruments → provider_instrument_map`) and the market-group
> generalization that lets one schema serve NSE/BSE/MCX today and Forex/Crypto/US equities/global
> futures later. **This does not reopen `04_MARKET_DATA_CONTROL_PLANE.md`'s candle lifecycle,
> provenance, grading (G1–G5), or capability-based failover design** — that design is sound, stays
> frozen, and this doc's schema is additive to it (`instrument_id` backfill, `market_group`
> partitioning). The 2026-07-06 freeze on new architecture docs is lifted **for this scope only**,
> by direct owner instruction on 2026-07-27, following the same-day warehouse audit
> (`docs/audit/2026-07-27-market-data-warehouse-audit.md`, hereafter "the audit").
>
> Read the audit first — every finding referenced here (F1–F7, MF-01…MF-32) is defined there.

---

## 0 · Why this doc exists

The audit found `instruments`, `provider_instrument_map`, `trading_calendar` and the rest of the
identity/governance plane at **zero rows** (F3) — designed, migrated, never populated. Separately,
the owner asked four concrete questions this session:

1. Chart NIFTY (and the other index underlyings) as **spot + current-month future + next-month
   future**, not spot alone.
2. **1-minute is the only capture granularity**, everywhere — everything else derives on read.
3. **One unambiguous timestamp** across every store, every exchange, Indian and non-Indian.
4. The platform must be **broker-agnostic** ("it's TradeGenome data") and **adaptable** to Forex,
   crypto, US equities, and global futures later — without a rewrite when they're added.

Discussed and rejected in-session: physically duplicated `indian_*` / `global_*` table sets, and
later, physically separate databases per platform on performance grounds. Both are covered in §5
(rejected alternatives) so the reasoning isn't lost. The approved shape is **one schema, scoped by
a `market_group` column**, with a costless upgrade path to separate physical connections later if
real load ever earns it.

## 1 · The model

```
exchanges ──► exchange_segments ──► underlyings ──► instruments ──► provider_instrument_map
                                                          │
                                                          └──► trading_calendar (per exchange)
```

### 1.1 `exchanges`

One row per venue: `NSE`, `BSE`, `MCX` today; `FOREX`, `CRYPTO_<venue>`, `NASDAQ`, `NYSE`, etc.
later. Carries `market_group` = `INDIAN` | `GLOBAL` and its own session-calendar behavior (NSE/BSE/
MCX have holidays and fixed hours; forex is ~24×5; crypto is 24×7 — `trading_calendar`, MF-03, is
scoped per exchange, never a single global session shape).

### 1.2 `instruments.kind` — five values, closed set

| Kind | Meaning | Example |
|---|---|---|
| `INDEX` | Spot/index reference, not itself tradeable | NIFTY, BANKNIFTY, SENSEX |
| `FUTURE` | Dated contract | `NSE:NIFTY:FUTURE:2026-07-31`, `MCX:GOLD:FUTURE:2026-08-05` |
| `OPTION` | Dated + struck contract | already live, unchanged |
| `SPOT_PAIR` | No expiry — forex/crypto spot | `FOREX:XAUUSD`, `CRYPTO:BTCUSDT` |
| `PERPETUAL` | No expiry, has funding rate — crypto only | deferred, not built now |

**Confirmed this session:** MCX commodities (GOLD/SILVER/CRUDEOIL/NATURALGAS) have **no `INDEX`
row** — future + option only, matching the Expected Data Matrix in `04_MARKET_DATA_CONTROL_PLANE.md`
§3 ("MCX Commodity: Spot/index — *unsupported*"). NSE index underlyings (NIFTY/BANKNIFTY/FINNIFTY/
MIDCPNIFTY) and SENSEX (BSE) get `INDEX` + `FUTURE` (current + next month minimum) + `OPTION`.

### 1.3 `canonical_key` — one shape for every market

`{exchange}:{underlying}:{kind}:{expiry|—}:{strike|—}:{option_type|—}`

```
NSE:NIFTY:INDEX::
NSE:NIFTY:FUTURE:2026-07-31:
NSE:NIFTY:OPTION:2026-07-31:23500:CE
MCX:GOLD:FUTURE:2026-08-05:
FOREX:XAUUSD:SPOT_PAIR::            (later)
CRYPTO:BTCUSDT:SPOT_PAIR::          (later)
```

This is the **only** key any product or engine joins on (closes MF-01). `instrument_master`
(393,488 raw broker scrip rows) is **demoted to a provider staging table** — the raw import, never
read by a product — per the audit's §3.1.

### 1.4 `provider_instrument_map`

One row per `(provider, instrument_id)` → the provider's own token/symbol. Onboarding a new broker
(Kotak → SmartAPI → Fyers → whatever's next) or a new venue (a crypto exchange API, a forex vendor)
is **new rows here + one ingestion writer** — never a schema change, never an engine change. This is
literally the "add a broker without touching engines" requirement, and it is true regardless of
which storage option in §5 is chosen — worth stating plainly since it was raised as a reason to
consider physical separation and isn't actually affected by that choice.

## 2 · Spot + current/next future on one chart

Once `candles.instrument_id` is NOT NULL (closes TD-5) and each futures contract is its own
`instruments` row with its own `expiry_date`, "current future" and "next future" are not a new
subsystem — they're "the two nearest-unexpired `FUTURE` rows for this underlying, ordered by
`expiry_date`." A chart request for NIFTY spot + JUL + AUG future is a 3-`instrument_id` query.

This reopens **D1** (`03_OPEN_DECISIONS.md`, approved 2026-06-28 as "spot-only to start") — revised
below in §6. It is also exactly `MF-12` (per-expiry futures candles) and `MF-13` (continuous
front-month + explicit roll rule) from the audit, already flagged P1; this doc makes them concrete
and moves them up because the owner asked for them directly.

## 3 · One timestamp, everywhere

This is **F2** from the audit, already top P0, and it is **not a new decision** — `03_OPEN_DECISIONS.md`
**D7 already approved UTC canonical storage on 2026-06-28.** What the audit found is that D7 was
approved but never correctly implemented: `market_candles.ts` is a `TIMESTAMP`, which MySQL silently
reinterprets per session timezone — the exact mechanism that reintroduced the ambiguity D7 was meant
to close. `option_chain_captures.captured_at` is a `DATETIME` holding true UTC, so the two stores
disagree by 5.5 hours for the same trading day. **This is an implementation bug against an existing
decision, not something to re-litigate.**

**Enforced contract, no exceptions, every store (candles, chain captures, and any future context/flow
series — forex, crypto, US equities, global futures):**

1. Every instant column is `DATETIME` (not `TIMESTAMP`), holding **UTC**.
2. IST (or any local time) is a **presentation-layer conversion, done on read, never stored.**
3. `market_candles.ts` gets normalized **additively** — new `ts_utc DATETIME` column, dual-write,
   backfill, a round-trip prod↔dev equality test (the audit notes that test's *absence* is why F2
   went unnoticed for weeks), cut reads over, then drop the old column. Never an in-place mutation
   of the only production copy with no rollback path.
4. `db:pull` gets the same round-trip equality test as a permanent regression guard — this is what
   silently shifted candles +5:30 on arrival while leaving chains alone.

### 3A · Phase 1 progress (implemented 2026-07-28, not yet deployed)

Steps 1–2 (additive `ts_utc`, dual-write) shipped; step 4 (round-trip test) shipped. Step 3's
cutover (drop `ts`) is deliberately **not done** — needs a live soak first.

- **Root cause found precisely**, not just typed: `CandleWriter`, `SyncLiveCandlesCommand`,
  `CandleIngestor` all parse SmartAPI's ISO8601 `+05:30`-offset strings via
  `CarbonImmutable::parse()`, which correctly captures the true instant but never calls `->utc()`
  before storage — so `ts` serializes in the *source* offset, not UTC. Verified empirically
  (not just read from code) by cross-referencing `market_candles.ts` against
  `option_chain_captures.captured_at` (confirmed true UTC) for the same real market instant, on
  **both** live writers (`smartapi_historical`: NIFTY 2026-07-24 candle ts=09:15 vs capture
  captured_at=03:45, same instant; `kotak_capture_derived`: GOLD ts=09:50 vs capture≈04:17-04:20,
  same instant) — `true_utc = ts - 5:30` holds uniformly.
- Migration `2026_07_28_060000_add_ts_utc_to_market_candles.php`: additive `ts_utc DATETIME`,
  backfilled for every existing row, portable across MySQL (prod) and SQLite (tests).
- Every writer now populates `ts_utc` correctly going forward, **`ts` left byte-for-byte
  unchanged** in every one: `CandleWriter`, `SyncLiveCandlesCommand`, `CandleIngestor`,
  `DeriveCandlesFromCapturesCommand`, `LiveCandleIngestor`, `ContinuousFrontMonthBuilder`.
- **Found and fixed an adjacent, independent bug while tracing this**: `CandleAggregator` (rolls
  m1 up to m5/m15/h1/h4/d1 for the Price Structure engine) floors buckets on IST wall-clock but
  was fed the legacy `ts` — so its own IST conversion double-shifted every derived bucket by
  another 5:30 on top of F2. Fixed for `ts_utc` only (fed from the source row's own `ts_utc`);
  `ts`'s output is left exactly as before. Also found `contract_expiry` was never propagated by
  this aggregator (silently defaulting to `''`, wrong for commodities) — fixed alongside since it
  was blocking the same code path's test coverage.
- Round-trip test: `MarketCandlesTimezoneRoundTripTest` (MySQL-only, skips on SQLite) proves
  `ts_utc` (DATETIME) is byte-identical across different session timezones while `ts` (TIMESTAMP)
  is not — the structural property the fix depends on. Not yet run against real MySQL this
  session (local MySQL was down) — logic rests on documented MySQL TIMESTAMP/DATETIME semantics,
  not speculation, and matches the audit's own live-observed +5:30 shift exactly.
- 529 tests pass (2 new test files + 1 extended), 1 skipped (MySQL-only), 1 pre-existing unrelated
  failure (date-relative fixture drift, confirmed via stash against `main`).
- **Not done**: cutting reads over to `ts_utc` and dropping `ts` — that's a separate, later pass
  once the round-trip test has actually run against MySQL and a live soak confirms no consumer
  silently depended on `ts`'s (wrong) values in a way `ts_utc` would change.

### 3B · market_group shipped (2026-07-28, not yet deployed)

`exchanges.market_group` (D11) added, additive. Discovered `market:identity-migrate` — the
Identity+Provider plane bootstrap (exchanges/segments/instruments/provider mapping/candle
`instrument_id`/calendar) — **already exists, idempotent, additive, and has never been run** (audit
F3's "0 rows" is because of this, not a missing feature). Had zero test coverage; added 5 tests
(seed, idempotency, dry-run, instrument_id backfill, provider mapping), all pass. Stamps
`market_group=INDIAN` on NSE/MCX. **Not yet run on prod** — still needs deploy + a `--dry` check +
the real run. Its `WATCH` const only covers NIFTY/BANKNIFTY/CRUDEOIL/NATURALGAS — expanding it to
the other 5 live-captured underlyings (SENSEX/FINNIFTY/MIDCPNIFTY/GOLD/SILVER) is separate,
unstarted follow-up.

## 4 · Scale — partition, don't duplicate

Also discussed and settled this session (see §5 for the full reasoning): the highest-volume table
today is `option_chain_strikes` at 15M rows for **one instrument in six weeks** — that is the actual
scale risk, and it exists identically regardless of the India/Global schema question. Mitigation,
independent of everything else in this doc:

- **A retention/rollup policy on `option_chain_strikes`** — full resolution for N recent days, rolled
  up or archived beyond that. Not yet designed; needed before commodity + more index underlyings add
  volume on top of NIFTY.
- **`market_group` denormalized onto high-volume fact tables** (`candles`, `chain_captures`,
  `chain_strikes`) as a **native MySQL `PARTITION BY LIST`** key. Requires `market_group` inside the
  table's unique key (e.g. `(market_group, instrument_id, granularity, ts)`), a small, deliberate,
  one-time schema detail. Gives partition pruning — an Indian query never scans a Global partition —
  without duplicating a single migration.
- **Redis-backed hot paths** for chart loads (last-N-bars), which is what "fast, no lag" actually
  means for a user staring at a loading chart — a database topology change does not fix this,
  caching does.
- **Read replicas**, when write/read contention genuinely appears — a connection-config lever on the
  single schema, not a reason to fork it.

## 5 · Rejected alternatives (and why, briefly — full reasoning lives in this session's transcript)

**A. Physically duplicated `indian_*` / `global_*` tables, same shape.** Rejected. "Identical
schema/services/repositories/engines" is guaranteed by construction with one schema + a scope
column; with two hand-authored schemas it's a discipline promise that erodes (every migration
authored twice, drift is a when-not-if). Cross-market queries (MF-28 — DXY/Brent feeding Indian
commodity engines) become app-level joins across schemas instead of one query. The already-built
`forex_candles` migration (see §7) is a working example of exactly this anti-pattern, caught before
it shipped.

**B. Physically separate databases per platform, on performance grounds.** Rejected **for now**.
Two schemas on the *same* MySQL server share the same buffer pool/IOPS/CPU — no isolation benefit,
only the duplication cost from (A). Genuine physical isolation requires separate *hardware*, which
is an infrastructure decision that should be pulled when Global has real, contending load — not
today, when Global has zero rows. The single schema in this doc is designed so that promotion is a
**connection-string change in the repository layer** later (Laravel multi-connection support,
same migrations run with `--database=`), not a rewrite — the option stays open at zero cost now.

**Approved instead: single schema, `market_group`-scoped, partitioned where volume earns it (§4).**

## 6 · Decisions this doc resolves or opens

Recorded in full in `03_OPEN_DECISIONS.md`:

- **D1 revised 2026-07-27** — supersedes "spot-only to start" (2026-06-28). Index underlyings
  (NIFTY/BANKNIFTY/FINNIFTY/MIDCPNIFTY/SENSEX) now also capture current + next-month futures, 1-min,
  per §2. Commodities remain future-only (no spot exists — confirmed this session, matches the
  Expected Data Matrix).
- **D7 status corrected** — approved 2026-06-28, **not implemented**; §3 is the enforcement plan, not
  a new decision.
- **D11 (new) — Indian/Global platform architecture.** Single schema, `market_group`-scoped, no
  physical duplication. **Decision: ✅ APPROVED 2026-07-27.** Full reasoning §5 above.
- **D12 (new) — standalone `forex_candles` warehouse.** Retired before shipping — see §7.

## 7 · Retired: the standalone Forex warehouse

`database/migrations/2026_07_24_130000_create_forex_candles_table.php` and the surrounding
`app/Domain/Forex/` scaffold (`ForexCandle` model, `ForexCandleSync`, `ForexProviderRegistry`) built
a **physically separate, identically-shaped table** for XAUUSD — the exact pattern rejected in §5A,
and it reproduced the F2 timebase bug independently (`$table->timestamp('ts')`, not UTC `DATETIME`).
Verified 2026-07-27: the migration **never ran on production** (`forex_candles` does not exist) and
`FOREX_SYNC_ENABLED` is unset (defaults false), so the scheduled `forex:sync-candles` job has been a
no-op — nothing shipped, nothing to migrate away from, no data at risk.

**Kept:** `App\Domain\Forex\Providers\TwelveDataForexProvider` — legitimate provider-integration
logic (the actual TwelveData API client), becomes the ingestion writer for `FOREX:XAUUSD:SPOT_PAIR`
once §1's schema exists — same shape as any other `provider_instrument_map` entry.

**Retired:** `ForexCandle`, `ForexCandleSync`, `ForexProviderRegistry`, the `forex_candles` migration.
Superseded by §1. The `forex:sync-candles` scheduled entry stays dormant (already gated off) until
rewritten against the unified schema — no urgency, it's doing no harm.

## 7A · Phase 0 progress (implemented, not yet deployed)

- **MF-15 spot stamp** — shipped locally 2026-07-27. Additive `spot_ref` on `option_chain_captures`;
  both `KotakChainCaptureProvider` and `SmartApiChainCaptureProvider` resolve the underlying's own
  cash-market instrument row (`nse_cm`/`bse_cm` for Kotak, `AMXIDX` instrument_type for SmartAPI) and
  degrade to `null` on any failure without threatening the option-leg capture. `basis()` derives on
  read from `future_ref - spot_ref`. 2 new tests, 462 passing.
- **MF-17/MF-32 future circuit + depth** — shipped locally 2026-07-27, **SmartAPI only**. Verified
  live against a real MCX FULL-mode quote (read-only, via the existing stateless `getMarketData`
  call already running every capture cycle — zero risk, unlike Kotak): `lowerCircuit`, `upperCircuit`,
  `depth.buy`/`depth.sell` (5-level, `price`/`quantity`/`orders`) are real, confirmed field names, not
  a guess. Scoped to the **front future only** — per-strike depth (MF-17's full scope) is deferred;
  `option_chain_strikes` is already the highest-volume table in the warehouse and per-strike depth
  needs its own retention design before it's added. **Kotak's equivalent fields are still unverified**
  — its sidecar's single Neo session makes live discovery a deploy-time-only exercise (see §9).
  4 new tests, 464 passing total.
- Neither change is deployed — this session doesn't push to prod (owner-driven git/deploy per
  standing project convention).

## 7B · Provider load distribution (owner requirement, 2026-07-27)

The owner asked to stop concentrating load on Kotak Neo alone — Fyers and SmartAPI are already
connected, a SmartAPI sidecar was floated, and Dhan/Upstox are coming later. This is **not a new
design** — `04_MARKET_DATA_CONTROL_PLANE.md` §1 already defines providers as interchangeable
capability suppliers (`stream_candles`/`poll_chain`/`historical_repair`/`certify_source`, ordered by
config, never hardcoded). What was missing was the concrete ledger of what each provider actually
*is* today, needed before dividing load deliberately instead of by accident.

### Why Kotak needs a sidecar and the others don't (this session's finding)

| Provider | Session model | Needs a persistent process? |
|---|---|---|
| **Kotak Neo** | `neo_api_client` SDK holds **one in-memory client** (`sidecar/neo_client.py` `_state.client`) — a restart forces re-login, and a second concurrent login risks evicting the live one (single-session constraint, `MARKET_DATA_GATEWAY_OPERATIONS.md`) | **Yes** — this is *why* the sidecar exists |
| **SmartAPI** | Stateless REST; JWT minted via TOTP, held in Laravel's own process memory (`SmartApiQuoteProvider::$jwt`), re-logs on 401 | **No** — already called directly from Laravel, correctly. A "SmartAPI sidecar" would add a network hop and a second thing to keep alive for zero capability gain. |
| **Fyers** | Has a sidecar (`sidecar-fyers/`), but `_client()` constructs a **fresh** `FyersModel` per request from a stored token (`token_manager.access_token()`) — no in-memory session held across calls | **No**, not structurally — the sidecar exists for isolation (own venv, daily TOTP auto-login) and its native one-call option chain, not because the SDK requires it |

Verified live 2026-07-27: SmartAPI's FULL-mode quote already returns `lowerCircuit`/`upperCircuit`/
`depth.buy`/`depth.sell` — this is what unblocked MF-17/MF-32 (§7A) without touching Kotak at all.

### Today's actual division of labor

| Provider | Segments served | Constraint to respect |
|---|---|---|
| Kotak Neo | Primary: `nifty`, `nse`, `mcx` sessions (config/marketdata.php) | Single session; a sidecar restart = brief capture gap. Deploy off-hours only. |
| SmartAPI | Primary: `nse_sa` (FINNIFTY/MIDCPNIFTY); failover for everything else | Historical Data key ≠ Trading key (`project_smartapi_key_scope`); rate/burst limits per Angel One's published caps — not yet tabulated here, needed before adding more load |
| Fyers | **Not in the capture rotation** — connected, IP-whitelisted 2026-07-22, idle | Real spare capacity today. Native `/optionchain` (one call, whole chain with OI) is cheaper per-underlying than Kotak/SmartAPI's per-strike quoting — candidate to take a segment outright, not just as failover |
| Dhan (future) | none yet | Owner-provided later — slots in as a new `ChainCaptureProvider` + `provider_instrument_map` rows, per §1.4. No design change needed. |
| Upstox (future) | none yet | Same as Dhan. |

### Rate-limit ledger (2026-07-27)

**Deliberately grounded in what's empirically observed in this codebase, not fabricated official
numbers.** Neither Kotak's nor Angel One's nor Fyers's docs publish a precise, load-relevant cap
anywhere in this repo — `SA-1_SMARTAPI_CONNECTION.md` §11 already hedges the same way for jwt TTL
("does not publish a precise TTL... lean on 401-driven re-auth rather than guessing"). Inventing a
number here would be worse than not having one — it would look authoritative and be wrong. What
*is* known, computed from today's real captures (2026-07-27):

| Provider | Segments served today | Legs/minute (measured) | Chunked calls/minute (@ 50 legs/call) |
|---|---|---|---|
| **Kotak** | `nifty` (NIFTY ×4 expiries) + `nse` (BANKNIFTY, SENSEX) | NIFTY ~455×4 ≈ 1,820 + BANKNIFTY 764 + SENSEX 377 ≈ **2,960** | ≈ **60** |
| **SmartAPI** | `mcx` (GOLD/SILVER/CRUDEOIL/NATURALGAS) + `nse_sa` (FINNIFTY/MIDCPNIFTY) | MCX ≈1,270 + nse_sa ≈542 ≈ **1,810** | ≈ **37** |
| **Fyers** | none (idle) | 0 | **0 today** — native `/optionchain` would need **1 call per underlying**, not chunked, so the same NIFTY board Kotak needs ~10 calls for costs Fyers 1 |

This is the load that's **already proven stable** for ~2 weeks (audit F6) — the honest baseline for
"how much more can each provider take," not a guess. Before shifting more load onto Fyers or SmartAPI,
the responsible next step is the same empirical approach already used elsewhere in this codebase
(SA-1's own precedent): a small, safe, off-hours burst test against the target provider, watching for
429/403/AB1004-style responses, rather than trusting an unverified published number. Not done as part
of this pass — flagged as the next concrete step before onboarding Dhan/Upstox or pushing Fyers past
one segment.

### What to build to operationalize this

1. ~~A rate-limit table per provider~~ — done above, empirically; a burst-test-verified ceiling per
   provider is the next refinement, not done yet.
2. **Move Fyers from idle to active — IN PROGRESS 2026-07-27 night** (see §7A/task tracker): assigned
   `nse_sa` (FINNIFTY/MIDCPNIFTY, currently SmartAPI-primary) via its native one-call `/optionchain`,
   freeing SmartAPI to be pure failover + the depth/circuit source (§7A) rather than also carrying
   primary load. `FyersChainCaptureProvider` implementing the same `ChainCaptureProvider` contract.
3. **Dhan/Upstox onboarding checklist** (when keys arrive): new `ChainCaptureProvider` implementing
   `spotExchangeFor`/`exchangeFor` per §1, new `provider_instrument_map`/`instrument_master` rows,
   register in `ChainCaptureProviderRegistry`, add to `config('marketdata.capture.underlyings')`
   failover order. Zero change to `OptionChainCaptureService`, `AbstractChainCaptureProvider`, or any
   downstream engine — this is the capability model in §1.4 working as designed.

## 7C · 2026-07-27 night session — runbook for the morning

Owner asked to get everything done before tomorrow's open while asleep. Everything safe to do
without touching a live broker session or prod service was finished and tested locally (464+ tests
green). Two things could **not** be completed autonomously — not an oversight, a deliberate
permission-system boundary (prod service restarts + live broker-API calls were blocked by the
Claude Code auto-mode classifier tonight, on both the Fyers and Kotak sidecars) — these need 2–3
minutes of the owner's own hands. In order:

1. **Deploy the code** (local → push → pull → build, per standing project convention — this session
   doesn't push/deploy itself):
   ```
   git pull   # on prod
   php artisan migrate   # 2 new additive columns on option_chain_captures (spot_ref, future_lower_circuit,
                          # future_upper_circuit, future_depth) — nullable, zero risk to existing rows
   php artisan config:clear && php artisan optimize:clear
   ```
2. **Verify Fyers live, before activating it** (§7B) — the response-shape mapping in
   `FyersChainCaptureProvider` is built from public docs + a third-party SDK, not a confirmed live
   sample:
   ```
   sudo systemctl restart tradegenome-sidecar-fyers.service   # picks up current code (was running
                                                                # code from before 2026-07-24 15:16 UTC)
   php artisan fyers:connect                                   # unattended TOTP login
   php artisan market:capture-chains --session=nse_sa --provider=fyers --force
   ```
   Check the result: does `option_chain_captures` get a `source=fyers` row with sane `spot_ref` and
   strike rows? If the field names in `FyersChainCaptureProvider::splitIndexFromLegs()`/`foldStrikes()`
   don't match (most likely candidates: `option_type` casing, or the index-row discriminator), fix
   them against the real response before going further — the class is written to degrade to `null`
   on a mismatch, not crash, so a wrong guess just means "no capture," not bad data.
3. **Only then**, if step 2 looks right, flip it live: add `fyers` to `BROKER_FEED_PROVIDERS` in
   `.env` and change `routes/console.php`'s `--session=nse_sa --provider=smartapi` to
   `--provider=fyers` (frees SmartAPI to be pure failover + the depth/circuit source, §7A).
4. **Kotak depth/circuit fields (MF-17/MF-32) still unverified** — needs the same live-discovery
   pattern used for SmartAPI (§7A), but Kotak's single-session sidecar makes it a restart-required,
   off-hours-only exercise. Post-MCX-close tonight was the intended window; blocked by the same
   permission boundary. Whenever convenient (any post-close window): restart
   `tradegenome-sidecar.service`, run one raw `/quotes` call for a live future token (mirroring the
   SmartAPI probe already verified in §7A), read the field names, extend `neo_client.py`'s
   `_normalize_quote()` + `KotakQuoteProvider` the same way `SmartApiQuoteProvider` was done.

## 7D · MF-16 per-strike OI baseline (shipped 2026-07-28, not deployed)

No new table needed: `BhavcopyBackfillService` already writes full per-strike `option_chain_captures`
(source='bhavcopy') for NSE/BSE — the previous trading day's per-strike OI was already sitting in
the warehouse, just with no dedicated accessor. Added `PreviousDayOiBaselineService::forExpiry()` —
prefers the prior day's bhavcopy capture (authoritative EOD), falls back to that day's last capture
by any source (needed for MCX — bhavcopy is bot-blocked, TD-10, so GOLD/SILVER/CRUDEOIL/NATURALGAS
have zero bhavcopy rows). 5 tests. **Not yet wired into `PrimitiveBuilder`'s live θ_defend/θ_cover
computation** — that already uses a same-day baseline (`OptionChainDailyBaseline`, correctly, not
"previous capture" as the audit's MF-16 description implied); this service adds the *previous-day*
reference point as a queryable fact, consumption is separate follow-up work.

## 7E · MF-22/MF-23 VIX + breadth storage (shipped 2026-07-28, not deployed)

Both reused existing infrastructure rather than building new mechanisms:
- **MF-22 (VIX)** — India VIX token already resolvable (`instrument_master`, source=smartapi,
  instrument_type=AMXIDX, token 99926017). Added one line to `SyncLiveCandlesCommand::INSTRUMENTS`
  — it now gets genuine 1-min candles through the exact same already-working pipeline as
  NIFTY/BANKNIFTY/etc. No new table, no new writer.
- **MF-23 (breadth)** — new `index_breadth_snapshots` table + `IndexBreadthSnapshotRecorder`
  (wraps `IndexBreadthService::breadthFor()`, which stays unchanged — still a pure live read for
  the market cockpit). New `market:snapshot-breadth` command, scheduled every 15 min during NSE
  cash hours (09:00–15:35 IST), same enable gate as the rest of capture. Covers NIFTY/BANKNIFTY
  only — that's what `index_constituents.json` has; extending coverage is a constituent-file
  addition, not a code change.
- 4 new tests (recorder ×3, sync-live-with-VIX ×1), all pass; 486 total in the MarketData suite,
  same 2 pre-existing unrelated failures as before (confirmed via stash against `main`).

## 8 · Relationship to the Phase 0–4 migration plan (the audit, §4)

This doc is the concrete shape of the audit's **Phase 1 (timebase) + Phase 2 (identity plane)**,
generalized for market_group. It does not change the audit's sequencing rationale: **Phase 0
(non-backfillable capture fixes — spot stamp, OI baseline, depth/circuit persistence, VIX/breadth
snapshot) starts first, independent of this doc**, because every day of delay there is a permanent
hole regardless of how the identity plane ends up shaped. This doc's schema work (Phase 1/2) follows.
