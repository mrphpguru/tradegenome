# 03 · Open Decisions

Owner decisions owed before the next build step. Recommendation in **bold**.
Update this doc with the chosen answer + date when resolved.

---

## D1 · Index futures candles — collect them, or spot-only?

NIFTY/BANKNIFTY *spot* (index) candles are in. *Futures* candles are not.

- **Option A (recommended): spot-only to start.** Cleaner, no expiry handling, enough
  for index-strategy backtests.
- Option B: also collect index futures (monthly expiry → same continuous + per-expiry
  model as commodities). Needed only if you backtest futures execution / basis / rollover.

**Decision:** ✅ **APPROVED 2026-06-28 — Option A (spot-only initially).**

**REVISED 2026-07-27** — see `05_INDIAN_GLOBAL_IDENTITY_PLANE.md` §2/§6. Index underlyings
(NIFTY/BANKNIFTY/FINNIFTY/MIDCPNIFTY/SENSEX) now also capture **current + next-month futures**,
1-min, so spot + both fronts can chart together. Commodities remain future-only — no spot exists
for MCX names, confirmed against the Expected Data Matrix (`04_MARKET_DATA_CONTROL_PLANE.md` §3).

---

## D2 · Commodity representation

Retroactive per-expiry is impossible from SmartAPI (see `02_CURRENT_STATE.md`).

- **Option A (recommended): continuous now + prospective per-expiry.** Store the
  continuous 5-year series (`contract_expiry='front'`) for depth today, and start
  capturing each live contract by its real expiry so a per-expiry archive accrues
  going forward. Retroactive per-expiry deferred to a vendor (D4).
- Option B: hold commodities entirely until a vendor is licensed.

**Decision:** _pending_

---

## D3 · Granularities to store

- **Option A (recommended): m1 + d1 for the active names.** All other timeframes
  (m3/m5/m15/h1…) **resample on read from m1** — never stored. m1 is heavy
  (~400k rows / year / instrument) but it's the atomic source.
- Option B: m1 only for actively-traded names, d1 for the rest.

**Decision:** _pending_

---

## D4 · Licensed historical vendor (retroactive per-expiry + breadth)

The only path to **retroactive** per-expiry commodity history and to non-SmartAPI
breadth. Candidates: GlobalDataFeeds · TrueData · Dhan · Polygon (per
`docs/marketdataarchitecture.md`). Cost + ToS (storage/redistribution rights) unknown.

**Decision:** _deferred — revisit when per-expiry history is genuinely needed_

---

## D5 · Build the clean sync now?

Proposed work package (in order):
1. Fix the `--continuous` / `--contract` labeling in the ingest path (§5 fix).
2. Add the `WatchSet` config + `dataset:backfill-history` reads from it.
3. Build `market:sync-candles` (daily rolling re-pull over the WatchSet) + schedule it.
4. Relabel/clean the ~11k mislabeled CRUDEOIL m1 probe rows once the fix lands.

**Recommended:** yes — proceed once D1–D3 are answered. Indices stay current via the
new daily job.

**Decision:** _pending_

---

## D6 · Cleanup of mislabeled CRUDEOIL m1 probe rows

~11k CRUDEOIL m1 rows (stamped `2026-07-20`, span 2023→2026) were created while
diagnosing on 2026-06-28.

- **Option A (recommended): let the `--continuous` fix relabel them to `'front'`.**
- Option B: purge now and re-pull cleanly under the new labeling.

**Decision:** _pending_

---

## D7 · Canonical storage timezone

Store all `ts` in one timezone to kill ambiguity.

- **Option A (recommended): UTC** in storage; convert to IST at the edges (display/query).
- Option B: store IST (Asia/Kolkata) directly — simpler for an India-only product, but
  bites later for crypto/forex/global instruments.

**Decision:** ✅ **APPROVED 2026-06-28 — Option A (UTC canonical; convert at edges).**

**Status corrected 2026-07-27** — approved, but **never correctly implemented**: `market_candles.ts`
is a `TIMESTAMP`, which MySQL silently reinterprets per session timezone, reintroducing the exact
ambiguity this decision was meant to close (audit finding F2 — `option_chain_captures.captured_at`
holds true UTC in a `DATETIME`, so the two stores disagree by 5.5h for the same trading day). This
is an implementation bug against an already-approved decision, not a reopened question. Enforcement
plan: `05_INDIAN_GLOBAL_IDENTITY_PLANE.md` §3.

---

## D8 · One canonical bar vs source-in-key

