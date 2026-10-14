# Overnight completion report — Sentinel live view + replay (2026-10-13)

Machine: home, repository `D:\laragon\www\tradegenome`, venv `bots\.venv` (Python 3.14.8), Node 24.18, Chrome
(headless) for browser tests. Times below are UTC unless marked IST. **Verified** = run and observed in this session.

## 0 · Morning start

**A verified viewer is already running:** http://127.0.0.1:8766/?mode=live — PID 16488, started 22:55 IST
2026-10-13, hidden window, launched with `run_viewer.cmd 8766`; log `storage\bot-sentinel\live\viewer-8766.log`.
It was started detached from the Claude session, but a reboot or sign-out stops it. If the page does not load:

```
D:\laragon\www\tradegenome\bots\tradegenome_sentinel\viewer\run_viewer.cmd 8766
```

wait ~40 s, then open http://127.0.0.1:8766/?mode=live. (Port **8765** is occupied by an older viewer started at
21:16 IST that this work did not create; it was left running. It serves the pre-live code. Stop it only if you want
8765 back: `Get-NetTCPConnection -LocalPort 8765 -State Listen | % { Stop-Process -Id $_.OwningProcess }`.)

How to use: `11_LIVE_VIEWER.md` §1–§4 (click a candle → **Replay from here**; **Return to Live**; feed states).

## 1 · Git

| | |
|---|---|
| Branch | `main` |
| Start HEAD | `3f2fdb2` (Hand over Sentinel work to the home machine) |
| End HEAD | `3f2fdb2` — **nothing committed or pushed** |
| Working tree | All Sentinel work of 2026-10-13 is uncommitted (13 modified, new files listed in §2). `storage/bot-coach/auto_state.json` is modified by the Coach's own auto job (`coach/auto.py`, last write 22:45 IST) — not by this work. |

## 2 · Files changed tonight and why

Tonight's work started from the live viewer built earlier on 2026-10-13 (lq-0.5, zones, regime-0.2 and the first live
version are described in `01_DEFINITIONS_LQ_0_5.md`, `10_…`, `11_…`). Changes made overnight:

| File | Change | Why |
|---|---|---|
| `bots/tradegenome_sentinel/live/feed.py` | **Settle rule**: a closed minute is stored only ≥ 20 s after its close; younger minutes are provisional (`pending`). Cache loading takes each minute's first *settled* observation. | **Defect found in the live smoke test:** CoinDCX revised 6 closed minutes within ~10 s of their close (volume, close, low). The feed had stored the premature copies as final. After the fix: 0 revisions over the observed period. |
| `bots/tradegenome_sentinel/live/source.py` | `provisional_bars` replaces `forming_bar`: one faded candle per bucket touched by a provisional minute; the live view returns `forming` + `settling`. | Display of the settle rule without dropping or completing any bucket early. |
| `bots/tradegenome_sentinel/viewer/static/app.js` | (a) `loadDay` keeps the current view when a day fails to load (it used to leave Live first); (b) stepping past the end/start of the data returns to the current day with a message (it used to leave an empty day loaded); (c) Live polls never overlap; (d) a non-LIVE feed turns the clock pill red ("Live view · feed STALE/…"); an unreachable server shows DISCONNECTED (was "FEED ?"); (e) the calendar shows the current month in Live; (f) settling candles drawn faded and refused for replay. | Defects found by code review and the browser runs; (d) prevents a stale feed from being mistaken for live. |
| `bots/tradegenome_sentinel/viewer/static/index.html` | Red style for a degraded clock pill. | (d) above. |
| `bots/tradegenome_sentinel/viewer/static/replay.js` | Refusal message also covers settling candles. | Accuracy. |
| `bots/tradegenome_sentinel/viewer/run_viewer.cmd` (new) | Launcher; derives the repository path from its own location; optional port. | Reliable morning start on either machine. |
| `bots/tradegenome_sentinel/tests/test_sentinel_live.py` | +3 tests (settle rule, settled-first cache, provisional candles across buckets); 2 existing fixtures moved past the settle window (assertions unchanged); helper unpacking updated for the 4-tuple. | Cover the fix; no assertion weakened. |
| `docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md`, `HANDOVER.md`, this report | Verified commands, statuses, stop/restart, recovery. | Morning startup. |

Unchanged: lq-0.2…0.5 definitions and builders, snapshots, MySQL rows, review records, Coach.

## 3 · Tests (final run, after the last edit)

| Command | Result |
|---|---|
| `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider` | **213 passed** (187 pre-live + 26 live) |
| `php artisan test tests/Unit/Sentinel tests/Unit/Console/DbPullSentinelProtectionTest.php` (Laragon PHP 8.3.30) | **13 passed** (93 assertions) |
| Node: `replay.js` clock + existing `stateAt` = Python model (inside the pytest run) | passed |
| Rebuild of every definition from code (`observer.snapshot()`) | lq-0.2 `1a0025365383` · lq-0.3 `39860e65c187` · lq-0.4 `9ed2bf2206df` · lq-0.5 `dcd2bbfc5e78` — **all identical** to the stored snapshots |
| sha256 of all 37 review records + snapshot files, before vs after | **identical** (32 review files present, none added or changed) |
| `git diff -- bots/xau_screenshot storage/bot-backtest` | **0 lines** (Coach code, rulebook, engine, caches untouched) |

