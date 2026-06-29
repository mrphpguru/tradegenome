# 01 · Data Sync Architecture (proposed)

This is the **complete logic** for how market data is pulled and kept current.
It is the architecture every future change must follow.

---

## 1. Untangle the four axes

Most of the confusion comes from conflating four independent dimensions. They are
orthogonal — reason about each separately:

| Axis | Values |
|---|---|
| **Instrument kind** | index/spot (no expiry) · futures (monthly expiry) · options (expiry + strike) |
| **Data shape** | OHLCV candle (time-series) · option-chain snapshot (strikes at one instant) · quote/LTP (real-time tick) |
| **Time domain** | historical (backfill **once**) · live (append **continuously**) |
| **Source** | SmartAPI Historical (candles) · Kotak Neo (live quotes/chain — **no candles, no history**) · SmartAPI WS (live ticks) · Bhavcopy (EOD) |

The decisive consequence: **these do not all go in one place, and the live feed does
NOT build the candle table.**

---

## 2. Two stores, two jobs

```
        market_candles                        option_chain_captures
        (OHLCV time-series)                    (option-chain cross-sections)
              ▲                                       ▲
        SmartAPI Historical                     Kotak Neo live (every 5 min)
        (batch: backfill once + daily roll)     (live-only — no historical source)
              │                                       │
              ▼                                       ▼
   backtest · forward test · MFE/MAE          OI · PCR · Market Structure Coach
   · Strategy Lab · charts
```

- **`market_candles`** — spot + futures price history. Key:
  `(instrument, granularity, source, contract_expiry, ts)`, idempotent upsert,
  append-only, never purged.
- **`option_chain_captures`** — the live OI/PCR warehouse. Inherently live-only
  because **no API sells historical option chains.**

They never overlap. "spot + future candles" → `market_candles`. Option data →
`option_chain_captures`.

---

## 3. The single most important rule

> **The candle table is fed by BATCH SmartAPI Historical pulls — not by the live
> websocket.** Websockets give ticks; "never write every tick to MySQL."

So "pull historical once, then continue with live" actually means:

```
backfill  [today-5y → today]   ── once, resumable
   then
daily EOD re-pull last ~3 days ── forever, idempotent upsert
```

Because **both write the same idempotent table keyed on `ts`**, the historical↔live
boundary is **invisible** — there is no switchover, no seam. The ~3-day overlap
self-heals any missed day. `source` records provenance. (Kotak Neo can *self-record*
candles going forward as a cross-check, but SmartAPI Historical is the primary
candle source because Neo has no historical candle endpoint.)

The Neo / SmartAPI **websockets** serve **two things only**: real-time UI/alerts
(ephemeral) and the **5-min option-chain capture** → `option_chain_captures`.

---

## 4. Instrument × representation matrix

What to actually maintain per underlying:

