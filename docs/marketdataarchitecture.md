# TradeGenome Market Data Architecture (North-Star)

## Purpose

TradeGenome is not a broker terminal.

Market data exists to support:

1. Strategy research
2. Backtesting
3. Forward testing
4. Live validation
5. YouTube influencer strategy validation
6. Trade journaling
7. Behavioral analytics
8. AI-assisted strategy discovery

This document defines the long-term market data architecture.

---

# Guiding Principle

The broker integration layer and the market data layer are separate systems.

```text
Broker APIs
      ↓
Execution Data

Market Data APIs
      ↓
Research Data
```

Executions answer:

```text
What trades happened?
```

Market data answers:

```text
What opportunities existed?
```

---

# Core Architecture

```text
                 ┌─────────────────┐
                 │ Broker Layer    │
                 └─────────────────┘
                          │
                          ▼
                 StrategyExecution

                          ▲
                          │

                 ┌─────────────────┐
                 │ Market Data     │
                 └─────────────────┘
                          │
          ┌───────────────┼───────────────┐
          │               │               │
          ▼               ▼               ▼

   Instrument       Historical      Live Feed
      Master          Candles        Streams
```

---

# Phase MD-1

## Unified Instrument Master

Create a broker-independent instrument registry.

Sources:

```text
Kotak Scrip Master

SmartAPI Instrument Master

Future Brokers
```

---

## Table

instrument_master

```sql
id

exchange

segment

symbol

trading_symbol

instrument_token

instrument_type

expiry_date

strike_price

option_type

lot_size

tick_size

is_active

metadata_json

created_at

updated_at
```

---

## Supported Segments

### Cash

```text
NSE CM
BSE CM
```

### Futures

```text
NSE F&O
MCX
Currency
```

### Options

```text
NIFTY

BANKNIFTY

FINNIFTY

MIDCPNIFTY

SENSEX

BANKEX

Stock Options
```

---

## Design Rule

Everything references:

```text
instrument_master.id
```

Never directly reference broker tokens.

---

# Phase MD-2

## Market Data Provider Layer

Create:

```php
MarketDataProviderInterface
```

Capabilities:

```php
getQuote()

getLtp()

getHistoricalCandles()

getInstrumentMaster()

getDepth()

getOptionChain()
```

---

## Providers

```php
KotakMarketDataProvider

SmartApiMarketDataProvider
```

Future:

```php
PolygonProvider

NSEProvider

VendorProvider
```

---

## Rule

Backtesting, scanners, and analytics must never depend directly on broker APIs.

They should depend on:

```php
MarketDataProviderInterface
```

only.

---

# Phase MD-3

## Historical Candle Store

Highest priority.

Without historical candles:

```text
No Backtesting

No Validation

No Research
```

---

## Table

market_candles

```sql
id

instrument_id

timeframe

timestamp

open

high

low

close

volume

open_interest

source

created_at
```

---

## Supported Timeframes

```text
1m

3m

5m

15m

30m

1h

4h

1d
```

---

## Rule

Store raw historical data.

Indicators must be derived.

Never store:

```text
RSI

EMA

VWAP

ATR
```

as primary records.

Compute them.

---

# Phase MD-4

## Option Contract Registry

Separate from candle storage.

Table:

option_contracts

```sql
id

underlying_id

expiry

strike

option_type

instrument_id
```

---

Purpose:

```text
Chain Construction

Option Analytics

Backtesting
```

---

# Phase MD-5

## Option Chain Snapshots

Table:

option_chain_snapshots

```sql
id

timestamp

underlying_id

expiry

strike

option_type

ltp

volume

oi

oi_change

iv
```

---

Purpose:

```text
OI Analysis

PCR

IV Studies

Strategy Validation
```

---

# Phase MD-6

## Market Snapshots

Store periodic market state.

Table:

market_snapshots

```sql
id

timestamp

instrument_id

ltp

volume

oi

oi_change

bid

ask
```

---

Purpose:

```text
Replay

Analytics

Research
```

---

# Phase MD-7

## Live Feed Layer

Sources:

```text
Kotak Websocket

SmartAPI Websocket
```

---

Design:

```text
Websocket
     ↓
Redis
     ↓
Consumers
```

