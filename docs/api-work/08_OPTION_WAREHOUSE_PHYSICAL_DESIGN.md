# 08 · Option Warehouse — Physical Design Decision

> **Date:** 2026-08-02 · **Status:** DECISION PENDING APPROVAL — nothing migrated, nothing modified.
> **Scope:** database engineering and capacity only. The canonical domain model is **FROZEN** and is
> not reopened here.
>
> **Governing invariant:**
> *A future strategy may require a new calculation, but should not lose backtestability because we
> unnecessarily discarded primitive historical market facts.*
>
> **Method:** measured, not estimated. All designs were **built and populated with 14,108,584 real
> option strike rows** (the local replica, 71% of production's 19,841,252) in an isolated `tg_bench`
> schema. Production and the `tradegenome` schema were never modified.

---

## 0 · Five concerns, deliberately kept separate

This document decides **one** of these. Conflating them is how a schema decision gets made for
infrastructure reasons — precisely the failure mode the governing invariant guards against.

| Concern | Class | Decided here? |
|---|---|---|
| **Schema / index design** — columns, keys, partition strategy | **Architectural** | **YES — this document** |
| **Storage capacity** — how many GB the volume holds | Infrastructure | No — sized here, procured separately |
| **`innodb_buffer_pool_size` / RAM** | Operational performance | No — reported here, tuned separately |
| **Collection policy** — which facts we choose to acquire | Policy | No — bid/ask is *recommended* here; the decision is `collection_policies` |
| **Provider policy** — where those facts come from | Policy | No — unchanged by this document |

**The architectural test applied throughout:** does the physical design remain correct if capacity,
RAM, collection breadth or providers change? A design that only works at today's volume, on today's
server, with today's instrument list, is not frozen — it is merely fitted.

---

## 1 · Measured results — three physical designs at 14,108,584 real rows

| Design | Data MB | Index MB | **Total MB** | **B/row** | vs today |
|---|---:|---:|---:|---:|---:|
| **D0** — current production shape | 1,700 | *(incl.)* | **1,700** | **126** | 1.00× |
| **D3** — canonical refs + partition date + bid/ask, **no instrument indexes** | 2,085 | 509 | **2,594** | **193** | 1.53× |
| **D1** — D3 **+** `k_ce` + `k_pe` | 2,085 | 1,522 | **3,607** | **268** | 2.12× |
| **D2** — D1 narrowed + `ROW_FORMAT=COMPRESSED` | 771 | 636 | **1,407** | **105** | **0.83×** |

Production measures **122 B/row**; the local replica **126 B/row**. The 3% difference is fill-factor
noise and does not affect any conclusion.

### 1.1 · Exact per-index cost (from `innodb_index_stats`)

| Index | Pages | **MB** | B/row |
|---|---:|---:|---:|
| `PRIMARY (id, observation_date)` — clustered, i.e. the data | 133,423 | 2,085 | 155 |
| `k_chain (capture_id, strike)` | 32,552 | **509** | 38 |
| `k_ce (ce_instrument_id, observation_date)` | 32,423 | **507** | 38 |
| `k_pe (pe_instrument_id, observation_date)` | 32,424 | **507** | 38 |

> **`k_ce` + `k_pe` = 1,014 MB per 14.1 M rows = 75 B/row = 20.1 GB/year at production rate.**
> This is the single largest discretionary line item in the design.

### 1.2 · Compression result — the decisive measurement

**D2 = `ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8` + narrowed column types**
(`ce_oi`/`pe_oi`/volumes `BIGINT`→`INT UNSIGNED`; `strike`/prices `DECIMAL(16,4)`→`DECIMAL(12,2)`).

| | D1 uncompressed | **D2 compressed** | Ratio |
|---|---:|---:|---:|
| Total | 3,607 MB | **1,407 MB** | **2.56×** |
| B/row | 268 | **105** | |

> **D2 is 17% SMALLER than the current production table (126 B/row) — while additionally carrying
> `ce_instrument_id`, `pe_instrument_id`, `observation_date`, four bid/ask columns, and two extra
> secondary indexes.**

That single result changes the character of this decision. The canonical-identity migration was
framed as a storage *cost*; measured, it is a storage *saving*.

**Query cost of compression** (same probes, warm, 14.1 M rows):

| Query | D1 | D2 | Δ |
|---|---:|---:|---:|
| Q1 chain at observation T | 105 ms | 117 ms | +11% |
| Q2 instrument → history | 109 ms | 113 ms | +4% |
| Q5 bid/ask history one leg | 890 ms | 1,106 ms | +24% |
| Q6 ATM±500 one month (233 k rows) | 3,313 ms | **6,328 ms** | **+91%** |
| Q8 AI extraction | 107 ms | 100 ms | −7% |

Indexed point/range lookups cost 4–24%. Only the large scan (Q6) roughly doubles, because every page
must be decompressed. **Q6 is a research query, not a UI path** — 6.3 s is acceptable for a
233,518-row analytical scan.

**A note in compression's favour on this particular server:** production runs a **128 MB buffer pool**.
Compressed pages are cached compressed, so the same pool holds ~2.5× more logical data. On a
memory-starved host, compression may well *improve* real-world performance rather than degrade it.
This is a plausible hypothesis from the architecture, **not something these benchmarks measured** —
the local box is not buffer-pool-constrained the same way. It should be verified after cutover, not
assumed.

**Reading caveat:** `innodb_index_stats` reports *logical* 16 KB page counts (D2 sums to 2,816 MB)
and does not reflect compression. The authoritative figure is `information_schema.tables`'
actual on-disk size: **1,407 MB**. All projections use the latter.

---

## 2 · Do `ce_instrument_id` / `pe_instrument_id` need full secondary indexes?

**Yes. This was tested, and the answer reversed a preliminary reading.**

An early probe against production suggested the instrument→history query was already fast (19 ms)
through the existing `(capture_id, strike)` index, implying the two new indexes were unnecessary.
**That probe was unrepresentative** — it hit a recent monthly contract with few captures. Re-run
against a densely-captured contract (NATURALGAS 2026-07-24, 2,539 observations), the picture inverts.

### 2.1 · Measured, warm cache, 14.1 M rows

| Query | With `k_ce` | Via D3 path (no instrument index) |
|---|---:|---:|
| instrument → full history | **109 ms** | **2,938 ms** |
| instrument → history, date-bounded (partition-pruned) | — | **2,650 ms** |
| instrument → history, capture-id subquery | — | **2,509 ms** |

**~24× penalty**, and it does not go away with partition pruning. The cause is structural: without an
instrument index the engine must seek `(capture_id, strike)` once per capture — thousands of seeks
for a contract observed every minute for a week.

Both paths return **identical results (2,539 rows)**, so this is purely a cost question, not a
correctness one.

### 2.2 · A limitation worth recording

`k_ce` covers *finding* rows, not *reading* them:

| Query on the same 2,539 rows | Time |
|---|---:|
| `COUNT(*)` — satisfied by the index alone | **109 ms** |
| `AVG(ce_ask - ce_bid)` — requires the row payload | **890 ms** |

The 8× gap is 2,539 clustered-index lookups. A covering index would remove it but would be several
times larger. **Recommendation: accept the 890 ms.** It is a research-time query, not a UI path.

### 2.3 · Verdict

Keep both indexes. They cost 20.1 GB/year and buy a 24× improvement on **three of the eight critical
queries** (instrument→history, bid/ask history, AI extraction) — the exact shapes that per-strike
research and AI dataset generation depend on. Dropping them would satisfy the letter of "cheapest
design" while defeating the purpose of adding canonical identity at all.

---

## 3 · Partition design

**Decision: a compact `observation_date DATE` routing column on `option_chain_strikes`, monthly
`RANGE COLUMNS` partitions.**

| Option | Cost/row | Verdict |
|---|---:|---|
| **`observation_date DATE`** | **3 B** | **Chosen.** Sufficient to route partitions and prune |
| Full `observed_at DATETIME` duplicated | 5 B | Rejected — 2 B/row (≈0.5 GB/yr) for a value that is *already* authoritative on the parent capture. Duplicating a timestamp invites the two copies to disagree |
| No routing column (partition by `id` range) | 0 B | Rejected — `id` ranges do not align to time, so no query prunes and `DROP PARTITION` cannot express a retention window |

> **The authoritative observation timestamp remains `option_chain_captures.captured_at`.**
> `observation_date` is explicitly a *partition-routing derivative*, not a second source of truth —
> it carries date granularity only, so it cannot drift into being used as the observation instant.

**Verified working:** `EXPLAIN` shows `partitions: p2026_07` for a date-bounded query — pruning to a
single partition out of four.

**MySQL requires the partition column in every unique key**, hence `PRIMARY KEY (id, observation_date)`.

### 3.1 · A constraint that rules out the "cleaner" natural key

Dropping the surrogate `id` for a natural `PRIMARY KEY (observation_date, capture_id, strike)` is
appealing — it saves 8 B/row and clusters chain reads perfectly. **It must not be done:**
`db:pull` synchronises `option_chain_strikes` incrementally via `id > watermark`
(`DbPullCommand`, `config/dbpull.php` `append_only`). Removing `id` breaks replica sync for the
largest table in the warehouse.

`PRIMARY KEY (id, observation_date)` keeps `id` monotonic and `db:pull` working unchanged.

---

## 4 · Bid/ask — APPROVED for collection

Added as **four `DECIMAL(12,2)` columns** (`ce_bid`, `ce_ask`, `pe_bid`, `pe_ask`).

- **Cost: 24 B/row ≈ 6.4 GB/year.**
- The provider already returns it — `AbstractChainCaptureProvider::foldStrikes()` discards it today.
- **Non-backfillable.** Every session not collected is permanently lost.
- Treated as **primitive fact collection**, not a new domain concept: bid and ask are facts of the
  CE and PE instruments, stored on the cross-section exactly as LTP and OI already are.

Benchmark confirms the columns behave normally (`AVG(ce_ask-ce_bid)` = 2.0155 on the probe leg).

---

## 5 · Per-strike depth — DO NOT COLLECT (measured separately, as instructed)

| Option | Volume | Verdict |
|---|---:|---|
| **L1 (best bid/ask only)** | 24 B/row → **6.4 GB/yr** | **Approved** — this is §4 |
| **L5 as JSON** (~1 KB/strike row) | **273 GB/yr** | **Rejected** |
| **L5 normalised** (2 legs × 10 levels) | **5.7 billion rows/yr** | **Rejected** |

L5 depth is 4–8× the *entire* warehouse per year for the shortest-lived fact in the system. Front-
future depth (already captured, JSON on the capture row) is retained and is sufficient for the
liquidity work that exists.

**This is not a destructive-retention decision** — it is a decision not to *start* collecting
something whose value is measured in hours and whose cost is measured in hundreds of GB per year.

---

## 6 · Retention — destructive rollup REJECTED, quantified

Per instruction, 1-minute primitive option history is **permanent by default**, and every destructive
proposal is costed against what it forecloses.

| Proposal | Saves | **Research permanently destroyed** |
|---|---:|---|
| Keep 1-min forever (**recommended**) | — | none |
| 5-min rollup after 90 days | 72 → **29 GB/yr** (≈43 GB/yr) | **MSC execution stamping** (`entry_capture_id` becomes ±5 min, destroying "what did the board look like when I entered"); intra-minute OI migration; event-window microstructure; sub-5-min replay fidelity; any future strategy with a sub-5-minute decision cycle |
| Daily close only | 72 → **0.2 GB/yr** | All intraday option-structure research. Ends the MSC/OIA programme |

### 6.1 · The economics, stated plainly

> Saving 43 GB/year is worth **≈ €2/month** of block storage (≈€0.044/GB/month).
>
> **Destroying 1-minute option history to save €2/month is not a trade-off; it is a mistake.**

**Non-destructive levers, in preference order:**

1. **Storage expansion** — see §6.2 for the correct way to size this.
2. **Compression** — see §1.2. No information loss.
3. **Monthly partitioning** — makes archival a metadata operation (`DROP`/`EXCHANGE PARTITION`).
4. **Cold archival** — export partitions older than ~2 years to compressed Parquet/object storage,
   still queryable, detached from the hot OLTP path.
5. **Cadence by moneyness** — far-OTM strikes at 5-min. Reduces *future* volume without discarding
   anything already collected, and it is a `collection_policies` row, not a schema change.

### 6.2 · Sizing caveat — 716 GB/10 yr is a floor, not a capacity plan

**The projections in §7 measure exactly one workload: today's option-chain capture, at today's
cadence, over today's 14 underlyings.** They are not a ten-year capacity forecast, and must not be
read as one. Every one of these will push the number up, some by multiples:

| Growth vector | Effect |
|---|---|
| More underlyings (single-stock F&O is ~180 names; we capture 5) | Large multiple |
| More expiries per underlying | Linear in expiry count |
| Global venues (COMEX, CME, crypto, FX) | New warehouses alongside |
| `instrument_bars` / `instrument_quotes` once Slice-01 activates | Additive |
| Per-leg depth if ever approved | +273 GB/yr (§5) |
| Higher collection coverage generally | Unbounded by design — that is the point of `collection_policies` |

> **Therefore: treat ~1 TB as near/medium-term capacity expansion, not as "ten years of headroom."**
> The architectural requirement is not a disk size. It is that the design supports
> **scalable hot / warm / cold tiering without changing canonical identity or `DatasetQuery`** — so
> that capacity can be added, tiered, or moved to a different store later as an *infrastructure*
> decision, never as a schema redesign.

Monthly partitioning (§3) is what delivers that property: a cold partition can be compressed,
`EXCHANGE PARTITION`-ed out, or archived to object storage while `instrument_id`, `product_id` and
the consumer contract remain untouched.

---

## 7 · Storage projections — measured B/row × production rate

Basis: **1,147,000 strike rows/trading day** (mean of the last 5 sessions), 250 trading days/year =
**286.75 M rows/year**.

| Design | B/row | Prod today (19.84 M) | **1 yr** | **5 yr** | **10 yr** |
|---|---:|---:|---:|---:|---:|
| D0 current | 126 | 2.33 GB | 33.7 GB | 169 GB | 337 GB |
| D3 (no instrument indexes) | 193 | 3.56 GB | 51.5 GB | 257 GB | 515 GB |
| D1 full uncompressed | 268 | 4.95 GB | 71.6 GB | 358 GB | 716 GB |
| D2 as first proposed (`INT` volume) | 105 | 1.93 GB | 27.9 GB | 140 GB | 279 GB |
| **D2 AMENDED — recommended** | **109** | **2.01 GB** | **29.0 GB** | **145 GB** | **290 GB** |

**Available disk on production: 19 GB.**

| | Runway without expansion |
|---|---|
| D1 uncompressed | ~3 months |
| **D2 amended** | **~7.0 months** |

**Both still require capacity expansion** — D2 buys time, not exemption. And per §6.2 these figures
cover *only* today's option workload; they are a floor for capacity planning, not a forecast.

---

## 8 · Migration disk requirement — the binding constraint

Measured during the benchmark: a single-transaction `INSERT … SELECT` of 14.1 M rows consumed
multiple GB of undo. **The migration must be chunked with periodic commits**, or undo alone can
exhaust the volume.

Peak disk on production for the one rewrite (19.84 M rows → **D2**):

| Component | GB |
|---|---:|
| Existing table (retained until cutover — this *is* the rollback) | 2.33 |
| New table, D2 shape | **1.93** |
| Secondary-index build temp space (**measured**: 3 GB locally) | 3.00 |
| Undo/redo with chunked commits | 0.50 |
| Local backup of the old table | 2.33 |
| **Peak total** | **≈ 10.1 GB** |

> Against **19 GB free**, the D2 rewrite fits with ~9 GB to spare — a comfortable margin, unlike D1
> (≈12.1 GB peak, ~7 GB left, ~2 months of runway).

**Capacity expansion remains required for the steady state** (7.3 months' runway post-migration), but
it is **no longer a blocker for the migration itself**. That separation matters: the schema decision
can proceed on its own timeline, and capacity is procured as infrastructure work (§0).

If the backup is taken off-box (recommended anyway), peak drops to **≈7.8 GB**.

### 8.1 · Migration technique (measured)

| Phase | Time, 14.1 M rows |
|---|---:|
| D1: single `INSERT … SELECT` with 3 secondary indexes maintained **inline** | **> 25 min** |
| D2: load into compressed table, **no** secondary indexes | 17 min 05 s |
| D2: `ALTER TABLE … ADD KEY` ×3 afterwards | **5 min 23 s** |

**Build indexes after the load, never during it.** D2's index phase — three indexes over 14.1 M rows —
took 5m23s, versus D1 where inline maintenance dominated a >25-minute statement. (D2's longer *load*
is compression CPU, not index work; the two effects are separable and only the index lesson
generalises.)

Two operational consequences:

1. **The production backfill must be chunked with periodic commits.** A single-transaction rewrite of
   19.84 M rows generates multi-GB of undo — the benchmark demonstrated this directly.
2. **Index maintenance cost lands on live capture too.** Each cycle inserts ~3,000 strike rows; with a
   128 MB buffer pool those are random writes into indexes that cannot be cached. Compression helps
   here (more index pages resident per MB), but capture-cycle latency **must be watched for a full
   session after cutover** — this is the §14 acceptance gate.

---

## 9 · Server capacity findings (measured on production)

| Setting | Value | Assessment |
|---|---|---|
| `innodb_buffer_pool_size` | **128 MB** (stock default) | **Severely undersized** — 2.8 GB of data, 18× the pool. Every non-trivial query is disk-bound |
| Total RAM | **3 GB** (≈2 GB available) | Caps the buffer pool at ~1–1.5 GB |
| Disk | 38 GB, **19 GB free** | ~3 months of runway under D1 |
| MySQL | 8.0.46 (prod) / 8.4.3 (bench) | Both support `RANGE COLUMNS` partitioning and compression |

> Raising `innodb_buffer_pool_size` from 128 MB to ~1 GB is a one-line config change and is very
> likely the **highest-value performance action available**, independent of this migration.

---

## 10 · `DatasetQuery` re-key

**Today** the consumer-facing contract is keyed on exactly the legacy identity being retired:

```php
DatasetQuery { DatasetKind $kind; string $instrument; TimeWindow $window;
               ?DataSource $source; ?string $contractExpiry }
DatasetId    { $kind, string $instrument, DataSource $source, $granularity }   // registry unique key
```

Two defects:

1. **Provider names are dataset *identity*, not provenance.** `DataSource` = `smartapi_historical`,
   `kotak_live`, `twelvedata` — and it is a component of `DatasetId::key()`, which is the `datasets`
   registry unique key. Swapping a broker therefore changes a public read API.
2. **A live provenance bug:** `DataSource::fromCaptureSource()` maps `'kotak'`, `'bhavcopy'`, `'seed'`
   explicitly and everything else to `Derived` — so **SmartAPI- and Fyers-sourced captures are
   labelled "derived"**, which is simply false.

**Target:**

```php
DatasetQuery { DatasetKind $kind; int $instrumentId; TimeWindow $window;
               ?DatasetOrigin $origin }          // product/universe variants alongside
DatasetId    { $kind, int $instrumentId, DatasetOrigin $origin, $granularity }
DatasetOrigin: live | historical | eod | derived | imported | seed   // provider-free
```

Provider survives as **provenance metadata on the returned series**, never as identity.

**Blast radius is small:** 6 construction sites in `app/`, ~14 in `tests/`.
`MarketDataRepository` already takes a canonical `Instrument` and translates down to the legacy key —
so this is an **inversion of an existing adapter**, not new plumbing. One migration is needed for the
`datasets` registry unique key.

---

## 11 · Critical-query results (14.1 M rows, warm)

| # | Query | D1 | Notes |
|---|---|---:|---|
| 1 | Complete chain at observation T | **105 ms** | `k_chain`; unchanged from today |
| 2 | instrument_id → complete historical series | **109 ms** | `k_ce`; 2,938 ms without it |
| 3 | underlying/product + expiry → all observations | **746 ms** | join via captures |
| 4 | OI change between arbitrary observations | **103 ms** | self-join on `k_chain` |
| 5 | bid/ask history for one strike | **890 ms** | index finds, payload requires lookups (§2.2) |
| 6 | ATM ± N strikes over a long period | **3,313 ms** | 233,518 rows, partition-pruned |
| 7 | Cross-expiry analysis | **746 ms** | as #3 |
| 8 | AI extraction: instrument × time range | **107 ms** | `k_ce` + partition pruning |

All eight are served. Nothing requires a new access structure.

---

## 12 · Rollback procedure

The old table is **retained, not dropped** — that is the rollback, and it is why §8 budgets its space.

| Stage | Action | Rollback |
|---|---|---|
| 1 | Create `option_chain_strikes_v2` (new shape, partitioned, no secondary indexes) | `DROP TABLE v2` |
| 2 | Chunked backfill by `id` range, periodic commits | `DROP TABLE v2` |
| 3 | `ADD KEY` ×3 | `DROP INDEX` |
| 4 | Verify: row count, `SUM(leg_count)` parity, spot-check chains | `DROP TABLE v2` |
| 5 | Dual-write both tables for one full session | stop dual-write |
| 6 | Rename swap (`RENAME TABLE` — atomic) | rename back |
| 7 | Retain the old table ≥ 2 weeks | rename back |
| 8 | Drop the old table | **irreversible — schedule separately** |

Capture continues throughout stages 1–4 (the old table is still the live target). Stage 6 is the only
moment requiring a brief pause, and `RENAME TABLE` is atomic.

---

## 13 · Recommended physical design

### 13.1 · The design

```sql
CREATE TABLE option_chain_strikes (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  observation_date DATE            NOT NULL,   -- partition routing ONLY; authoritative
                                               -- instant stays on option_chain_captures.captured_at
  capture_id       BIGINT UNSIGNED NOT NULL,
  strike           DECIMAL(12,2)   NOT NULL,
  ce_instrument_id BIGINT UNSIGNED     NULL,   -- canonical identity (review-06)
  pe_instrument_id BIGINT UNSIGNED     NULL,
  ce_oi            INT UNSIGNED    NOT NULL DEFAULT 0,   -- G-D2: 56x headroom, safe
  ce_ltp           DECIMAL(12,2)       NULL,
  ce_volume        BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- G-D2 AMENDED: NOT narrowed (§15.3)
  ce_bid           DECIMAL(12,2)       NULL,   -- new primitive fact (non-backfillable)
  ce_ask           DECIMAL(12,2)       NULL,
  pe_oi            INT UNSIGNED    NOT NULL DEFAULT 0,
  pe_ltp           DECIMAL(12,2)       NULL,
  pe_volume        BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- G-D2 AMENDED
  pe_bid           DECIMAL(12,2)       NULL,
  pe_ask           DECIMAL(12,2)       NULL,
  PRIMARY KEY (id, observation_date),          -- id retained: db:pull watermark (§3.1)
  KEY k_chain (capture_id, strike),
  KEY k_ce    (ce_instrument_id, observation_date),
  KEY k_pe    (pe_instrument_id, observation_date)
) ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8
PARTITION BY RANGE COLUMNS (observation_date) ( /* monthly, + pmax */ );
```

`option_chain_captures` additionally gains `product_id`, `observation_id`, `identity_state`
(review-06 §I) — a small table, no rewrite concern.

### 13.2 · Measured expectations

*(Figures below are the **G-D2-amended** design — `BIGINT` volume, 109 B/row.)*

| Metric | Value |
|---|---|
| **Size at cutover** (19.84 M rows) | **2.01 GB** (from 2.33 GB — a **14% reduction**) |
| **Annual growth** | **29.0 GB/yr** at current cadence and watch set |
| **5 yr / 10 yr** | 145 GB / 290 GB *(option workload only — see §6.2)* |
| **Migration peak disk** | **≈10.2 GB** (**≈7.8 GB** with off-box backup) vs 19 GB free |
| **Post-migration runway** | ~7.0 months before expansion is required |
| Q1 chain at observation T | 117 ms |
| Q2 instrument → history | 113 ms |
| Q4 OI delta between observations | ~105 ms |
| Q5 bid/ask history one leg | 1,106 ms |
| Q6 ATM±N over a month | 6,328 ms |
| Q7 cross-expiry / all observations | ~750 ms |
| Q8 AI extraction | 100 ms |

All eight critical queries are served. Nothing requires a new access structure.

### 13.3 · Why this design and not the others

| Rejected | Reason |
|---|---|
| **D0** (do nothing) | No canonical identity, no bid/ask, unpartitionable, and *larger* than D2 |
| **D3** (drop `k_ce`/`k_pe`) | Saves 20 GB/yr but costs **24×** on instrument→history — measured, and it defeats the purpose of adding identity |
| **D1** (uncompressed) | 2.56× the storage of D2 for ~10–25% better indexed queries. Wrong trade when storage is the binding constraint |
| Natural PK, no `id` | Breaks `db:pull` replica sync (§3.1) |
| Full `observed_at DATETIME` on strikes | Duplicates an authoritative parent value for 2 B/row; invites drift |
| Per-strike L5 depth | 273 GB/yr for the shortest-lived fact in the system |
| Destructive 1-min → 5-min rollup | Saves ≈€2/month; permanently destroys execution stamping precision and sub-5-min research |

---

## 14 · Recommendation

# **APPROVE the amended D2 physical design. DO NOT YET APPROVE the physical FREEZE.**

> **Status after CTO review + G-D2 (2026-08-02):** D2 was approved by the CTO as the production
> implementation candidate, subject to gate **G-D2**. G-D2 ran against the full authoritative
> production history, **failed on `volume`**, and the design was amended (§15). The amended design is
> re-measured, **passes G-D2**, and is what is recommended below. Canonical architecture was not
> reopened — the change came from a measured gate failure, as specified.

### 14.1 · What is approved

The **D2 design in §13.1** is recommended for the single production rewrite, combining — in **one**
operation, per instruction:

1. canonical identity references (`ce_instrument_id`, `pe_instrument_id`) — review-06
2. `product_id` / `observation_id` / `identity_state` on the parent capture — review-06
3. the `observation_date` partition-routing column + monthly `RANGE COLUMNS` partitioning
4. per-leg bid/ask collection
5. narrowed column types + `ROW_FORMAT=COMPRESSED`
6. final index set (`k_chain`, `k_ce`, `k_pe`), built **after** the load

The measured case is strong: it delivers canonical identity **and** a new non-backfillable primitive
fact **and** partitionability, while *shrinking* the largest table in the warehouse by **14%**, and
serving all eight critical queries.

**Execution plan:** `09_OPTION_WAREHOUSE_MIGRATION_RUNBOOK.md` — M1…M10, with nine verification
gates, four dual-write parity checks, and an explicit rollback command at every stage.

### 14.2 · Why the FREEZE is withheld

A physical freeze asserts *"this will not need to change."* Three things must be true first, and
none is a schema question:

| # | Prerequisite | Class (§0) |
|---|---|---|
| **P1** | **Capacity plan** — 27.9 GB/yr against 19 GB free. Not a blocker for the migration (§8), but the steady state has ~7 months' runway | Infrastructure |
| **P2** | **Buffer-pool baseline established, then tuned and measured** — see §14.2.1. Strongly recommended operational work; **not a correctness dependency** | Operational |
| **P3** | **One full session of post-cutover capture-latency observation** — index maintenance now lands on every capture cycle (§8.1). "Capture completeness unchanged" is the acceptance gate | Operational |
| **G-D2** | **Numeric safety proven against the full authoritative production history** — see §15 | Architectural (blocking) |

#### 14.2.1 · P2, stated correctly

An earlier draft of this document implied D2's correctness depended on raising
`innodb_buffer_pool_size` to ~1 GB. **That framing was wrong and is withdrawn.**

> **D2 is architecturally correct at any buffer-pool size.** Compression, narrowed types,
> partitioning and the index set are all correct regardless of how much RAM the server caches. Buffer
> pool affects **latency**, never **correctness, durability or capacity**.

What is actually true:

- The current 128 MB is the stock default and is almost certainly undersized for a 2.8 GB working set.
- Compression **reduces** buffer-pool pressure (more logical data per cached MB), so if anything D2 is
  *less* sensitive to a small pool than D0 is.
- The claim that compression may *help* on a small pool remains an untested hypothesis (§1.2).

**Therefore P2 is: baseline → tune → measure, not "set it to 1 GB."**

| Step | Action |
|---|---|
| 1 | **Baseline before touching anything** — capture `Innodb_buffer_pool_read_requests`, `Innodb_buffer_pool_reads`, hit ratio, and capture-cycle latency over one full session |
| 2 | **Tune conservatively.** 3 GB total RAM with MySQL, PHP-FPM, queue workers and two Python sidecars co-resident. Step to ~512 MB first, not 1 GB. Over-allocating invites the OOM killer, which is a far worse outcome than a small pool |
| 3 | **Measure the same metrics again**, one full session |
| 4 | Repeat only if step 3 shows benefit and free memory remains healthy |

No D2 acceptance gate references a buffer-pool value. If tuning delivers nothing, D2 is unaffected.

**Freeze the physical schema after P3 passes, not before.** Until then the design is *approved for
implementation* but not *sealed against revision* — if capture latency regresses, the index set is the
first thing that must be free to change.

### 14.3 · Explicitly not approved

- ❌ Any destructive retention or rollup (§6)
- ❌ Per-strike L5 depth collection (§5)
- ❌ Dropping legacy identity columns (review-06 Phase G)
- ❌ Any production change, migration, or backfill at this time
- ❌ Admin / collection-policy UI — out of scope

### 14.4 · The invariant, re-tested

> *A future strategy may require a new calculation, but should not lose backtestability because we
> unnecessarily discarded primitive historical market facts.*

**Upheld.** Nothing is discarded. One primitive fact is *added* (bid/ask). 1-minute history remains
permanent. Every proposal that would have destroyed history was rejected on measured evidence, and
the compression result means preservation is now also the *cheaper* option — the invariant and the
budget point the same way.

**Architecturally**, tiering (hot/warm/cold) is delivered by monthly partitioning without touching
canonical identity or `DatasetQuery` — so future capacity decisions stay infrastructure decisions.

---

---

## 15 · Gate G-D2 · Numeric safety — **FAILED AS SPECIFIED; DESIGN AMENDED**

Run against the **complete authoritative production history — all 19,841,252 rows**, full scan, not
inferred from the 14.1 M local benchmark.

### 15.1 · Measured maxima and headroom

| Column | **Max observed (prod, all history)** | D2 type as proposed | Type limit | **Headroom** | Verdict |
|---|---:|---|---:|---:|:--:|
| `strike` | 348,000.00 | `DECIMAL(12,2)` | 9,999,999,999.99 | **28,735×** | ✅ |
| `ce_ltp` | 77,928.15 | `DECIMAL(12,2)` | 9,999,999,999.99 | **128,320×** | ✅ |
| `pe_ltp` | 131,725.50 | `DECIMAL(12,2)` | 9,999,999,999.99 | **75,915×** | ✅ |
| `ce_oi` | 76,624,665 | `INT UNSIGNED` | 4,294,967,295 | **56.0×** | ✅ |
| `pe_oi` | 72,034,820 | `INT UNSIGNED` | 4,294,967,295 | **59.6×** | ✅ |
| `ce_volume` | **2,145,598,065** | `INT UNSIGNED` | 4,294,967,295 | **2.00×** | ❌ |
| `pe_volume` | **2,147,246,010** | `INT UNSIGNED` | 4,294,967,295 | **2.00×** | ❌ |

### 15.2 · Precision — the risk that mattered most, and it is clean

The `DECIMAL(16,4) → DECIMAL(12,2)` narrowing discards two decimal places. Silent truncation of
historical prices would have been the worst possible outcome of this migration. Measured across all
19,841,252 rows:

| Check | Rows affected |
|---|---:|
| `strike <> ROUND(strike,2)` | **0** |
| `ce_ltp <> ROUND(ce_ltp,2)` | **0** |
| `pe_ltp <> ROUND(pe_ltp,2)` | **0** |

**Zero precision loss.** Indian strikes and option ticks are 2-decimal by construction. The 4-decimal
columns were carrying two always-zero digits on every one of 19.8 M rows.

### 15.3 · The failure: `volume` must not narrow

#### 15.3.1 · Forensics — and a correction to this document's first reading

The maxima sit within 0.1% of 2³¹ (2,147,483,648):

| Column | Max | % of 2³¹ |
|---|---:|---:|
| `pe_volume` | 2,147,246,010 | **99.989%** |
| `ce_volume` | 2,145,598,065 | **99.912%** |

**An earlier draft of this section called that "the signature of values already saturated at INT32."
The forensics do not support that, and the claim is withdrawn.** The evidence points the other way:

| Test | Result | Interpretation |
|---|---:|---|
| Rows exceeding 2³¹ | **0** | nothing overflowed |
| Rows pinned at exactly 2147483647 / 2147483648 | **0** | **no clipping pile-up** — the decisive test |
| Rows > 2³⁰ | 1,414 | smooth taper, not a wall |
| Rows > 2.0 × 10⁹ | 89 | all distinct values |
| Rows > 10⁸ | 55,046 | |

Clipping produces **many identical rows at the ceiling**. There are none, and the observed maximum
sits 237,638 *below* 2³¹. The top values are all distinct and smoothly distributed.

The context confirms the data is genuine, not corrupt:

- Every extreme value is **NIFTY, at an ATM strike, on its own expiry day** (24000 on 2026-07-28;
  24450/24500 on 2026-07-07; 24200 on 2026-07-21) — exactly where the world's most-traded derivative
  concentrates its volume.
- The by-underlying maxima form a clean liquidity ranking: NIFTY 2.15 × 10⁹ → NATURALGAS 1.44 × 10⁹
  → SENSEX 1.03 × 10⁹ → BANKNIFTY 2.85 × 10⁸ → … → ADANIENT 2.9 × 10⁴.

**Conclusion: the data is real and uncorrupted.**

#### 15.3.2 · Why `volume` still must not narrow — a stronger reason

The correction makes the case *more* urgent, not less:

> **NIFTY option volume is currently at 99.989% of 2³¹ and rising. It is not overflowing yet — it is
> about to.**

1. **2.00× headroom is unacceptable** for a permanent, non-backfillable warehouse column, on the
   single fastest-growing series we hold. One heavier expiry consumes it.
2. **Any signed 32-bit integer anywhere in the ingestion path will overflow within months** — a
   provider field, a sidecar cast, a JSON decode, a normalizer. This is now a *predictable, dated*
   failure rather than a hypothetical.
3. Narrowing to `INT UNSIGNED` would set our own ceiling at 4.29 × 10⁹ — roughly **two expiry seasons**
   of headroom on NIFTY.

`BIGINT UNSIGNED` costs 8 B/row raw and removes the entire class of risk permanently.

### 15.4 · Amendment to the approved design

| Column | Before G-D2 | **After G-D2** |
|---|---|---|
| `ce_oi` / `pe_oi` | `INT UNSIGNED` | `INT UNSIGNED` — **unchanged**, 56× headroom |
| `ce_volume` / `pe_volume` | `INT UNSIGNED` | **`BIGINT UNSIGNED` — reverted** |
| `strike`, all LTP/bid/ask | `DECIMAL(12,2)` | `DECIMAL(12,2)` — **unchanged**, 0 precision loss |

**Cost:** +8 B/row raw (two columns × 4 B). Post-compression the effect is smaller still; D2 remains
far below the current 126 B/row and below D1. This is re-measured before authorization (§15.6).

### 15.5 · Separate risk raised — an *imminent* overflow, not an existing defect

Independent of physical design, and **not fixed here**:

- **Finding:** NIFTY option volume reached **2,147,246,010** on 2026-07-28 — **99.989% of 2³¹**. The
  data is genuine (§15.3.1). Nothing has overflowed yet.
- **Our own stack is 32-bit-clean — audited, not assumed:**

  | Layer | Handling | Safe? |
  |---|---|:--:|
  | MySQL column (today) | `BIGINT UNSIGNED` | ✅ |
  | `AbstractChainCaptureProvider:255` | `max(0, (int) $quote->volume)` | ✅ PHP_INT_MAX = 9.22 × 10¹⁸ (64-bit) |
  | `FyersChainCaptureProvider:152` | same | ✅ |
  | `MarketQuote::$volume` | `float` — exact to 2⁵³ ≈ 9 × 10¹⁵ | ✅ at these magnitudes |
  | `OptionChainStrike` cast | `'integer'` (PHP 64-bit) | ✅ |
  | Python sidecar | Python `int` is arbitrary precision | ✅ |

- **Residual exposure is upstream only:** whether Kotak/SmartAPI themselves serve volume through a
  32-bit field. Not determinable from our side; it would show up as values pinning at 2147483647 or
  wrapping negative.
- **The sharpest way to state the G-D2 failure:** our storage is `BIGINT UNSIGNED` today and the data
  is real. **Narrowing to `INT UNSIGNED` would introduce a ceiling that does not currently exist**, at
  2× the live maximum, on our fastest-growing series. That is the whole argument.
- **Recommended owner action (independent of this migration):** watch the detection query below
  across the next two NIFTY expiries. If a value ever lands exactly on 2147483647, the provider is
  capping and that is a provider-policy conversation.

**Detection query** (add to the capture health checks):

```sql
SELECT COUNT(*) FROM option_chain_strikes
WHERE ce_volume > 2000000000 OR pe_volume > 2000000000;   -- 89 today, trending up
```

### 15.6 · Gate status — **PASSED (amended design)**

The amended design was **built and populated with the same 14,108,584 real rows** and measured:

| Design | Data | Index | **Total** | **B/row** | vs D0 today |
|---|---:|---:|---:|---:|---:|
| D0 current production | — | — | 1,700 MB | 126 | — |
| D2 as proposed (`INT` volume) | 771 | 636 | 1,407 MB | 105 | −17% |
| **D2 AMENDED (`BIGINT` volume)** | 825 | 636 | **1,461 MB** | **109** | **−14%** |
| D1 uncompressed | 2,085 | 1,522 | 3,607 MB | 268 | +113% |

Column types verified on the built table: `strike decimal(12,2)`, `ce_oi int unsigned`,
`ce_volume bigint unsigned`.

> **Cost of the G-D2 amendment: +54 MB per 14.1 M rows (+4 B/row) ≈ +1.0 GB/year.**
> Removing a hard ceiling on our fastest-growing series for 1 GB/year is not a trade-off worth
> debating.

**The amended design is still 14% smaller than the table in production today**, while carrying
canonical identity, bid/ask, partition routing and two extra indexes.

| Gate item | Status |
|---|:--|
| 1 · Amended D2 re-benchmarked and B/row measured | ✅ 109 B/row |
| 2 · Volume forensics resolved | ✅ data is real, not clipped (§15.3.1) |
| 3 · Section updated with amended figures | ✅ |

**G-D2 PASSED.**

**This is exactly what the gate was for.** Two narrowings were proposed on the strength of a 14.1 M-row
local benchmark. Against the full authoritative history, one was proven safe with zero precision loss
and the other was caught before it could cap a live series — and the document's first interpretation
of *why* it was unsafe was itself wrong and had to be corrected by evidence.

---

**STOPPED FOR APPROVAL.** Nothing implemented. Production untouched (all queries read-only).
`tradegenome` schema untouched. Option-chain capture untouched. Slice-01 untouched. All benchmarks
ran in an isolated `tg_bench` schema, which can be dropped at any time.
