---
name: sentinel-owner-decisions
description: "TradeGenome Sentinel (XAU research bot) binding owner rules + this home machine's setup state"
metadata:
  node_type: memory
  type: project
  originSessionId: a9fbeba1-a31e-4b86-8243-fb6aa2440326
  modified: 2026-10-24T07:17:16.013Z
---

Canonical: `docs/archive/AiBot/TradeGenomeSentinel/HANDOVER.md` §2 (the 3 Nov hand-over, archived 6 Dec 2026 as a hand-over; its owner decisions still bind) — re-read it before Sentinel work.

Key rules: sentinel_* tables in the existing `tradegenome` DB (local = root from Laravel .env, no grants, no backup);
db:pull ignores sentinel_*; never touch the Senior EMA Coach; never run the full XAU suite unless owner says "go for
full"; no live orders; no commits/pushes unless asked; never print credentials; definitions are immutable (change =
new version). Credential rotation for secrets in commit cad0c9e is proposed but NOT approved.

**Why:** office-machine memory doesn't travel; the handover doc restates these.
**How to apply:** this machine (home, D:\laragon\www\tradegenome) was set up 2026-10-13: schema 0001–0018 applied,
archive ingested, lq-0.2/0.3/0.4 snapshots loaded (dataset ids 2/3/4). **2026-10-24 owner decision: HOME is the
PRIMARY machine and owns all data; office is secondary, dev only** (HANDOVER §00000) — the daily archive task runs HERE
("TradeGenome Sentinel Archive", 06:00 IST, gold + natgas; .env SENTINEL_ARCHIVE_PRIMARY=1), never at the office. Use sys.path `D:/laragon/www/tradegenome` (handover assumes E:). Laragon PHP 8.3 is
at D:\laragon\bin\php\php-8.3.30-Win32-vs16-x64. lq-0.5 (zones + regime-0.2) built and loaded as dataset id 5; Phase 1 exit PASS under owner delegation (docs 10_). Credential rotation still open. Live viewer: `bots\tradegenome_sentinel\viewer\run_viewer.cmd [port]` (docs 11_, OVERNIGHT_COMPLETION_REPORT.md); live settle rule 20 s.

State 2026-10-15 (pushed 9d35874): P5 CLOSED by owner sign-off; engine is eng-0.2 (C4 conflict code on held stays, 12_ §20); authoritative run p4_fbb36b5102a1 (ledger 232fc39c…, 45 delegated verdicts, all correct); eng-0.1 runs p4_5578c0e3c26b / p4_7450d0eebdb9 are frozen history and cannot be rebuilt from HEAD (recipe in HANDOVER §0 step 4). O-2 = Option A (documented limitation; scratch measurement before P7). P6 NOT authorised. Git ops only when the owner explicitly authorises them; delegated reviews must state plainly what was and was not inspected by eye.
Ops (2026-10-24, home machine): viewers 8766/8768 + both Stage A trackers run under `bots/tradegenome_sentinel/ops/start_sentinel.ps1` (detached supervisor, single-instance guard), registered with owner approval as Task Scheduler task "TradeGenome Sentinel" at logon. Never start them as Claude Code background jobs (the memory reaper kills them). Stop: `stop_sentinel.ps1`. Trackers share one headless Chrome on CDP 9341. Supervisor also runs a feed watch (feed_health.json, feed_alerts.log, msg.exe popup when a feed is stale >5 min in session). 2026-10-24: natural gas archived + in MySQL (`archive natgas`, prefix natgas/); gold archive caught up to 10-23; both now on the daily task here (doc 06 last sections). Owner authorised (2026-10-24) a DAILY AUTO commit+push of data only: run_archive.cmd → ops/backup_data.ps1 (commits storage/bot-* via --only, pushes main; failures logged to logs/backup.log + popup). Code commits/pushes still only when asked. Alerts (doc 34, 2026-10-24): supervisor job `alerts` (bots/tradegenome_sentinel/alerts/), setup alerts = forward-tracker records (tracker now 1M/3M/5M/15M), defaults natgas 15M + gold 5M, one chime, Windows toast + Telegram (SENTINEL_TELEGRAM_TOKEN/CHAT_ID in sentinel .env; `alerts telegram-setup`).
Related: [[bot-docs-location]], [[bot-data-in-git]].
