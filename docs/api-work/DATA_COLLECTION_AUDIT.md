# Data Collection Platform — Audit & Checklist

> Sprint reset: **Data Collection Platform only** (collect · normalize · validate · maintain
> multi-source market + option-chain data into one canonical store). No trader-facing features.
> This is the **audit before code** — Completed ✅ / Partial 🟡 / Missing ❌ per objective, with
> work estimates for the gaps. Consumer Convergence is **paused** (read-side); this sprint is the
> **acquisition/write side**. Estimates are rough build-days for one engineer.

---

## Scoreboard — the sprint's YES/NO deliverables

| Question | Today |
|---|---|
| Can we import historical data? | ✅ YES (SmartAPI, 5y for indices) |
| Can we continue with live data? | 🟡 PARTIAL (batch EOD re-pull only; no live→candle writer) |
| Can we resume after downtime? | 🟡 PARTIAL (`--resume` works, but recomputed from min/max — no durable checkpoint) |
| Can we detect gaps? | 🟡 PARTIAL (calendar capability exists; no scheduled scan + no `data_gaps` registry) |
| Can we repair gaps? | ❌ NO (manual re-pull only) |
| Can we normalize data from any provider? | 🟡 PARTIAL (only SmartAPI→candles; no generic provider→candle seam) |
| Can we add a provider without redesign? | 🟡 PARTIAL (`providers` table exists; no capability registry/routing) |
| Can we add an exchange without redesign? | ✅ ~YES (exchanges/segments tables; seed-only) |
| Can we add an instrument without redesign? | 🟡 PARTIAL (identity supports it, but watch lists are **hardcoded** in commands) |
| Can we maintain one canonical dataset for years? | ✅ storage YES; 🟡 continuity automation missing |

**Verdict:** the **foundation (P1 identity + canonical storage + idempotent backfill + resume +
gap-detection capability + coverage)** is solid. The **Acquisition Control Plane** (watch-set config,
checkpoints, gap registry/repair, daily sync) and the **Provider Plane** (capability registry,
multi-provider, CSV, live→candle) are the missing ~60% of this sprint.

---

## 1 · Data Sources / Provider abstraction

| Item | Status | Notes / Work |
|---|---|---|
| SmartAPI historical candles | ✅ | `SmartApiHistoricalProvider` |
| Kotak Neo live quotes | ✅ | sidecar; live only (Kotak has no historical candles — by design) |
| Bhavcopy | 🟡 | writes **option-chain strikes**, not candles. Bhavcopy→**candle** EOD path ❌ (~1d) |
| CSV market-data import | ❌ | none (IMP-1 is *executions*). New `CsvCandleProvider` + import surface (~1.5d) |
| Future providers (Yahoo/Polygon/TwelveData) | ❌ | `TwelveDataQuoteProvider` exists (quotes only). Need the registry first |
| **Capability registry + routing** (`MarketDataProviderInterface`, per-capability/segment) | ❌ | the keystone for "add a provider without redesign" (~2–3d) |
| Provider tokens quarantined (`provider_instrument_map`) | ✅ | P1 |

## 2 · Historical Data

| Item | Status | Notes / Work |
|---|---|---|
| One-time 5y backfill | ✅ | `dataset:backfill-history`; NIFTY/BANKNIFTY 5y, commodities continuous |
| Idempotent / no duplicates | ✅ | unique key + upsert (V1-validated) |
| Resume after interruption | 🟡 | `--resume` (end-extension only; no durable checkpoint, no interior-hole repair) |
| Incremental daily sync | ❌ | only `forward:refresh-feed` (forward-test-scoped). General `market:sync-candles` over a watch-set (~1d) |
| Gap **detection** | 🟡 | `TradingCalendar::missingTradingDays` capability ✅; scheduled `market:gap-scan` + `data_gaps` table ❌ (~1.5d) |
| Gap **repair** | ❌ | `market:gap-repair` (refetch open gaps, fallback provider) ❌ (~1d) |

## 3 · Live Data pipeline

| Item | Status | Notes / Work |
|---|---|---|
| Live quotes during market hours | 🟡 | providers exist (cockpit consumes); not part of a candle pipeline |
| **Completed candles from live → canonical DB** | ❌ | live tick/quote → minute-candle aggregator → `market_candles` (~2–3d, design-led) |
| One continuous history (no two datasets) | 🟡 | batch re-pull gives continuity; live-built candles must upsert the SAME table/keys |
| *(Note)* | | this is the "live market data architecture" previously gated — **now in scope** per this sprint |

## 4 · Canonical Storage / normalization