Never write every tick directly into MySQL.

---

# Phase MD-8

## Strategy Research Layer

Future consumers:

```text
Backtesting Engine

Forward Testing Engine

Paper Trading

AI Research

Signal Detection
```

These systems should consume:

```text
Instrument Master

Historical Candles

Option Snapshots

Market Snapshots
```

and remain independent from broker APIs.

---

# Phase MD-9

## YouTube Strategy Validation Program

Core TradeGenome differentiator.

Workflow:

```text
YouTube Video
       ↓
Strategy Definition
       ↓
Backtest
       ↓
Forward Test
       ↓
Live Validation
       ↓
Comparison
```

---

Metrics

```text
Win Rate

Expectancy

Profit Factor

Max Drawdown

Sharpe

Sortino

Risk/Reward

Exposure
```

---

Store all results against:

```text
strategy_id
```

---

# Phase MD-10

## AI Research Layer

Future capability.

Questions:

```text
Which strategies survive live trading?

Which influencers outperform?

Which setups fail most often?

What behavior causes losses?

What conditions improve expectancy?
```

All answers should come from:

```text
Execution Data
+
Market Data
```

combined.

---

# Immediate Priorities

Do NOT build:

```text
Greeks Engine

Advanced Scanners

Complex Option Analytics

Broker Terminals
```

yet.

---

Build in this order:

1. Unified Instrument Master
2. Historical Candle Architecture
3. MarketDataProviderInterface
4. Instrument Synchronization
5. Candle Synchronization
6. Option Contract Registry
7. Live Feed Infrastructure

Only after those exist should option-chain analytics and advanced research features be introduced.

---

# Success Criteria

TradeGenome should be able to answer:

```text
What happened?
```

using:

```text
StrategyExecution
```

and:

```text
What could have happened?
```

using:

```text
Market Data
```

The combination of those two systems enables:

```text
Research

Backtesting

Validation

Journaling

AI Analytics
```

which is the long-term objective of the platform.

---

# Reconciliation & Sequencing Note (2026-06-07)

> This document is a **north-star**, not a build-now backlog. It is the canonical
> home for the **market-data / backtest / strategy-validation program** that the
> broker reconciliation (`docs/kotackneowork.md`) explicitly deferred — so the two
> docs agree: broker = execution data, this = research data, gated separately.

## Status vs. the codebase

This is **genuinely greenfield**: there is no `app/Domain/MarketData/` context, no
candle/instrument/snapshot tables, and no MFE/MAE code today. So unlike the broker
reconciliation ("extend, don't replace"), most of this is new construction. That makes
**sequencing discipline** the main risk control — build the seam, defer the warehouse,
and let a real consumer pull each piece into existence.

## What aligns with existing invariants (keep)

- **Store raw candles; derive indicators (RSI/EMA/VWAP/ATR) on read.** This is the
  existing analytics invariant (derive-on-read, no precomputed/cached metrics). Do not
  store computed indicators as primary records.
- **`MarketDataProviderInterface` mirrors the `BrokerFeed` provider pattern** —
  config-switched providers, per-provider implementations, a `source()`-style provenance
  marker on stored rows. Reuse that shape; do not invent a parallel abstraction.
- **`instrument_master.id` is the universal join key, never broker tokens** — the same
  "normalize at the edge" principle as `NormalizedRow` / `BrokerSource`.
- **New bounded context** `app/Domain/MarketData/`, separate from `BrokerFeed`.

## Sequencing corrections (supersede the doc's "Immediate Priorities" order)

1. **MD-3's "historical candle store = highest priority" is reframed.** The store is
   highest priority *for backtesting*, which is itself deferred. The highest-priority
   near-term need is far smaller: **on-demand candles for a single closed trade's
   `opened_at → closed_at` window → compute MFE/MAE** (already flagged in CLAUDE.md as
   the DL-1 next step), plus pre-trade context on the Today cockpit. These need the
   provider interface but **no candle warehouse**.
2. **First slice = seam + one visible consumer**, not infrastructure:
   - `MarketDataProviderInterface` (quote / LTP / historical candles).
   - **MFE/MAE for a closed execution** via on-demand fetch (visible in replay; validates
     the interface and real data availability with zero storage).
