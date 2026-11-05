# TradeGenome Sentinel — Archive Ingestion into MySQL

Done 2026-10-13. Target: the existing local MySQL database `tradegenome` (`sentinel_*` tables, Revision 3 schema).
Code: `bots/tradegenome_sentinel/store/` (`db.py`, `candles.py`, `ingest.py`). Run with:

```
bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); runpy.run_module('bots.tradegenome_sentinel.store.ingest', run_name='__main__')"
```

## Pre-checks (all passed)

| Check | Result |
|---|---|
| `check --require-complete` | All 17 migrations applied and intact |
| Post-verification | 16 tables + ledger, 22 named indexes, 15 foreign keys, 20 triggers; ledger checksums match; triggers block UPDATE / DELETE |
| `db:pull --dry-run` | 0 Sentinel tables in the plan |
| Archive integrity | 554 files, 554 manifest entries; **all 554 match the manifest after line-ending normalisation** |

**The archive-hash bug found during the pre-checks.**
- **Cause:** the archiver wrote files in text mode, so Windows stored them with CRLF, while the manifest hashed the LF
  text *before* writing.
- **Evidence that nothing changed:** 0 / 554 matched on raw bytes, but **554 / 554 matched after LF normalisation**,
  and the parsed candle content of every file matched its recorded `candles_sha256` (554 / 554). So the files are
  unchanged since they were written.
- **Fix:** `archive/daily.py` now writes with `newline="\n"`, so future bytes hash to the manifest value. Regression
  test: `test_file_bytes_hash_to_the_manifest_sha`. The 554 files and the append-only manifest were not touched.
- **Ingester:** accepts either the raw or the LF-normalised hash, and also checks each file's `response_sha256`.

## Dependency

- `PyMySQL==1.1.1` installed into `bots\.venv` only and pinned in `bots/tradegenome_sentinel/requirements.txt`.
- The freeze diff is exactly that one line (`storage/bot-sentinel/env/venv_{before,after}_pymysql.txt`).
- `pymysql.__version__` prints `1.4.6`; that is its MySQLdb-compatibility string.

## Credentials

- **Read at run time:** first from `bots/tradegenome_sentinel/.env` (`SENTINEL_DB_*`, intended for the future
  `sentinel_writer`), otherwise from the Laravel `.env` (`DB_*`). No secret is in the source and none was printed.
- **Owner decision (2026-10-13): local development uses `root` from the Laravel `.env`.** No separate runtime
  accounts are created locally. The `bots/tradegenome_sentinel/.env` override remains available for any future
  deployment with a least-privilege writer.

## Results

| | 1M | 15M (native) |
|---|---|---|
| Files processed / rejected | 277 / 0 | 277 / 0 |
| Rows read | 398,260 | 26,545 |
| Inserted (first run) | 398,260 | 26,545 |
| Identical duplicates (first run) | 0 | 0 |
| Conflicts | 0 | 0 |
| Rejected rows (malformed, misaligned, OHLC, volume, precision, unfinished) | 0 | 0 |
| Missing volume (stored NULL) | 0 | 0 |
| Coverage in the database | 2026-01-09 10:16 → 2026-10-12 23:59 UTC | 2026-01-09 10:15 → 2026-10-12 23:45 UTC |
| Missing bars, open market (reported, not filled) | **0** | **6** (2026-03-27, the known CoinDCX native outage) |
| Missing bars, closed windows | 4 (the known weekend minutes) | 0 |

| Table | Rows |
|---|---|
| `sentinel_raw_candles` | 424,805 |
| `sentinel_fetches` | 554 (one per archive file; all carry `archive_file`; every candle links to one) |
| `sentinel_candle_observations` | 0 |
| `sentinel_datasets` | 1: `arc-4b71f7244643` (`archive-ingest-1`, content digest of all 424,805 candles) |
| `sentinel_quality_runs` | 1 (verdict `clean`; report `storage/bot-sentinel/reports/ingest/state_17ba9ba58eae.json`) |
| `sentinel_quality_findings` | 6 (`missing_bar_open_market`, 15M) |

`raw_max_id` is 424,821 rather than 424,805. The 16 missing ids were consumed by the earlier post-migration trigger
tests, which inserted test rows and rolled them back.

