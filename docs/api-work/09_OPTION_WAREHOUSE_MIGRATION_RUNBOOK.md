# 09 · Option Warehouse — Production Migration Runbook

> **Date:** 2026-08-02 · **Status:** PREPARED, **NOT AUTHORIZED, NOT EXECUTED**
> **Implements:** the amended D2 design — `08_OPTION_WAREHOUSE_PHYSICAL_DESIGN.md` §13.1 + §15.4
> — together with the canonical identity references from `06_OPTION_CHAIN_CANONICAL_IDENTITY_REVIEW.md`.
>
> **One rewrite, not several.** Identity references, product/observation links, partition routing,
> bid/ask columns, narrowed types, compression and the final index set all land in a single pass.
>
> **Nothing in this document may be executed until G-D2 passes (§15.6 of doc 08) and the owner
> authorizes.**

---

## 0 · Target schema (amended by G-D2)

```sql
CREATE TABLE option_chain_strikes_v2 (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  observation_date DATE            NOT NULL,   -- partition routing ONLY
  capture_id       BIGINT UNSIGNED NOT NULL,
  strike           DECIMAL(12,2)   NOT NULL,   -- G-D2: 0 precision loss over 19.84M rows
  ce_instrument_id BIGINT UNSIGNED     NULL,
  pe_instrument_id BIGINT UNSIGNED     NULL,
  ce_oi            INT UNSIGNED    NOT NULL DEFAULT 0,   -- G-D2: 56x headroom
  ce_ltp           DECIMAL(12,2)       NULL,
  ce_volume        BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- G-D2: NOT narrowed (2^31 finding)
  ce_bid           DECIMAL(12,2)       NULL,
  ce_ask           DECIMAL(12,2)       NULL,
  pe_oi            INT UNSIGNED    NOT NULL DEFAULT 0,
  pe_ltp           DECIMAL(12,2)       NULL,
  pe_volume        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  pe_bid           DECIMAL(12,2)       NULL,
  pe_ask           DECIMAL(12,2)       NULL,
  PRIMARY KEY (id, observation_date)
) ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8
PARTITION BY RANGE COLUMNS (observation_date) (
  PARTITION p2026_06 VALUES LESS THAN ('2026-07-01'),
  PARTITION p2026_07 VALUES LESS THAN ('2026-08-01'),
  PARTITION p2026_08 VALUES LESS THAN ('2026-09-01'),
  PARTITION p2026_09 VALUES LESS THAN ('2026-10-01'),
  PARTITION p2026_10 VALUES LESS THAN ('2026-11-01'),
  PARTITION p2026_11 VALUES LESS THAN ('2026-12-01'),
  PARTITION p2026_12 VALUES LESS THAN ('2027-01-01'),
  PARTITION pmax     VALUES LESS THAN (MAXVALUE)
);
```

Indexes are added **after** the backfill (M4) — measured 5m23s vs a >25-minute inline build.

Parent table, additive only (small, no rewrite):

```sql
ALTER TABLE option_chain_captures
  ADD COLUMN product_id      BIGINT UNSIGNED NULL AFTER exchange,
  ADD COLUMN observation_id  BIGINT UNSIGNED NULL AFTER captured_at,
  ADD COLUMN identity_state  VARCHAR(24)     NULL AFTER source,
  ADD KEY k_product_expiry (product_id, expiry_date, captured_at);
```

---

## 1 · Preconditions — all must hold before M2

| # | Gate | Check | Blocking |
|---|---|---|:--:|
| **PRE-1** | G-D2 passed and re-measured | doc 08 §15.6 | ✅ |
| **PRE-2** | Option products + instruments exist | `SELECT COUNT(*) FROM products WHERE kind='option'` > 0 | ✅ |
| **PRE-3** | M-1 decision resolved (one option product per asset vs weekly/monthly split) | doc 06 §M | ✅ |
| **PRE-4** | Free disk ≥ 14 GB | `df -h /` | ✅ |
| **PRE-5** | Off-box backup of `option_chain_strikes` verified restorable | §2 | ✅ |
| **PRE-6** | Executed **outside market hours** — after 23:35 IST or on a weekend | — | ✅ |
| **PRE-7** | Buffer-pool baseline captured (P2 step 1) | doc 08 §14.2.1 | ⚠️ recommended |
| **PRE-8** | No `market:detect-patterns` or other long job running | `SHOW PROCESSLIST` | ✅ |