Today `(instrument, granularity, source, contract_expiry, ts)` lets the *same* bar exist
once per provider (duplicate risk).

- **Option A (recommended): one canonical row per `(instrument_id, timeframe, ts)`**;
  provider-priority decides the writer; `source` is an attribute; optional
  `candle_revisions` keeps displaced versions.
- Option B: keep source in the key + a canonical "best source" view on read.

**Decision:** ✅ **APPROVED 2026-06-28 — Option A (one canonical bar; provider is metadata, not identity).**

---

## D9 · Continuous futures: build-our-own vs provider-native

- **Option A (recommended): both, staged.** Label the SmartAPI front-token series as a
  `provider_native` continuous instrument now (honest), and build our **own reproducible**
  continuous from per-expiry as that data accrues.
- Option B: rely on provider-native continuous only (not reproducible, unknown roll).

**Decision:** ✅ **APPROVED 2026-06-28 — Option A (provider-native now; own roll engine later, P6).**

---

## D10 · Trading-calendar source

Gap detection needs a calendar.

- **Option A (recommended): bootstrap from observed candle dates, then maintain a curated
  NSE/MCX holiday list** (small, yearly).
- Option B: integrate a calendar API/library.

**Decision:** ✅ **APPROVED 2026-06-28 — Option A (bootstrap from observed sessions + curated holiday list).**

---

## D11 · Indian/Global market platform architecture

Prompted by the 2026-07-27 warehouse audit + owner requirement that the architecture be adaptable
to Forex/Crypto/US equities/global futures without a rewrite. Two alternatives were discussed and
rejected before landing here — full reasoning in `05_INDIAN_GLOBAL_IDENTITY_PLANE.md` §5:

- Rejected: physically duplicated `indian_*` / `global_*` tables (schema-drift risk, cross-market
  queries become app-level joins, doubles every migration forever).
- Rejected: physically separate databases per platform for performance (no isolation benefit on the
  same server; genuine isolation needs separate hardware, which should be pulled when Global has
  real contending load, not now).
- **Option A (recommended, approved): single schema, `market_group` (`INDIAN`|`GLOBAL`) column on
  `exchanges`, denormalized onto high-volume fact tables as a partition key.** Identical
  services/repositories/engines by construction (one implementation, not a discipline promise).
  New exchange/broker = new `exchanges` row + `provider_instrument_map` rows + one ingestion writer,
  zero engine change. Promotion to a physically separate database later is a connection-string
  change in the repository layer, not a rewrite.

**Decision:** ✅ **APPROVED 2026-07-27 — Option A.**

---

## D12 · Standalone Forex warehouse (`forex_candles`)

Built 2026-07-24 as a physically separate, identically-shaped table for XAUUSD — the same pattern
rejected in D11. Verified 2026-07-27: migration never ran on production, `FOREX_SYNC_ENABLED` unset,
nothing shipped. See `05_INDIAN_GLOBAL_IDENTITY_PLANE.md` §7 for what's kept (`TwelveDataForexProvider`)
vs retired (`ForexCandle`, `ForexCandleSync`, `ForexProviderRegistry`, the migration).

**Decision:** ✅ **APPROVED 2026-07-27 — retire the standalone table; keep the TwelveData provider
client for later use against the unified schema (D11).**

---

## Decision log

| Date | Decision | Choice |
|---|---|---|
| 2026-06-28 | (folder created; D1–D6 opened) | — |
| 2026-06-28 | first-principles redesign → `PLATFORM_ARCHITECTURE.md`; D7–D10 opened | — |
| 2026-06-28 | **CTO locked P1 decisions** | **D1=spot-only · D7=UTC · D8=one canonical bar · D9=provider-native continuous now · D10=calendar bootstrap+curated.** P1 approved to proceed. |
| 2026-06-28 | New roadmap item logged (future, non-P1) | **Market Data Catalog** — operational view; see `PLATFORM_ARCHITECTURE.md §15`. |
| 2026-07-27 | Warehouse audit (`docs/audit/2026-07-27-market-data-warehouse-audit.md`) — 7 findings, F2/F1 P0-blocking | — |
| 2026-07-27 | **Owner lifted the 2026-07-06 architecture freeze for this scope only**; D1 revised, D7 status corrected, **D11/D12 opened and approved** | **D1=spot+current/next future for index underlyings · D11=single schema, `market_group`-scoped, no physical duplication · D12=retire standalone forex_candles.** See `05_INDIAN_GLOBAL_IDENTITY_PLANE.md`. Phase 0 (audit §4) authorized to start same day. |