The full XAU/Coach suite was not run (owner rule: only on "go for full").

## 4 · Live smoke test (real public data, read-only)

- Feed: `LIVE`; latest observed completed candle **2026-10-13 17:38 UTC (23:08 IST), closed 17:39**; forming 17:40;
  last successful poll 17:40:09; facts as of 17:39. Polled every 10 s; responses 0.4–1.4 s, including during facts
  rebuilds.
- Latest completed candle advanced minute by minute over a 3-minute watch and a 75-second browser watch.
- Consistency: live facts vs the gated lq-0.5 snapshot up to 2026-10-10 11:44 → **0 differing facts**. The earlier 468
  were all 4H facts, caused by leaving closure-window minutes out of the merge (fixed before tonight, with a test).
- After the settle fix: revisions 0, fact revisions 0, missing open-market minutes 0, source conflicts 0.

## 5 · Browser scenarios (headless Chrome, real mouse events; 0 JS exceptions, 0 failed requests)

Live viewer (port 8766) — **22/22 passed**:
- Live: mode + feed state shown; **3M / 5M / 15M / 1H / 4H** each populated, candles aligned to their grid,
  unfinished candle separate and after the last completed one, nothing after the clock.
- The latest completed candle advanced while watching (75 s).
- Save review in Live: not clickable, reason shown, the page guard refuses a programmatic click; no file written.
- Click a 15M candle → **Replay from here** → clock at that candle's close, newest visible candle = clock, no fact
  before its confirmation, no early fact in the table.
- ◀ candle ×2 (−30 min), candle ▶ ×3 (+45 min), ◀ 3M (on the 3M grid), Play then Pause (advances, then stops),
  slider (sets the clock) — no leakage after each.
- ◀ candle at 00:00 crosses into the previous day (live data).
- **Return to Live** resumes at the latest close.
- Gated 2026-04-16: opens in replay at the end of the day (unchanged default), replay from a 1H candle, candle ▶ ×6
  follows the real 1H closes (the daily break has no bar) across midnight into 2026-04-17 on gated data; Save review
  still enabled for gated days.
- No review file written during the run.

Feed forced unreachable (temporary viewer on port 8768, stopped afterwards) — **4/4 passed**:
- Status `DISCONNECTED` with the real error, never LIVE; clock pill red.
- Gated replay works; stepping across midnight works; today's cached live day replays, and stepping past the data
  keeps the clock with a message.

Two checks failed on the first browser run because the *checks* were mis-specified (the Live save button is
deliberately unclickable; six 1H steps skip the daily-break hour). The checks were corrected to test the real
behaviour more strictly; no product change was needed for them.

## 6 · Acceptance criteria

| # | Criterion | Status |
|---|---|---|
| 1 | lq-0.5 viewer starts | ✅ verified (launcher, port 8766) |
| 2 | Live shows real CoinDCX XAU-USDT candles + accurate freshness | ✅ verified |
| 3 | Latest completed candle advances | ✅ verified |
| 4 | All timeframes render | ✅ verified (5/5) |
| 5 | Select a completed candle → Replay from here | ✅ verified (live day and gated day) |
| 6 | Replay respects the timestamp, no future leakage | ✅ verified (tests + browser checks after every step) |
| 7 | Return to Live resumes the latest data | ✅ verified |
| 8 | Existing replay, reviews, snapshots, Coach unchanged | ✅ verified (hashes, rebuilds, 0-line Coach diff, gated browser run) |
| 9 | Relevant tests pass | ✅ 213 Python + 13 PHP + browser 26/26 |
| 10 | Startup instructions correct for this machine | ✅ launcher verified by starting the running instance |

## 7 · Open items, risks, assumptions

- **Not verified overnight:** behaviour through the daily break / weekend closure in real time (covered by fixtures
  and the MARKET_CLOSED rule, not observed live). The running viewer will pass the 21:00–22:00 UTC break tonight; check
  its status in the morning.
- The settle window (20 s) is chosen from 6 observed revisions (all within ~11 s). If CoinDCX ever revises later,
  the revision counter will show it; the value can be raised.
- Live facts lag the newest candle by about one build (~1 min).
- The viewer on 8765 (not created by this work) runs older code; its page has no Live mode.
- Days after 2026-10-10 are ungated observation data and cannot be reviewed — by design.
- Still open from before: credential rotation (owner decision). Nothing here touched it.

## 8 · Confirmations

- No orders were placed, modified or cancelled; only the public CoinDCX candle endpoint was read. No credentials used.
- No Senior EMA Coach file, rulebook, engine or cache was changed.
- No existing review record or snapshot was overwritten or deleted (hash-verified); no review was written tonight.
- No database operation other than reads (the live view only reads MySQL).
- No archive scheduler was created on this machine.
- Nothing was committed or pushed.
