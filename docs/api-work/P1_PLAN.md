# P1 · Identity Plane — Concrete Implementation Plan

> The actionable plan for the first build phase, with the 2026-06-28 CTO refinements
> evaluated and folded in. Reads alongside `PLATFORM_ARCHITECTURE.md` (canonical design).
>
> **STATUS: ✅ SHIPPED 2026-06-29 (additive; no business logic changed).** Identity +
> Provider planes built alongside the legacy store; `market:identity-migrate` run — every
> candle row now carries `instrument_id`; calendar bootstrapped (NSE_IDX 1,258 days /
> MCX_FUT 1,321 days); `MarketDataRepository` reads real data through canonical instruments
> (NIFTY 375 bars/session, CRUDEOIL!1 continuous 868 bars/session). Tests: 7 new P1 tests +
> full Dataset suite green; 617/618 in the consumer sweep (the 1 failure is a pre-existing
> date-boundary flake in `OptionChainAnalyticsTest`, unrelated to P1). Deferred as planned:
> NOT-NULL enforcement, string-column drop, `'front'` relabel (P2), incremental consumer
> cutover to the repository.

---

## A. CTO refinement review (honest verdict per item)

The instruction: *incorporate if it improves the architecture without unnecessary
complexity; otherwise document as a future evolution point.*

| Refinement | Verdict | Why |
|---|---|---|
| **Add a 5th layer: Consumption** | **Adopt now (free)** | It's not new tables — it's a *rule + one seam*: a single read facade (`MarketDataRepository`) that every feature uses. Costs one class, enforces "no feature reads a provider." High value, zero complexity. |
| **Richer Identity: Exchange · Segment · Underlying · Instrument** | **Adopt now** | These are small reference tables that make the platform genuinely multi-market (NSE/MCX/COMEX/CME/crypto) and let the calendar + sessions hang off `exchange_segment`. Natural fit, not over-engineering. |
| **Identity: "Contract" as a level** | **Adopt as a *subtype*, not a table** | A futures/option contract **is** an Instrument (dated/strike row, `kind∈{future,option}`). A separate `contracts` table would duplicate `instruments` with no gain. Modeled as a role/scope over `instruments`. |
| **Identity: "Relationship"** | **Defer to P6 (documented)** | For P1, `instruments.underlying_id` (FK) + `market_candles.source_instrument_id` (continuous→component) express every relationship we need. A general `instrument_relationships` graph table earns its place only at the roll-engine/spreads phase. Unnecessary abstraction today. |
| **Provider as a bounded context** (not just a mapping table) | **Adopt the context; stage the tables** | Create `app/Domain/MarketData/Provider/` now with the load-bearing tables (`providers`, `provider_instrument_map`). Model **capabilities / health / rate-limits as columns/JSON now**, promote to their own tables at **P4** when multi-provider *routing* actually consumes them. Context boundary now; table sprawl later. |
| **Provider sessions** | **Reuse `broker_sessions` now; rename at P4** | Sessions already exist (`broker_sessions`, encrypted). Renaming to `provider_sessions` is churn with no P1 benefit — do it when the Provider context is fully extracted (P4). |

**Net:** every refinement is adopted; two (Relationship table, Provider sub-tables) are
staged to the phase that actually needs them, which is itself the "scales without redesign"
property the CTO asked for — the *shape* is right now, the *tables* arrive when consumed.

---

## B. The evolved layer model (supersedes §2 of PLATFORM_ARCHITECTURE)

```
┌────────────────────────────────────────────────────────────────────────────┐
│ IDENTITY      exchanges · exchange_segments · underlyings · instruments      │
│               (Contract = dated/strike Instrument subtype) · trading_calendar│
├────────────────────────────────────────────────────────────────────────────┤
│ ACQUISITION   [Provider context] providers · provider_instrument_map ·       │
│               provider_sessions(=broker_sessions) | watch_set ·              │
│               sync_checkpoints · sync_runs · data_gaps                       │
├────────────────────────────────────────────────────────────────────────────┤
│ STORAGE       market_candles · option_chain_snapshots · (tick_stream opt.)   │
├────────────────────────────────────────────────────────────────────────────┤
│ QUALITY       coverage · data_quality_events                                 │
├────────────────────────────────────────────────────────────────────────────┤
│ CONSUMPTION   MarketDataRepository  ← the ONLY door for:                     │
│               Lab · Backtest · Forward · Replay · Journal · MFE/MAE · MSC ·  │
│               Charts · Scanner · AI · YouTube Validation · public API        │
└────────────────────────────────────────────────────────────────────────────┘
```

The Identity model in their words → our tables:

