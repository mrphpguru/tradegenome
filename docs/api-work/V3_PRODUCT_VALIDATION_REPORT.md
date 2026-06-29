# V3 · Product Validation Report (TradeGenome Acceptance Testing)

> Validating **TradeGenome itself** against real production market data — complete user
> journeys, not components. Discipline: record + classify findings; fix only what invalidates
> a journey (Finding #1 was fixed because it blocked Journey 1). Date: 2026-06-29.

## Scoreboard

| Journey | Verdict |
|---|---|
| 1 · Strategy Lab | ✅ **PASS** (after Finding #1 fix) |
| 2 · Replay | 🟡 **PASS WITH OBSERVATIONS** |
| 3 · MFE / MAE | ❌ **FAIL** (no values on the real execution set) |
| 4 · Journal | 🟡 **PASS WITH OBSERVATIONS** |
| 5 · Performance | 🟡 **PASS WITH OBSERVATIONS** (read path doesn't scale to long windows) |
| 6 · UX (as a trader) | 🟡 Observations (Gold gap; synthetic-data gap) |

---

## Journey 1 · Strategy Lab — ✅ PASS

Select instrument → load candles → build → backtest → review. Backtesting the real strategy
#12 ("EMA5 Rejection Short", NIFTY) failed → **Finding #1** (one engine, two evaluators, stale CLI).
**Fixed (Solution A):** `LabBacktestService` is the single canonical entry point; #12 now backtests
on real NIFTY m1 (6,375 bars, 33 trades). Evidence + roadmap in `FINDING_01_strategy_execution_paths.md`.

---

## Journey 2 · Replay — 🟡 PASS WITH OBSERVATIONS

The canonical candle-read path works on real data (NIFTY 1-day → 375 bars via `MarketDataRepository`
/ `DatasetGateway`). Existing replay behaviour is unchanged (full regression 1095/0).

- **Observation:** "view execution correctly" / candle-aligned replay **could not be value-validated**
  because the only executions in the DB are **synthetic seed data** (golden set) — see Finding #2 root
  cause. The replay *machinery* is sound; there is no realistic execution to replay against real candles.

---

## Journey 3 · MFE / MAE — ❌ FAIL → Finding #2

Computing excursions on real closed executions yields **zero values** (`Computed 0, skipped 1`).

**Business impact.** MFE/MAE is designated "Market Data Consumer #1" — the flagship proof that the
platform turns market data into trader insight (capture %, giveback, exit efficiency, AI coaching).
Today it produces **nothing** on the real execution set, so that value is undelivered.

**Root cause (two compounding issues):**
1. **It bypasses the canonical warehouse.** `ComputeExecutionExcursionAction` reads candles via the
   on-demand `MarketDataProvider` seam (bound to `SmartApiMarketDataProvider`), **not** through
   `MarketDataRepository` / `market_candles`. So the 1.7M bars we just validated are invisible to it.
2. **The execution set doesn't align with any market data.** The seed/golden executions are on
   **synthetic dates** (e.g. 2026-06-06 is a Saturday), **UTC-ish times** (04:15–06:00), and **dated /
   expired contracts** (NIFTY24MAYFUT, options, GOLD24JUNFUT) — none correspond to a real trading
   session or to a warehouse instrument, and the on-demand fetch interprets the UTC window as IST,
   landing pre-market. No candles exist for those windows from *any* source.

**Existing architecture involved.** `app/Domain/Execution/Actions/ComputeExecutionExcursionAction`,
`MfeMaeAnalyzer`, the `MarketData/Contracts/MarketDataProvider` seam (separate from the
Dataset/warehouse read path).

**Recommended long-term solution.** Converge MFE/MAE onto the canonical read door: have the excursion
action consume `MarketDataRepository` (warehouse-first), resolving the execution's instrument to a
canonical `Instrument` and reading stored candles — with a timezone-correct window (D7: store UTC,
convert at the edge). This is the **consumer-side analogue of Finding #1** (one market-data read path,
no bypass). Validate against a *real* execution placed in a real session window.

**Recommended priority: HIGH** (flagship consumer delivers no value), but **not a P1 regression** —
P1 didn't change this; validation exposed a pre-existing gap. Classify as **Finding #2 → backlog**.

**Temporary workaround:** none warranted; do not special-case the seed data.

---

## Journey 4 · Journal — 🟡 PASS WITH OBSERVATIONS

Existing journal/execution-review behaviour is preserved (regression 1095/0; P1 changed nothing here).

- **Observation:** "charts load / candles align" inherits Finding #2 — for the synthetic executions
  there is no real candle context to align to. The journal data path itself is intact.

---

## Journey 5 · Performance — 🟡 PASS WITH OBSERVATIONS → Finding #3

Baseline timings (real data, warm):

| Operation | Time |
|---|---|
| Identity lookup (`Instrument::find`) | **1 ms** ✅ |
| Repository candles — 1 day NIFTY m1 (375 bars) | 75 ms |
| Repository candles — 1 month NIFTY m1 (7,875 bars) | **1,249 ms** ⚠️ |
| Repository candles — 1 year NIFTY m1 (~95k bars) | **OOM crash** ❌ |
| Coverage scan — NIFTY m1 (453k rows, SQL-aggregated) | fast (the P0 fix holds) |

**Finding #3 — the candle *read* path doesn't scale to long windows.** `CandleReader` loads every
row and maps to `Bar` DTOs in memory; 1 month already costs ~1.25 s, and a 1-year intraday read
exhausts memory. Because `LabBacktestService` reads through this path, **a 1-year 1-minute backtest
would crash** — the same class of issue as the coverage-scanner OOM (P0), still present on the read
side. **Recommended priority: MEDIUM–HIGH** (caps backtest window length; chunked/streamed reads or a
columnar fetch needed). Identity/lookup performance is excellent.

---

## Journey 6 · UX (as a trader) — observations → Product Improvement backlog

- **Gold/Silver are not onboarded, yet the trader already trades Gold** (real `GOLD24JUNFUT`
  executions exist). The product can't show market data, backtests, or MFE/MAE for an instrument the
  user actively trades. **High-value, low-effort** (P1 watch-set makes it config + backfill).
- **Synthetic execution data undermines every market-data feature.** Replay-on-candles, MFE/MAE, and
  journal charts all need executions that sit in real sessions on warehouse instruments. A realistic
  seed (real dates/sessions/symbols) would make the whole post-trade loop demonstrable.
- **Commodity 1-minute data ~47% complete** (V2) — intraday Crude/NatGas work is not yet trustworthy.
- **Cosmetic:** Process backtests label the strategy `"process"` and echo the strategy's own timeframe
  rather than the requested one.

---

## Consolidated findings & priority

| # | Finding | Journey | Verdict | Priority |
|---|---|---|---|---|
| 1 | Stale CLI / two evaluators (one canonical pipeline) | 1 | **Fixed** | — (done) |
| 2 | MFE/MAE bypasses the warehouse + yields no values | 3,4 | Open | **HIGH** |
| 3 | Candle read path doesn't scale to long windows (OOM) | 5 | Open | **MEDIUM-HIGH** |
| 4 | Gold/Silver not onboarded (but traded) | 6 | Open | **HIGH (low-effort)** |
| 5 | Synthetic seed executions misalign with market data | 2,3,4 | Open | MEDIUM |
| 6 | Commodity m1 ~47% (sourcing) | (V2) | Open | MEDIUM (D4) |
| 7 | Process backtest cosmetic labels | 1 | Open | LOW |

**Architectural conclusion.** P1 is sound — none of these are P1 regressions (regression gate 1095/0).
Findings #2 and #3 are **convergence/scalability gaps that real usage exposed**, exactly as the
validation-first directive intended. The platform foundation holds; the product's market-data
*consumers* (MFE/MAE) and *read scalability* are the next evidence-driven work — to be prioritized
and scheduled after this report, not patched mid-validation.
