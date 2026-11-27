---
name: sentinel-open-items-2026-10-24
description: "Where the Sentinel work stood at 2026-10-25 evening (alerts, CoinDCX sync, positions + LTP P&L, layout, Nginx; all pushed at ef3baf0) and the open owner items"
metadata:
  node_type: memory
  type: project
  originSessionId: 92a2404b-3881-4e1f-8e5d-d1bd6537db13
  modified: 2026-10-27T03:30:25.044Z
---

State at 2026-10-24 ~16:10 UTC (home = primary machine). Everything is committed and pushed; last code commit is
76784bd. Only the alert loop's state.json files change continuously, and the 06:00 backup commits them.

Running outside Claude Code:
- Task Scheduler "TradeGenome Sentinel" (supervisor): viewers 8766 / 8768, 2 Stage A trackers, the `alerts` job and
  the feed watch.
- "TradeGenome Sentinel Archive": 06:00 IST, archives gold + natgas, then a data commit + push.

Restart pattern: kill the job's python process; the supervisor restarts it within 30 s. Gold takes about 3 min, and
live facts take a few more minutes. Static page files (app.js / index.html) are served from disk, so a browser
refresh is enough. server.py or alerts/*.py changes need the process restarted.

**Alert system (doc 34_ALERTS.md) — the plan's phases 1–3 are all built:**
- **Kinds:** setup (natgas 15M, gold 5M); price / zone (user set); open trade (journal open trades: near / at stop
  and target, P&L amounts — 24/7); key level (untouched PDH / PDL, EQ, 4H; once per level; near = gold 2.00, natgas
  0.010; same-price levels merged; market hours only; via the viewer's GET /api/alerts/levels); health.
- **Management:** edit, pause one, pause pushes 30 min / 2 h, Windows / Telegram switches, send test, right-click
  on the chart.
- **"show":** marks in place (yellow candle, 🔔, dashed time line, price line). Notification links use
  ?mode=live&show=.
- **Owner preference:** keep alerts SIMPLE and low-noise. They rejected taken / swept / run alerts ("just want alert
  before event occur").

**Why:** the owner restarts PowerShell often; this is the pick-up list. See [[sentinel-owner-decisions]].

**How to apply — open items (ask before acting):**
- Not yet verified live:
  - the first real setup / key-level alerts after market open, Mon 03:30 IST;
  - the in-session "show" (yellow candle);
  - so far only weekend off-session marks were seen.
- Owner test alerts on natgas: 5 price alerts. 3.068 "every time" keeps firing. "Market hours only" is UNTICKED on
  natgas, so they fire on weekends. Suggest tidying.
- Real trades #70–73 had no stop / target, so only P&L alerts can apply (P&L amounts are off). The owner should
  fill stop / target in the ticket.
- Owner should delete Downloads\ref1.png (it shows the Telegram bot token), and optionally /revoke the token and
  update SENTINEL_TELEGRAM_TOKEN.
- Office machine: disable its old "TradeGenome Sentinel Archive" task; pull only (HANDOVER).
- Live rebuild memory (~440 MB gold / ~300 MB natgas) needs an incremental live builder (deferred).
- **CoinDCX account sync (doc 36): P0–P2 DONE 2026-10-24 (committed 6f041f2).** Supervisor job account-sync (every 15 s) imports CoinDCX fills → journal (carol 14) via POST internal/sentinel/trades/sync (idempotent: dedup_key dcx:<pair>:<first order>, broker_order_id per fill). Fees = USDT as the API gives (owner saw ₹12.4 = 0.1467 USDT). New journal status `voided` (+ executions:void). #70–73 voided. Backfill since 2026-04-01: 148 closed + #222 open (natgas short 100 @ 3.052). Backup storage/app/backups/journal_before_coindcx_sync_*.sql. 3 unrelated market-data migrations still pending on this machine (left alone). PHP CLI = /d/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe (not on PATH). P3 open: retire ticket Buy/Sell, funding fees, past-trade SL/TP, daily check.
- **2026-10-25 (pushed 6f041f2 + data 4287ae3):** P2 committed; open positions everywhere (GET /api/portfolio, header ◉ + drawer, P&L now at CoinDCX LAST traded price from public current_prices/futures/rt — owner confirmed the app uses LTP, and the positions API mark_price is a stale snapshot; ROE = pnl / locked_margin; price refresh 2 s, positions 8 s; pushed 8a8bb97; drawer also shows "If SL / TP hits" amounts + reward:risk — pushed 76d0128, data ef3baf0); page layout doc 37 (trades/alerts in header drawers, right column analysis only, ⚙/ⓘ in panel titles).
- **Web server (home machine, outside the repo):** Laragon switched Apache → Nginx + php-cgi on 2026-10-25 because threaded Apache intermittently ran Laravel without .env (production / no APP_KEY / sqlite / 401 Sentinel key). Hand-written vhosts in D:\laragon\etc\nginx\sites-enabled\ (tradegenome.test, globetrader.test, globetradernew.test); laragon.ini [apache] Use=0. Do NOT use `php artisan config:cache` (tests would read the cached MySQL config). Office machine needs the same switch if it serves the journal. market.globetrader.test missing from hosts.
- **State at restart 2026-10-25 night: everything committed + pushed (last code 76d0128 = drawer "If SL / TP hits" amounts + reward:risk; data ef3baf0); main in sync.** Only alert state.json / tracker status files change continuously (06:00 backup commits them).
  - P&L detail: CoinDCX app shows Active PNL at LTP (verified vs owner screenshot: short 100 @ 3.052, LTP 3.073 → −₹214.20, ROE −6.88 %). Positions API `mark_price` is stale (only written when the position changes) → used only as fallback with an error line. ROE rounds HALF_UP (as app); money truncates.
  - Refresh: PortfolioCache PRICE_TTL 2 s (public prices, skipped when flat), TTL 8 s positions, rate 300 s; page polls /api/portfolio every 2 s with an in-flight guard. Measured: fresh read ~1 s, cached ~0.07 s.
  - Test screenshot tool: scratchpad shot.mjs (CDP headless Chrome) — session scratchpad, may be gone after restart.
- **Lots Step 1 built + pushed 2026-10-26 (d2e1ec0, data f4de238; doc 38_COINDCX_LOTS.md):** account/lots.py (each entry order = own lot/journal trade from LOTS_FROM 2026-10-26T00:00Z; closes → linked order's lot else FIFO; open orders linked by equal qty; checks leftover/over/nosl/postpsl/incomplete/unlinked) → logs/account_lots.json (gitignored) written by account-sync; journal fillPlan fills null stop/target once; alerts follow lot's current order levels + pass_lots fires ⛔/⚠ once; drawer lot rows + ✎ typed levels (POST /api/lots/levels → logs/lot_levels.json); chart lot lines. Verified identical grouping on real history. Step 2 PLANNED NOT BUILT (owner: "we will implement it later") — full plan + safeguards in doc 38 "Step 2" section + todo.md; 2a auto-cancel left-over order first; needs owner explicit go-ahead + reversal of read-only rule, separate trade key, kill switch default off, dry-run first. Not yet seen live with a real 2-lot position.
- **2026-10-26 owner lesson (explained, no code):** the owner put a SL on natgas short 100 @ 3.052 as a LIMIT BUY @ 3.083 with the market at 3.074. It filled at once and closed the position, because a limit buy fills at that price or lower. Rule taught:
  - SL = Stop Market order (short: Stop BUY, trigger above the market; long: Stop SELL, trigger below);
  - TP = Limit order (short: Limit BUY below; long: Limit SELL above);
  - a limit priced through the market fills instantly.
  - Added to doc 38 "How to trade it". Possible future idea (owner has NOT asked): warn when a reduce-side limit is priced through the market.
- **2026-10-26 evening: home synced to the office's eb6a78f handover (section 0000000).**
  - Stack restarted; Telegram test sent from home.
  - Home has no "DB Sync" task; the journal migrations are present.
  - Tailscale installed on home: node `desktop-eulmnmo.taila10275.ts.net` (100.70.99.119); office = desktop-4m3h02i; phone = oneplus-nord-ce-3-lite-5g.
  - `tailscale serve --bg` set up for 8766 / 8768, tailnet only (no admin needed). Both were reached over HTTPS. Never use funnel.
- **2026-10-27 morning (pushed d81f35f, data 5221a7b; handover section 00000000 home → office written):**
  - Viewer: every page opens on Live + Analysis view (desktop + phone). Replay via `?mode=replay` / `?date=` / `?at=` / `?zone=` / `?trade=`; `?view=trading` opens Trading; the view switch is no longer remembered (`VIEW_KEY` removed; `TV.DEFAULT_VIEW` = "analysis").
  - Phone ≤ 760 px: price-only labels for the 3 nearest distinct levels each side (`phoneLabels`); drawing tools behind a ✎ button (`@pen`); `overflow-x: clip`. Docs 32 and 37 updated.
  - Phone screenshots via scratchpad `shotm.mjs` (mobile emulation, DPR 2).
  - Another home session committed struct-0.2 (423f3f3, doc 39) at 06:38; not this session's work.
  - The natgas short #222 is closed (by the owner's limit order); no open position.
- Next owner-facing items: verify alerts + live fill sync after market open Mon 03:30 IST; P3 (retire ticket Buy/Sell, funding fees, past-trade SL/TP, daily journal↔CoinDCX check); office machine Nginx switch; tidy natgas test price alerts; delete ref1.png.
- Earlier pending:
  - (fees #70–72: moot, voided — CoinDCX import has actual fees);
  - morning gold BUY 0.5 @ 4123 unrecorded;
  - timestamp-correction package awaiting approval;
  - D5 chart review of ez-0.2;
  - gold regime artifact is 50.6 MB.

**Update 2026-10-28 (home):** structure experiment F-1/F-2 committed on `exp/structure-15m` @ `0d9ae5e` and pushed;
handover "0000000000" (home → office) + home data on main `14f6c90`, pushed. Detail: [[struct-exp-15m-status]].
Next on restart: wait for owner review / D-7 decision; nothing pending to commit (only live runtime storage changes).
Older open items unchanged: verify lots Step 1 on a real two-lot position; lots Step 2 only on go-ahead; CoinDCX sync P3;
office Nginx/.env/logon task; delete Downloads\ref1.png; tidy natgas test alerts; pre-existing register test failure.
