# 15 · Server → T40: one archive, a short server window, space that never runs out

**Status: plan, no code (owner, 21 Nov 2026):**
> First plan how to get those data to the T40, as we have lots of space. Sync properly. I do not want old data on the
> server, so we must have a proper system to delete old data from the server; suppose we keep 30 or 60 days, or what
> you suggest. All data will be in our T40, so server space never runs out.

**Read with:**
- `docs/TODO.md` item 0g: the server's state.
- api-work doc 14: the one feed platform.
- `config/dbpull.php`: the existing `db:pull`.
- `docs/ONE_PRODUCT_PLAN.md`.

---

## 1 · The rule

- **The T40 is the archive.** It holds every market record we ever collected, forever.
- **The server collects.** It keeps only a short recent window.
- **The server deletes a day only after the T40 has proven it holds that day exactly:** same row count and same
  checksum. Nothing is ever deleted that the T40 has not confirmed.

```
 SERVER (collects, keeps N days)                       T40 (archive, keeps everything)
 brokers → scheduler → MySQL ──── sync every 15 min ────► MySQL (archive)
                          ▲          (pull over SSH)          │
                          │                                   ├─ daily check per table per day: rows + checksum
                          └──── "day D of table T confirmed" ◄┘
 retention job: drop days older than N that are confirmed     nightly backup of the archive (second disk)
```

---

## 2 · Measured on 21 Nov 2026

| | Server | T40 copy |
|---|---|---|
| Disk | 38 GB, **95 % used**, 2 GB free | 281 GB, 23 % used, **207 GB free** (+ an unused SSD) |
| MySQL | 24 GB: tables 19 GB + binary logs 2.5 GB (28 days) + system | 8.3 GB |
| option_chain_strikes | 13.9 GB, 91.8 M rows, **~1 M rows ≈ 150 MB per trading day** | 45.7 M rows, to **1 Oct** |
| option_chain_captures | 492 MB, 738 k, ~8.3 k per day | to 1 Oct |
| instrument_quotes | 1.27 GB, 1.38 M, ~15 k per day (~15 MB, depth JSON) | to **4 Sep** |
| instrument_bars | 187 MB, 1.27 M, ~14 k per day | to 4 Sep |
| other tables | ≤ 365 MB each (instrument_master, pattern occurrences, health events …) | — |
| laravel.log | 908 MB, never rotated | — |

Growth on the server: **about 3.3 GB a month**, nearly all of it option strikes. Its 2 GB of free space lasts weeks.

---

## 3 · How the data moves (sync)

`db:pull` already exists. It dumps over SSH and imports into the T40:
- **write-once tables:** copied above an id watermark;
- **the rest:** full reload.

It is switched off, and its key path is the home PC's. The plan keeps it and fixes what retention would break.

