# TradeGenome Sentinel — MySQL Storage Plan, revision 3 (verified; for final approval)

| Revision | Date | Change |
|---|---|---|
| 1 | 2026-10-13 | Separate `tradegenome_sentinel` schema (rejected) |
| 2 | 2026-10-13 | `sentinel_*` tables in `tradegenome`, Python writes, Laravel reads (approved in principle) |
| **3** | 2026-10-13 | Every open item **proven in a disposable MySQL 8.4.3 sandbox**. **No standing migrator account:** schema changes are an admin-run, checksummed process. Tested backup/restore, immutability, partial-migration recovery and executable permission tests. |

**Nothing has been created on the real server.** Verified after the work:
- `tradegenome` has 0 `sentinel*` tables, 0 `sentinel*` users and 0 test databases.
- `PyMySQL` is not installed.
- The `db:pull` protection (revision 2, unchanged), the Coach and its cache, and the other app tables are untouched.
- All 554 archive files are present.

---

## 0 · Owner decision (2026-10-13): local development uses `root`

**On this local machine, Sentinel (Python and Laravel) connects as the existing `root` account from the Laravel
`.env`.** The `sentinel_writer` / `sentinel_reader` / `sentinel_backup` accounts and the `grant` / `verify` steps are
**not used locally**. They stay documented (§6–§7) for any future shared or production deployment.

What still protects the data locally:
- **Immutability triggers:** they refuse UPDATE / DELETE on append-only tables for every account, `root` included.
- **Foreign keys:** they block `TRUNCATE` of referenced tables.
- **The Python code:** it only ever INSERTs and never issues DDL.
- **Schema changes:** only through `database/sentinel/sentinel_db.php`.
- **`db:pull`:** protected by the `sentinel_` prefix rule.

What this gives up:
- MySQL no longer enforces "the runtime cannot write" or "the backup cannot write". A code bug running as `root` could
  `TRUNCATE` / `DROP` an unreferenced Sentinel table (the residual risk in §4).
- Backups (`sentinel_db.php backup`) run with the admin connection.

## 1 · How the evidence was produced

**The sandbox:**
- A throwaway `mysqld` from Laragon's own 8.4.3 binaries, on port 3399, with its data folder in the session scratchpad.
- Configured **like the real server:** `log_bin = 1`, `log_bin_trust_function_creators = 0`, `lower_case_table_names = 1`.
- It contained a `tradegenome` database with stand-in app tables (`migrations`, `users`, `market_candles`).
- Shut down and deleted afterwards.

**The files that ran there are the deliverables themselves:**

| File | Purpose |
|---|---|
| `database/sentinel/ddl/0001…0017_*.sql` | The versioned DDL: 16 tables and 20 append-only triggers |
| `database/sentinel/sentinel_db.php` | The admin tool, PHP CLI + PDO. No framework, no new dependency. Commands: `status`, `migrate`, `resume`, `check`, `grant`, `verify`, `backup`, `restore-test` |

---

## 2 · Item 1 — Migration privileges: the boundary, and the decision

**Experiment** (a `sentinel_migrator` with table-level grants on one future table name):

| Attempt by the migrator | Result |
|---|---|
| `GRANT … ON tradegenome.sentinel_fetches` while that table did not exist | **Accepted** by MySQL 8.4 |
| `CREATE TABLE sentinel_fetches` (the granted name) | **Allowed** |
| `CREATE TABLE sentinel_other` (another `sentinel_` name) | **Denied** (1142) |
| `CREATE TABLE evil` / `ALTER TABLE users` / `SELECT users` | **Denied** |
| `DROP` / `TRUNCATE` of its own table, `DELETE FROM migrations` | **Denied** |
| `CREATE TRIGGER` on its own table | **Denied: 1419** ("no SUPER privilege and binary logging is enabled") |

**Conclusion:**
- MySQL does enforce a per-table-name boundary.
- But every new table would still need an **admin** grant first.
- The immutability **triggers can only be created by an admin**, unless `log_bin_trust_function_creators` is turned on, which this plan does not do.