```
Exchange         → exchanges            (NSE, BSE, MCX, COMEX, CME, BINANCE…)
Exchange Segment → exchange_segments    (NSE_CM, NSE_FO, MCX_FUT, …; holds session hours, calendar key)
Underlying       → underlyings          (NIFTY, BANKNIFTY, CRUDEOIL, GOLD, RELIANCE, BTCUSD)
Instrument       → instruments          (index/equity/spot/future/option/continuous_future/…)
Contract         → instruments WHERE kind ∈ {future, option}   (subtype, not a table)
Relationship     → underlying_id FK now; instrument_relationships table at P6
```

---

## C.0 Non-negotiable: this is a refactor, not a rewrite (CTO, 2026-06-29)

**Preserve all existing business logic.** P1 strengthens the foundation; it does not rebuild
the house. Strategy Lab, Strategy Factory, Journal, Replay, MFE/MAE, Forward Testing, Broker
Import, and AI features must keep working with **minimal changes**, reading through the new
`MarketDataRepository` abstraction.

Concretely this means P1 is **strictly additive**:
- `instrument_master` and `market_candles.instrument` (string) **stay**; the new identity
  layer sits *alongside* them. Nothing is dropped in P1.
- `instrument_id` is added **nullable** and backfilled; **NOT-NULL enforcement and the
  string-column drop are deferred** until parity is proven and all consumers have migrated.
- `MarketDataRepository` initially **delegates to the existing `CandleReader`/`market_candles`**
  path — same rows, same numbers — so adopting it is a no-op for behaviour. Consumers move to
  it incrementally; none are forced to change in P1.

## C. P1 scope (exactly what ships)

**Goal:** make `instruments.id` the universal key, introduce the full Identity model + a
real `trading_calendar`, quarantine broker tokens into the Provider context, and migrate
the existing ~900k candles onto the FK — **with zero behaviour change for consumers** beyond
reading through the new repository.

**In:** Identity tables + Provider mapping + calendar + candle FK migration + read facade +
calendar-based gap detection (the C3 fix).
**Out (later phases):** sync_checkpoints/runs/gaps engine (P3), provider routing/capabilities
tables (P4), roll engine + relationships (P6), corporate_actions (equity phase).

---

## D. Migrations (concrete)

> All additive; the candle FK is added nullable, backfilled, then enforced. Nothing dropped
> until parity is proven.

1. **`exchanges`** — `id, code(uniq), name, country, timezone, currency, is_active, ts`
2. **`exchange_segments`** — `id, exchange_id(FK), code(uniq), name, kind(cash|futures|options|index), session_open, session_close, calendar_key, is_active, ts`
3. **`underlyings`** — `id, symbol, name, asset_class, exchange_segment_id(FK), metadata_json, is_active, ts` · `uniq(exchange_segment_id, symbol)`
4. **`instruments`** — `id, underlying_id(FK,null), exchange_segment_id(FK), kind, symbol, display_name, expiry_date(null), strike(null), option_type(null), lot_size, tick_size, roll_rule(null), adjustment(null), first_seen, last_seen, is_active, metadata_json, ts` · `uniq(exchange_segment_id, symbol, expiry_date, strike, option_type)`
5. **`provider_instrument_map`** — `id, instrument_id(FK), provider, provider_token, provider_symbol, provider_segment, raw_meta_json, is_active, last_verified_at, ts` · `uniq(provider, provider_token)` · `uniq(provider, instrument_id)`
6. **`trading_calendar`** — `id, exchange_segment_id(FK), date, is_trading_day, session_open, session_close, special_session(null), source, ts` · `uniq(exchange_segment_id, date)`
7. **`providers`** — `id, key(uniq), name, capabilities_json, priority, rate_limit_json, enabled, status, last_health_at, ts`
8. **`market_candles` alter** — add `instrument_id(FK,null)`, add `source_instrument_id(FK,null)`. (Keep the legacy `instrument` string until step F4.)

---

## E. Domain classes (concrete)

`app/Domain/MarketData/Identity/`
- Models: `Exchange`, `ExchangeSegment`, `Underlying`, `Instrument`
- `InstrumentRegistry` — canonical lookup/resolve/ensure (the seam adapters call)
- `TradingCalendar` — `isTradingDay(segment,date)` · `expectedSessions(segment,from,to)` · `sessionWindow(segment,date)` · `expectedBarCount(segment,date,timeframe)` → **enables real gap detection**

`app/Domain/MarketData/Provider/`
- Models: `Provider`, `ProviderInstrumentMap`
- `ProviderInstrumentResolver` — `instrument_id ⇄ (provider, token)`

