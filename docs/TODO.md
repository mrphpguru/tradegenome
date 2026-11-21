# TradeGenome — the one to-do list

**The rule (owner, 21 Nov 2026; `docs/SYSTEM_CODING.md` R14):**
- This is the **only** to-do list for the whole product, Laravel and Sentinel.
- Every finding, open question and "decided to do later" is **added** here as a dated line under its item. Earlier
  lines are never rewritten or deleted; they are only ticked `[x]` or marked in progress `[~]`.
- Detail lives in the owning doc; this list points to it.

Other `todo.md` files in `docs/` (AiBot, api-work, smc-engine-clasic, option-structure-engine, strategy-lab) are the
owner's design briefs for those areas, kept as history. New work goes here (item 0d folds them in).

---

## 0 · The one product (21 Nov 2026)

- [x] 0a. ONE_PRODUCT_PLAN.md agreed by the owner, 21 Nov: D-1 … D-6 yes ("No duplicate. Laravel product and all engine workers Python").
- [x] 0b. SC-1 System Coding Standard written: docs/SYSTEM_CODING.md (R1–R15, definition of done). Every change follows it.
- [ ] 0c. `contracts/` folder: the four contracts as JSON Schema (market record, engine fact, strategy, execution), read by PHP and Python tests (SC-1 R3). Start with the market record at C2.
- [ ] 0d. Fold the area `todo.md` files (docs/AiBot/todo.md, docs/AiBot/TradeGenomeSentinel/todo.md, docs/api-work/todo.md, docs/smc-engine-clasic/todo.md, docs/option-structure-engine/todo.md, docs/strategy-lab/todo.md, docs/strategy-lab/strategy-factory/todo.md): open items copied here with their source, each file marked "history; open items moved to docs/TODO.md".
- [ ] 0e. GARBAGE CLEAN (owner 21 Nov, SC-1 R12): inventory with evidence (unused Python, unused PHP classes, dead routes/views, stale branches/worktrees, superseded docs, frozen legacy stores), then delete in tested batches. Findings below as they are found.
  - 21 Nov inventory (tools: vulture for Python, a reference scan for PHP classes and artisan signatures, git, sizes). Both codebases are mostly clean; the garbage is concentrated:
  - [x] G1 (21 Nov, deleting now, evidence: no reference anywhere): `docs/tradegenome.sql` (85 MB phpMyAdmin dump of 20 Jun, includes the users table); `docs/img/morningbrief.png` (byte-identical copy of docs/trader-os/img/morningbrief.png; MB-1 link repointed); PHP never referenced: `Forex/Models/ForexCandle` (the table stays, read by query), `Validation/Enums/RunStatus`, `Validation/Enums/RunKind`, `Execution/Metrics/Enums/CostBasisMethod`, `View/Components/GuestLayout`.
  - [x] G1-SECURITY DONE 21 Nov (owner: "you run force push"): history rewritten without docs/tradegenome.sql and force-pushed (main d59ecc37, exp/ema5-near, both tags); the T40's work copy, live copy and ema5-near worktree moved onto it with working files untouched; old objects pruned (0 commits with the dump anywhere on the T40). OPEN: (a) the home PC: `git fetch origin` then `git reset --soft origin/main`; (b) GitHub keeps the old commits reachable from pull request #1 (refs/pull/1/head, read-only) until GitHub Support purges them; (c) done: the one-time purge script deleted after use (R12).
  - [x] G1-SECURITY 21 Nov: owner said yes. The rewrite is prepared (filter-repo removes only docs/tradegenome.sql) but the force-push to GitHub was refused by the session's permission guard; the OWNER runs `bash bots/tradegenome_sentinel/ops/linux/purge_history.sh` on the T40 (one-time tool: delete it after use, R12) (or allows force-push) — then both checkouts move with `git reset --soft origin/main`, and the home PC the same. GitHub keeps old objects reachable from pull request #1 until GitHub Support purges them.
  - [x] G1-SECURITY (owner decision): the SQL dump stays in git HISTORY (user emails, password hashes as of 20 Jun). Removing it from history needs a history rewrite + force push on main (destructive, both machines re-clone). Recommendation: rewrite once now, while only the owner's two machines hold clones.
  - [ ] G2 artisan commands never mentioned anywhere (one-time tools?): market:backfill-bars, analyst:calibrate, market:symbol-coverage, market:rekey-canonical-keys, market:seed-option-collection-policies, influencer:export-template — confirm each was one-time, then delete.
  - [ ] G3 PHP classes used only by tests (~13, ~800 lines): PcrCalculator, RDistribution, LegacyTradeMigration, PreviousDayOiBaselineService, DatasetPrecondition, NoopPass, FakeDecryptor, ReviewVersionsInPeriod, CountingVisitor, SignalsInPeriod, LegsInPeriod, ScoringHorizon, SupportedInstruments — each: planned (keep, say where) or dead (delete with its test).
  - [ ] G4 Python dead functions (~22, vulture): e.g. zones01.detect_all/lifecycles/zones_at, zones01_stream.visible/known_at_ms, structure_events.provisional_swings, pipeline.fees/entry_zones_day, emabuy.is_rule, news.calendar.forecasts, instrument.calendar/sources/costs contract classes — check each against tests and research, delete the dead.
  - [ ] G5 names from removed features (doc 81 lesson): setups/stage_a_bias.py (bias-0.1, live), setups/stage_a_liquidity.py (lqtaken-0.1, live) → neutral names (R13).
  - [x] G6 done 21 Nov (owner: "yes remove"): P4 candidate + P6 review panels, viewer/candidates.py, viewer/p6review.py, modules/ (sweep_reclaim, breakout_retest, common), the opportunity engine core (engine.py, rank.py, lifecycle.py, ledger.py; contracts.py + risk.py stay for zone setups), 19 research scripts/packages, 23 test files, the P4/P6 data (storage research p4_*/p6_*/oracle/validation, p6-reviews, reviews/candidates) and two P4-only profile fields. Kept: research/zones01 + simulate.py + metrics.py (the zone layer's evidence). Was:
  - [x] G6 research on main: bots/tradegenome_sentinel/research/ (24 items, 1.9 MB, Phase-1 P4/P6 oracle runs) — the gold viewer's P4 candidates and P6 review panels read some of it. Owner: keep those panels (then move research under the library entry) or retire them (then delete all).
  - [x] G7 done 21 Nov (owner): exp/fcr-break, exp/ema5-crude-trail, exp/structure-15m, exp/sweep-shift deleted (branches, GitHub, T40 worktrees; all clean); one line each in doc 81 §7. exp/ema5-near kept (weekly recheck). Was:
  - [x] G7 experiment branches (doc 81: owner chooses live / archive / delete): exp/fcr-break (no edge, 121 trades −29.6R), exp/ema5-crude-trail (no style passes), exp/structure-15m, exp/sweep-shift (archived by owner), exp/ema5-near (weekly recheck, keep).
  - [x] G8 done 21 Nov (owner): bots/xau_screenshot, storage/bot-coach, storage/bot-captures deleted; backup/sync scripts and the isolation test follow. Also deleted: storage stagea_forward (Stage A removed 18 Nov) and fcr_paper (experiment deleted). Was:
  - [x] G8 bots/xau_screenshot (2.1 MB, the frozen Senior EMA Coach; no service runs it; Sentinel's tests import 2 helpers): owner: keep frozen, or move what Sentinel uses and delete the rest.
  - [ ] G9 docs/ root clutter: owner briefs and scratch (error.md, result.md, phase3reply.md, phase4.md, phase4d.md, backfronttest.md, brokerimport.md, optionchaintask.md, expirycockpit.md, Positions.csv, advance.png, calender.png, currentpage.png, kotak.png) → move to docs/archive/ with links fixed (not deleted: they are the owner's words).
  - [x] G1 done 21 Nov: deleted; the Laravel suite gives the SAME result before and after (54 failed / 352 passed, identical failing list), so nothing depended on them.
  - [ ] G10 FOUND 21 Nov (fix-every-error rule): 54 Laravel tests already fail on main, independent of the clean-up (same list before / after). Groups: Lab BacktestWorkspace / VerdictPanel / ForwardTestPanel, MarketData Acquisition (CandleAcquisition, SmartAPI, Onboard, FuturesIdentityRegistrar), Dataset (CandleIngestor, ContinuousFrontMonth), Validation (report, leaderboard, trade inspector, sequential routing), PortfolioCalendar default, MarketOnboardWizard. Also: the work checkout has no .env, so without APP_KEY 408 tests fail at boot — tests should set their own key (phpunit.xml). Fix group by group.
  - 21 Nov LESSON (incident): after the G6 deploy (07:05–07:30 UTC) every chart page threw "renderCandidates is not defined" on each redraw (side panels stopped updating; candles fine). Unit tests do not run the page's render; the design checker does and caught it, but it ran after the deploy. Rule added to SC-1 §2: a page change runs `design/check.py --page <page>` BEFORE it is deployed.
  - [ ] G11 FOUND 21 Nov (GitHub warning at the history push): `storage/bot-sentinel/observer/0c6c9a4616ea/mtf_regime-0.3_struct-0.1_e05527ad0a0e.json` is 50.6 MB, over GitHub's 50 MB recommendation (100 MB is the hard limit). Decide: keep (it is the accepted gold MTF artifact), compress, or rebuild-on-demand instead of committing.
  - Kept on purpose (not garbage): legacy `trades` + migration (Phase 5 plan), frozen `market_candles` (until Phase 5 / doc 13 says drop), PHP engines until C5 (0f).
- [ ] 0g. C1 · THE PRODUCTION SERVER (checked 21 Nov 2026 at the owner's request; Hetzner, 4 GB RAM, 38 GB disk; /var/www/tradegenome; services tradegenome-scheduler (schedule:work), tradegenome-worker (queue:work redis), tradegenome-sidecar (Kotak Neo), tradegenome-sidecar-fyers, MySQL, Redis, nginx, php-fpm). Findings:
  - [x] COLLECTING: instrument_bars to 20 Nov 18:04 UTC (1.37 M rows), quotes to 18:05 (1.43 M), option chains to 18:00 (770 k captures, 94.6 M strike rows) = Friday's MCX close. The "collection stopped since Sep" note was about the T40 / home PC copy, not the server.
  - [ ] S1 DISK 95 % (2 GB free): MySQL 24 GB (option_chain_strikes 94.6 M rows and growing), laravel.log 908 MB never rotated, other sites on the box (globetraderNew 2.6 GB …). Disk full = MySQL stops = collection stops.
  - [ ] S2 MEMORY: no swap; the scheduler was killed by the OOM killer 39 times (restarted each time; last 20 Nov 19:38 UTC); MySQL 831 MB.
  - [ ] S3 ERRORS per day (19–20 Nov): Kotak sidecar quotes HTTP 502 "Please set the Neo symbol max value" ×5,304; SmartAPI HTTP 403 marketData ×1,524 + login ×30; provider fallback ×5,626; no provider could serve ×2,226; canonical bar conflict refused ×2,040; market:snapshot-commentary fails ×104 ("No market context is bound"); MySQL deadlocks ×38.
  - [ ] S4 CODE: the server runs c68be273 (16 Aug 2026), three months behind main, with 4 uncommitted local changes. Since the 21 Nov history rewrite a plain `git pull` there will fail: deploy = fetch + move to origin/main after keeping the local changes.
  - [ ] S5 the T40's db:pull from the server is switched off (DB_PULL_SCHEDULE_ENABLED=false); its SSH key path in .env is the home PC's (C:/Users/DELL/...), the password works.
  - PRODUCTION SERVER WORK (owner 21 Nov: "add those in to do for production server work"), each needs the owner's go on the server:
    - [x] P1 laravel.log → daily files, 14 kept (frees ~0.9 GB now) — S1 · DONE 21 Nov 08:24 UTC: .env LOG_STACK=daily + LOG_DAILY_DAYS=14 (backup /root/tradegenome.env.bak-20261121); the 908 MB log kept as storage/logs/laravel-until-2026-11-21.log.gz (20 MB); worker + scheduler restarted; disk 95 % → 93 % (2.9 GB free). Check Monday that laravel-YYYY-MM-DD.log files appear.
    - [ ] P2 swap file — S2 (the OOM restarts). 21 Nov: 1 GB for now (2 GB after R6 frees space); refused by the session's permission guard (system files on production) — the owner runs it or allows it:
      `fallocate -l 1G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile && echo '/swapfile none swap sw 0 0' >> /etc/fstab && echo vm.swappiness=10 > /etc/sysctl.d/99-tradegenome-swap.conf && sysctl -p /etc/sysctl.d/99-tradegenome-swap.conf`
    - [x] P3 binary logs kept 3 days instead of ~28 (frees ~2.2 GB) — S1 · 21 Nov: the purge was refused by the session's permission guard (destructive on production); needs the owner to run it or allow it: `mysql -e "SET PERSIST binlog_expire_logs_seconds = 259200; PURGE BINARY LOGS BEFORE NOW() - INTERVAL 3 DAY;"`
      - 21 Nov, run on the owner's word: binlog_expire_logs_seconds = 259200 (3 days, persisted); PURGE removed 2 files only (28 → 26, 2.3 GB left, disk 92 %, 3.1 GB free). CORRECTION: binlogs are 100 MB files, ~8 a day (~800 MB/day, mostly option-chain inserts), so the 28 files were ~3 days, not ~28, and the estimated 2.2 GB saving was wrong.
      - [x] P3b DONE 21 Nov (owner: yes): binlog_expire_logs_seconds = 86400 (1 day, persisted), purged to 7 files / 558 MB; disk 92 % → 87 % (4.8 GB free). Later: off once R3–R5 hold. Was: OWNER CHOICE: keep 1 day (frees ~1.5 GB now, no restart; recommended until the T40 archive + backup hold) or turn binary logging off (frees ~2.3 GB + ~800 MB/day of disk writes; MySQL restart; first confirm no replica uses them).
    - [ ] P4 logrotate limits for /var/log (584 MB) — S1
    - [ ] P5 Kotak quotes "Please set the Neo symbol max value" ×5,304/day: the batch is larger than Neo allows — S3
    - [ ] P6 SmartAPI HTTP 403 (marketData ×1,524, login ×30): key, IP allowlist or expiry — S3
    - [ ] P7 market:snapshot-commentary fails ×104/day ("No market context is bound") — S3
    - [ ] P8 provider fallbacks / "no provider could serve" / bar conflicts refused / deadlocks: investigate after P5–P6 — S3
    - [ ] P9 deploy current main safely (keep the 4 local changes; the history was rewritten 21 Nov, so fetch + move, not pull; migrations; restart services) — S4
    - [ ] P11 SECURITY FOUND 21 Nov: root SSH accepts passwords from the internet — 59,794 failed password attempts in the current auth.log, btmp 106 MB. After R1 (keys for the T40 and the PCs): password login off, root key-only, fail2ban.
    - [ ] P10 the other sites on the same disk (globetraderNew 2.6 GB, -v1, marketplace): owner: keep or move — S1
  - [ ] ARCHIVE + RETENTION PLAN (owner 21 Nov: all data on the T40, the server keeps a short window, space never runs out): docs/api-work/15_SERVER_TO_T40_ARCHIVE_PLAN.md. Steps R0 space now → R1 secure access (SSH key + read-only MySQL user) → R2 bars / quotes / health events incremental (a full reload would wipe the T40's history once the server trims) → R3 catch-up (~7–11 weeks, ~50 M strike rows) + 15-minute sync → R4 nightly rows + checksum confirmation per table per day → R5 backup of the archive (SSD + home PC) → R6 retention (strikes partitioned; only confirmed days dropped) → R7 alerts. OWNER DECISIONS A-1 windows (30 days strikes / 60 the rest), A-2 15 min, A-3 SSD backup, A-4 binlogs 3 days, A-5 server pages show the window only.
    - [x] 21 Nov: owner agreed A-1 … A-5 and said "complete the job end to end as decided".
    - [x] R0 space: laravel.log daily ×14 (+0.9 GB), binlogs 1 day (+1.7 GB; 3 days freed nothing — ~800 MB/day), 1 GB swap + swappiness 10, journald ≤150 MB. Disk 95 % → 90 % with the swap (4.0 GB free).
    - [x] R1 access: server user tgsync (key only, no sudo), MySQL tg_archive (SELECT) and tg_retention (SELECT + DELETE on the 9 window tables), passwords only in /home/tgsync/.my.cnf; the T40 key ~/.ssh/tg_archive_ed25519; .env DB_ARCHIVE_SSH_USER / DB_ARCHIVE_SSH_KEY. No replica uses the server's binlogs.
    - [x] R2 the worker bots/tradegenome_sentinel/archive/server_sync.py (+ migration market_sync_runs, market_archive_days; 12 tests). Not db:pull: db:pull drops and reloads every non-ignored table, which would overwrite the T40's own data (account ledger …).
    - [~] R3 catch-up started 21 Nov ~08:50 UTC (identity + captures done; strikes ~1.1 M rows / 10 min, ~50 M to go, done ~17:00 UTC); timer every 15 min enabled.
    - [~] R4 proof: works (captures 15 Sep, 19, 20 Nov identical); after the catch-up: verify ALL history, then nightly 7 days at 00:20 IST.
    - [x] R5 backup: the existing nightly full dump reaches the OptiPlex (05:15). [ ] SSD later, hands-on (erases its old Windows).
    - [ ] R6 purge: built (two keys, re-count, children first); switch on DB_ARCHIVE_PURGE=1 once every old day is confirmed. [ ] R6b one-time shrink on a closed-market weekend: small tables first, then strikes (needs ~3.5 GB free).
    - [~] R7 health on Telegram (disk ≥80/90 %, copy failures, lag > 1 h, days unconfirmed 3 days): runs after every sync and nightly.
  - [ ] S7 FOUND 21 Nov (owner asked "is the OptiPlex syncing?"): only the OFFICE PC (officedesk, DESKTOP-4M3H02I) pulls from the server, and only while it is on (~5 runs in 3 days). The OptiPlex (homedesk) has a Schedule Runner task but no pull reached the server in 14 days; the T40 never pulls. Plan: the T40 pulls directly every 15 min (doc 15 R1–R3); the office PC's and OptiPlex's server pulls stop after that; the PCs get data from the T40 (the nightly backup already reaches the OptiPlex at 05:15).
  - [ ] S6 DECISION (ONE_PRODUCT_PLAN C1): where the product runs — the server (public, 4 GB) and the T40 (Sentinel, 16 GB) — and how data flows between them.
- [ ] 0f. Engine convergence (ONE_PRODUCT_PLAN C5, SC-1 R2): PHP engines (Price Structure Engine, MD-3 OI engine, acquisition jobs) move to Python only after a proven-identical comparison; then the PHP copy is removed. No new PHP engine code from 21 Nov.

---

## Carried over from the agreed list of 20 Nov 2026 (unchanged; history kept)

Owner 20 Nov 2026: "We will do the above to do list. Please remember as need to complete." The app design (doc 83) is
done; these are still open, in the agreed order:

1. ✓ Strategies page phone overflow fixed 20 Nov (DS3 F23). Then the clearer alert wording:
   "Small gap: 0.97, the rule needs more than 1.00" and a "Next: …" line in every step's text (cards are done, the
   text bodies are not).
2. Two wallets on the chart: the viewer still draws one position per market.
3. After the 25 Nov shadow report: coach C4 (Telegram READY carries size, verdict, Took / Left), then C2 (Take / Skip
   sheet, skip reasons, SL-within-2-min guard, after-trade review), then C3 (personal cohorts in SELF, weekly coach).
   Doc 79 §8.
   - 21 Nov: the Sweep / shift research is closed — its branch was deleted by the owner (doc 81 §7); remove it from this line.
4. When the owner chooses: doc 80 Sweep / shift research, reduce-half from Telegram (not built), MCX/NSE collection
   (stopped since Sep; where to run).
5. Account extras: open P&L, a combined INR total, an export.

Also pending:
- 23 Nov: the near-miss weekly recheck.
- 25 Nov: the shadow report, plus the owner's soft / hard decision.
- Crude EMA5: judged at 30 trades.
- Design system DS-1 (docs/DESIGN_SYSTEM.md, approved 20 Nov): DS0 tokens ✓ done 20 Nov (commit 15e10d26) → DS1 gallery ✓ approved 20 Nov ("simplicity is best") → DS2 checks ✓ approved 20 Nov → DS3 in progress. Owner: "fix all findings or keep track": every finding is a row in docs/DESIGN_SYSTEM.md §14 (F1–F18); F8 done 20 Nov: phone chart sheet (sheet.js, mockup 91; never moves by itself, peek line lights). F9/F35 done 20 Nov (one bar where it fits, panel on/off everywhere, bias strip opens the panel). Open (tracker §14): F10–F12 colours (DS5), F15 home pages, F16 Laravel, F18/F22 checker, F26/F27 raw colours in scripts, F34 slow dashboard, F36–F44 mockup 90 v2 items; then DS4 multi-chart, DS5 accessibility; owner approves each step. [[feedback-design-system]]
- Chart page: doc 90 screen and layout rule (multi-chart panes, design for space not device), owner said yes on 20 Nov. Next: a resizable mockup with the 1/2/4/6/8 layout picker, then L1 fluid page → L2 panes 1/2/4 → L3 links and saved layouts (Wall) → L4 6/8. Keep from mockup v2: coach chip, news chip, OHLC legend, countdown, position strip, market list, layer chips, watermark, focus. [[feedback-design-for-space-not-device]]

## Design track: the agreed order (owner 20 Nov: "never forget the list; tick once done")
Detail per item: docs/DESIGN_SYSTEM.md §14 (F-numbers). Tick here AND in §14 when done.
- [x] 1. F27 / F26 colours written into the chart scripts (~150) and the bottom app bar → tokens — done 20 Nov (palette.js; also F45 doc page, F46 not-found page)
- [x] 2. F34 slow first dashboard (~4 s) and Today (2.3 s) — done 20 Nov: cause = T40 memory (F48, item 6b); home keeps Laravel warm; now 0.83 s / 0.48 s. Also F47 Size pop-up fixed
- [x] 3. F15 Rules, Your decisions, Alerts onto the shared parts — done 20 Nov (tg-prose, tg-switch, tg-stats, tg-tabs, tg-sheet)
- [x] 4. F16 Laravel login pages onto the tokens — done 20 Nov (tg-journal.css generated from tokens; before/after compared)
- [x] 4b. F49 market terminal pages on the tokens, OI terminal no longer 1,498 px wide — done 20 Nov
- [x] 5. DS5 contrast — done 20 Nov (owner: the recommendation 1–6 B, 7 A; on-accent token; 0 contrast faults on any page; baseline 1211 → 4)
- [x] 5b. F50 chart at 2560 — measured 20 Nov: draw fine (31 ms); headless screenshot not user-facing; per-second full-layer redraw for the P&L tag → fix inside item 7 (multi-chart)
- [x] 6. Checker signs in + opens fold-outs / pop-ups — done 20 Nov (F18, F22; found F51 slow Laravel pages, F52 fixed, F49 terminal 1498 px wide)
- [ ] 6d. LATER (owner 20 Nov: keep the HDD for now, track it): MySQL to the SSD (erases the old Windows) and the 1 GB MySQL cache after 6b
- [x] 6c. F51 slow Laravel pages — done 20 Nov (owner chose MySQL option A; lock writes removed; captures index; counts cached): market data 12.6 → 0.34 s, Markets 5.7 → 0.21 s. Still for the owner: C = MySQL on the SSD (erases old Windows), B = 1 GB MySQL cache with F48
- [ ] 6b. F48 T40 memory + F53 viewer stalls (doc 92). History, newest last (append-only):
  - 20 Nov (original): owner chose A (builds in a worker process) THEN C (replay layers on request); doc 92 §4. Step 0 done (timings at /api/live/build, switch interval 1 ms; gold rebuild ~12 s: facts 4.7, mtf 1.9, zones 5.4 full each time). Step 1 measured: zone reuse never hits (build runs once per new completed minute; ~20 s CPU/min on gold: facts 5–13, mtf 2–11, zones 5–9 incl setups 2.5–4.5) — removed. Next then: worker process (fixes stalls) → incremental facts/zones with verification → measure → C.
  - 20 Nov evening: owner: micro workers, MEMORY FIRST (NIFTY/BANK NIFTY planned), accuracy must not change. Measured crude ~1 GB objects: 2/3 is REPLAY (raw 231, bias layer 328, replay bars 91 MB) → order changed (doc 92 §5): A1 recorded answers (viewer/answers.py) → step 2 saved past days → step 3 live worker → step 4 shared price values.
  - [x] 20 Nov 22:30 UTC, step 2 DONE (ecc0b1ef): all six markets on saved past days (viewer/replay_store.py worker; switch = viewer/saved_markets.json; TG_REPLAY_MEMORY=1 = back); every day identical (cl 185, natgas 173, xag 247, eth 261, btc 261, xau 226 via `answers saved-vs-viewer`); live consistency 0. Memory MB: cl 1606→987, natgas 1574→1055, xag 2025→1196, eth 1897→1036, btc 1965→1048, xau 3058→1224; six viewers 12.1 → 6.5 GB, 7.6 GB available.
  - Lesson 20 Nov: never run an extra full-market process on the T40 (HDD swap crawls); BTC/ETH were paused 18:00–20:37 UTC 20 Nov for that (promised 1 h).
  - [x] 21 Nov, step 3a DEPLOYED (23dd2ea7): state → viewer/state.py (route edits no longer rebuild saved sets; 1,353 days identical after the one rebuild), gc_watch (timed collections, freeze after start-up + first live build). Two stale tests fixed (EMA colour token; P3 freeze test checks edits only).
  - 21 Nov finding: stalls UNCHANGED (median 35–45 ms, p99 ~1–1.75 s; collector 0.15–0.6 s/min is only part; the rest = live builds 20–30 s CPU/min/market). Six viewers settled 7.6 GB (gold ~1,850 MB). CPU now the limit (~2.5 of 4 cores; NIFTY+BANKNIFTY ~+0.8).
  - 21 Nov: owner asked for the industry standard instead of the A/B choice → continues as 6e.
- [ ] 6e. INDUSTRY-STANDARD LIVE PIPELINE (owner 21 Nov: "what is industry standard", forget savings; add all points + the choice). Target = all six parts, each proven by recorded answers before going live:
  - [ ] 1 Feed: one feed handler per market/venue, separate from consumers (now inside each viewer). OWNER DISCUSSING FIRST (21 Nov). Findings 21 Nov (standard vs ours):
    - [ ] F1 feed = its own process per venue (now inside each viewer; a viewer restart/deploy stops that market's feed, refilled after) — BIG
    - [ ] F2 streaming first (WebSocket every trade), REST only to repair gaps + cross-check (now REST poll every 10 s, minute final 20 s after close; stream display-only) — BIG
    - [ ] F3 one connection per venue shared by all consumers (publish/subscribe) (now: alerts read recording files + HTTP to viewers, archive downloads again) — MEDIUM
    - [ ] F4 one standard record shape for every venue (instrument, time, OHLC, volume, venue, received-at, provisional/final) + venue interface (now CoinDCX-shaped; Kotak data in Laravel MySQL another shape) — MEDIUM, REQUIRED before NIFTY/BANK NIFTY in Sentinel
    - [x] F5 append-only replayable recording — already ours (arrival times, revisions, zone layer replays it)
    - [~] F6 gap detection + repair + daily reconciliation — mostly ours (hole refill, daily archive, conflict counts)
    - [~] F7 health: heartbeat, staleness, alarms — ours (feed watch, Telegram); MISSING: exchange-time → our-time delay measured
    - [ ] F8 second source / failover per instrument — optional for now
    - Proposed order (no code until owner agrees): F1 feed process per venue → F4 standard record + venue interface (CoinDCX first, then Kotak/Angel) → F2 stream first (final value stays CoinDCX's candle, accuracy unchanged) → F7 delay measured.
    - OPEN QUESTION to owner (21 Nov): NIFTY/BANK NIFTY into Sentinel (charts, facts, alerts like the other markets) or stay on the Laravel side? Decides F4's design.
    - 21 Nov ANSWER (owner): one combined product. Laravel keeps the feed pulling + brokers (Fyers, Kotak, Angel One…) = the one market-data platform; Sentinel = the engine for EVERY market; a user can see a BANK NIFTY chart the Sentinel way; a trader can trade any market; be ready to switch (crypto ban → NIFTY).
    - 21 Nov PLAN written: docs/api-work/14_ONE_FEED_PLATFORM.md (no code). Standard record (bar/quote/tick keyed by instruments.id, provisional/final, revisions) + feed handler per venue + Redis streams bus + instrument_bars one store + identity/calendar + Sentinel engine reader + joined health. Phases P0 agree → P1 contract+identity (CoinDCX markets as instruments) → P2 CoinDCX feed handler out of viewers → P3 one store (proven identical) → P4 NSE/MCX live again (Laravel scheduler stopped since Sep) → P5 Sentinel on NIFTY/BANK NIFTY → P6 switch drill.
    - [ ] 21 Nov OWNER DECISIONS OPEN (doc 14 §7): D1 bus = Redis streams? D2 store = instrument_bars (raises 6d SSD priority)? D3 NIFTY chart = index + front future beside it? D4 NSE live = Kotak, history = SmartAPI/Fyers? D5 order P1→P2 first?
    - Finding 21 Nov: strategies' edges do NOT transfer between markets; switching = data + charts + descriptive alerts ready at once, strategies researched per market (doc 81/76).
- [ ] 6f. ONE PRODUCT (owner 21 Nov: "plan a combined project, not this project and that project"). Plan: docs/ONE_PRODUCT_PLAN.md (no code). Laravel = product shell + system of record (users, journal, executions, analytics, account, strategy registry, market-data platform); Sentinel = the Python engine service already foreseen in SYSTEM_ARCHITECTURE (market engines, charts, strategy evaluation backtest/paper/live, alerts/Telegram/broker actions). One owner per concept; four contracts (standard market record, engine fact contract = docs/engine-platform, strategy id+version, execution). Overlaps found O1–O8: two data worlds, two structure engines (PHP Price Structure vs Python lq/struct/zone), two chart stacks, two strategy systems, two session catalogs, two homes, two coaches, Sentinel single-owner.
  - Road: [ ] C0 agree + decisions → [ ] C1 run Laravel scheduler/queue on T40 (NSE/MCX collection stopped since Sep/Oct) → [ ] C2 one feed (= 6e / doc 14 P1–P3) → [ ] C3 one identity + calendar → [ ] C4 NIFTY/BANK NIFTY in the engine → [ ] C5 one engine per concept (PHP vs Python fact comparison) → [ ] C6 one strategy life → [ ] C7 one app (Decision Spine home) → [ ] C8 multi-user.
  - [x] OWNER DECISIONS (21 Nov) — AGREED by the owner the same day ("Yes I agree", see 0a): D-1 principle (Laravel shell/record, Python engines) · D-2 one name (TradeGenome; Sentinel = engine service) · D-3 = doc 14 D1–D5 · D-4 canonical structure engine decided on evidence at C5 · D-5 Sentinel chart for every instrument, price terminal retired after parity · D-6 order C1→C2→C3→C4 then C5–C7.
  - [ ] 2 Compute bar-by-bar: every rule updates on each new bar, full recompute only as a periodic check (now facts/zones/entry zones rebuild all history each minute; only bias layer is bar-by-bar).
  - [ ] 3 Separate compute worker process; web servers thin, never wait (now one process: the stalls).
  - [~] 4 Results store: past days on disk = DONE (step 2); live results still in viewer memory.
  - [ ] 5 Push to browser (WebSocket / server events) instead of 5 s polling.
  - [~] 6 Checks: recorded answers + saved-vs-viewer = DONE for past days; bias layer self-checks; extend to every live rule.
  - THE CHOICE (asked 21 Nov, answered by the standard): not either/or. Order = 2 bar-by-bar → 3+4 worker + results store → 5 push. Feed (1) discussed first at owner's request.
- [~] 7. DS4 multi-chart — L2 built 20 Nov: /s/multi (layouts 1/2v/2h/3/4/6/8 by space, pane mode ?pane=1, market+tf per pane, ⊞ Charts button). Next L3: links (crosshair/time sync, market groups), named saved layouts + Wall, P&L tag own layer (F50)
- [ ] 8. Mockup 90 v2 items F36–F44: coach chip, news chip, OHLC legend, candle countdown, your trade in the top bar, market list with genome, layer chips, watermark, focus mode
- [ ] 9. Then the earlier list above (alert wording, two wallets on chart, coach C4/C2/C3 after 25 Nov, account extras, …)