| Underlying | Spot/Index candles | Futures candles | Option chain |
|---|---|---|---|
| NIFTY | ✅ | ⬜ optional (decision #1) | live capture |
| BANKNIFTY | ✅ | ⬜ optional (decision #1) | live capture |
| CRUDEOIL | n/a (no spot) | ✅ continuous + per-expiry | live capture |
| NATURALGAS | n/a (no spot) | ✅ continuous + per-expiry | live capture |
| GOLD / SILVER (future) | n/a | ✅ commodity-future | optional |
| SENSEX (future) | index (BSE) | future | live |

---

## 5. The futures / expiry model (resolves the commodity problem)

Anything with **monthly expiry** (commodities *and* index futures) gets **two
coexisting series in the same table, distinguished by `contract_expiry`:**

### 5a. Continuous series — `contract_expiry = 'front'`
The stitched front-month series SmartAPI returns from the current front-month token.
Gives **5-year depth now**. Best for backtesting/charting. The `CoverageScanner`
already **excludes `'front'`** from coverage counts (`where('contract_expiry','!=','front')`)
so it never double-counts against the per-expiry series — the design anticipated this.

### 5b. Per-expiry series — `contract_expiry = '2026-07-20'`, …
Each real contract pulled by its own token, labeled with its true expiry.
**Obtainable only going forward** (capture each contract before it expires) or from a
paid vendor. **Cannot be rebuilt 5 years back from SmartAPI** — expired contract
tokens drop off Angel's *current-snapshot* scrip master (proven 2026-06-28: only 6
FUTCOM contracts exist per commodity, Jun→Nov 2026).

> **The bug to fix (see `02_CURRENT_STATE.md`):** the ingester currently stamps the
> continuous series with the *resolved contract's real expiry*, so a 2023→2026
> continuous pull gets labeled `2026-07-20` — a data-model lie. Fix = a `--continuous`
> ingest mode that stamps `'front'`, distinct from a `--contract` mode that stamps the
> real expiry. That one distinction makes both series truthful.

**Honest answer to "crude/natgas 5y expiry-wise":** continuous now (depth) +
prospective per-expiry archive accruing from today. Retroactive per-expiry = vendor.

---

## 6. The WatchSet — one config drives everything

A single config list (e.g. `config/marketdata.php → watchset`) declares, per entry:

```
instrument   : NIFTY
kind         : index_spot | index_fut | commodity_fut | equity_spot
exchange     : NSE | BSE | MCX
symbol       : "Nifty 50"          (instrument_master lookup)
granularities: [m1, d1]
series       : [spot]              or [continuous, by_expiry] for futures
```

Two jobs operate over the WatchSet — and **only** the WatchSet:

| Job | Cadence | What it does |
|---|---|---|
| `dataset:backfill-history` | one-time / on demand | fill `[today-5y → today]`, resumable, idempotent |
| `market:sync-candles` *(to build)* | daily EOD (scheduled) | rolling re-pull of last ~3 days for the whole WatchSet, upsert |
| `market:capture-chains` | every 5 min (live) | option-chain snapshot → `option_chain_captures` *(already running)* |
| Neo / SmartAPI WS | real-time | ephemeral UI/alerts only — **never** the candle table |

`market:sync-candles` is a **generalization of the existing `forward:refresh-feed`**
(which already does a rolling SmartAPI re-pull, but only for instruments under an
active forward test). Same pattern, widened to the WatchSet.

---

## 7. End-to-end picture

```
                         WatchSet (config)
                               │
   ┌───────────────┬───────────┴───────────┬───────────────────┐
   │ ONE-TIME      │ DAILY EOD             │ EVERY 5 MIN        │ REAL-TIME
   ▼               ▼                       ▼                    ▼
backfill-history   market:sync-candles     market:capture-chains  Neo/SmartAPI WS
[today-5y→today]   rolling last ~3d        option chains          ephemeral
   │               (whole WatchSet)        (Neo)                  (UI / alerts)
   └──────┬────────┘                       │                      │
          ▼                                ▼                      (not stored as
     market_candles                  option_chain_captures         candles)
   (idempotent upsert,
    historical↔live seam invisible)
          │
          ▼
   resample-on-read (m3/m5/m15/h1…)  →  backtest · forward · Lab · MFE/MAE
```

---

## 8. Adding a new instrument later (Gold / Silver / Sensex)

By construction: **add one WatchSet entry + run `dataset:backfill-history` once.**
The daily `market:sync-candles` picks it up automatically. No per-instrument code.

- SENSEX → `kind: index` on `BSE`.
- GOLD / SILVER → `kind: commodity_fut` on `MCX` (same continuous + per-expiry model
  as crude/natgas).

---

## 9. Provenance & trust

Every candle row carries `source` (`smartapi_historical`, `kotak_live`, `bhavcopy`,
`derived`, `seed`). Consumers apply the env-vs-provenance precedence rule
(`docs/IMP-1_BROKER_IMPORT.md §15`). This is what lets historical and live data
coexist in one table while staying auditable.