3. **Decide historical-data source + license before building MD-3's store.** Indian
   broker APIs (SmartAPI `getCandleData`, Kotak historical) give limited, rate-capped
   history and their ToS typically **prohibit storing/redistributing** candle data. A
   persisted multi-year warehouse realistically needs a **licensed vendor**
   (`PolygonProvider` / `VendorProvider` — GlobalDataFeeds / TrueData / Dhan for
   NSE/MCX). This decision gates whether MD-3 is even feasible from broker feeds.
4. **Then** instrument master → candle warehouse → option registry, when backtesting is
   genuinely the active phase.

## Open design questions (resolve before the relevant phase)

- **`option_contracts` (MD-4) is largely redundant with `instrument_master`** (which
  already carries expiry / strike / option_type / instrument_type). An option contract
  *is* an instrument row — prefer a query/view over a second stored table, per this
  doc's own "compute, don't store" rule. Only materialize it if a measured need appears.
- **Snapshot cadence + retention is undefined and will explode.** `option_chain_snapshots`
  (per-strike, per-interval) and `market_snapshots` grow enormously. Define the sampling
  interval (e.g. 1–5 min) and a retention/rollup policy **before** writing either.
- **Backtest correctness (MD-8) is the hard 80%**, not the schema: point-in-time
  instrument master (expired contracts), survivorship / look-ahead bias, equity
  corporate-action adjustment. Name it now so it isn't a surprise later.

## Blocked dependencies

- **Kotak Neo provides LIVE market data but NOT historical candles** (verified against the
  official Kotak Neo API docs 2026-06-07): the **Quotes API** (LTP, current-day OHLC snapshot,
  market depth, circuit limits) and the **NEO Websocket** (streaming scrip/index/depth, ≤200
  scrips). It has **no historical candle time-series** endpoint — the Quotes `ohlc` is only the
  *current day's* O/H/L/C, not an intraday or past-date series.
- **Implication:** **historical** candles — what MFE/MAE on already-closed trades and any
  backtest need — must come from **SmartAPI Historical Data** (key-gated) or a **third-party
  vendor** (Polygon / GlobalDataFeeds / TrueData / Dhan). Kotak's *live* feed can supply
  real-time market context and self-recorded candles **going forward**. See
  `project_smartapi_key_scope` for the SmartAPI key tiers.

## Decision still owed by the owner

Which first consumer drives sequencing — **MFE/MAE on closed trades**, **pre-trade
context (levels/OI/PCR) on the cockpit**, or the **backtest engine**? That single answer
determines the whole build order. Until then this stays a planning artifact; no code.





# Market Data Consumer #1

## Decision

The first market-data consumer will be:

```text
MFE / MAE Analysis
```

for completed trades.

This becomes the sequencing driver for Market Data Phase 1.

---

# Why MFE / MAE First

It provides immediate value to:

```text
Trade Journal

Behavior Analytics

Execution Review

AI Coaching
```

without requiring:

```text
Full Backtest Engine

Option Analytics

Market Warehouse

Live Feed Infrastructure
```

It validates the market-data seam using a very small surface area.

---

# Success Question

For every closed execution, TradeGenome should answer:

```text
How far did the market move in my favor?

How far did the market move against me?

Did I exit too early?

Was my stop too wide?

Was my stop too tight?
```

---

# Required Inputs

Existing:

```text
StrategyExecution

TradeLeg

Execution timestamps

Entry price

Exit price
```

Needed:

```text
Historical candles
```

for the execution window only.

---

# Scope Constraint

Do NOT build a market-data warehouse.

Do NOT build candle synchronization jobs.

Do NOT build option-chain storage.

Do NOT build market snapshots.

Only build enough infrastructure to answer:

```text
MFE

MAE
```

for a completed execution.

---

# Phase MFE-1

## Market Data Seam

Create:

```php
MarketDataProviderInterface
```

Minimum contract:

```php
getCandles(
    InstrumentId $instrument,
    Carbon $from,
    Carbon $to,
    Timeframe $timeframe
);
```

Nothing more initially.

---

# Phase MFE-2

## MFE / MAE Service

Create:

```php
MfeMaeAnalyzer
```

Input:

```text
Closed StrategyExecution
```

