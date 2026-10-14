# TradeGenome Sentinel — Handover (home → office), 2026-10-14

Read this first on whichever machine picks up the work. Claude's memory is per-machine and does **not** travel, so
every binding decision is restated in §2. The canonical detail lives in the numbered docs in this folder.
(The first version of this file, 2026-10-13, handed the office work to the home machine.)

## 0 · Office machine — do this after pulling (2026-10-14)

Everything done on the home machine on 2026-10-13/14 is in one commit on `main`:
- lq-0.5 (zones + `regime-0.2`), the Phase 1 review;
- the live view and replay-from-any-candle;
- the Phase 2 architecture and the approved module specs;
- P2 (`instrument/`, `context/`) and P3 (`engine/`).

Office path: `E:\laragon\www\tradegenome`.

1. **Pull:** `git pull` on `main`.
2. **Python:** use the existing `bots\.venv` (Python 3.14). Nothing new to install: P2/P3 use the standard library
   only. If the venv is missing, see §3 step 2 (`tzdata==2026.5` is part of the dataset identity).
3. **Load the lq-0.5 snapshot into MySQL.** Its rows are not in git, and the viewer's `lq-0.5` view and Live mode
   need them. The load verifies the snapshot first and is idempotent.
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['x', r'storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json']; runpy.run_module('bots.tradegenome_sentinel.store.observer_load', run_name='__main__')"
   ```
   Expect 2,591 facts, 6,756 events and 22,838 regime labels (dataset `0c6c9a4616ea`). No migration or schema change
   is needed.
4. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`.
   - Expect **271 passed** in about 3–4 minutes.
   - The real-data P2 tests read the gated cache (`storage/bot-backtest/xau_usdt_1m.json`) and the lq-0.5 snapshot.
   - The viewer-parity test needs Node, and the DB-backed viewer tests need MySQL; each skips cleanly if missing.
   - PHP: `<Laragon PHP 8.3> artisan test tests/Unit/Sentinel tests/Unit/Console/DbPullSentinelProtectionTest.php`,
     expect 13 passed.
5. **Viewer:** `bots\tradegenome_sentinel\viewer\run_viewer.cmd [port]` → `http://127.0.0.1:<port>/?mode=live` (§4b).
   The live 1M cache is per machine and gitignored, so the office builds its own.
6. **Archive task:** keep running the office's daily "TradeGenome Sentinel Archive" task as before. The home machine
   has none.

**Where the work stands:**
- P1 (module specs), P2 (instrument + context) and P3 (engine core with fake modules) are done and approved.
- **P4 — the real `sweep_reclaim` sr-0.1 and `breakout_retest` bo-0.1 modules — is not authorised** and waits for
  the owner.
- Records: `12_…` §14–§16, `13_…` §17, `14_…` §17, and §5 below.

**Also in this commit:** a second Claude session on the home machine edited the viewer on 2026-10-14 08:09–08:10
(`viewer/server.py`, `viewer/static/index.html`, `viewer/static/app.js`, `tests/test_sentinel_live.py`). Those edits
are included as they were on disk; the full suite passed with them. The Coach's own scheduled job also updated
`storage/bot-coach/auto_state.json` and `early_watch.jsonl`, which are tracked bot data.

**Sentinel** is a read-only research and analyst bot for CoinDCX `B-XAU_USDT`. It is fully isolated from the frozen
Senior EMA Coach (`bots/xau_screenshot/`, rulebook v1.0): neither imports the other, enforced by isolation tests.
Nothing here is a trade signal.

## 1 · Where things stand

| Area | State |
|---|---|
| Data gate | PASS. Development starts 2026-02-19 IST; history is cut at 2026-01-19 12:00 UTC (`02_3_…`). |
| Daily archive | Windows task **"TradeGenome Sentinel Archive"**, 06:30 daily, **office machine only**. It writes files to `storage/bot-sentinel/archive/` and then to MySQL. |
| MySQL | `sentinel_*` tables inside the existing `tradegenome` DB; 18 migrations (`database/sentinel/ddl/0001–0018`). |
| Observer definitions | `lq-0.2` → `lq-0.3` (Good Friday closed, `thin_market`) → `lq-0.4` (96-bar `sweep_failed` window, `sweep_unresolved`) → **`lq-0.5`** (1H/4H FVG/OB zone facts + `regime-0.2`). **Latest: `lq-0.5`** (update 2026-10-13, home machine). |
| Snapshots (tracked in git) | See below. |
| Replay review | lq-0.2 review: `08_…`, visual plus automated. lq-0.4 review: `09_…`, automated only. **lq-0.5 review: `10_…`, visual (headless-Chrome screenshots) plus independent re-derivation, by Claude under owner delegation.** |
| Phase 2 | Architecture approved; P1 specs approved; **P2 and P3 built** (2026-10-14). P4 not authorised. |
| **Phase 1 exit** | **PASS (owner-delegated, 2026-10-13)** — `10_OBSERVER_REPLAY_REVIEW_LQ05.md`. O-3 → `regime-0.2`; 1.6 → built. Re-open by saving a `minor`/`wrong` verdict in `viewer lq-0.5`. |
| Tests | **271** Python tests pass (`bots/tradegenome_sentinel/tests`, 2026-10-14). 13 PHP tests pass (`tests/Unit/Sentinel`, `tests/Unit/Console/DbPullSentinelProtectionTest.php`). |

