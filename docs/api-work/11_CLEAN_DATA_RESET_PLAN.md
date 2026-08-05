# 11 · Clean Data Reset — plan and verification gates

**Status: PROPOSED. Nothing deleted. Awaiting explicit authorization.**
Prepared 2026-08-05. Evidence gathered read-only against the dev DB (a pull of prod).

---

## 1 · Verdict

**Recommend the clean reset of legacy candle facts. Recommend AGAINST touching option-chain history.**

The legacy candle store is not merely messy — it is collecting the wrong instruments under a
corrupt timebase, and the corruption is *still active and growing*. Rescuing it means writing
attribution rules to preserve data the control plane says should not exist.

But a reset alone does not deliver the objective, and **must not be executed first**. Two faults
would survive it and recreate the mess within days. They are §4.

---

## 2 · The evidence

### 2.1 The timebase corruption is live and accelerating

`ts − ts_utc` takes exactly two values across `market_candles`: `+330` minutes (correct IST
labelling) and `+660` (the IST conversion applied twice).

| Date (UTC) | Correct rows | Double-converted |
|---|---|---|
| 2026-07-27 | 4,987 | 0 |
| 2026-07-28 | 5,293 | 580 |
| 2026-07-29 | 4,310 | 0 |
| 2026-07-30 | 4,388 | 1,668 |
| 2026-07-31 | 1,472 | 2,676 |
| 2026-08-03 | 2,588 | 2,742 |
| 2026-08-04 | 4,012 | **3,178** |

It began 2026-07-28 — the day `ts_utc` was introduced — and now affects the *majority* of some
days' rows. On corrupted days the last write lands at ~23:52; on clean days it does not. The fault
is in a late-day scheduled path, not in live capture.

`ts_utc` is correct on **both** row sets; `ts` is the corrupt field. Proof: the +660 NIFTY rows
carry `ts` from 15:30 to 20:59 — after the NSE close — while their `ts_utc` (04:30–09:59) sits
exactly inside the NSE session in UTC. Same for GOLD against the MCX session.

**Every duplicate and every conflicting canonical instant is caused by this one fault.** Excluding
+660 rows drops duplicate groups from 6,114 to **0** and conflicts from 47 to **0**. All 41
cross-source Kotak/SmartAPI collisions are `kotak(+330) × smartapi(+660)`; there is not a single
collision between two correctly-labelled rows. The Kotak derive command's own `ts`-based dedup
never failed — 0 rows share a legacy `ts`.

### 2.2 The control plane and the fact plane disagree completely

All 18 `collection_policies` rows are scoped to **`kind=future`** products. Yet:

- **0** of 27 active dated futures have a single canonical bar.
- 62,680 legacy rows are `contract_expiry='front'` — a pseudo-instrument the architecture forbids.
- The remaining legacy rows are index/spot series (NIFTY, BANKNIFTY, SENSEX, INDIAVIX, FINNIFTY,
  MIDCPNIFTY) that **no policy enables**.

So the legacy candle store contains almost exclusively data the control plane does not authorize,
and contains none of the data it does. This is the strongest argument for reset: there is nothing
here to preserve that the target architecture would have collected.

### 2.3 The option-chain store is healthy and valuable — do not touch it

| Check | Result |
|---|---|
| `option_chain_strikes` | **22,135,196** rows |
| `option_chain_captures` | 120,298 rows over 38 days |
| `captured_at` UTC hour range | **3–18** — exactly NSE ∪ MCX in UTC. No timezone disease. |
| Duplicate `(underlying, expiry, captured_at)` | 84 (**0.07%**) |
| Orphan strike rows | 1,887 (**0.008%**) |
| Captures missing `future_ref` | 28 (**0.02%**) |

Single coherent UTC timebase, negligible defect rate, and irreplaceable — it cannot be re-fetched
from any vendor. Separately, `future_ref` is now a *proven* quantity: it equals SmartAPI's
close(T−1) in **95.5%** of GOLD and **95.2%** of SILVER comparisons, mean deviation **0.91** and
**0.44 bps**. That makes the chain store a usable independent price reference in its own right.

**Preserve in full.** It is a different lane with a different quality profile, and the candle reset
gives no reason to disturb it.

---

## 3 · Disposition

### Preserve — untouched (reference / control / identity plane)

`underlyings` (10) · `products` (9) · `instruments` (35) · `provider_instrument_map` (80) ·
`collection_policies` (18) · `exchanges` (3) · `exchange_segments` (6) ·
`instrument_capabilities` (193) · `provider_capabilities` (16) · `instrument_master` (545,073) ·
`observations` · canonical key builder + Market Universe controls (code, not data).