So a standing migrator account adds no safety. **Decision (your preferred fallback): no migrator account.** Schema changes run only through the admin tool, run locally by you, with the existing admin connection. No runtime identity (Python or Laravel) has any DDL privilege.

**Why not Laravel migrations** (the revision 2 idea): one tool that runs identically against the sandbox and the real
server is what made the proofs possible, and it has no route to an accidental `migrate` or `migrate:rollback`.
- **Ledger:** applied files are recorded in **`sentinel_schema_migrations`** (name, sha256, statement count, who,
  when). It sits under the same `sentinel_` protection from `db:pull`.
- **Laravel's own `migrations` table is not used.**
- **Laravel** only reads Sentinel tables (§9).

---

## 3 · Item 2 — Backup that explicitly enumerates the tables, verified by a restore

**Command** (run by you, or scheduled with the backup account):

```
set SENTINEL_BACKUP_PASSWORD=…   (from the gitignored .env, never typed on the command line)
php database/sentinel/sentinel_db.php backup --host=127.0.0.1 --port=3306 --database=tradegenome --out=storage/db-backups/sentinel
```

**What it does:**
1. Lists every base table matching `sentinel\_%` (underscore escaped) from `information_schema`, as the backup account.
2. Refuses if any table defined by the DDL files is missing from that list.
3. Records row counts and `CHECKSUM TABLE … EXTENDED` per table.
4. Runs `mysqldump --single-transaction --no-tablespaces --no-create-info --skip-triggers --hex-blob
   --complete-insert --order-by-primary` with the **explicit table list**. The credentials go through a temporary
   `--defaults-extra-file` that is deleted afterwards.
5. Writes a manifest (counts, checksums, dump sha256, DDL checksums).

The dump is **data only**. The schema comes from the versioned DDL, so the backup account never needs `TRIGGER`
privilege (which would let it drop the immutability triggers).

**Restore test:**

```
php database/sentinel/sentinel_db.php restore-test --dump=… --manifest=…
```

1. Checks the dump's sha256 against the manifest.
2. Creates a fresh `tradegenome_restore_test_<stamp>`.
3. Applies the DDL.
4. Loads the dump.
5. Compares every table's rows and checksum.
6. Counts the triggers.
7. Drops **only** that scratch database.

**Sandbox result**, with real data (2 archived days = 2,880 1M candles, 2 fetches, 1 shadow observation, 1 review,
17 ledger rows):

| Check | Result |
|---|---|
| Tables backed up | **17** (the 16 Sentinel tables + the ledger) |
| Application tables in the dump | **none** (`users`, `market_candles`, `migrations` absent) |
| Restore: every table's rows and checksum | **identical** (17 / 17) |
| Restore: triggers | **20 / 20** |
| Scratch database | dropped |

---

## 4 · Item 3 — Immutability (raw candles, observations, fetches, shadow observations)

**Three layers:**
1. Runtime accounts have no `UPDATE` / `DELETE` grant.
2. `BEFORE UPDATE` / `BEFORE DELETE` triggers raise `SQLSTATE 45000 "… is append-only"` for **any** account,
   `root` included.
3. Foreign keys make `TRUNCATE` impossible on referenced tables.

**Proven** (`verify`, all inside transactions that are rolled back):

| Account | Attempt | Result |
|---|---|---|
| writer | UPDATE / DELETE on raw candles, observations, fetches, shadow observations | **denied** (1142) |
| writer | `INSERT … ON DUPLICATE KEY UPDATE`, `REPLACE INTO` on raw candles | **denied** (needs UPDATE / DELETE) |
| writer | `INSERT IGNORE` of a duplicate raw candle | allowed, **no change** (the idempotent path) |
| writer | TRUNCATE, DROP TABLE, DROP TRIGGER | **denied** |
| admin (`root`) | UPDATE / DELETE on all four | **refused by trigger** (1644, "append-only") |
| admin (`root`) | TRUNCATE `sentinel_raw_candles` / `sentinel_fetches` | **refused** (1701, referenced by a foreign key) |