**Second run:**
- All 554 files reported `already_ingested`; 398,260 + 26,545 rows were identical no-ops.
- **0 inserted, 0 conflicts, no new fetch, dataset, quality-run or finding rows.**
- Same dataset key.

## Reconciliation

| Source | Result |
|---|---|
| Manifest row counts | 398,260 (1M) and 26,545 (15M): equal to rows read |
| Gated 1M cache (`xau_usdt_1m.json`, 394,684 rows, 394,644 unique) | **All 394,644 unique minutes present with identical content**, nothing extra in its span. The 40 extra cache rows were exact duplicates. The archive also adds 2026-10-10 11:44 → 10-12 23:59. |
| Gated 15M cache (26,304 rows) | 26,303 identical. **1 differs: 2026-10-10 11:30 UTC.** That bar was still forming when the cache was downloaded (11:43:23 UTC; only 13–14 of its minutes had closed), and the Stage 2 gate already excluded it as "unfinished at download". The archived bar was fetched after the day ended and equals the aggregate of its 15 archived 1M bars, volume included (202.411 vs the cache's partial 200.561). Not a conflict; the cache is not ingested. |

## Tests

- `pytest bots/tradegenome_sentinel/tests` → **130 passed**.
- The 13 new ingestion tests use an in-memory store and no database. They cover:
  - exact decimals;
  - every rejection reason;
  - missing volume kept as NULL;
  - first-seen wins, identical no-op and conflict observation;
  - a tampered file rejected whole;
  - CRLF legacy files verifying;
  - crash rollback and resume;
  - an unchanged rerun writing nothing.

## Daily archive also writes MySQL (2026-10-13)

The scheduled task **"TradeGenome Sentinel Archive"** (daily at 06:30, catches up at the next login) now runs in two
steps (`bots/tradegenome_sentinel/archive/__main__.py`).

**Steps:**
1. **Files first.** The append-only day files and manifest work exactly as before; they remain the original record.
2. **MySQL second.** Every manifest entry not yet recorded in `sentinel_fetches.archive_file` is loaded with the same
   idempotent ingester (`ingest.pending_paths()` → `ingest.run(only=…)`). That covers new days, later-differing
   re-downloads (stored as conflict observations, never applied) and any day a failed run missed.

**State and identity:**
- The state report, dataset snapshot and quality run always describe the **whole** database.
- Ingestion findings (rejected files and rows, missing volume) are cumulative across runs.
- So a day that adds nothing writes nothing. Each day that adds rows produces one new dataset snapshot and quality run.

**Exit codes** (in `storage/bot-sentinel/archive/task.log`):

| Code | Meaning |
|---|---|
| 0 | OK |
| 1 | A CoinDCX fetch failed |
| 3 | The MySQL step failed. The files were still written, and the next run catches up. |

**Verified 2026-10-13:**
- **Scheduled-task run:** result 0; 4 latest day files re-verified identical; 0 pending; nothing written.
- **Re-ingest of one real file through the pending path:** 1,440 identical no-ops; no new quality run or dataset row;
  all counts unchanged.
- **Tests:** 133 pass, including pending-only ingestion with catch-up, a MySQL failure reported without touching
  files, and rejections staying in the state after later runs.

The first real new-day load will be 2026-10-13's data at the next scheduled run.

## Natural gas, gold catch-up and the feed watch (2026-10-24, home machine)

Owner request: "do all 3" (back up gold's live period, put natural gas into MySQL, alert when a feed stops).

**Code (one market per run, gold unchanged):**
- `archive/daily.py`: `MARKETS` — gold (`B-XAU_USDT`, `storage/bot-sentinel/archive/`, from 2026-01-09, prefix "")
  and natural gas (`B-NATGAS_USDT`, `storage/bot-sentinel/instruments/natgas/archive/`, from 2026-03-27, prefix
  `natgas/`). `run(..., pair=)` requests and records that pair.
- `store/ingest.py`: `run(..., pair=, prefix=)`. A market's `archive_file` values carry its prefix (both markets use
  the same relative file names); the state report, dataset snapshot and quality run cover that pair only.
  Natural gas datasets are `arc-natgas-<digest>`; its reports go to `instruments/natgas/reports/ingest/`.
- **Gold identity check before any write:** the pair-filtered digest equals the stored `arc-4b71f7244643`
  (424,805 rows).
- `python -m bots.tradegenome_sentinel.archive [gold] [natgas]` — no argument = gold only, so `run_archive.cmd` and
  the office task behave as before. Tests: archive + ingest 25 pass (new: a second market is kept apart and never
  changes gold's state; a market's pair is requested and recorded).

**Runs (by hand on this machine; no scheduled task created here):**

| Market | Archived | MySQL | Conflicts / rejected | Dataset |
|---|---|---|---|---|
| Gold | 2026-10-14 … 10-23 (20 files) | +16,896 → 441,701 rows | 0 / 0 | `arc-eafc939f22b3` |
| Natural gas | 2026-03-27 … 10-23 (422 files) | 315,563 rows | 0 / 0 | `arc-natgas-f3dc3ae40744` |

The first natural gas run was interrupted part-way; its written files are write-once and manifested, and the rerun
archived the remaining 108 and ingested all 422.

Coverage in MySQL afterwards (open-market minutes only): gold 1M 2026-01-09 → 10-23, 0 missing; gold 15M 6 missing
(2026-03-27 02:30, pre-existing); natural gas 1M 2026-04-01 → 10-23, 100 missing in 97 runs of ≤ 2 minutes (the
no-trade minutes the D-NG6/8 fill rule covers); natural gas 15M 0 missing.

**Feed watch** (`ops/start_sentinel.ps1`, `Check-Feeds`, every 30 s): during the session, a viewer whose newest
completed minute is more than 5 minutes old, whose feed is not fresh, or that has not answered for 5 minutes is
STALE. Not fresh with no error must last 2 minutes first, because a viewer that has just opened reports it until its
first poll catches up; not fresh with an error is STALE at once. Each change (stale / OK again) is written once to `logs/supervisor.log` and `logs/feed_alerts.log` and shown
as a Windows message (`msg.exe`); `logs/feed_health.json` holds the latest check. Off-session (weekend, daily break)
never alerts. Tested against a fake viewer: one alert per change, no repeats, recovery reported.

**Open (resolved below — primary machine + daily task):** gold's
14–23 Oct files were written here, so an office archive of the same days would differ only in fetch time — keep one
machine's copy when merging.

## Primary machine and the daily schedule (2026-10-24, owner decision)

- **The home machine is the primary and owns the data; the office machine is development only** (HANDOVER §00000).
  This replaces the 2026-10-13 arrangement (archive task on the office machine).
- `archive/__main__.py` archives only where `SENTINEL_ARCHIVE_PRIMARY=1` is set (gitignored
  `bots/tradegenome_sentinel/.env`, or the environment); elsewhere it writes nothing and exits 4. Test:
  `test_only_the_primary_machine_archives`.
- `run_archive.cmd` now runs `archive gold natgas`.
- Windows task **"TradeGenome Sentinel Archive"** on the primary: daily 06:00 IST (00:30 UTC, after the 00:10 UTC
  settle), runs late if the PC was off, one hour limit. First run 2026-10-24 12:10 IST: result 0, both markets
  re-verified, nothing pending. MySQL (Laragon) must be up for the MySQL step; if it is not, the files are still
  written (exit 3) and the next run loads them.
- **Daily off-machine backup** (owner: "commit push and daily auto push"): after the archive, `run_archive.cmd` runs
  `ops/backup_data.ps1` (primary only). It commits **only** `storage/bot-sentinel`, `storage/bot-coach`,
  `storage/bot-backtest` and `storage/bot-captures` (`git commit --only`, so code or anything else staged is never
  included) as "Data: daily backup <date>", then pushes `main` to origin. Nothing to commit = no commit. A failed
  commit or push (no network, origin moved on) is logged to `logs/backup.log` and shown as a Windows message; nothing
  is forced, rebased or reset, and the next run pushes what is waiting. Pushing `main` also pushes any other local
  commits on it. Run logs (`storage/bot-sentinel/logs/`) are gitignored.

## Waiting for MySQL after a boot (2026-11-02)

On 2 Nov the task ran at 06:26 after a power cut, MySQL only started at 06:33, and the load failed until it was run by
hand. `archive/__main__.py wait_for_mysql` now waits up to 20 min (every 30 s) before the first market, then carries
on either way: the files never depend on MySQL, and the next run still catches up.