Output:

```php
MfeMaeResult
{
    mfe_points
    mfe_percent

    mae_points
    mae_percent

    mfe_r

    mae_r
}
```

---

# Long Trades

Example:

```text
Entry:
100

Exit:
105
```

Candles during trade:

```text
Highest High:
112

Lowest Low:
98
```

Result:

```text
MFE:
+12

MAE:
-2
```

---

# Short Trades

Example:

```text
Entry:
100

Exit:
95
```

Candles during trade:

```text
Lowest Low:
88

Highest High:
103
```

Result:

```text
MFE:
+12

MAE:
-3
```

---

# Phase MFE-3

## Journal Integration

Add to execution review:

```text
Trade PnL

MFE

MAE

Capture Ratio
```

Example:

```text
Profit:
2R

MFE:
8R

Capture:
25%
```

---

# Phase MFE-4

## Behavioral Analytics

Aggregate:

```text
Average MFE

Average MAE

Average Capture %

Average Giveback %

Exit Efficiency
```

Questions:

```text
Do winners run after exit?

Do losers recover?

Are stops too tight?

Are targets too conservative?
```

---

# Phase MFE-5

## AI Coaching

Future consumer.

Examples:

```text
You capture only 28% of available move.

Your average winner reaches 3.7R but you realize only 1.2R.

Your stop is frequently inside normal adverse movement.
```

---

# Data Source Decision

Before implementation:

Determine the cheapest licensed source capable of providing:

```text
Historical OHLC
```

for:

```text
NSE

BSE

MCX

F&O
```

The provider must satisfy MFE/MAE requirements before any warehouse design begins.

---

# Explicit Non-Goals

Not now:

```text
Backtest Engine

Option Analytics

OI Storage

PCR Analytics

Market Snapshots

Tick Database

Strategy Research Platform
```

These remain future consumers.

MFE/MAE is the first market-data consumer and the validation step for the entire Market Data architecture.

---

# Consumer #1 — Implementation Notes (binding, 2026-06-07)

Corrections folded in after review, so the build stays consistent with the codebase's
hard invariants. These override the sketch above where they differ.

1. **`mfe_r` / `mae_r` reuse the existing R basis.** R-unit is
   `|planned_entry − planned_stop| × planned_quantity` (see
   `App\Domain\Execution\Support\PnlCalculator::rMultiple`), bcmath-truncated. Compute
   `mfe_r` / `mae_r` by feeding the *excursion P&L* (`excursion_points × entry_qty`) into
   that same method, so they're directly comparable to `realized_r`. **Null when planned
   values are missing** — never invent a second R definition.
2. **MFE/MAE is an Execution *outcome attribute*, not an Analytics metric — store it.**
   Persisted on `strategy_executions` alongside `realized_pnl` / `realized_r`
   (immutable once the trade window + historical candles are fixed). This is consistent
   with — not a violation of — the "Analytics is derive-on-read / no caching" invariant,
   which governs the read-only Analytics layer. MFE-4 analytics *reads* these stored
   fields. Lives in the **Execution domain**; `MarketData` is a dependency.
3. **Out of the deterministic replay path.** Computation needs an external candle fetch
   that can fail/be unavailable; `ExecutionLifecycleOrchestrator` must stay deterministic
   from local data. So MFE/MAE is a **separate, idempotent enrichment action** that fails
   gracefully to `null` and never blocks a close or replay.
4. **Per leg first.** MFE/MAE is computed per `StrategyExecution` (one instrument leg),
   long/short aware. Trade-level (per `ExecutionGroup`) excursion needs candle-timestamp
   alignment across legs — explicitly deferred.
5. **Descriptive language only.** Any MFE/MAE copy that reaches an analytics/insight
   surface (MFE-4/MFE-5) must pass the forbidden-vocabulary guards: state the numbers
   ("realized 1.2R of an 8R favorable excursion — 15% capture"), never causal/judgmental
   phrasing ("stop too tight", "target too conservative", "you should…").