### Preserve — evaluated separately, verdict PRESERVE

`option_chain_captures` · `option_chain_strikes` · `option_chain_daily_baselines` (277).

### Reset candidates (legacy market FACT data only)

| Table | Rows | Disposition |
|---|---|---|
| `market_candles` | 105,929 | **Archive then truncate** — corrupt timebase, unauthorized instruments, front pseudo-rows |
| `instrument_bars` | 38,265 | **Truncate** — derived wholly from `market_candles`; rebuildable, no independent value |
| `instrument_quotes` | 0 | no-op |
| `forex_candles` | 0 | no-op |
| `data_gaps` / `sync_runs` / `sync_checkpoints` | 0 | no-op |
| `structure_derivation_runs` | 4 | truncate — derived bookkeeping |

Nothing else is proposed for deletion.

---

## 4 · BLOCKERS — must be fixed BEFORE any reset

A reset executed today recreates the same corruption inside a week.

- **B1 · Fix the +660 double-conversion at its source.** Locate the late-day scheduled write path
  and prove it stamps `ts`/`ts_utc` once. Until this is fixed, reset is actively harmful — it
  destroys the evidence needed to diagnose it.
- **B2 · Wire per-expiry futures collection.** All 18 policies name futures; nothing has ever
  collected one. Reset without this leaves the warehouse *empty*, not clean.

Fixing B1 requires the current `market_candles` contents as the diagnostic corpus. **Archive
first, and keep the archive until B1 is proven fixed on fresh data.**

---

## 5 · Verification gates

Each gate maps to one stated condition and must pass on **freshly collected** data before deletion
is authorized. All are automatable as tests or a single `market:verify-canonical` command.

| # | Gate | Pass criterion |
|---|---|---|
| **G1** | Fresh canonical collection works end-to-end | One trading session collected into `instrument_bars` with zero manual steps |
| **G2** | Index bars hit the correct canonical instrument | Every NIFTY/index bar's `instrument_id` resolves to `kind=index` for that underlying; 0 misroutes |
| **G3** | Every dated future writes to its own instrument + expiry | ≥2 expiries per underlying carry bars on distinct `instrument_id`s; each maps to the right `expiry_date` |
| **G4** | No stored front pseudo-instrument | 0 rows in `instrument_bars` whose instrument is `continuous_future`; 0 `'front'` labels anywhere in the canonical plane |
| **G5** | UTC semantics unambiguous | For every bar, `ts_utc` falls inside the venue session **in UTC**; no second time column exists to disagree with it |
| **G6** | Identical duplicates idempotent | Re-running the same collection inserts 0 and conflicts 0 |
| **G7** | Conflicting duplicates never silently overwrite | Writer refuses both, reports both, leaves stored bar untouched *(already implemented + tested)* |
| **G8** | Historical backfill and live acquisition converge | Both paths write through `BarWriter`; a backfill overlapping a live-collected window produces 0 conflicts |
| **G9** | Collection only where `collection_policies` enables it | 0 bars for any (instrument, fact_type) without an active policy — the exact check today's data fails |
| **G10** | DatasetQuery / backtest reads the canonical store | `CandleReader` (or its successor) reads `instrument_bars` keyed on `ts_utc`; a backtest runs green off canonical facts |

G7 is already built and covered by tests. G1–G6 and G8–G10 are not yet implemented.

---

## 6 · Archive before deletion

Off-box, verifiable, retained until B1 is proven fixed on fresh data.

1. `mysqldump` `market_candles` + `instrument_bars` (schema + data), gzipped.
2. Record row counts and a checksum per table in the archive manifest.
3. Copy **off this box** — the dev machine is not a backup target.
4. Restore-test into a scratch schema and re-count before any `TRUNCATE`.
5. Only then truncate, inside a transaction-wrapped, logged maintenance step.

Option-chain tables are **not** part of this archive-and-delete flow — they stay live.

---

## 7 · Execution order

1. Archive (§6) — reversible, do it regardless.
2. Fix **B1**, prove on fresh data that only `+330` rows are produced.
3. Fix **B2**, per-expiry futures collection running under policy control.
4. Run gates **G1–G10** on freshly collected data.
5. Report results. **STOP — authorization required.**
6. Only on explicit approval: truncate the §3 reset candidates.

**Steps 5 and 6 are a hard stop. No deletion, no reader cutover, no production change is
authorized by this document.**
