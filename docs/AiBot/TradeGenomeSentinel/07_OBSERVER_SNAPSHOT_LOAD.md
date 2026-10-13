# 07 · Observer snapshot → MySQL

Date: 2026-10-13 · Target: local `tradegenome` (root via the Laravel `.env`, owner decision) · Code: `bots/tradegenome_sentinel/store/observer_load.py`

## 1 · What was loaded

| | |
|---|---|
| Snapshot | `storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json` |
| File SHA-256 | `e9d9239173996bd77c6f5079cac4f80e11acf77992d4d2655f98911e46ad8e00` |
| facts_sha256 | `1a002536538320b015fab950f6c42b0ee48be5e9b027ed5615b7228ba1ea68cc` (recomputed) |
| Dataset | `1bc363b5ff5c` (lq-0.2, history from 2026-01-19 12:00 UTC, periods `ef5d6df58cda`) → `sentinel_datasets.id = 2` |
| snapshot_key (`sentinel_facts.params_hash`) | `abeb1305ee15360c` = sha256(`lq-0.2|regime-0.1|facts_sha256`)[:16] |

The previous snapshot `..._0ac34bf32998.json` (sha `bb7a1107…`) is kept unchanged and was **not** loaded. Its six duplicate pool ids are the reason the identity changed.

## 2 · Fact identity change (owner option A)

A `liq.pool` id now also hashes `confirmed_at` and its sorted member ids (`facts/model.py`). Non-pool ids are unchanged.

Old snapshot vs new:
- All 145 pool ids changed.
- 312 `pooled` event references (`pool`, `superseded_by`) changed with them.
- Everything else is identical: identity, periods, regime, non-pool facts and their events.

New snapshot: 0 duplicate fact ids, 0 duplicate events, and every reference resolves to exactly one `liq.pool` fact. Regression tests are in `tests/test_sentinel_fact_identity.py`:
- the six collisions are reproduced under the old rule and resolved under the new one;
- uniqueness and reference resolution hold over the full snapshot;
- member order does not affect a pool's id.

## 3 · Migration 0018

`ALTER TABLE sentinel_regime_labels MODIFY COLUMN atr DECIMAL(40,28) NULL`. Status:
- Applied; the ledger has 18 rows, and `check --require-complete` passes.
- `information_schema` reads `decimal(40,28)` with `IS_NULLABLE = YES`.
- All 22,917 non-null ATR values round-trip exactly; 42 are NULL in both the snapshot and the DB.

## 4 · Loader rules

1. **Verify before writing.** The loader checks:
   - `facts_sha256` recomputes;
   - fact ids and (fact, kind, at) events are unique;
   - every pool reference resolves to exactly one fact;
   - every price fits DECIMAL(18,6) and every ATR fits DECIMAL(40,28);
   - regime rows are unique per tf.

   On any failure the loader writes nothing.
2. **One transaction.** It loads, in order: the dataset, facts, events (mapped to the DB `fact_id` through `fact_key`), regime labels, and provenance. The provenance is a `sentinel_quality_runs` row keyed by the snapshot file's sha256, plus one `observer_snapshot_loaded` finding with the versions, hashes and counts.
3. **Idempotent and conflict-safe.** An existing row with identical content is skipped. An existing row with different content raises `Conflict` and rolls back the whole load.
4. **No recalculation.** Values are stored exactly as the snapshot holds them: Decimal prices and ATR, epoch milliseconds, and JSON attributes verbatim.

## 5 · Results

Rows per table:

| Table | Snapshot | Load 1: inserted | Load 1: existing | Load 2: inserted | Load 2: existing | Rejected | Conflicting |
|---|---|---|---|---|---|---|---|
| sentinel_datasets | 1 | 1 | 0 | 0 | 1 | 0 | 0 |
| sentinel_facts | 2,013 | 2,013 | 0 | 0 | 2,013 | 0 | 0 |
| sentinel_fact_events | 4,923 | 4,923 | 0 | 0 | 4,923 | 0 | 0 |
| sentinel_regime_labels | 22,959 (15M 17,428 · 1H 4,357 · 4H 1,174) | 22,959 | 0 | 0 | 22,959 | 0 | 0 |
| sentinel_quality_runs (provenance) | — | 1 | 0 | 0 | 1 | 0 | 0 |
| sentinel_quality_findings | — | 1 | 0 | 0 | 0 | 0 | 0 |

Verification after load 1, comparing the DB with the snapshot row by row:
- **Facts:** 0 content mismatches.
- **Events:**
  - The event-key set read back through `JOIN sentinel_facts` (fact_key, kind, at_ms) equals the snapshot's.
  - Per-fact event counts are equal.
  - 0 attribute mismatches and 0 orphan events.
- **Pool references:** all 312 resolve to `liq.pool` facts in the DB.
- **Regime:** 0 mismatches, including exact ATR.

Database counts:

| | Before | After load 1 | After load 2 |
|---|---|---|---|
| datasets | 1 | 2 | 2 |
| facts | 0 | 2,013 | 2,013 |
| fact_events | 0 | 4,923 | 4,923 |
| regime_labels | 0 | 22,959 | 22,959 |
| quality_runs | 1 | 2 | 2 |
| quality_findings | 6 | 7 | 7 |
| raw_candles / fetches | 424,805 / 554 | unchanged | unchanged |

## 6 · Run

```
python -I -c "import sys,runpy; sys.path.insert(0,r'E:/laragon/www/tradegenome'); sys.argv=['x','<snapshot.json>']; runpy.run_module('bots.tradegenome_sentinel.store.observer_load', run_name='__main__')"
```

With no argument, the loader uses the newest snapshot. Tests: `tests/test_sentinel_observer_load.py` (7).

## 7 · Replay viewer reads the loaded facts (2026-10-13)

`bots/tradegenome_sentinel/viewer/` now takes facts, events and regime labels from MySQL instead of the snapshot
file (`viewer/db_source.py`); candles are unchanged (CoinDCX XAU-USDT session series from
`storage/bot-backtest/xau_usdt_{1m,15m}.json`; the XAU/USD reference feed is not used).

- **Dataset association, checked at startup — the viewer refuses to start on any mismatch:**
  - the candle files' recomputed identity is `1bc363b5ff5c` and hashes to `sentinel_datasets.content_sha256`;
  - exactly one `observer-snapshot-load-1` provenance run exists;
  - the DB facts/events/regime counts equal its recorded counts.
- **Point in time:**
  - The day payload never contains facts confirmed after the day's end, or events after it.
  - The page draws only bars closed and facts confirmed at the replay time.
  - `app.js stateAt` is tested equal to `Fact.state_at` over the DB facts.
- **Fact inspector:** click a fact in the table to see:
  - type, timeframe, side, price, formed and confirmed times, state, id;
  - pool member facts (linked) and attributes;
  - only the events up to the replay time, with `pool` and `superseded_by` links.

  The selected fact gets a thick line, plus C/P/X markers along with T/S/R/F.
- **Tests:** `tests/test_sentinel_viewer_source.py` (7).
- **Open it:** `python -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); runpy.run_module('bots.tradegenome_sentinel.viewer', run_name='__main__')"`, then go to http://127.0.0.1:8765/.