---

## 2 · M1 · Backup

```bash
# Off-box (preferred — keeps peak disk at ~7.8 GB instead of ~10.1 GB)
ssh root@157.90.244.59 \
  "MYSQL_PWD='***' mysqldump -u admin --single-transaction --quick \
     tradegenome option_chain_strikes option_chain_captures | gzip -1" \
  > ./backups/ocs_$(date +%Y%m%d_%H%M).sql.gz

# Verify it is restorable — NOT merely that the file exists
gunzip -t ./backups/ocs_*.sql.gz && echo "archive OK"
zcat ./backups/ocs_*.sql.gz | head -50 | grep -c "CREATE TABLE"
```

**Do not proceed if the archive fails `gunzip -t`.**

Record for the rollback record:

```sql
SELECT COUNT(*) FROM option_chain_strikes;        -- expect 19,841,252+
SELECT COUNT(*) FROM option_chain_captures;       -- expect 108,037+
SELECT SUM(leg_count) FROM option_chain_captures; -- expect 39,682,243+
SELECT MAX(id) FROM option_chain_strikes;         -- the backfill high-water mark
```

---

## 3 · M2 · Create the new table (zero risk — empty)

Run the `CREATE TABLE option_chain_strikes_v2` from §0, plus the `option_chain_captures` ALTER.

**Rollback:** `DROP TABLE option_chain_strikes_v2;` and drop the three added columns.
Capture is entirely unaffected — it is still writing to the original table.

---

## 4 · M3 · Chunked backfill

**Chunked with periodic commits — never one transaction.** The benchmark showed a single-transaction
14.1 M-row insert generating multi-GB of undo.

```sql
-- Repeat until no rows remain. 250k rows/chunk. Resumable and idempotent.
INSERT IGNORE INTO option_chain_strikes_v2
  (id, observation_date, capture_id, strike,
   ce_instrument_id, pe_instrument_id,
   ce_oi, ce_ltp, ce_volume, pe_oi, pe_ltp, pe_volume)
SELECT s.id, DATE(c.captured_at), s.capture_id, s.strike,
       ice.id, ipe.id,
       s.ce_oi, s.ce_ltp, s.ce_volume, s.pe_oi, s.pe_ltp, s.pe_volume
FROM option_chain_strikes s
JOIN option_chain_captures c ON c.id = s.capture_id
LEFT JOIN instruments ice ON ice.canonical_key =
      CONCAT(<venue>,':',c.underlying,':OPT:',c.expiry_date,':',s.strike,':CE')
LEFT JOIN instruments ipe ON ipe.canonical_key =
      CONCAT(<venue>,':',c.underlying,':OPT:',c.expiry_date,':',s.strike,':PE')
WHERE s.id > :cursor AND s.id <= :cursor + 250000
ORDER BY s.id;
```

Wrap in an artisan command with `--chunk`, `--resume`, `--dry`, progress output and a cursor
persisted in `sync_checkpoints`. Expected wall time by extrapolation from the benchmark
(14.1 M in ~17 min compressed load): **~25–35 minutes** for 19.84 M rows, plus join overhead.

`bid`/`ask` are left NULL for history — they were never collected. **This is correct and must not be
back-filled with derived values**; NULL means "not observed."

**Rollback:** `DROP TABLE option_chain_strikes_v2;` — original untouched.

---

## 5 · M4 · Build indexes (after data, never during)

```sql
ALTER TABLE option_chain_strikes_v2
  ADD KEY k_chain (capture_id, strike),
  ADD KEY k_ce    (ce_instrument_id, observation_date),
  ADD KEY k_pe    (pe_instrument_id, observation_date);
```

Measured: **5 min 23 s** for three indexes over 14.1 M rows; expect ~8 min at 19.84 M.
Temp space measured at ~3 GB.

**Rollback:** `DROP INDEX` (or drop the table).

---

## 6 · M5 · Verification gates — all must pass before dual-write

