# 06 · Option-Chain Canonical Identity — Architecture Review

> **Date:** 2026-08-02 · **Status:** REVIEW ONLY — no code, no migration, no data change.
> **Answers:** `docs/archive/api-work/todo.md` §12 (the owner's 13 deliverables).
> **Authority:** `MARKET_DOMAIN_MODEL_FINAL_SIGNOFF.md` (frozen model) + `MARKET_DOMAIN_SCHEMA.md`.
>
> Every number below was measured **read-only against production** on 2026-08-02, not taken from
> docs or memory. Prod was idle (last capture 2026-07-31, a Friday).
>
> **Headline:** the migration is viable and cheaper than feared. Canonical identity is **100%
> reconstructable** for every historical leg. Provider *token* recovery is **70.3%**. Those are two
> different questions and the distinction is what makes this safe.

---

## A · Verified PROD current state

Measured directly. Migration ledger at **batch 20**; all of the 2026-07-28/29 domain-model work is applied.

### A.1 · Identity plane — populated, but options are absent

| Table | Rows | Note |
|---|---:|---|
| `exchanges` (Venue) | 3 | NSE, MCX, BSE — all `market_group=india` |
| `exchange_segments` | 5 | `NSE_IDX`, `MCX_FUT`, **`NSE_FO`**, **`BSE_FO`**, **`MCX_FO`** |
| `underlyings` (Asset) | 9 | 5 index + 4 commodity |
| `products` | 9 | **all `*_FUT`** — `NIFTY_FUT` … `SILVER_FUT` |
| `instruments` | 31 | 2 `index`, 27 `future`, 2 `continuous_future` (deactivated) |
| `provider_instrument_map` | 80 | smartapi 29 · fyers 27 · kotak 24 |
| `instrument_capabilities` | 189 | |
| `product_capabilities` | 63 | |
| `collection_policies` | 18 | 9 × bars(1m) + 9 × quotes, both cadence 60s |
| `provider_capabilities` | 16 | |
| `observations` | **0** | table exists, never written |
| `instrument_bars` | **0** | Slice-01 acquisition still dormant |
| `instrument_quotes` | **0** | ditto |
| `instrument_master` | 543,626 | provider staging |
| `market_candles` | 101,187 | |

> **The single most important fact in this section: there are ZERO option products and ZERO option
> instruments in production.** The canonical parent that a chain capture would point at does not
> exist yet. This migration is therefore not "add an FK" — it is "create the option half of the
> identity plane, then point at it."

### A.2 · The chain warehouse

| | Value |
|---|---:|
| `option_chain_captures` | **108,037** |
| `option_chain_strikes` | **19,841,252** |
| `SUM(leg_count)` | **39,682,243** |
| Ratio legs : strike rows | **2.0000** |
| Physical size, strikes | **2,313 MB** (1,725 data + 588 index) |
| Whole DB | 2.79 GB |
| Disk | 38 G total, **19 G available**, 49% used |
| Capture window | 2026-06-12 → 2026-07-31 (~7 weeks) |
| Distinct underlyings captured | **14** |
| Cohorts (underlying × exchange × expiry) | 45 |

The exact 2.0 ratio confirms the physical shape: **one strike row carries two option instruments**
(CE + PE). `leg_count` counts legs; the table stores strikes.

`option_chain_strikes` has exactly two indexes: `PRIMARY(id)` and `(capture_id, strike)`. There is
no index that supports an instrument-oriented read today.

### A.3 · Five captured underlyings have no canonical identity at all

`RELIANCE`, `TCS`, `ICICIBANK`, `HDFCBANK`, `ADANIENT` are being captured (`nse_fo`) but have **no
`underlyings` row, no product, no instrument**. RELIANCE/TCS have 376 captures each since
2026-07-20; the other three have exactly 1 capture each (2026-07-31).

This contradicts the memory note that single-stock F&O was "prepped but not live". **It is live and
writing to prod.** It is not a large volume (~148k legs, 0.4%) but it is unowned data.

---

## B · Verified LOCAL divergence — a separate defect

| | PROD | LOCAL |
|---|---:|---:|
| Migration batch | **20** | 15 |
| Pending migrations | 0 | **9** |
| `option_chain_captures` | 108,037 | 77,393 |
| `option_chain_strikes` | **19,841,252** | 14,108,584 |
| `instruments` | 31 | **0** |
| `products` | 9 | **table does not exist** |
| `observations` | 0 (exists) | **table does not exist** |
| `instrument_bars` / `_quotes` | 0 (exist) | **do not exist** |
| `spot_ref` / `spot_source` / `future_depth` columns | present | **absent** |

The 9 unapplied migrations are `2026_07_27_090000` … `2026_07_29_110000`.

**Consequences, stated plainly:**

1. **No mapping algorithm can be tested locally today** — the target tables are absent.
2. Local is missing 5.7M strike rows and 30k captures, so any local coverage figure would be wrong.
3. Any test written against local would pass against a schema production does not have.

> **This is its own workstream (§K). It must not be bundled into the option-chain identity change,
> and the identity design must not be shaped by what happens to be convenient locally.**

---

## C · Current chain identity defects

| # | Defect | Evidence | Severity |
|---|---|---|---|
| **C1** | **No canonical parent.** Capture identity is `(underlying:varchar32, exchange:varchar16, expiry_date)` — three strings, no FK to anything | schema §A.2 | **High** |
| **C2** | **No canonical leg identity.** `option_chain_strikes` has `capture_id` + `strike` only. A CE and a PE are columns, not instruments. There is no way to ask "24000 CE's OI over the week" without string matching | schema | **High** |
| **C3** | **Foreign facts on the chain row.** `future_ref`, `future_oi`, `future_lower_circuit`, `future_upper_circuit`, `future_depth` are facts of the **futures** instrument; `spot_ref`/`spot_source` are facts of the **index** instrument | `OptionChainCapture` fillable | **High** (already documented as the model's motivating defect) |
| **C4** | **No simultaneity record.** 476 legs from one broker response share only a truncated `captured_at`. `observations` exists and is unused (0 rows) | `OptionChainCaptureService::persist` | Medium |
| **C5** | **Completeness is capture-level only.** A capture marked `ok` with 476 legs and one with 200 are indistinguishable | `leg_count` + `status` | Medium |
| **C6** | **Unowned underlyings.** 5 captured symbols have no asset/product/instrument | §A.3 | Medium |
| **C7** | **Phantom expiry.** `NATURALGAS 2036-06-23` — 306 captures, 55,692 legs — matches **no provider scrip master at all**. (`CRUDEOIL 2036-06-16` is different: it *does* exist in Kotak's master and maps 202/202) | §F.4 | Low volume, needs adjudication |
| **C8** | **Staging-table ambiguity.** 958 duplicate `(source, exchange, name, expiry, strike, type)` keys in `instrument_master`, caused by its unique key being on `instrument_token` — a re-import with a changed token leaves both rows alive | §F.3 | Medium (bounded — see §G) |

**One thing that is NOT a defect, and this is load-bearing for the design:**

`option_chain_captures.exchange` holds `nse_fo` / `bse_fo` / `mcx_fo`. Those are **not** raw broker
strings — SmartAPI-sourced captures carry them too (SmartAPI's own segments are `NFO`/`BFO`/`MCX`).
They are already a normalised internal segment code, and they map **case-insensitively 1:1** onto
`exchange_segments.code` (`NSE_FO`, `BSE_FO`, `MCX_FO`), all five of which already exist in prod.

> That gives us a deterministic, provider-free venue resolution path for free. It is the single
> luckiest fact in this migration.

---

## D · Target canonical relationships — validated against the frozen model

The owner's proposed shape is **confirmed correct** by the frozen model. It is not a new design;
it is the model's own §6 read-model projection applied to the existing physical table.

```
assets (underlyings)              GLOBAL, venue-free
   │  NIFTY · SENSEX · CRUDEOIL · RELIANCE …
   ▼
products                          venue + specification + expiry_rule
   │  NIFTY_OPT  (NEW — none exist today)
   ▼
instruments                       dated + strike + side, immutable
      NSE:NIFTY:OPT:2026-08-25:24000:CE
      NSE:NIFTY:OPT:2026-08-25:24000:PE
```

### D.1 · Answers to `todo.md` §1 A–F

| Q | Answer | Authority |
|---|---|---|
| **A. Capture belongs to asset, product, or other?** | **`product_id`** — the option product (`NIFTY_OPT`), not the asset and not an instrument | Frozen model: a chain is a cross-section over *one product family at one expiry*. Asset is too coarse (can't distinguish NSE from BSE listing); instrument is wrong (a chain is not an instrument) |
| **B. Expiry stays on the capture?** | **Yes — keep it, denormalised, with an enforced invariant** | Sign-off §7 explicitly permits denormalised read-model identity. Invariant: every leg's `instruments.expiry_date` must equal `capture.expiry_date`. Deriving it from legs would make the dominant query ("board at 10:15") a join |
| **C. CE/PE rows reference canonical instruments?** | **Yes — `ce_instrument_id` + `pe_instrument_id` on the existing strike row.** Do **not** explode | Domain review Q5: *"keep the cross-section, derive the series."* Storage math in §I.1 |
| **D. Provider provenance?** | Via **`observation_id` → `observations.provider`**, not a string on the capture. `source` stays as a legacy compat column | Frozen schema §4.1. Symbology stays confined to `provider_instrument_map` |
| **E. Observation relates atomic legs?** | **Yes — one `observations` row per (provider, product, expiry, cycle instant)**; `capture.observation_id` FK. Gives `expected_members` vs `observed_members`, fixing C5 | Frozen schema §4.1. Table already exists, 0 rows |
| **F. Which columns become legacy-compat?** | `underlying`, `exchange`, `source`, and all five `future_*` + both `spot_*` — see §E | — |

### D.2 · One genuine open question the model does not settle

`MARKET_DOMAIN_SCHEMA.md` §1.3 gives `NIFTY_OPT_WEEKLY` as a sample product code and puts
`expiry_rule` on the product. NIFTY has **11 distinct captured expiries** — weeklies and monthlies mixed.

So: **one `NIFTY_OPT` product, or `NIFTY_OPT_WEEKLY` + `NIFTY_OPT_MONTHLY`?** Both are defensible
and the frozen model permits either. This is decision **M-1** — it changes product cardinality and
every capture's `product_id`, so it must be settled before Phase A, not after.

---

## E · Field ownership classification

Per `todo.md` §2. Categories: **1** canonical instrument fact · **2** chain-level fact · **3**
derived/read-model · **4** provider/acquisition metadata · **5** legacy compatibility.

### `option_chain_captures`

| Column | Class | Canonical owner (target) | Disposition |
|---|:--:|---|---|
| `id` | 2 | — | keep |
| `underlying` | **5** | superseded by `product_id` → asset | keep, freeze, retire in Phase G |
| `exchange` | **5** | superseded by `product_id` → venue | keep, freeze; **is the Phase-B venue resolution key** |
| `expiry_date` | **2** | chain identity, with the §D.1-B invariant | **keep permanently** |
| `captured_at` | 2 | chain identity (cycle instant, UTC) | keep permanently |
| `spot_ref` | **1** | **INDEX instrument** (`NIFTY` `kind=index`) | keep as denormalised compat; **not the future canonical source** |
| `spot_source` | **4** | → `observations.provider` | keep as compat |
| `future_ref` | **1** | **dated FUTURE instrument** | keep as compat |
| `future_oi` | **1** | **dated FUTURE instrument** | keep as compat |
| `future_lower_circuit` | **1** | dated FUTURE instrument | keep as compat |
| `future_upper_circuit` | **1** | dated FUTURE instrument | keep as compat |
| `future_depth` | **1** | dated FUTURE instrument | keep as compat |
| `atm_strike` | **3** | derived from spot/future + ladder | keep; recomputable |
| `leg_count` | **4** | → `observations.observed_members` | keep as compat |
| `status` | **4** | → `observations.status` | keep as compat |
| `source` | **4** | → `observations.provider` | keep as compat |
| *(new)* `product_id` | 2 | — | **Phase A** |
| *(new)* `observation_id` | 4 | — | **Phase A** |
| *(new)* `identity_state` | 4 | — | **Phase A** — mapping outcome, never NULL-as-unknown |

### `option_chain_strikes`

| Column | Class | Canonical owner (target) | Disposition |
|---|:--:|---|---|
| `capture_id` | 2 | — | keep |
| `strike` | **2→1** | becomes an attribute of the CE/PE instruments; stays denormalised for ladder reads | keep permanently |
| `ce_oi` · `ce_ltp` · `ce_volume` | **1** | **the CE instrument** | keep in place (§I.1) |
| `pe_oi` · `pe_ltp` · `pe_volume` | **1** | **the PE instrument** | keep in place |
| *(new)* `ce_instrument_id` | 1 | — | **Phase A**, nullable |
| *(new)* `pe_instrument_id` | 1 | — | **Phase A**, nullable |

> **Per §7 of the brief: no spot/future fact is moved by this task.** They are classified as
> instrument facts whose canonical home is `instrument_quotes`, and they stay on the capture as
> explicitly-labelled denormalised compat values until Slice-01 acquisition is actually populating
> those instruments. Writing them twice is correct during migration; designing them as the future
> source of truth is not.

---

## F · Exact historical mapping algorithm

### F.1 · The two questions, separated

The brief's §5 insight is exactly right and the data confirms it:

| Question | Inputs | Recoverable from |
|---|---|---|
| **Q1 · What canonical instrument is this?** | underlying, venue, expiry, strike, option_type | **The chain rows themselves.** All five are immutable market facts already stored |
| **Q2 · What was the provider's token for it?** | provider scrip master | **Only if the master still holds it** |

**Q1 does not depend on Q2.** A canonical option instrument can be created for an expired contract
with complete confidence, because nothing about its identity was ever provider-derived. What cannot
be recovered is the token — and a canonical instrument with **no `provider_instrument_map` row** is
a correct, honest representation of "this contract existed, we observed it, no provider lists it
today." That is precisely what the frozen model means by *"a provider that doesn't list it simply
has no row."*

> **Never invent a provider token.** Absence of a mapping row is the encoding for absence.

### F.2 · The algorithm

**Step 1 — venue segment (deterministic, provider-free):**
```
capture.exchange ('nse_fo')  →  UPPER()  →  exchange_segments.code ('NSE_FO')  →  exchange_id
```
All 3 distinct capture values map to existing segments. **Zero unresolved.**

**Step 2 — asset:** `capture.underlying` → `underlyings.symbol` (exact, uppercase).
9 of 14 resolve today; 5 need creation (§A.3).

**Step 3 — option product:** `(exchange_id, asset_id, kind='option')`, code per decision **M-1**.
**All 9+ must be created — none exist.**

**Step 4 — canonical option instrument (Q1) — always succeeds:**
```
canonical_key = '{VENUE}:{ASSET}:OPT:{expiry:Y-m-d}:{strike}:{CE|PE}'
              e.g. NSE:NIFTY:OPT:2026-08-25:24000:CE
```
Built from `(capture.exchange, capture.underlying, capture.expiry_date, strike.strike, side)`.
Deterministic, idempotent, no provider involved. Upsert on `canonical_key`.

**Step 5 — provider token (Q2) — best-effort, never guessed:**
```
instrument_master
  WHERE source = capture.source
    AND name = capture.underlying
    AND expiry_date = capture.expiry_date
    AND strike_price = strike.strike
    AND option_type IN ('CE','PE')
    AND instrument_type LIKE 'OPT%'
    AND exchange = <provider's own spelling for that segment>
```
→ **exactly 1 row** ⇒ write `provider_instrument_map`.
→ **0 rows** ⇒ no mapping row. Canonical instrument still created.
→ **>1 rows** ⇒ **ambiguous — write nothing, log for adjudication.**

`exchange` **must** be in the key: 382 keys collide across venues without it.

### F.3 · Verified: strike scale and ambiguity

- **Strike scaling is consistent.** `instrument_master.strike_price` is de-scaled to rupees and
  joins cleanly to `option_chain_strikes.strike` at `decimal(16,4)`. Confirmed by 30 cohorts
  matching 100%. **No scaling correction is needed** — a real risk, measured and eliminated.
- **Ambiguity is bounded and confined.** 958 duplicate keys exist across the whole staging table,
  but restricted to *our captured underlyings* there are only **96**:

  | Asset | Ambiguous keys |
  |---|---:|
  | SENSEX | 40 |
  | TCS | 36 |
  | RELIANCE | 10 |
  | HDFCBANK | 4 |
  | ICICIBANK | 4 |
  | ADANIENT | 2 |
  | **NIFTY, BANKNIFTY, FINNIFTY, MIDCPNIFTY, CRUDEOIL, NATURALGAS, GOLD, SILVER** | **0** |

  Cause: `instrument_master`'s unique key is `(source, exchange, instrument_token)`, so a re-import
  where the broker changed a token leaves *both* rows alive with identical symbols. Example:
  `360ONE26AUG780CE` exists as tokens `35130` and `77270`.
  **These affect only Q2 (token), never Q1 (canonical identity).**

### F.4 · Worked examples

**Fully mapped — `NIFTY 2026-08-25 24000 CE`**
```
nse_fo → NSE_FO → NSE ✓ | NIFTY → asset #1 ✓ | NIFTY_OPT (create) | strike 24000, CE
canonical: NSE:NIFTY:OPT:2026-08-25:24000:CE      ← created
token:     instrument_master(smartapi, NFO, NIFTY, 2026-08-25, 24000, CE) → 1 row ✓
```
Cohort `NIFTY 2026-08-25`: 238/238 strikes matched CE **and** PE.

**Canonical-only — `NIFTY 2026-07-21` (expired weekly)**
```
canonical: all 224 strikes → created ✓   (identity is a market fact, not a broker fact)
token:     only 58/224 CE and 56/224 PE still in any scrip master
           → 166 legs get a canonical instrument with NO provider mapping. Correct, not a failure.
```

**Genuinely unmappable — `NATURALGAS 2036-06-23`**
```
306 captures, 55,692 legs. 0/91 strikes in ANY provider master, any source.
Contrast CRUDEOIL 2036-06-16: 202/202 matched (Kotak genuinely lists it).
→ Canonical identity is *technically* constructable, but a 2036 natural-gas option is
  almost certainly a bad capture, not a real contract. DO NOT auto-create. → decision M-4.
```

---

## G · Mapping coverage — measured, not estimated

Method: for each of the 45 cohorts, take the **widest** capture (max `leg_count`) as the
authoritative strike ladder, then left-join that ladder to `instrument_master`. Weighted by
`SUM(leg_count)` across all 39,682,243 legs.

### G.1 · Q2 — provider token recovery

| Bucket | Cohorts | Legs | % of legs |
|---|---:|---:|---:|
| **A · 100% of ladder mapped** | 30 | 27,898,540 | **70.30%** |
| **B · partial** | 13 | 11,727,021 | 29.55% |
| **C · 0% (master has nothing)** | 2 | 56,682 | 0.14% |

Bucket **B** splits cleanly by cause:
- *near-100%* (95–98%) — **live/recent expiries**, a handful of far-OTM strikes delisted mid-life
  (BANKNIFTY 07-28: 367/382 · NIFTY 07-28: 234/238 · FINNIFTY 07-28: 243/257)
- *~26–36%* — **expired weeklies purged from the scrip master**
  (NIFTY 07-21: 58/224 · BANKNIFTY 06-30: 123/406 · NIFTY 06-23: 79/225 · NIFTY 06-16: 81/225)

### G.2 · The five buckets the brief asked for

| # | Bucket | Legs | % | Handling |
|---|---|---:|---:|---|
| 1 | **Deterministically mapped** (canonical + token) | ~27.9 M | **70.3%** | Full mapping, both planes |
| 2 | **Provider master unavailable — contract expired** | ~11.7 M | 29.6% | **Canonical created; no token row.** Marked `identity_state='canonical_only'` |
| 3 | **Canonical missing but reconstructable** | **39.7 M** | **100%** | *Every leg is currently in this state* — zero option instruments exist. This is the work |
| 4 | **Ambiguous** | 96 keys (single-stock + SENSEX) | <0.5% | **Token withheld**, canonical still created, logged for adjudication |
| 5 | **Genuinely unmappable** | 55,692 | **0.14%** | `NATURALGAS 2036-06-23` only → M-4 |

> **The number that matters: canonical identity coverage is 100.00%** (pending only the 0.14%
> phantom-expiry adjudication). Token coverage is 70.3% and *that is an acceptable, honest ceiling* —
> it reflects a real property of broker scrip masters, not a defect in our migration.

### G.3 · New option instruments this creates

Distinct `(venue, asset, expiry, strike, side)` across all 45 cohorts ≈ **2 × ~9,700 ladder strikes
≈ ~19,000 option instrument rows.** Trivial next to 543k staging rows — exactly the frozen model's
*"identity is cheap, collection is expensive."*

---

## H · Consumer impact matrix

**122 files** reference the chain tables: **67 in `app/`**, **55 test files**.

| Category | Count | Representative files | Breaks if identity changes? |
|---|---:|---|---|
| **Writer** | 1 | `OptionChainCaptureService::persist` | **The only writer.** Adding nullable columns: no break. Must dual-write in Phase D |
| **Capture providers** | 4 | `ChainCaptureProvider` + Kotak/SmartAPI/Fyers via `AbstractChainCaptureProvider`; `SpotReferenceResolver`, `Spot\KotakSpotStrategy` | Build `CapturedChain` DTO; **never touch the tables directly**. No break |
| **Option-structure / MSC** | 8 | `OptionStructurePipeline`, `CaptureProcessor`, `ArchetypeDetector`, `DynamicsDetector`, `PrimitiveBuilder`, `OptionStructureReadModel` | Read `capture->strikes`. Additive columns: no break |
| **Analyst / Evidence (OIA)** | 9 | `OiMigrationProjector`, `OptionStructureReplay`, `EloquentEvidenceWarehouse`, 5 `*ObservationBuilder`, `EvidenceCard` | Heavy `underlying` string filtering. **Highest read-path risk at Phase F** |
| **Chain analytics / read models** | 11 | `OptionChainAnalytics`, `OptionChainHistory`, `OptionChainGridBuilder`, `OptionChainMigration`, `MarketHeaderReadModel`, `RegimeClassifier`, `PatternDetection`, `CommentaryValidation`, `IntelligenceScorecard`, `OptionGreeksCalculator`, `DailyBaselineRecorder` | Same — `where('underlying', …)` throughout |
| **Dataset / backtest gateway** | 8 | `OptionChainReader`, `FutureReader`, `CoverageScanner`, `DatasetGateway`, `DatasetDiscovery`, `DatasetRegistrar` | `FutureReader` reads `future_ref`/`future_oi` **off the capture** — the C3 defect with a consumer. Do not disturb |
| **Health / ops** | 5 | `CaptureCompletenessScorer`, `CaptureHealth`, `CaptureWatchdog`, `SchedulerHealth`, `DataQuality` | Count-based. No break |
| **Livewire / admin UI** | 5 | `LiveMarketWatch`, `MarketTicker`, `CaptureBrowser`, `OptionsIntelligenceAnalyst`, `EvidenceCard` | No break additively |
| **Commands** | 6 | `CaptureOptionChainsCommand`, `DetectPatternsCommand`, `OptionStructureBackfillCommand`, `DeriveCandlesFromCapturesCommand`, `AnalystCalibrateCommand` | `DeriveCandlesFromCapturesCommand` mines `future_ref` into candles — C3 again |
| **Execution bridge** | 1 | `StampEntryStructureAction` | **Non-backfillable stamping.** Must not regress |
| **Tests** | 55 | — | Additive: green. Phase F: expect churn |

**Net:** Phases A–E are additive and should break **nothing**. The risk is concentrated entirely in
**Phase F** (cutting readers to canonical identity), and within that, in the OIA/Analyst and chain-
analytics clusters where `where('underlying', …)` is pervasive. That is why F is gated behind an
equivalence harness (§L).

---

## I · Storage implications and the additive design

### I.1 · Additive vs explode — measured, and it is not close

| | Additive (`ce_/pe_instrument_id`) | Explode to `instrument_quotes` |
|---|---|---|
| Rows added, historical | **0** | **+39,682,243** |
| Storage, historical | 2×BIGINT × 19.84 M ≈ **317 MB** + ~2 indexes ≈ **~0.9 GB** | ~160 B/row ≈ 6.3 GB + ~3 GB idx ≈ **~9.3 GB** |
| vs 19 GB free | ~5% | **~49% of all remaining disk** |
| Forward rate | ~+0.13 GB/yr | ~295 M rows/yr ≈ **~47 GB/yr** |
| Chain read (board at 10:15) | **1 index seek, unchanged** | N-row gather on `observation_id` |
| Instrument read (24000 CE all week) | new index `(ce_instrument_id, capture_id)` | native |
| Migration risk | nullable columns + backfill | full rewrite of 19.8 M rows |

**Recommendation: additive.** It satisfies both required query shapes:

- **CHAIN** — `capture_id → strikes` unchanged, still one seek on the existing `(capture_id, strike)`.
- **INSTRUMENT** — `ce_instrument_id → captures.captured_at` served by two new indexes
  `(ce_instrument_id, capture_id)` and `(pe_instrument_id, capture_id)`.

This is the frozen model's own *"keep the cross-section, derive the series"*, and it corrects
`MARKET_DOMAIN_SCHEMA.md` §7's 750M–1B rows/yr projection with a measured figure: **~295M legs/yr
at current cadence and watch set** — still far too large to justify the rewrite.

### I.2 · Index cost

Two new secondary indexes on a 19.84M-row table ≈ **+450–600 MB**. Current index footprint is
588 MB, so this roughly doubles it. Acceptable within 19 GB, but it is the largest single cost of
the change and should be created **after** the backfill, not before.

---

## J · Rollback plan

Every phase is independently reversible. No phase mutates existing data in place.

| Phase | Rollback | Data loss |
|---|---|---|
| **A** add nullable columns + `observations` FK | `DROP COLUMN` ×5 | none — nothing read them |
| **B** create option products/instruments | deactivate (`is_active=0`); **never delete** — same reasoning as `retire_continuous_future_instruments` | none |
| **C** backfill `ce_/pe_instrument_id` | `UPDATE … SET ce_instrument_id=NULL` (or drop the columns) | none |
| **D** dual-write new captures | revert `OptionChainCaptureService`; legacy columns still written throughout | none |
| **E** validation | read-only | none |
| **F** cut readers | revert the commit; legacy columns still populated | none |
| **G** retire legacy columns | **irreversible — do not schedule** | this is the one-way door |

**The dual-write in Phase D is what makes A–F reversible at any point.** Legacy identity keeps
being written for the entire migration; Phase G is the only step that forecloses rollback, and it
is deliberately left unscheduled.

---

## K · Local replica repair — proposed, NOT executed

Separate workstream. **Do not run as part of this migration.**

### K.1 · Sequence (own gate, after architecture approval)

1. **Schema parity** — `php artisan migrate` locally; assert local `migrations` ledger == prod's.
2. **Data parity** — `php artisan db:pull --full`. Required, not incremental: local diverged
   (14.1M vs 19.8M rows) and `db:pull`'s id-watermark logic **silently skips** on divergence — the
   caveat already recorded for this tool.
3. **Identity parity** — assert `instruments`/`products`/`provider_instrument_map` counts match prod.
4. **Invariant checks** — row counts, `SUM(leg_count)`, cohort count, max ids.
5. **Mapping tests** — only now can §F be tested meaningfully.

### K.2 · Permanent parity check (proposed)

A dev-time preflight, not a prod cron:

```
php artisan db:parity           # exit 0 = in sync, 1 = drift
```

- Reads prod's `migrations` table over the **existing** `db:pull` SSH channel (read-only, no new creds).
- Reports: migrations applied locally-not-prod, prod-not-locally; identity-table row-count deltas.
- **Wire into `composer dev`** as a non-fatal warning banner, and into CI as a hard gate.

> Per the standing rule that recurring jobs belong on the scheduler page with a config gate: the
> *local* check is a preflight, not a scheduled job. If a **prod-side** drift alert is also wanted
> (prod ahead of `main`), that would be a scheduled command with its own config gate — flagged as
> decision **M-5** rather than assumed.

---

## L · Acceptance gates

Mapped to `todo.md` §11, with measured baselines where they exist.

| Gate | Criterion | Baseline (prod, 2026-08-02) |
|---|---|---|
| **G1** | Historical row count unchanged | captures **108,037** · strikes **19,841,252** |
| **G2** | No capture/strike data lost | `SUM(leg_count)` = **39,682,243** |
| **G3** | Capture cadence unchanged | per-minute completeness ≥ pre-migration for one full session |
| **G4** | New captures resolve to canonical product | 100% of new captures have non-null `product_id` |
| **G5** | Every mappable CE/PE leg → correct instrument | ≥99.9% of new-capture strikes carry both ids |
| **G6** | Tokens resolve via provider mapping, never string matching | no new domain-code branch on provider |
| **G7** | Backfill reports total/mapped/unmapped/ambiguous | expected ≈ 100% canonical · **70.3%** token · **96** ambiguous keys |
| **G8** | **Ambiguous = 0 before auto-backfill accepted** | 96 known — **must be adjudicated or explicitly quarantined first** |
| **G9** | One live session proves canonical identity written correctly | — |
| **G10** | Existing pages/engines produce equivalent results | **equivalence harness required** — snapshot N outputs of the 11 chain-analytics + 9 OIA consumers before/after |
| **G11** | Query one contract's OI/price history by `instrument_id`, no string matching | via `(ce_instrument_id, capture_id)` index |
| **G12** | Reconstruct a full chain for product+expiry+observation efficiently | ≤ current latency on `(capture_id, strike)` |
| **G13** | No new fact written with only broker/string identity | enforced at the single writer |

**G8 and G10 are the two that can actually stop this.** G8 has a measured, bounded answer (96 keys,
none on the major cohorts). G10 has no harness today and one must be built.

---

## M · Decisions required before implementation

| # | Decision | Why it blocks | Recommendation |
|---|---|---|---|
| **M-1** | **One `NIFTY_OPT` product, or `_WEEKLY` + `_MONTHLY`?** | Sets product cardinality and every capture's `product_id`. Changing it later rewrites 108k rows | **One product per (venue, asset), with `expiry_rule` describing the family.** Simpler; weekly/monthly is derivable from `expiry_date`. Split only if a consumer needs different specs per cadence |
| **M-2** | **Onboard the 5 unowned single-stock underlyings** (RELIANCE, TCS, ICICIBANK, HDFCBANK, ADANIENT)? | They are capturing to prod now with no canonical identity | **Yes — create assets + option products.** Alternative is to stop capturing them; leaving them unowned is the only bad option |
| **M-3** | **Ambiguous tokens (96 keys): quarantine or adjudicate?** | G8 gate | **Quarantine** — create canonical instrument, withhold the token, log. Zero risk, no guessing, satisfies G8 as "0 ambiguous *accepted*" |
| **M-4** | **`NATURALGAS 2036-06-23` — 306 captures, 55,692 legs, in no scrip master.** Real contract or bad capture? | Determines whether to create a canonical instrument for it | **Do not auto-create.** Mark `identity_state='quarantined'`, preserve rows untouched. Needs your read on whether Kotak ever legitimately listed it |
| **M-5** | **Prod-side schema-drift alert** — scheduled command, or local preflight only? | Scope of §K.2 | Local preflight now; prod alert only if you want it |
| **M-6** | **Does Phase F include the OIA/Analyst cluster, or is it deferred?** | 9 files, the heaviest `underlying`-string readers, and the newest product surface | **Defer OIA to a Phase F2.** Cut the stable chain-analytics readers first, prove equivalence, then move the surface under active development |

---

## Proposed migration sequence (for approval — not scheduled)

| Phase | Content | Reversible | Gates |
|---|---|:--:|---|
| **A** | Additive nullable columns: `captures.product_id`, `captures.observation_id`, `captures.identity_state`, `strikes.ce_instrument_id`, `strikes.pe_instrument_id`. No indexes yet | ✅ | — |
| **B** | Create option products + ~19k option instruments + provider mappings where unambiguous. Idempotent registrar, `--dry` first | ✅ | G7, G8 |
| **C** | Backfill historical `product_id` / `ce_`/`pe_instrument_id`. Chunked, resumable, read-only on all existing columns. **Then** create the two indexes | ✅ | G1, G2, G7 |
| **D** | Dual-write in `OptionChainCaptureService` + first `observations` rows. Legacy columns keep being written | ✅ | G3, G4, G5, G13 |
| **E** | One full live session of validation. No reader changes | ✅ | G3, G9 |
| **F** | Cut readers to canonical identity, behind the G10 equivalence harness. OIA deferred to F2 (M-6) | ✅ | G10, G11, G12 |
| **G** | Retire legacy identity columns | ❌ | **not scheduled** |

Phases A–C touch no live behaviour. Phase D is the only one that modifies the capture path, and it
is purely additive to it.

---

## Verdict

The migration is **safe, affordable, and smaller than the brief feared** — on three measured grounds:

1. **Canonical identity is 100% recoverable** because it was never provider-derived. The 70.3%
   token-recovery ceiling is a property of broker scrip masters, not a limit on this migration.
2. **No row explosion is needed.** Two nullable BIGINTs on the existing cross-section buy both
   required query shapes for ~0.9 GB, against ~9.3 GB and a 19.8M-row rewrite for the pure
   alternative.
3. **Ambiguity is bounded to 96 keys**, none on the eight highest-volume underlyings, and every one
   can be quarantined rather than guessed.

The two real risks are **not** in the schema: they are **G10** (no equivalence harness exists for
122 consumer files) and the **five decisions in §M**, of which **M-1 is genuinely structural** and
cannot be deferred past Phase A.

**Stopping here for approval, as instructed. No code written, no local migrations run, no
production change, no modification to Slice-01 futures acquisition.**