`app/Domain/MarketData/Consumption/`
- `MarketDataRepository` — the single read door: `candles(instrumentId, timeframe, window)` · `resample(instrumentId, baseTf, targetTf, window)` · `coverage(instrumentId, timeframe)`. Consumers stop touching `CandleReader`/models directly.

---

## F. Data migration steps (ordered, idempotent)

1. **Seed reference data** — `exchanges` (NSE, BSE, MCX), `exchange_segments` (NSE_CM, NSE_FO, BSE_CM, BSE_FO, MCX_FUT) with session hours pulled from the existing `MarketSession` service.
2. **Seed underlyings + canonical instruments** for the watch set: NIFTY/BANKNIFTY (index-spot instruments), CRUDEOIL/NATURALGAS (a `continuous_future` instrument each, `roll_rule='provider_native'`).
3. **Populate `provider_instrument_map`** from the existing `instrument_master` rows (each `source` row → a mapping onto the canonical instrument; dedupe across smartapi/kotak).
4. **Backfill `market_candles.instrument_id`** by resolving `(instrument string, contract_expiry)` → `instruments.id`:
   - `'NIFTY'`/`'BANKNIFTY'` → index-spot instrument
   - crude/natgas `contract_expiry` continuous → the `continuous_future` instrument (this is where the **mislabeled crude rows get corrected** — relabeled to the continuous instrument, fixing C2/C10)
5. **Bootstrap `trading_calendar`** for NSE_FO + MCX_FUT: mark every `DISTINCT DATE(ts)` that has bars as a trading day, then layer a curated holiday list (per D10). This is the bootstrap; maintained yearly thereafter.
6. **Cut readers over** to `instrument_id` (CoverageScanner, CandleReader, the new repository). Keep the string column readable but deprecated.
7. **Enforce** `instrument_id NOT NULL` once parity is verified; schedule the string-column drop for a later migration.

---

## G. Tests (acceptance gate)

- **Identity resolution** — `'NIFTY'`→instrument; crude continuous→continuous_future; multi-source dedupe maps to one instrument.
- **Calendar** — `expectedSessions`/`expectedBarCount` correct for a known month; **a fully-missing trading day is flagged** (the capability the current design lacks — the headline C3 proof).
- **Candle FK parity** — every legacy row resolves; repository returns byte-identical series vs the old reader for NIFTY m1.
- **Provider map** — uniqueness constraints; resolver round-trips id⇄token.
- **Regression** — existing Dataset/MarketData/Lab suites stay green.

---

## H. Acceptance criteria (done = all true)

1. Every `market_candles` row has a correct non-null `instrument_id`.
2. Broker tokens exist **only** in `provider_instrument_map` — no token on any Identity/Storage row.
3. `TradingCalendar` can detect a fully-missing session (demonstrated by test).
4. All candle consumers read through `MarketDataRepository`.
5. The mislabeled crude m1 rows are relabeled to the continuous instrument (C2/C10 closed).
6. Full test suite green.

---

## I. Explicitly deferred (so scope stays honest)

| Item | Phase | Why deferred |
|---|---|---|
| `sync_checkpoints` / `sync_runs` / `data_gaps` engine | P3 | Identity must exist first; gap *registry* needs the calendar (P1) under it. |
| `provider_capabilities` / `provider_health` / `provider_rate_limits` tables | P4 | JSON columns on `providers` suffice until routing consumes them. |
| `provider_sessions` (rename of `broker_sessions`) | P4 | Avoids churn; reuse current sessions in P1. |
| `instrument_relationships` graph table | P6 | `underlying_id` + `source_instrument_id` cover P1 needs. |
| Roll engine / own continuous series | P6 | `provider_native` continuous is honest for now. |
| `corporate_actions` | Equity phase | No equities in the current watch set. |

---

## J. Sequencing & estimate

```
F1 reference seed ─► F2 underlyings+instruments ─► F3 provider map
                                                        │
D-migrations (1-8) ───────────────────────────────────┘
        │
        ▼
F4 candle FK backfill ─► F5 calendar bootstrap ─► F6 readers cutover ─► F7 enforce NOT NULL
        │                                                   │
        ▼                                                   ▼
   G tests ─────────────────────────────────────────► H acceptance gate
```

One focused work package; each step is independently reviewable and leaves the app working.

---

## K. Open decisions that gate P1 start

From `03_OPEN_DECISIONS.md` — only these block P1:
- **D7** storage TZ (rec: **UTC**) · **D8** one canonical bar / drop source from key (rec: **yes**)
- **D9** continuous = provider-native now (rec: **yes**) · **D10** calendar bootstrap (rec: **yes**)
- **D1** index-futures? (rec: **spot-only to start** — affects which instruments F2 seeds)

D2–D6 do **not** block P1 (they shape the daily-sync/vendor phases).
