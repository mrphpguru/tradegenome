# API Work — Market Data Sync

> Canonical working folder for **how TradeGenome pulls, stores, and keeps market
> data current** from broker/data APIs (SmartAPI, Kotak Neo) — historical backfill
> *and* live continuation, across spot / futures / option-chain data.
>
> This folder is the **operational source of truth** for the data-sync program.
> The long-term vision lives in `docs/marketdataarchitecture.md` (north-star);
> this folder is the build-now reconciliation of that vision with the code as it
> actually exists today.

## Why this folder exists

The data layer grew organically (historical backfill, forward-test feed, 5-min
option-chain capture) and the mental model got muddy: *what comes from where, what
is "live" vs "historical", and how do the two meet without duplication?* These docs
fix one clear architecture so every future change (new instrument, new granularity,
new source) follows the same rules.

## Read in this order

| Doc | What it answers |
|---|---|
| [`PLATFORM_ARCHITECTURE.md`](PLATFORM_ARCHITECTURE.md) | **★ THE canonical design.** First-principles, provider-independent Market Data Platform — honest critique of the current design + the four-plane target architecture, answering all of `todo.md`. **Start here.** |
| [`P1_PLAN.md`](P1_PLAN.md) | **★ The concrete build plan for Phase 1 (Identity Plane)** — CTO-refinement verdicts, the evolved 5-layer model, exact migrations/classes/steps/tests/acceptance, and what's deferred. The thing we execute. |
| [`15_SERVER_TO_T40_ARCHIVE_PLAN.md`](15_SERVER_TO_T40_ARCHIVE_PLAN.md) | **★ Server → T40 archive + server retention (21 Nov 2026, plan):** the T40 keeps everything, the server a 30 / 60-day window; sync every 15 min, rows + checksum proof before any delete, partitioned strikes, backups, space guards; steps R0–R7. |
| [`14_ONE_FEED_PLATFORM.md`](14_ONE_FEED_PLATFORM.md) | **★ One feed platform for every market (21 Nov 2026, plan):** Laravel = the market-data platform (brokers, identity, store), Sentinel = the engine for every market; standard record, feed handler per venue, Redis bus, phases P1–P6, owner decisions D1–D5. |
| [`todo.md`](todo.md) | The owner's design brief + CTO refinements (the direction this program follows). |
| [`00_GOALS.md`](00_GOALS.md) | **What are we trying to achieve?** The objective, scope, and success criteria. |
| [`02_CURRENT_STATE.md`](02_CURRENT_STATE.md) | **Where are we now?** What's built, current coverage, and the bugs found/fixed on 2026-06-28. |
| [`03_OPEN_DECISIONS.md`](03_OPEN_DECISIONS.md) | **What's blocking?** The owner decisions owed before the next build step. |
| [`MARKET_DATA_POLICY.md`](MARKET_DATA_POLICY.md) | **★ Permanent policy.** What data we collect per asset type × level (Underlying/Spot/Continuous/Per-expiry/Options) — history availability, provider, consumers, mandatory/optional. Governs every onboarding; kills one-off decisions. |
| [`DATA_COLLECTION_AUDIT.md`](DATA_COLLECTION_AUDIT.md) | **★ Active sprint — Data Collection Platform.** Completed/Partial/Missing audit + path-to-100% build order (watch_set → checkpoints → daily sync → gaps → provider registry → CSV/Bhavcopy → live→candle → observability → instruments). |
| [`CONSUMER_CONVERGENCE.md`](CONSUMER_CONVERGENCE.md) | *(paused — resumes next sprint)* Roadmap to bring every market-data **consumer** onto `MarketDataRepository`. 4 done (#1/#2/#4/#5), 1 reclassified; read-side. |
| [`VALIDATION.md`](VALIDATION.md) | The V0–V2 validation log (regression, acquisition idempotency, calendar/completeness). |
| [`V3_PRODUCT_VALIDATION_REPORT.md`](V3_PRODUCT_VALIDATION_REPORT.md) | TradeGenome acceptance testing — six user journeys, PASS/OBS/FAIL, findings + priorities. |
| [`FINDING_01_strategy_execution_paths.md`](FINDING_01_strategy_execution_paths.md) | Product Validation Finding #1 (RCA + Solution A): one canonical backtest pipeline. |
| [`01_DATA_SYNC_ARCHITECTURE.md`](01_DATA_SYNC_ARCHITECTURE.md) | *(superseded)* The first, broker-flavoured sync pass. Kept for history; `PLATFORM_ARCHITECTURE.md` wins where they differ. |

> **Note:** `01` was an early, SmartAPI/Neo-centric framing. `PLATFORM_ARCHITECTURE.md`
> replaces it with a market-data-centric design where brokers are interchangeable adapters.

## One-line summary

> **Two stores.** `market_candles` (OHLCV time-series, fed by *batch* SmartAPI
> Historical — backfill once, then a daily rolling re-pull) and
> `option_chain_captures` (option-chain cross-sections, fed by *live* Kotak Neo
> every 5 min). The live websocket feed is for real-time UI only and **never**
> builds the candle table. Everything is driven by one config **WatchSet** and
> keyed on `instrument_master.id`.
