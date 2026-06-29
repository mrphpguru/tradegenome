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

## V2 · Calendar & Completeness Audit — 🚧 in progress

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

**Next in V2:** run `missingTradingDays` for BANKNIFTY/Crude/NatGas against their segment reference
to find any real cross-instrument gaps in the 5-year series.

---

## V3 · Product Validation — ⏳ pending

Use the platform as an end user: run Strategy Lab, Replay, MFE/MAE, Journal against the real
production dataset (through `MarketDataRepository` where applicable).

---

## V4 · Performance Validation — ⏳ pending

Benchmark repository queries, identity lookups, replay/strategy loading, gap scans, sync.
P1 must improve architecture without degrading scalability.

---

## Verdicts carried forward

- **Defer:** P2 (futures roll engine / per-expiry separation), curated holiday list (D10),
  `MarketDataRepository` consumer cutover — until validation proves the need / a real consumer exists.
