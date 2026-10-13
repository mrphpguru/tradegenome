# TradeGenome Sentinel — Handover (office → home), 2026-10-13

Read this first on the home machine. Claude's memory is per-machine and does **not** travel, so the decisions that
were only in office-machine memory are restated in §2. The canonical detail lives in the numbered docs in this folder.

**Sentinel** is a read-only research and analyst bot for CoinDCX `B-XAU_USDT`. It is fully isolated from the frozen
Senior EMA Coach (`bots/xau_screenshot/`, rulebook v1.0): neither imports the other, enforced by isolation tests.
Nothing here is a trade signal.

## 1 · Where things stand

| Area | State |
|---|---|
| Data gate | PASS. Development starts 2026-02-19 IST; history is cut at 2026-01-19 12:00 UTC (`02_3_…`). |
| Daily archive | Windows task **"TradeGenome Sentinel Archive"**, 06:30 daily, **office machine only**. It writes files to `storage/bot-sentinel/archive/` and then to MySQL. |
| MySQL | `sentinel_*` tables inside the existing `tradegenome` DB; 18 migrations (`database/sentinel/ddl/0001–0018`). |
| Observer definitions | `lq-0.2` → `lq-0.3` (Good Friday closed, `thin_market`) → **`lq-0.4`** (96-bar `sweep_failed` window, `sweep_unresolved`). **Latest: `lq-0.4`.** |
| Snapshots (tracked in git) | See below. |
| Replay review | lq-0.2 review: `08_…`, visual plus automated. lq-0.4 review: `09_…`, **automated only**, because the browser was disconnected. |
| **Phase 1 exit** | **BLOCKED** on three things: (1) your visual approval of the 10 days; (2) the O-3 regime "ranging" decision; (3) master plan 1.6 FVG/OB facts, which are not built. |
| Tests | 176 Python tests pass (`bots/tradegenome_sentinel/tests`). 13 PHP tests pass (`tests/Unit/Sentinel`, `tests/Unit/Console/DbPullSentinelProtectionTest.php`). |

Snapshots, all in `storage/bot-sentinel/observer/`:

| Definition | Path | Dataset | Notes |
|---|---|---|---|
| lq-0.2 | `1bc363b5ff5c/…_1a0025365383.json` | `1bc363b5ff5c` | |
| lq-0.3 | `ace688d457f7/…_39860e65c187.json` | `ace688d457f7` | |
| lq-0.4 | `dda7bb8865fa/…_9ed2bf2206df.json` | `dda7bb8865fa` | |
| — | `…_0ac34bf32998.json` | — | Historical, with the 6 duplicate pool IDs. **Never load it.** |

## 2 · Owner decisions (binding)

- **Docs:** every Sentinel doc lives in `docs/AiBot/TradeGenomeSentinel/`. Code is `bots/tradegenome_sentinel/`, storage is `storage/bot-sentinel/`, and tests are `test_sentinel_*`.
- **Database:**
  - Use the existing `tradegenome` DB with `sentinel_*` tables. A separate DB is rejected.
  - `db:pull` never touches `sentinel_*` (`config/dbpull.php` `ignore_prefixes`).
  - **Locally, use `root` from the Laravel `.env`.** Don't set up runtime accounts or grants locally.
  - No backup is needed locally (owner, 2026-10-13).
- **Coach:** never modify the Senior EMA Coach, its rulebook or its cache.
- **Restrictions:**
  - Never run the full XAU suite unless the owner says "go for full".
  - No live orders.
  - No commits or pushes without the owner asking.
  - Never print credentials.
- **Versioning:** definitions are versioned and immutable. A change makes a new definition and a new dataset identity, and older snapshots and DB rows stay untouched.
- **Approved definitions:**
  - `lq-0.3` closes Good Friday 2026-04-03 as a closed window (owner option A). There is no general holiday calendar.
  - `lq-0.4`'s unresolved outcome is named `sweep_unresolved` (owner choice; the event column is `VARCHAR(16)`).
- **Credentials (still open):** `DB_PULL_REMOTE_DB_PASS` and four other secrets are in commit `cad0c9e` (`.env.bak-2026-08-05`) on private GitHub. A rotation plan was proposed but **not approved or executed**.

## 3 · Set up the home machine

Paths below assume `E:\laragon\www\tradegenome`. If the home path differs, change the `sys.path.insert(...)` path in each command.