**The one residual risk, stated plainly.** An **admin** can still `TRUNCATE` or `DROP` an *unreferenced* table, such
as `sentinel_shadow_observations` or `sentinel_reviews`. No trigger fires on those statements; this was shown in the
sandbox. No runtime account can do it.

Mitigations:
- Admin use is limited to you, running the tool.
- Tested backups (§3).
- Shadow observations and reviews are also kept as files by their writers (the viewer already writes reviews to
  `storage/bot-sentinel/reviews/`).

**Recovery:**

| Lost | Restored from |
|---|---|
| Raw candles / fetches | Re-load from the **554+ archive files** (idempotent; identical `content_sha256`) |
| Facts / regime / research | Recomputed from dataset + versioned definitions; checked against stored hashes |
| Shadow observations / reviews | The latest Sentinel backup (§3), or the pre-pull full backup `db:pull` writes, plus their file copies |

---

## 5 · Item 4 — Partial migrations: detection and recovery, never dropping data

**What can go wrong:** MySQL DDL commits each statement on its own. One DDL file is either one `CREATE TABLE` (atomic)
or a list of single-statement triggers (0017). The ledger row is written **only after every statement of a file
succeeds**.

**Detection** (`status`): each file is classified as one of:

| State | Meaning |
|---|---|
| `applied` | Recorded, and every object present |
| `pending` | Not recorded; no object present |
| **`PARTIAL`** | Not recorded, but some of its objects exist (they are listed) |
| `checksum_mismatch` | The recorded sha256 differs from the file (it was edited after being applied) |
| `applied_but_objects_missing` | Recorded, but an object has gone |

`migrate` **refuses to run** while any file is in one of the last three states.

**Recovery** (`resume --file=NAME`, explicit, one file at a time):
- Every *existing* object of the file must match its DDL: same column order for tables, same action text for triggers.
- Only the *missing* objects are created. Then the file is recorded.
- If an existing object differs, it **stops and changes nothing**: manual review.
- Nothing is ever dropped or altered.

**Sandbox proof:**

| Case | What happened |
|---|---|
| Real failure mid-sequence (migrating account without SUPER) | 0001–0016 applied; 0017 failed at statement 1 with error 1419. Report: "Nothing was dropped." `status`: 0017 `pending`. |
| Crash part-way through 0017 (2 of 20 triggers created) | `status`: `PARTIAL`, present `sentinel_fetches_no_update`, `sentinel_fetches_no_delete`. `migrate` refused. `resume` created the 18 missing, kept the 2 existing, recorded the file. `check` passed. |
| A conflicting table (wrong columns, holding data) | `status`: `PARTIAL`. `resume`: "differs from its DDL — STOP". **The data was still there.** |

**Manual review rule** for a conflicting object:
- Never drop a table that contains rows.
- An *empty* conflicting Sentinel table may be dropped only by you, with one named statement, after
  `SELECT COUNT(*) = 0` has been checked.
- A non-empty one is renamed aside (`RENAME TABLE x TO x_conflict_<date>`) and kept.

---

## 6 · Item 5 — Executable permission tests (updated in the preflight, 2026-10-13)

`php database/sentinel/sentinel_db.php verify` runs **81 positive and negative tests**. The last sandbox run gave
**81 passed, 0 failed**.
- Every write happens inside a transaction that is rolled back; the final test asserts that no verification row
  remains.
- It includes a **privilege inventory**: each identity's actual global, schema, column and table privileges are read
  from `information_schema` and must equal the matrix in §7 **exactly**.
- That check was proven to catch drift: one extra `DELETE` grant injected in the sandbox made it fail (80 / 81), and
  revoking it restored 81 / 81.