| Gate | Query | Pass condition |
|---|---|---|
| **V1 row parity** | `SELECT COUNT(*) FROM option_chain_strikes_v2;` | **exactly** equals the M1 baseline |
| **V2 no orphans** | `SELECT COUNT(*) FROM option_chain_strikes_v2 v LEFT JOIN option_chain_captures c ON c.id=v.capture_id WHERE c.id IS NULL;` | `0` |
| **V3 value parity** | `SELECT SUM(ce_oi)+SUM(pe_oi), SUM(ce_volume)+SUM(pe_volume) FROM …` on both tables | **identical** on both |
| **V4 precision parity** | `SELECT COUNT(*) FROM option_chain_strikes s JOIN option_chain_strikes_v2 v USING(id) WHERE s.strike<>v.strike OR COALESCE(s.ce_ltp,-1)<>COALESCE(v.ce_ltp,-1) OR COALESCE(s.pe_ltp,-1)<>COALESCE(v.pe_ltp,-1);` | **`0`** — the G-D2 promise, verified row-by-row |
| **V5 partition routing** | `SELECT partition_name, table_rows FROM information_schema.partitions WHERE table_name='option_chain_strikes_v2';` | every partition populated as expected, `pmax` empty |
| **V6 pruning works** | `EXPLAIN SELECT COUNT(*) FROM option_chain_strikes_v2 WHERE observation_date BETWEEN '2026-07-01' AND '2026-07-31';` | `partitions: p2026_07` only |
| **V7 identity coverage** | `SELECT COUNT(*) mapped FROM option_chain_strikes_v2 WHERE ce_instrument_id IS NOT NULL;` | matches doc 06 §G expectation (~100% canonical) |
| **V8 size** | `information_schema.tables` | ≈1.9–2.1 GB; **must be smaller than the original 2.33 GB** |
| **V9 critical queries** | the 8 queries of doc 08 §11 | within ~1.5× benchmark timings |

**Any gate fails → stop, `DROP TABLE option_chain_strikes_v2`, investigate. Do not proceed.**

---

## 7 · M6 · Dual-write

Modify `OptionChainCaptureService::persist()` to write both tables inside the existing transaction.

```php
// Behind config gate: config('marketdata.chain_dual_write')
$capture->strikes()->delete();
$capture->strikes()->createMany($chain->rows);          // legacy — unchanged, still authoritative
if (config('marketdata.chain_dual_write')) {
    $this->writeV2($capture, $chain->rows);             // new table + bid/ask + instrument ids
}
```

**The legacy table remains authoritative throughout M6–M7.** All readers still read it. If the v2
write throws, it is caught and reported — it must never fail a capture.

This is also where **bid/ask collection begins** — `foldStrikes()` stops discarding the provider's
bid/ask (doc 08 §4).

**Rollback:** set `chain_dual_write=false`. Instant, no data change.

---

## 8 · M7 · Dual-write parity checks — one full session

Run after a complete trading session (09:00–23:35 IST) with dual-write on.

```sql
-- P1 · row parity for the session
SELECT
 (SELECT COUNT(*) FROM option_chain_strikes  s JOIN option_chain_captures c ON c.id=s.capture_id
   WHERE DATE(c.captured_at)=CURDATE()) AS legacy,
 (SELECT COUNT(*) FROM option_chain_strikes_v2 WHERE observation_date=CURDATE()) AS v2;
-- MUST be equal

-- P2 · per-capture parity (finds partial writes a total would hide)
SELECT s.capture_id, COUNT(*) legacy, COALESCE(v.n,0) v2
FROM option_chain_strikes s
LEFT JOIN (SELECT capture_id, COUNT(*) n FROM option_chain_strikes_v2 GROUP BY capture_id) v
  ON v.capture_id=s.capture_id
JOIN option_chain_captures c ON c.id=s.capture_id AND DATE(c.captured_at)=CURDATE()
GROUP BY s.capture_id, v.n HAVING legacy<>v2;
-- MUST return 0 rows

-- P3 · value parity
SELECT SUM(s.ce_oi)-SUM(v.ce_oi) AS d_ce_oi,
       SUM(s.pe_oi)-SUM(v.pe_oi) AS d_pe_oi,
       SUM(s.ce_volume)-SUM(v.ce_volume) AS d_ce_vol
FROM option_chain_strikes s JOIN option_chain_strikes_v2 v USING(id);
-- MUST be 0,0,0

-- P4 · new facts actually arriving
SELECT COUNT(*) total,
       SUM(ce_bid IS NOT NULL) ce_bid_present,
       SUM(ce_instrument_id IS NOT NULL) ce_id_present
FROM option_chain_strikes_v2 WHERE observation_date=CURDATE();
-- bid/ask and instrument ids should be ~100% for live captures
```

### 8.1 · The real acceptance gate — capture must not regress