**Who pulls today (checked 21 Nov from the server's SSH log, 14 days):**
- **The office PC** (`officedesk`, DESKTOP-4M3H02I, key `sunanda@DESKTOP-4M3H02I`): it pulls only while it is on, e.g.
  19 Nov 10:30 / 12:31, 20 Nov 08:31 / 10:30 UTC, about 5 runs in 3 days.
- **The OptiPlex** (`homedesk`): it has a "TradeGenome Schedule Runner" task, but no pull reached the server from the
  home connection in 14 days.
- **The T40:** never (its schedule is off; the key path is a Windows one).
- **The two dedicated keys** `tradegenome-dbpull` and `tradegenome-db-pull-local` were not used.

So no machine copies continuously. The **T40 is always on**, so it pulls directly from the server (R1–R3). The other
PCs then get their data from the T40: the nightly T40 backup is already copied to the OptiPlex at 05:15 (doc 71), and
it becomes R5's second copy. After R3, the office PC's and the OptiPlex's server pulls stop, so the server serves one
puller.

**Table classes**

| Class | Tables | How they are copied | Deleted on the server? |
|---|---|---|---|
| **A · write-once warehouse** | option_chain_captures, option_chain_strikes, daily baselines, commentary snapshots, pattern occurrences, structure / option-structure facts and edges, market_candles, capture completeness, workflow events | id watermark (as now) | **yes**, after confirmation |
| **B · time series with revisions** | instrument_bars (BarWriter keeps revisions), instrument_quotes, provider_health_events | **today: full reload — must change.** A full reload would copy the server's short window over the T40's history and erase it. New: incremental by `id` / `updated_at` watermark with upsert | **yes**, after confirmation |
| **C · identity and reference** | instruments, provider_instrument_map, instrument_master, collection_policies, provider_capabilities, calendars … | full reload (small, always complete) | **no** |
| **D · product / user data** | users, journal, executions … (local-only today, `ignore` list) | unchanged; decided in ONE_PRODUCT_PLAN C1 | **no** |

**How it runs**
- **Schedule:** every **15 minutes**, as a systemd timer on the T40 (the T40's other jobs already run this way).
- **Access:** its own SSH key and a **read-only MySQL user** on the server, never root.
- **Record:** each run writes a sync record (table, watermark before and after, rows, seconds) to `market_sync_runs`
  on the T40.
- **Overlap:** a run that finds the previous one still running exits.

**Catch-up first:** the T40 is missing about 7–11 weeks (about 50 M strike rows, ~7.5 GB). Copied in id order, in
chunks, at low priority, outside market hours.

---

## 4 · Proof before delete (confirmation)

**Every night, for each class A / B table and each completed day:**
- Both sides compute `rows` and a checksum: the sum of the CRC32 of each row's key fields and values.
- The T40 compares them.
  - **Equal:** it writes a confirmation row on the server: `archive_confirmations(table, day, rows, checksum,
    confirmed_at)`.
  - **Different:** it re-copies that day and checks again.
  - **Different twice:** a Telegram alert. The day is never confirmed.

The server's retention reads only those confirmations.

---

## 5 · Deleting on the server (retention)

**Windows (recommendation; owner decides):**

| Data | Server keeps | Why |
|---|---|---|
| option_chain_strikes (the big one) | **30 days** | one monthly expiry cycle on the server for the OI pages; older days live on the T40 |
| option_chain_captures, quotes, bars, health events, other class A | **60 days** | small; two months of context for the server's pages |
| identity / reference / product data | forever | small; never purged |

**Expected size:**
- 30 days of strikes ≈ 3.3 GB, plus 60 days of the rest ≈ 1 GB.
- The database settles near **6–7 GB instead of 19 GB**, and stays there.

**How:**
- A server job `market:retention` runs once a day, after the MCX close (23:45 IST).
- **Only confirmed days are removed.** An unconfirmed old day stays, and an alert says why.
- **The strikes table becomes partitioned by day range:**
  - Deleted rows inside one InnoDB file never give disk space back.
  - Dropping a partition does, and it is instant and needs no rebuild.
  - The conversion is a one-time step (§7, R4), done once space is freed.
- The other tables are small: chunked deletes (10 k rows a batch), then an occasional `OPTIMIZE`.

---

## 6 · Space that never runs out (guards)

- **Binary logs:** they are written at ~800 MB a day (measured 21 Nov), so 3 days is ~2.4 GB. Keep **1 day** until the
  T40 archive and its backup hold, then turn them off (they serve replication and point-in-time recovery only; InnoDB's
  redo log does crash recovery).
- **laravel.log:** daily files, **14 kept** (frees ~0.9 GB now).
- **System logs (/var/log, 584 MB):** logrotate limits.
- **Swap:** a 2 GB swap file. The scheduler was killed by the OOM killer 39 times, and the server has no swap.
- **Watch:**
  - disk at 80 % → a Telegram warning; 90 % → an alarm;
  - the T40 more than 1 hour behind → an alarm;
  - retention not run, or a day unconfirmed for 3 days → an alarm.
  - One line a day in the T40's status: server disk, DB size, sync lag, last confirmed day.

---

## 7 · The archive is then the only full copy: back it up

After retention, history exists only on the T40, on one hard disk (the T40's memory has shown ECC warnings, doc 71).

- **Nightly:** a compressed dump of the class A / B tables (new days only, incremental) to the **unused SSD** (to-do
  6d: it holds an old Windows; formatting it is the owner's call).
- **Weekly:** a copy to the home PC. Restore is tested once a month (one day of one table).

---

## 8 · Order (each step checked before the next)

| Step | What | Check |
|---|---|---|
| **R0 · space now** (server) | log rotation (+0.9 GB), binary logs 3 days (+2.2 GB), 2 GB swap | disk ≈ 80 %; no OOM restarts for a week |
| **R1 · secure access** | an SSH key for the T40 and a read-only MySQL user on the server; the T40 `.env` points at them | `db:pull --dry-run` works without the root password |
| **R2 · class B incremental** | bars / quotes / health events copied incrementally with upsert (no full reload) | a pull leaves the T40's older rows untouched (tested on a copy) |
| **R3 · catch-up + schedule** | copy the missing weeks; then the 15-minute timer and `market_sync_runs` | the T40 is current; lag < 20 min in market hours |
| **R4 · confirmation** | the nightly rows + checksum per table per day; `archive_confirmations` on the server | every completed day since the start confirmed, or listed with its difference |
| **R5 · backup** | the T40's nightly MySQL backup already reaches the OptiPlex at 05:15 (doc 71): check that it includes the market tables and keeps up as they grow; add the SSD (after the owner's go); a monthly restore test | one day restored and compared |
| **R6 · retention** | strikes partitioned (once), then `market:retention` daily with the windows above | the DB shrinks to ~6–7 GB; only confirmed days were dropped |
| **R7 · guards** | disk / lag / retention / confirmation alerts on Telegram; the daily status line | a test alert at each threshold |

R6 starts only after R4 and R5 hold. Nothing on the server is deleted before the T40 has proven and backed up
that day.

---

## 9 · Owner decisions

| # | Decision | Recommendation |
|---|---|---|
| A-1 | Server windows | **30 days** strikes; **60 days** everything else in classes A / B |
| A-2 | Sync interval | **15 minutes** |
| A-3 | Backup target | the **SSD** in the T40 (erases its old Windows) + weekly to the home PC |
| A-4 | Binary logs on the server | **1 day** now (3 days set 21 Nov freed little: ~800 MB a day are written); **off** once R3–R5 hold |
| A-5 | The server's pages for old days (OI replay, history) | read only the window on the server; full history is on the T40 (the product decision in ONE_PRODUCT_PLAN C1) |


---

## 10 · As built (21 Nov 2026; owner: "complete the job end to end as decided")

**Who does what**
- **The worker:** `bots/tradegenome_sentinel/archive/server_sync.py` (Python, SC-1 R2) — `sync` · `verify` · `purge` · `nightly` · `status`.
- **Its tables** (Laravel migration): `market_sync_runs` (every copy) and `market_archive_days` (every table-day proven, and when it was purged on the server).
- **Timers on the T40:** `tradegenome-market-archive.timer` every 15 minutes; `tradegenome-market-verify.timer` at 00:20 IST runs `nightly` (verify 7 days → purge → health). `install.sh live` enables both.
- **On the server:**
  - Linux user `tgsync`: key only, no password, no sudo; the T40 key `~/.ssh/tg_archive_ed25519`.
  - MySQL `tg_archive`: SELECT on tradegenome.
  - MySQL `tg_retention`: SELECT + DELETE on the nine window tables only.
  - Their passwords exist only in `/home/tgsync/.my.cnf` (600).

**Changes from the plan above**
- **The T40 deletes on the server** (R6), through `tg_retention`: no server code or deploy is needed, and the purge reads the T40's own proofs. If the T40 is down, the server only grows; the disk alert covers that.
- **No partitioning.**
  - InnoDB reuses the pages freed by deleted rows for new rows, so once the window is reached the files stop growing.
  - One shrink per big table returns the space already used (R6b, a weekend, markets closed).
  - The smaller tables go first, so the strikes rebuild has room.
- **Tables other rows point at are never REPLACEd** (captures, instruments, derivation runs, identity tables). REPLACE deletes and re-inserts, and their ON DELETE CASCADE children (strikes, commentary, patterns) would lose rows on the T40.
- **Identity tables get new rows only.**
- **Purge safety:**
  - two keys (`--yes` and `DB_ARCHIVE_PURGE=1` in the T40 `.env`; the nightly job needs only the flag);
  - every day is re-counted on the server first: a changed day is marked `stale` and proven again, never deleted;
  - a capture day goes only when the server shows zero strikes, commentary and patterns for it.
- **Backup (R5):** the T40's nightly full dump already reaches the OptiPlex (05:15, 1.68 GB on 21 Nov) and carries the archive. The SSD stays a later, hands-on step (it erases the old Windows).
- **Binary logs:** 1 day (measured ~800 MB a day; §6).

**Measured:** ~1,300 captures a second; strikes ~5,400 rows a second in one chunk, ~1,800 a second under nice + idle I/O on the T40's hard disk. The first proofs (captures on 15 Sep, 19 and 20 Nov) were identical on both sides.