1. **Pull the code:** `git pull` on `main`.
2. **Python environment:**
   - Use Python 3.14 (the office uses 3.14.7). The venv `bots\.venv` is gitignored, so create it.
   - `bots\.venv\Scripts\python.exe -m pip install -r bots\tradegenome_sentinel\requirements.txt pytest`
   - `tzdata==2026.5` is part of the dataset identity. A different version gives different dataset IDs.
3. **Schema** (with the admin password in env `SENTINEL_ADMIN_PASSWORD`, never on the command line):
   ```
   php database/sentinel/sentinel_db.php migrate --dry-run --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   php database/sentinel/sentinel_db.php migrate --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   php database/sentinel/sentinel_db.php check --require-complete --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   ```
   Use Laragon's PHP 8.3 binary, not a bare `php` that may be 7.4.
4. **Ingest the archive** into MySQL. It is idempotent, and a rerun writes nothing:
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); runpy.run_module('bots.tradegenome_sentinel.store.ingest', run_name='__main__')"
   ```
5. **Load the three Observer snapshots**, in this order. Each load verifies the snapshot first and is idempotent:
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['x', r'storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json']; runpy.run_module('bots.tradegenome_sentinel.store.observer_load', run_name='__main__')"
   ```
   Then repeat with `ace688d457f7/snapshot_lq-0.3_regime-0.1_39860e65c187.json`, then `dda7bb8865fa/snapshot_lq-0.4_regime-0.1_9ed2bf2206df.json`. Expected rows per load:
   - lq-0.2: 2,013 facts, 4,923 events, 22,959 regime labels;
   - lq-0.3: 2,002 facts, 4,894 events, 22,838 regime labels;
   - lq-0.4: 2,002 facts, 4,948 events, 22,838 regime labels.
6. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`. Expect 176 passed; the DB-backed viewer tests skip if MySQL is unavailable.
7. **Don't create the archive task at home.** Two machines archiving into the same git-tracked folder would conflict. Keep it on the office machine.

## 4 · Open the replay viewer

```
bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['viewer', 'lq-0.4']; runpy.run_module('bots.tradegenome_sentinel.viewer', run_name='__main__')"
```

- It takes about 30 s to start, then runs at http://127.0.0.1:8765/.
- Use `lq-0.2` or `lq-0.3` as the argument to view an older version. The viewer refuses to start if the candles don't match the loaded dataset.
- Using it:
  - Click a fact row to inspect it. **Save review** writes a new file to `storage/bot-sentinel/reviews/`; it never overwrites.
  - The "✓ reviewed" marks are not version-aware.

## 5 · Next steps (owner)

1. **Visual review on lq-0.4.**
   - Check the 10 designated days: 02-19, 02-20, 03-03, 03-09, 03-23, 03-27, 04-03, 04-13, 04-16 and 06-09, plus 04-06.
   - Save a verdict per day.
   - Focus on the U markers on 02-20, 04-13 and 06-09, and on the Good Friday closure (04-03 and 04-06).
2. **Decide O-3:** accept `regime-0.1` "ranging" as is, or specify `regime-0.2`.
3. **Decide 1.6:** build FVG/order-block facts before the Phase 1 exit, or defer them explicitly.
4. **Credential rotation:** approve the plan or decline it.

Candidate research stays blocked until Phase 1 passes.

## 6 · Doc map

| Doc | Content |
|---|---|
| `00_MASTER_PLAN.md` | Phases and exits |
| `01_DEFINITIONS*.md` | lq-0.1 (base), `_LQ_0_2`, `_LQ_0_3`, `_LQ_0_4` |
| `02_*` | Data gate |
| `03_STORAGE_PROPOSAL.md` | MySQL design (rev 3) |
| `04_*` | Order-book findings |
| `05_OBSERVER_FACTS_V0.md` | Fact/regime rules and the review method |
| `06_ARCHIVE_INGESTION.md` | Archive → MySQL |
| `07_OBSERVER_SNAPSHOT_LOAD.md` | Loader and viewer |
| `08_OBSERVER_REPLAY_REVIEW.md` | lq-0.2 review and the D-1 / O-2 / O-3 findings |
| `09_OBSERVER_REPLAY_REVIEW_LQ04.md` | lq-0.4 review and the Phase 1 verdict |
| `todo.md` | The owner's own list |