| Item | Status | Notes / Work |
|---|---|---|
| One candle model (`market_candles` + `instruments`) | ✅ | P1 |
| One option-chain model (`option_chain_captures`/snapshots) | ✅ | live capture (no historical chain source exists anywhere) |
| Every source normalizes to it | 🟡 | SmartAPI→candles ✅; needs the generic provider→`Bar` seam so CSV/Bhavcopy/vendor all land identically |
| Continuous-future modelling (`contract_expiry='front'` relabel) | 🟡 | P2 item — commodity continuous still labeled by resolved expiry |

## 5 · Instrument & Exchange coverage

| Item | Status | Notes / Work |
|---|---|---|
| Identity supports onboarding (exchanges→segments→underlyings→instruments) | ✅ | P1 |
| **`watch_set` config table** (drives backfill + sync) | ❌ | replace the hardcoded `INSTRUMENTS`/`WATCH` consts (~1d) — the thing that makes onboarding *config-only* |
| Onboarded today | 🟡 | NIFTY, BANKNIFTY, CRUDEOIL, NATURALGAS |
| Gold / Silver / Sensex / Copper / forex / global | ❌ | seed + backfill once `watch_set` exists (~0.5d each, mostly data + a backfill run) |

## 6 · Data Quality / observability

| Item | Status | Notes / Work |
|---|---|---|
| Candle coverage | ✅ | `CoverageScanner` (SQL-aggregated) + `datasets` catalog |
| Missing candles / trading days | 🟡 | capability ✅; persistent registry + monitoring ❌ |
| Sync status / last successful sync | ❌ | `sync_checkpoints` + `sync_runs` tables (~1–1.5d) |
| Repair status | ❌ | from `data_gaps` (part of gap work) |
| Provider health | 🟡 | `providers.status` column; no health probe/job (~0.5d) |
| Option-chain capture completeness | ✅ | `CaptureCompletenessScorer` + `capture:completeness` (daily) |
| **Operational dashboard** (Market Data Catalog, §15) | ❌ | single-pane health view over the above (~1–2d) |

---

## Path to 100% (build order — Acquisition Plane first)

> **Milestone A ✅ SHIPPED 2026-06-29** (items 1–3) — see `MILESTONE_A_ACQUISITION_BACKBONE.md`.
> The acquisition backbone (watch_set + checkpoints + runs + `market:sync-candles` + `watch:onboard`)
> is live, provider-agnostic, real-data validated. 5 engine tests + real NIFTY sync.

1. ~~**`watch_set` config table**~~ ✅ — config-driven sync units; `watch:onboard` adds by config.
2. ~~**`sync_checkpoints` + `sync_runs`**~~ ✅ — durable progress SSOT + per-attempt audit.
3. ~~**`market:sync-candles`**~~ ✅ — canonical entry point; checkpoint-driven, bounded, idempotent.
4. ~~**`data_gaps` + `market:gap-scan` + `market:gap-repair`** + `market:data-health`~~ ✅ **SHIPPED (Sprint B, 2026-06-29)** — calendar-driven detect, automatic repair (fill/unfillable), self-monitoring health. Real: 1369 gaps detected, 3/3 repaired, completeness self-reported. Scheduled.
5. **Provider capability registry + `MarketDataProviderInterface` routing** — the seam for any new source. *(~2–3d)*
6. **`CsvCandleProvider`** + import surface; **Bhavcopy→candle** EOD path. *(~2d)*
7. **Live→candle writer** (tick/quote → minute candle → `market_candles`, one continuous history). *(~2–3d)*
8. **Provider health + Market Data Catalog dashboard** (observability). *(~2d)*
9. **Instrument onboarding**: Gold, Silver, Sensex, Copper via `watch_set` (config + backfill). *(~0.5d each)*

**Rough total to "all-YES": ~14–18 build-days.** Items 1–4 (Acquisition Plane) make the *existing*
4 instruments fully self-maintaining; 5–7 deliver true multi-source + live continuity; 8 gives
observability; 9 is the expansion proof (Gold first).

## Out of scope this sprint
Strategy Lab, Replay, Journal, MFE/MAE, AI, Strategy Factory, product performance, and the paused
Consumer-Convergence read-side work (resumes next sprint). The continuous-future `'front'` relabel
(P2) is pulled in only as far as item 4 needs it.

## Recommendation for the first milestone
Build **items 1–3** (watch_set → checkpoints → daily sync) as Milestone A — it turns the current
backfill into a **self-maintaining, config-driven, resumable daily pipeline** for the onboarded
instruments, which is the spine everything else hangs off. Then items 4 (gaps) + 9 (Gold) prove
detect/repair + expansion. Provider registry (5), CSV/Bhavcopy (6), and live→candle (7) follow.