| Metric | Source | Pass condition |
|---|---|---|
| Capture completeness | `capture_completeness_daily` | **≥ the trailing 5-session mean** |
| Captures per session | `option_chain_captures` | within normal range (~6,100–6,270) |
| Missing minutes | completeness scorer | no increase |
| Capture-cycle latency | `market:capture-chains` logs | no sustained increase |

> **If capture completeness drops, the indexes are the first suspect** (doc 08 §8.1). Roll back
> dual-write immediately; that is a config flag, not a migration.

---

## 9 · M8 · Cutover

Only after M7 passes a full session.

```sql
-- Atomic. Sub-second. Do outside market hours.
RENAME TABLE option_chain_strikes    TO option_chain_strikes_legacy,
             option_chain_strikes_v2 TO option_chain_strikes;
```

Then:
1. Turn **off** dual-write (one table again).
2. Point the model at the new columns; keep legacy identity columns on captures (doc 06 Phase G is
   **not** part of this migration).
3. Update `config/dbpull.php` if the table name in `append_only` changed — it does not, because the
   rename puts the new table under the original name and `id` remains monotonic.

**Rollback (immediate):**
```sql
RENAME TABLE option_chain_strikes        TO option_chain_strikes_v2,
             option_chain_strikes_legacy TO option_chain_strikes;
```
Then re-enable dual-write. Total exposure: seconds.

---

## 10 · M9 · Soak — 2 weeks

`option_chain_strikes_legacy` is **retained**. This is the real rollback and is why §8 of doc 08
budgets its space.

Watch: capture completeness daily · the 8 critical queries · MSC/OIA surfaces · disk growth vs the
27.9 GB/yr projection · buffer-pool hit ratio (P2 step 3).

**Rollback during soak:** the M8 rename, reversed.

---

## 11 · M10 · Decommission — SEPARATE AUTHORIZATION

```sql
DROP TABLE option_chain_strikes_legacy;   -- IRREVERSIBLE
```

**Not part of this runbook's authorization.** Requires a fresh decision after the soak, and reclaims
~2.33 GB.

---

## 12 · Partition maintenance — must not be forgotten

`pmax` is a safety net, not a plan: rows landing there get no pruning. Partitions must be created
ahead of time.

```sql
ALTER TABLE option_chain_strikes REORGANIZE PARTITION pmax INTO (
  PARTITION p2027_01 VALUES LESS THAN ('2027-02-01'),
  PARTITION pmax     VALUES LESS THAN (MAXVALUE));
```

Per the standing project rule that **every recurring job is registered on the scheduler with a config
gate** — never an ad-hoc cron — this ships as a scheduled command:

```php
Schedule::command('warehouse:ensure-partitions --months=3')
    ->monthlyOn(1, '02:00')
    ->timezone('Asia/Kolkata')
    ->when(fn () => (bool) config('marketdata.partition_maintenance.enabled'));
```

Idempotent; keeps ≥3 months of partitions ahead. **A missed run degrades pruning, it does not lose
data** — `pmax` still accepts the rows.

---

## 13 · Timeline (outside market hours)

| Step | Est. | Cumulative |
|---|---:|---:|
| M1 backup + verify | 15 min | 0:15 |
| M2 create | <1 min | 0:16 |
| M3 chunked backfill | 25–35 min | 0:51 |
| M4 indexes | ~8 min | 0:59 |
| M5 verification gates | 15 min | 1:14 |
| M6 enable dual-write | 5 min | 1:19 |

**≈1h20m to dual-write.** Then one full session (M7), then M8 cutover (seconds), then 2-week soak.

---

## 14 · What this runbook does NOT do

- ❌ Drop or alter any legacy identity column (doc 06 Phase G)
- ❌ Change option-chain capture cadence, providers or the watch set
- ❌ Touch Slice-01 futures acquisition
- ❌ Activate any destructive retention or rollup
- ❌ Build the admin / collection-policy UI
- ❌ Re-key `DatasetQuery` (doc 08 §10 — separate, additive, no rewrite)
- ❌ Fix the 2³¹ volume anomaly (doc 08 §15.5 — separate defect)

---

**PREPARED FOR AUTHORIZATION. NOT EXECUTED.**
Blocked on: **G-D2 re-measurement** (doc 08 §15.6), **PRE-2/PRE-3** (option identity plane must exist
first — doc 06), and owner authorization.