6. **Data source: on-demand, not a warehouse.** For Consumer #1 we fetch a small, recent
   candle window per closed trade transiently and store only the *derived result* — no
   candle storage. The candle source is **SmartAPI `getCandleData` (Historical Data key)
   or a third-party data vendor** — Kotak Neo has no market data. The licensed-vendor /
   larger-history decision belongs to MD-3 (backtest warehouse), not here. Build it
   fake-tested now against the `MarketDataProvider` seam; wire the real provider once the
   key (or vendor) is available.

## Build status

- **MFE-1 (seam)** — `app/Domain/MarketData/`: `Contracts/MarketDataProvider`
  (`getCandles(MarketInstrument, from, to, Timeframe)`), `DTOs/Candle`,
  `DTOs/MarketInstrument`, `Enums/Timeframe`, `Providers/FakeMarketDataProvider`. ✅
- **MFE-2 (analyzer + storage)** — `MfeMaeAnalyzer` (pure, per-leg, long/short, R via
  `PnlCalculator`), `DTOs/MfeMaeResult`, additive nullable columns on
  `strategy_executions`, `ComputeExecutionExcursionAction` (window → provider → analyzer
  → persist; idempotent; graceful null), `executions:compute-excursion` command. ✅
  Fake-tested; live-pending a real candle provider (SmartAPI Historical Data key or a
  third-party data vendor — Kotak Neo has no market data).
- **MFE-3/4/5** — review display, descriptive aggregates, AI coaching — not yet built.

## MD-1 Instrument Master — build status (2026-06-07)

Built and populated. The one market-data piece that needed **no API key** (public scrip
master), so it's the unblocked foundation for both MFE/MAE token resolution and SA-3.

- `instrument_master` table + `InstrumentMaster` model — the canonical join key
  (`source`, `exchange`, `instrument_token`, `symbol`, `name`, `instrument_type`,
  `expiry_date`, `strike_price`, `option_type`, `lot_size`, `tick_size`, …). Options live
  here (no separate `option_contracts` table, per the reconciliation).
- `ScripMasterImporter` (pure map/filter/idempotent upsert; strike ×100 de-scale, expiry
  parse, option-type derive), `SmartApiScripMasterSource` (public JSON fetch),
  `instruments:sync` command (segments default NSE/NFO/BSE/BFO/MCX).
- `InstrumentResolver` — execution → instrument row (options by underlying+expiry+strike+
  type via `NseOptionSymbolParser`; else exact trading symbol). This is the seam the real
  candle provider will call.
- **Live run (SmartAPI):** 164,905 scrip rows → **120,155 instruments** imported (BFO 41,444 ·
  NFO 40,540 · MCX 15,801 · BSE 12,718 · NSE 9,652). Tests: `ScripMasterImporterTest` 2 +
  `InstrumentResolverTest` 3.
- **Kotak source added (2026-06-07, multi-source).** Kotak tokens differ from SmartAPI's and
  are needed for live Kotak Quotes/websocket, so a second source feeds the same table with
  `source='kotak'`, segments stored raw (`nse_cm`/`nse_fo`/…) exactly as the Quotes API expects
  (`nse_cm|<pSymbol>`). Sidecar `/scripmaster` returns per-segment CSV URLs (session-gated);
  the public CSVs are downloaded + parsed in Laravel (`KotakScripMasterSource` +
  `KotakScripMasterImporter`; strike ÷100, expiry from `pScripRefKey`). Command
  `instruments:sync-kotak`. **Live run: 172,859 Kotak instruments** (nse_fo 91,584 · bse_fo
  40,957 · mcx_fo 15,425 · bse_cm 12,697 · nse_cm 12,196). Admin browser gained a source
  filter/column. Tests: `KotakScripMasterImporterTest` 2. This is the prerequisite for KN-2
  (live Kotak quotes).

**Next for MFE/MAE go-live:** a real `MarketDataProvider` (candle fetch). **Verified blocked
2026-06-07** — `php artisan smartapi:probe-candles` logs in fine but `getCandleData` returns
"Invalid API Key": the current key lacks the **Historical Data API** tier (same blocker
family as the Trading key for positions — see [[project-smartapi-key-scope]]). The resolver +
master + analyzer + seam are all ready; this needs a **SmartAPI Historical Data key or a
third-party data vendor** — **Kotak Neo provides no market data**, so there is no Kotak
candle path. `SmartApiClient::getCandleData()` is built and ready for that key swap.

