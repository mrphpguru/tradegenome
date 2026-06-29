# Platform Validation Log

> Per the CTO standing directive (`todo.md`): validate P1 with **real production data**
> before any expansion. Sequence V0 → V4. This log records results and findings.
> "Real usage is the best architectural review."

---

## V0 · Regression Validation — ✅ PASS (2026-06-29)

P1 must change *no* application behaviour (additive refactor).

- **Full suite: 1095 passed / 0 failed.** Includes every named consumer — Strategy Lab
  (Validation), Replay (Calendar/GroupDetail), Journal, MFE/MAE (Execution excursion),
  Dataset consumers, PriceTerminal (live candle reads), Today Cockpit — plus the 7 new P1 tests.
- Conclusion: **existing business logic preserved exactly.** Foundation strengthened, house intact.

---

## V1 · Acquisition Repeatability — ✅ PASS (2026-06-29)

Re-synchronising covered windows must never duplicate or corrupt.

- Re-ingested NIFTY m1 2026-06-22→24: **750 real bars fetched, 0 rows added** (453,642 →
  453,642; grand total 1,775,327 unchanged). Idempotent upsert on the unique key holds on real data.
- **Finding → fixed:** `CandleIngestor` (the single writer) did not stamp `instrument_id`, so
  genuinely *new* candles from the continuation path would land with a null id — silently
  breaking the P1 invariant. **Verdict: Adopt Now (correctness, not expansion).** Now stamps the
  canonical id via the Provider token→instrument map; best-effort (unmapped contract → null,
  never blocks ingest); never null-overwrites an existing id.

---

## V2 · Calendar & Completeness Audit — ✅ PASS (2026-06-29)

Validate completeness using the new `TradingCalendar`; prove genuinely-missing sessions
are detectable. **Finding (from the owner's holiday note, 2026-06-29):**

- **Holidays are handled correctly and segment-specifically.** NSE was closed Fri **2026-06-26**
  (one-off holiday); MCX traded that day. The data-driven per-segment calendar reflects exactly
  this: `NSE_IDX` excludes 06-26, `MCX_FUT` includes it. Normal weekends excluded.
- **Special weekend sessions are correctly retained as trading days** (a naïve weekday-minus-holiday
  rule would have wrongly dropped them): Diwali **muhurat** 2023-11-12, NSE special/BCP Saturdays
  (2024-01-20, 03-02, 05-18), **Budget-day** sessions 2025-02-01 / 2026-02-01. → the **data-driven
  calendar is the right design**, not a static rule.
- **Hardened:** `TradingCalendar::isTradingDay()` is now range-aware — within the observed range an
  absent date is authoritatively non-trading (holiday/weekend); weekday heuristic only beyond known
  data. `missingTradingDays()` (the gap detector) was already holiday-safe (it trusts only
  `is_trading_day=true` rows).
- **Residual limitation → Defer (D10):** the bootstrap-from-observed cannot distinguish a real feed
  *gap on the reference series itself* (NIFTY/NSE) from a holiday — both look like "no data." Resolved
  later by a curated holiday list (D10) and/or cross-segment market-day reconciliation. Today this is
  safe because NIFTY/BANKNIFTY are verified complete (61/61 months, 375 bars/session).

### V2 completeness audit results (2026-06-29) — gap detection **works**, and found real gaps

Ran `missingTradingDays` per instrument against the segment calendar (bootstrapped from the
complete **d1** series as reference). Verified the misses are genuine (the day has a `d1` bar
but no `m1` bars), so these are real **1-minute** holes, not calendar noise:

| Series | d1 (daily) | m1 sessions present | m1 missing | m1 completeness |
|---|---|---|---|---|
| NIFTY | complete | 1,216 | **42** (mostly 2021–22) | ~97% |
| BANKNIFTY | complete | 1,205 | **34** (mostly 2021–22) | ~97% |
| CRUDEOIL | 1,189 days | 560 | **632** | **~47%** |
| NATURALGAS | 1,314 days | 551 | **641** | **~46%** |

**Findings + verdicts:**
- **Daily (d1) is complete** for all four — daily backtests are on solid ground.
- **Index m1 ~97%** — small, mostly early-2021 holes. **Crude/NatGas m1 ~47%** — the continuous
  front-token m1 backfill covers less than half the sessions the daily data confirms traded.
- **The gap-detection capability is validated** (it found, and we verified, real holes a naïve
  bar-count check missed). This is the V2 success criterion.
- **Likely cause / verdict — Defer the "fix":** much of the missing m1 is probably **SmartAPI
  history-depth limit**, not a repairable gap (1-min history is shallower than daily, and the
  commodity continuous token has limited intraday depth). Distinguishing "repairable gap" from
  "source has no such data" is the next data-sourcing decision (re-pull via `--resume` for the
  repairable part; the rest points to a vendor — D4). **No new infrastructure needed to learn
  this** — the platform told us.

**V2 conclusion: ✅ PASS** — completeness is now measurable and known per instrument/timeframe.
Daily fully usable; intraday m1 usable for indices, partial for commodities.

---

## V3 · Product Validation (TradeGenome Acceptance Testing) — 🚧 in progress

Use the platform as an end user across complete journeys.

### Journey 1 · Strategy Lab — ✅ PASS (after fixing Finding #1)
- Backtesting the real strategy #12 ("EMA5 Rejection Short", NIFTY) via `strategy:backtest`
  failed with *"Ruleset has no entry block"* → **Product Validation Finding #1**
  (`FINDING_01_strategy_execution_paths.md`): one engine, two evaluators, a stale CLI that
  knew only the legacy ruleset.
- **Resolved (Solution A):** `LabBacktestService` is the single canonical entry point; the CLI is
  now a thin client. Strategy #12 backtests on **real NIFTY m1** (6,375 bars, 33 trades). Regression
  test proves CLI == service for legacy + sequential-Process strategies. 111 Lab/Validation tests green.
- **Convergence roadmap (Solution B, deferred)** documented: 4 remaining bypasses (forward-test
  advancer duplicates evaluator selection; `strategy:simulate`/`strategy:evaluate` are legacy-only).
- *Observation (not a fix):* the Process backtest reports `strategy = "process"` and echoes the
  strategy's own timeframe (m5) rather than the requested granularity — cosmetic, pre-existing in
  the service, logged to the Product Improvement backlog.

### Journeys 2–6 — complete. Full results in `V3_PRODUCT_VALIDATION_REPORT.md`.
- J2 Replay 🟡 PASS WITH OBS · J3 MFE/MAE ❌ FAIL (Finding #2: bypasses warehouse, no values on
  the synthetic execution set) · J4 Journal 🟡 PASS WITH OBS · J5 Performance 🟡 PASS WITH OBS
  (Finding #3: read path OOMs on long windows) · J6 UX (Gold not onboarded but traded; synthetic
  seed data undermines market-data features).
- **V3 conclusion:** P1 is sound (no regressions); validation exposed consumer-side convergence
  (MFE/MAE) + read scalability gaps — scheduled to the backlog, not patched mid-validation.

---

## V4 · Performance Validation — ⏳ pending

Benchmark repository queries, identity lookups, replay/strategy loading, gap scans, sync.
P1 must improve architecture without degrading scalability.

---

## Verdicts carried forward

- **Defer:** P2 (futures roll engine / per-expiry separation), curated holiday list (D10),
  `MarketDataRepository` consumer cutover — until validation proves the need / a real consumer exists.