- `CREATE TRIGGER` attempts count as refused whether MySQL answers 1142 (no privilege) or 1419 (binary logging
  without SUPER). The inventory separately proves that no runtime or backup identity holds `TRIGGER`, so the result
  does not depend on the server's binary-log setting.

## 7 · Final identities and least-privilege matrix

There are **four identities: one admin, two runtime, one backup.** No other account is created, and `sentinel_ui`
remains deferred. All accounts are `@'localhost'` (verified to match TCP 127.0.0.1 connections).

| Identity | Exact name | Purpose | Scope |
|---|---|---|---|
| Administrative DDL | **The existing local MySQL admin** (currently `root@localhost`). **No new admin account.** | You run `sentinel_db.php` by hand: `status`, `migrate`, `resume`, `check`, `grant`, `restore-test` | Whole server (it is the admin). Used only interactively, never by Python or Laravel. |
| Python writer | `sentinel_writer@localhost` | Archive loader, facts, research, shadow logging | Table-level grants on the `tradegenome.sentinel_*` tables only |
| Laravel reader | `sentinel_reader@localhost` | Laravel `sentinel` connection (read-only models) | Table-level SELECT on `tradegenome.sentinel_*` only |
| Backup reader | `sentinel_backup@localhost` | `sentinel_db.php backup` (data-only dump + manifest) | Table-level SELECT on `tradegenome.sentinel_*` only |

**What each identity can do:**

| Operation | Admin | Writer | Reader | Backup |
|---|---|---|---|---|
| SELECT raw candles, observations, fetches | yes | yes | yes | yes |
| SELECT facts, fact events, regime labels | yes | yes | yes | yes |
| SELECT research runs, sim trades, candidates | yes | yes | yes | yes |
| SELECT shadow observations, reviews | yes | yes | yes | yes |
| SELECT the schema ledger | yes | yes (read the schema version) | yes | yes (needed for a complete backup) |
| INSERT into Sentinel tables | yes | **yes** (not the ledger) | no | no |
| UPDATE | trigger-blocked on append-only tables | **only `sentinel_research_runs`** | no | no |
| DELETE | trigger-blocked on append-only tables | no | no | no |
| TRUNCATE / DROP TABLE | possible on unreferenced tables (residual risk, §4) | no | no | no |
| ALTER / CREATE TABLE / CREATE or DROP TRIGGER | yes, through the tool only | no | no | no |
| Any non-Sentinel `tradegenome` table, or any other database | yes | **no** | **no** | **no** |
| Global or database-wide privileges | yes | none (USAGE only) | none | none |

**Exact grants** (applied by `grant`, idempotent, table by table on every `sentinel_*` table that exists):

| Account | Grant |
|---|---|
| writer | `SELECT, INSERT` on every Sentinel table; `SELECT, INSERT, UPDATE` on `sentinel_research_runs`; `SELECT` on `sentinel_schema_migrations` |
| reader | `SELECT` on every Sentinel table, ledger included |
| backup | `SELECT` on every Sentinel table, ledger included |

The backup account has no `TRIGGER`, `LOCK TABLES`, `PROCESS`, `RELOAD` or `SHOW VIEW`, and needs none: the dump uses
`--single-transaction --no-tablespaces --skip-triggers --no-create-info`, all proven in the sandbox.

**Admin vs backup:**
- **Restoring requires the admin:** it creates a database, applies the DDL and triggers, and loads data.
- **Backing up requires only the backup reader.**
- They are never the same identity.

**Consistency fix.** Revision 3's earlier text said "three runtime accounts". The tool, tests and this matrix all use
**writer and reader (runtime) plus backup (service)**. The wording is corrected here and in §8.

## 8 · Final setup and migration sequence (for approval)

Each step is run by you in a local shell, and each must pass before the next.