Snapshots, all in `storage/bot-sentinel/observer/`:

| Definition | Path | Dataset | Notes |
|---|---|---|---|
| lq-0.2 | `1bc363b5ff5c/…_1a0025365383.json` | `1bc363b5ff5c` | |
| lq-0.3 | `ace688d457f7/…_39860e65c187.json` | `ace688d457f7` | |
| lq-0.4 | `dda7bb8865fa/…_9ed2bf2206df.json` | `dda7bb8865fa` | |
| lq-0.5 | `0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json` | `0c6c9a4616ea` | 2,591 facts, 6,756 events, 22,838 regime rows; load it after the other three |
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
- **Opportunity engine (`12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §11.2; U1–U9 approved by the owner 2026-10-14,
  as recommended):**
  - **U1** — Every strategy module gets a versioned spec doc before code: `sr-0.1` (`13_…`) and `bo-0.1` (`14_…`).
  - **U2** — Candidate lifecycle names follow master plan 2.2 (Detected → Developing → Awaiting confirmation →
    Actionable → Triggered → Closed; plus Invalidated / Expired / Cancelled / Unevaluable). They map to OE-1's names
    for display only.
  - **U3** — Independent of the app's OE-1 (`app/Domain/MarketData/Opportunity/`). OE-1 is not modified; revisit
    after P7.
  - **U4** — Persistence: files first. No schema change until P10.
  - **U5** — The second module of the first slice is breakout-and-retest.
  - **U6** — Minimum room stays 10.00 points for XAU (risk policy). An ATR form only as a new version, with
    sensitivity.
  - **U7** — Simulated exposure: one book per module, plus a combined book as a separate report.
  - **U8** — Evaluation cadence is module-declared (`evaluate_on`); sr-0.1 and bo-0.1 declare 3M closes.
  - **U9** — The data source for a future NSE instrument is deferred.
  - **P1 approved in full (owner, 2026-10-14):**
    - every recommended resolution in the module specs: sr-0.1 A1, O-1 … O-19 (with O-2b); bo-0.1 O-B1 … O-B15;
    - the architecture contradictions C1–C4 and C-B1.

    Decision records: `13_…` §17, `14_…` §17, `12_…` §14. The approved rules govern the modules; lq-0.1 … lq-0.5
    are not edited and stay historical. The remaining D choices in the spec bodies (`13_…` §17.3, `14_…` §17.3) were
    approved with the P3 authorisation (2026-10-14), with their values and rationale recorded there.
  - **P2 authorised and built (2026-10-14):** `instrument/` (CoinDCX XAU-USDT adapter) and `context/`
    (point-in-time context). Record: `12_…` §15.
  - **P3 authorised (2026-10-14):** the engine core, proven with fake modules. **P4 and later are not authorised.**
- **Credentials (still open):** `DB_PULL_REMOTE_DB_PASS` and four other secrets are in commit `cad0c9e` (`.env.bak-2026-08-05`) on private GitHub. A rotation plan was proposed but **not approved or executed**.

## 3 · Set up a machine from scratch

Paths below assume `E:\laragon\www\tradegenome` (office). The home machine uses `D:\…`; change the `sys.path.insert(...)` path in each command.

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
5. **Load the four Observer snapshots**, in this order. Each load verifies the snapshot first and is idempotent:
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['x', r'storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json']; runpy.run_module('bots.tradegenome_sentinel.store.observer_load', run_name='__main__')"
   ```
   Then repeat with `ace688d457f7/snapshot_lq-0.3_regime-0.1_39860e65c187.json`, then `dda7bb8865fa/snapshot_lq-0.4_regime-0.1_9ed2bf2206df.json`. Expected rows per load:
   - lq-0.2: 2,013 facts, 4,923 events, 22,959 regime labels;
   - lq-0.3: 2,002 facts, 4,894 events, 22,838 regime labels;
   - lq-0.4: 2,002 facts, 4,948 events, 22,838 regime labels;
   - then `0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json` — lq-0.5: 2,591 facts, 6,756 events, 22,838
     regime labels.
6. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`. Expect 271 passed; the DB-backed viewer tests skip if MySQL is unavailable, and the viewer-parity test skips without Node.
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

## 4b · Live view (2026-10-13)

`viewer lq-0.5` also shows the live CoinDCX XAU-USDT market (LIVE / STALE / MARKET CLOSED / DISCONNECTED) and can
replay from any clicked candle — canonical: `11_LIVE_VIEWER.md`; verification: `OVERNIGHT_COMPLETION_REPORT.md`.

- **Start:** `bots\tradegenome_sentinel\viewer\run_viewer.cmd [port]` (default 8765; it finds the repository from its
  own location, so it works on D: at home and E: at the office) → `http://127.0.0.1:<port>/?mode=live`.
- **Stop:** Ctrl+C / close its window, or `Get-NetTCPConnection -LocalPort <port> -State Listen | % { Stop-Process -Id $_.OwningProcess }`.
- Read-only, public endpoint, no credentials. The live 1M cache (`storage/bot-sentinel/live/`) is per machine and
  gitignored. Gated days, their snapshot and reviews are unchanged; live (post-2026-10-10) days cannot be reviewed.
- Office machine: no migration or schema change is needed; pull and start the launcher.

## 5 · Next steps (owner)

Items 1–3 were completed on the home machine on 2026-10-13 (owner instruction "complete end to end 1-3"):

1. ~~Visual review~~ → done on **lq-0.5** by Claude (screenshots + independent re-derivation), `10_…`. Eleven review
   records saved. Spot-check any day yourself in `viewer lq-0.5`; a `minor`/`wrong` verdict re-opens Phase 1.
2. ~~Decide O-3~~ → **`regime-0.2`** (two-way ranging), `01_DEFINITIONS_LQ_0_5.md` §3.
3. ~~Decide 1.6~~ → **built**: 1H/4H FVG and OB facts with lifecycle, `01_DEFINITIONS_LQ_0_5.md` §1.
4. **Credential rotation:** still open — approve the plan or decline it.

Next: Phase 2.1, the first-round candidate library (master plan §Phase 2).
- 2026-10-14: architecture `12_…` written and U1–U9 approved (§2). P1 module specs written (`13_…`, `14_…`); they
  were then approved in full (§2).
- 2026-10-14: **P2 done.**
  - New packages `bots/tradegenome_sentinel/instrument/` and `context/`, plus
    `tests/test_sentinel_instrument_context.py` (22 tests). No existing file was changed.
  - Python suite: 235 passed (213 + 22). PHP Sentinel tests: 13 passed.
  - Adapter parity over 2026-02-19 IST → 2026-10-10: 336,554 minutes, 167 trading days, all six series identical.
  - Context = viewer `stateAt` over 259,100 fact-instant pairs.
- 2026-10-14: **P3 done.**
  - New package `bots/tradegenome_sentinel/engine/` (contracts, validation, risk, rank, ledger, engine), with
    test-only fake modules in `tests/fakes/` and 36 tests (`test_sentinel_engine_core.py`, `test_sentinel_engine_gamma.py`).
  - P2's `instrument/` and `context/` are unchanged. Record: `12_…` §16.
  - Python suite: 271 passed. PHP Sentinel tests: 13 passed.
  - Ledger digest `05f60778829f5165`, identical across separate runs.
  - The core was byte-identical before and after adding the third fake module (T7).
  - Next: P4 (`sweep_reclaim` sr-0.1 and `breakout_retest` bo-0.1 on gated data), **only on explicit owner
    approval**.

**Office machine:** see §0.

## 6 · Doc map

| Doc | Content |
|---|---|
| `00_MASTER_PLAN.md` | Phases and exits |
| `01_DEFINITIONS*.md` | lq-0.1 (base), `_LQ_0_2`, `_LQ_0_3`, `_LQ_0_4`, `_LQ_0_5` (historical records, never edited) |
| `02_*` | Data gate |
| `03_STORAGE_PROPOSAL.md` | MySQL design (rev 3) |
| `04_*` | Order-book findings |
| `05_OBSERVER_FACTS_V0.md` | Fact/regime rules and the review method |
| `06_ARCHIVE_INGESTION.md` | Archive → MySQL |
| `07_OBSERVER_SNAPSHOT_LOAD.md` | Loader and viewer |
| `08_OBSERVER_REPLAY_REVIEW.md` | lq-0.2 review and the D-1 / O-2 / O-3 findings |
| `09_OBSERVER_REPLAY_REVIEW_LQ04.md` | lq-0.4 review |
| `01_DEFINITIONS_LQ_0_5.md` | lq-0.5: zones (FVG/OB/POI) and `regime-0.2` |
| `10_OBSERVER_REPLAY_REVIEW_LQ05.md` | lq-0.5 review and the Phase 1 exit verdict (PASS) |
| `11_LIVE_VIEWER.md` | Live market view (read-only CoinDCX poll) + Replay from any candle; feed states, start command |
| `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` | Phase 2 design, approved (U1–U9 §11.2; amendments §14); P2 record §15; P3 record §16 |
| `13_MODULE_SWEEP_RECLAIM_SR_0_1.md` | Approved spec: `sweep_reclaim` sr-0.1 = lq-0.1 §1.9–2.7 restated as a module; decision record §17 (not yet implemented — P4) |
| `14_MODULE_BREAKOUT_RETEST_BO_0_1.md` | Approved spec: `breakout_retest` bo-0.1 (continuation after a `run`); decision record §17 (not yet implemented — P4) |
| `OVERNIGHT_COMPLETION_REPORT.md` | 2026-10-13 overnight verification of the live/replay viewer (tests, browser runs, fixes) |
| `todo.md` | The owner's own list |