| # | Step | Command / action | Pass condition |
|---|---|---|---|
| 0 | Approve this plan | — | — |
| 1 | Pre-flight | `php database/sentinel/sentinel_db.php status …` | All 17 files `pending`; 0 `sentinel` tables |
| 2 | Pre-change backup of the whole database | The existing `db:pull`-style local dump: `mysqldump --single-transaction --no-tablespaces tradegenome > storage/db-backups/pre-sentinel-<date>.sql` | File written; size sensible |
| 3 | **First table only** | `sentinel_db.php migrate --dry-run --stop-after-one-file` (must print only `0001_sentinel_fetches.sql`), then `migrate --stop-after-one-file`, then `php artisan db:pull --dry-run` | 0001 `applied`, 16 pending. **`sentinel_fetches` absent from the pull plan** (the live protection check). |
| 4 | Remaining tables and triggers | `migrate --dry-run` (must list 0002–0017), then `migrate`, then `check --require-complete` | All 17 applied and intact |
| 5 | Writer, reader and backup accounts | Generate 3 passwords locally into the gitignored `.env` (`SENTINEL_WRITER_PASSWORD`, `…READER…`, `…BACKUP…`); then `grant` | "grants applied on 17 sentinel tables" |
| 6 | Permission tests | `verify` | **81 / 81 passed**, including the exact privilege inventory; no residual rows |
| 7 | Backup and restore drill | `backup` then `restore-test` | All tables MATCH, 20 / 20 triggers, scratch DB dropped |
| 8 | Install `PyMySQL` | `bots\.venv\Scripts\python.exe -m pip install PyMySQL==<pinned>`, recorded like `tzdata` | Import works; version pinned |
| 9 | Load the 554 archive files | A new Python loader, using the writer account and `INSERT IGNORE` + observation-on-conflict | Counts reported; **0 conflicts expected**; files untouched |
| 10 | Daily task | The archive task also writes MySQL, then runs `backup` | Next run: files and DB agree; backup + manifest written |
| 11 | Laravel read side | Add a `sentinel` connection (reader account) + read-only models in `app/Domain/Sentinel/` | Feature tests read the same rows |

`--stop-after-one-file` and `--dry-run` are implemented (preflight, 2026-10-13). They share one planning function,
so a dry run prints exactly what the real run would apply. Unit tests: `tests/Unit/Sentinel/SentinelSchemaPlanTest.php`.
`db:pull` itself is unchanged apart from the prefix protection: its `--dry-run` is only used as the protection check.

---

## 9 · Laravel access (unchanged from revision 2)

- **Connection:** `sentinel` in `config/database.php` (same host and database, `sentinel_reader`).
- **Models:** read-only Eloquent models (`save` / `delete` throw) in `app/Domain/Sentinel/`.
- **Queries:** apply the point-in-time rule `confirmed_at_ms` / `at_ms` ≤ t.
- **No copies:** no Laravel job copies or recomputes Sentinel records.

---

## 10 · Retention, volume, rollback (summary)

- **Volume:** about 1–1.5 GB per year.
- **Retention:** raw data, provenance, datasets, quality runs, research runs, shadow observations and reviews are
  kept forever.
- **No automated rollback exists:** the tool has no drop command.
- **Abandoning Sentinel storage:** take a final backup (§3), then you drop the `sentinel_*` tables by name. The
  `db:pull` prefix rule can stay.

## 11 · Outstanding operational action (not a code item)

- **Rotate the production DB-pull password.** `DB_PULL_REMOTE_DB_PASS` was printed once in a tool output during
  revision 1's inspection (session transcript only). Its replacement is never to be requested, printed or stored by
  the assistant. Rotate it on the server and update the gitignored `.env` yourself.

## 12 · Decisions requested

1. Approve the **admin-run tool instead of a migrator account**, and the ledger table.
2. Approve the three runtime accounts and the grants in §7 (`sentinel_ui` deferred).
3. Approve the backup method (data-only, explicit table list, manifest + restore drill) and where it is stored
   (`storage/db-backups/sentinel/`, gitignored).
4. Approve the setup sequence in §8, including step 8 (`PyMySQL`).
