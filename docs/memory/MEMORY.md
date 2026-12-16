# Shared memory — every bot, every Claude account, every machine (owner, 27 Nov 2026)

One memory for everyone, in git. **Read** this index at the start (CLAUDE.md loads it). **Write** new or
corrected facts HERE (`docs/memory/<slug>.md` + one line below), never only in a per-machine
`~/.claude/.../memory/` folder. Then commit and push with the rest of the session's hand-over.
Update a file rather than adding a duplicate; delete one that turns out wrong. Never put secret
values here (names and locations of secrets only).

File format: frontmatter `name` (kebab slug) / `description` (one line) / `metadata.type`
(user | feedback | project | reference), then the fact; feedback/project add **Why:** and
**How to apply:**; link others with `[[slug]]`.

- [Research pattern](feedback-research-pattern.md) — ALWAYS: exp/<name> branch + ../tg-<name> worktree, research_* folder, home-page links for machine + mobile; never in main/Sentinel
- [Bot docs location](bot-docs-location.md) — all XAU bot / Senior EMA Coach docs go in docs/AiBot/
- [Commit directly to main](commit-directly-to-main.md) — no branches in tradegenome; commit straight to main when asked
- [XAU single rulebook](xau-single-rulebook.md) — one canonical rulebook in price points for every XAU bot module; no per-phase variants
- [Bot data in git](bot-data-in-git.md) — push all storage/bot-* data so home/office sync by pull; never .env secrets
- [Targeted tests only](run-targeted-tests-only.md) — run the touched module's tests; full suite only when asked or truly required
- [Sentinel owner decisions](sentinel-owner-decisions.md) — binding Sentinel rules + home-machine setup state (2026-10-13)
- [Sentinel open items](sentinel-open-items-2026-10-24.md) — state to 2026-10-28: CoinDCX sync, LTP P&L, lots Step 1 (Step 2 needs go-ahead), Tailscale, viewer defaults; structure exp pushed + handover 0000000000 → office
- [struct-0.2 status](struct-0-2-status.md) — CH Option A + ATR internals built beside struct-0.1 (2026-10-27), default still 0.1, promotion = owner decision
- [Sentinel R&D branches](struct-exp-15m-status.md) — structure-15m, sweep-shift, fcr-break, ema5-crude-trail all DELETED 21 Nov (owner); only exp/ema5-near remains
- [EMA5 status](ema5-status.md) — rule 0.5; validation + holdout FAIL (all gold data used); live gold signals running since 2026-11-01 (committed 3089188)
- [Click jumps to candle](feedback-click-jumps-to-candle.md) — Sentinel lists: one click lands on the event's candle, zoomed + highlighted
- [EMA buy 15M](ema-buy-reverse-status.md) — 15M EMA34 buy + 4-ATR skip + trail; live on Sentinel gold from 2026-11-02 (committed 3089188)
- [Power cut 2026-11-02](sentinel-power-cut-2026-11-02.md) — recovery hardening in 3089188; CoinDCX key replaced on home only (IP-bound); open: Laragon Start All
- [FCR Break status](fcr-break-status.md) — DELETED 21 Nov (owner): no edge (121 trades, −29.6R); branch + worktree gone, doc 81 §7
- [Live price stream](live-price-stream.md) — trades relayed by the viewer, display only; CoinDCX via the viewer, NIFTY via the Fyers tick job on Redis md:ticks (11 Dec); ⚡ always opens live
- [EMA5 missed 3 Nov](ema5-missed-2026-11-03.md) — no alert was the 1-point gap filter, not a fault; owner's decision on the filter is open
- [URLs for machine and mobile](feedback-urls-machine-and-mobile.md) — RULE: always give both links, labelled Mobile (https://t40.taila10275.ts.net/s/<market>/…) and T40 (http://127.0.0.1:<port>/…), checked first; everything built to be seen goes ON the T40 (owner 11 Dec); public only after the owner says "publish"
- [Four markets the same](four-markets-same.md) — gold, natgas, silver, crude behave alike and all live on main (8766, 8768, 8772, 8774); EMA buy gold only, EMA5 gold + silver + crude (19 Nov)
- [Session state 3 Nov](session-state-2026-11-03.md) — where work stopped before the home restart: post-restart checks, open owner items
- [Home page](home-page.md) — Sentinel home on 8760 is the one address for everything; give it first, new research folders list themselves
- [Nat gas review](natgas-review-2026-11-04.md) — searches beat no random; rules A and B frozen in doc 58, paper record from 6 Nov runs after the 06:00 archive; first check 7 Nov morning
- [Trade decisions](trade-decisions.md) — Telegram Left/Took buttons, reply notes, weekly/monthly/quarterly reviews (doc 60); live since 5 Nov restart, owner used buttons and a reply note on Telegram 2026-11-06, works
- [Place SL with PIN](place-sl-pin.md) — doc 61: position SL after PIN, phone approves only; LIVE since 6 Nov evening, first live SL placed on natgas
- [News Risk Engine](news-risk-engine.md) — doc 62, live 7 Nov as job 'news'; DDL applied 7 Nov, MySQL live; /news with past impact on Telegram
- [News bracket](news-event-gold-research.md) — doc 107: LIVE ON PAPER gold + silver 10 Dec (Fed/CPI/jobs OCO ±0.25A, SL 1.5A, out +15m); order-book recorder; auto needs resting stop entries
- [Telegram light status](telegram-light-status.md) — /price, /trades, /price gold with 🔄 refresh: the weak-network view of markets and trades
- [Close from Telegram](close-from-telegram.md) — doc 63: ✖ Close under /trades, full exit + 🛡 SL tighten-only with PIN; LIVE since 7 Nov 23:21; reduce not built (no reduce-only)
- [Trailing SL](trailing-sl.md) — doc 64: trail job A–D + 💰 book 50% at target (plain opposite order, netting tested live, min 612 INR, backstop 3R); LIVE since 7 Nov 23:21
- [T40 server](t40-server.md) — Dell T40 Ubuntu 16 GB bought 8 Nov: becomes the only live Sentinel runner (systemd); home PC = workbench + cold standby; waiting on owner's SSH/Tailscale setup
- [Gold up-moves study](gold-upmoves-research.md) — 9 Nov: branch exp/gold-upmoves, worktree tg-upmoves; no up-side pattern survives 1,200 set-ups + holdout; only size by hour (US session, Monday reopen)
- [Two wallets](two-wallets.md) — INR + USDT positions per market (tested live 9 Nov); Sentinel wallet-aware everywhere (doc 65); chart page still one position
- [DB changes via Laravel migrations](feedback-db-changes-via-laravel-migrations.md) — every schema change (Sentinel too) is a Laravel migration recorded in migrations table; never raw DDL
- [Trade setup tag](trade-setup-tag.md) — 9 Nov: Telegram asks setup per new lot; journal stores funding_wallet + sentinel_setup; wallet never implies strategy
- [Gold trendline study](gold-trendline-research.md) — 9 Nov: exp/gold-trendline (tg-trendline); sloped lose, flat +0.15R unproven, candle stop worse; owner rule "whole line on EMA200 trend side" lifts flat to +0.28R (random 2%), 2nd-close confirm rescues sloped; lab on 8777 has management presets; edge only on 15m; paper T1 (step) from 9 Nov, daily task needs owner to create; fails on silver/natgas/crude/ETH/BTC (incl. 2024–25 OOS); 9/20 EMA adds nothing except strong-break filter (flat +48.8R, in-sample), saves owner_marks.json (read it next session)
- [MCX collection / prod server](mcx-collection-stopped.md) — CORRECTED 21 Nov: the Hetzner server IS collecting (bars, quotes, chains); only the T40 copy stopped; server issues in TODO 0g
- [EMA200 trendline F1](ema200-trendline-f1.md) — 9 Nov: F1 live in Sentinel (engine trend200, doc 67), committed a5f1e81f, jobs restarted 17:29 IST; judge paper at 30 trades
- [EMA5 sell vs EMA200](ema5-sell-ema200-research.md) — 9 Nov: 'sell above 15M EMA200 works' fails on full data (above −25.8R, below +10.6R); exp/ema5-sell-ema200, tg-ema5-200
- [Live build watch](live-build-watch.md) — bw-0.1 in every viewer: live_build.log, self-repair, exit-restart, Telegram after 5 min; live 11 Nov; new markets forced by test
- [Whole TradeGenome, not Sentinel alone](feedback-tradegenome-whole-not-sentinel-alone.md) — server/setup work covers Laravel/PHP, composer, node, full DB, scheduler, queue, sidecar + Sentinel
- [Latest Python + PHP](feedback-python-latest.md) — keep PHP and Python newest: patches automatic (apt daily, uv Sundays), new minor tested beside then switched on a weekend; T40 on PHP 8.5 since 23 Nov
- [MTF bias doc 72](mtf-bias-doc72.md) — 1D/3M/1M rows (regime-0.4 beside 0.3), trader view, /bias Telegram; live 12 Nov at 5de2bc70
- [SBR removed](sbr-removed.md) — SBR/Stage A fully deleted 18 Nov 2026 (code, jobs, alerts, tag, exp/sbr branch); doc 74 only record; never bring back
- [Session analysis rule](session-analysis-rule.md) — doc 76: every strategy gets backtest/paper/live/real by session; flags describe, drops = owner + new version; FVG all-session alerts live 13 Nov
- [OANDA style default](oanda-style-default.md) — RULE: market hours (no weekend/break/holiday) by default everywhere; CoinDCX Sat & Sun / all-candles (holidays + break) only as opt-in options
- [Live chart history](live-chart-history.md) — doc 77, 16 Nov: market-hours windows, scroll-back, patch polls, "Include Sat & Sun" + "Include holidays & daily break" options (off = OANDA); alerts unchanged
- [Strategy lifecycle](strategy-lifecycle.md) — every strategy, current and new: plan → research branch → library → live → session table → paper/real → new versions; park if no edge
- [EMA5 silver](ema5-silver.md) — 17 Nov: backtest FAIL (536, −17.4R, random 30%), live on paper anyway; Market.engines + ema5.UNITS; doc 78
- [Decision coach plan](decision-coach-plan.md) — 18 Nov: doc 79 coach (all strategies) + doc 80 Sweep + shift strategy plan + mockup + §4 risk management (plan per strategy, size limits, brakes); no code
- [Strategy create/live/retire/delete rule](feedback-experiment-isolation-deletion.md) — MUST FOLLOW doc 81: experiments isolated; live = research under library entry + branch deleted; archive; delete + one-line record; retire
- [No hard-coded hosts](feedback-no-hardcoded-hosts.md) — RULE: hosts/ports/tailnet/app paths only from one config (app map); future hosting
- [Fix every error](feedback-fix-every-error.md) — RULE: any error/failing test found gets fixed, mine or not
- [App design](app-design.md) — doc 83 approved 19 Nov; Today, Alerts, Markets, Rules, charts, Your decisions, journal all done (dark default + light)
- [Account ledger](account-ledger.md) — ACC-1 19 Nov: /admin/account: money in/out, P&L/fees/funding split, by market, balance curve, hand-kept accounts, trades by setup; hourly CoinDCX feed
- [EMA5 near-miss study](ema5-near-research.md) — 19 Nov: near misses lose on gold/silver (live + history); crude dev passes, watch forward; weekly recheck task Mon 06:43 IST
- [EMA5 crude](ema5-crude.md) — live 19 Nov (doc 85): gold ÷ 20.2, size 8; rule −7.85R in dev, near misses +21.7R; owner may trade it
- [Crude EMA5 book 50%](ema5-crude-trail.md) — no style passed; exp/ema5-crude-trail DELETED 21 Nov (owner)
- [Alert cards rule](alert-cards-rule.md) — RULE doc 86: strategy steps = one Telegram card per setup (edit + reply), silent before ready, ring from ready; every new strategy must pass card=
- [Trade story](trade-story.md) — Story view doc 89: trade told on chart from engine story(); all 5 strategies + notes + app entry points done
- [Big candles by default](feedback-chart-big-candles.md) — RULE: every chart load ~18 px a bar (≈18 candles on a phone), never fitContent; price axis never widened for far levels (edge chips); fit-all only on a button
- [Agreed to-do 20 Nov](todo-agreed-2026-11-20.md) — THE ONE to-do list, MUST COMPLETE, tick when done: design track 1–9, 6b memory/stalls (step 2 + 3a done), 6e industry-standard live pipeline (feed plan docs/api-work/14), 6f ONE PRODUCT plan (docs/ONE_PRODUCT_PLAN.md: Laravel = shell/record, Sentinel = Python engine service; decisions D-1…D-6 open), multi-chart, mockup 90 v2, then alert wording, two wallets, coach C4/C2/C3, sweep, reduce-half, MCX, account extras
- [Docs organisation](feedback-docs-organisation.md) — RULE 6 Dec: README → task → PROGRESS → START_HERE → INDEX → TODO; new doc = INDEX line; shipped/paused/retired = PROGRESS; scratch → docs/archive/
- [One to-do list](feedback-one-todo-list.md) — RULE: docs/TODO.md is THE list (repo); append every finding as a dated line; never overwrite. All code follows docs/SYSTEM_CODING.md (SC-1)
- [Design for space, not device](feedback-design-for-space-not-device.md) — RULE doc 90: no per-screen designs; chart page = grid of panes (multi-chart), container queries, never scrolls, text-size setting
- [Design system rule](feedback-design-system.md) — RULE: docs/DESIGN_SYSTEM.md governs every screen; ONE template on every page and market (7 Dec: check all 5 markets live+replay at 360/400/laptop, e2e J8)
- [Removed 21 Nov](removed-2026-11-21.md) — old EMA coach, P4/P6 panels + Phase-1 research, 4 exp branches, SQL dump: gone, history purged 21 Nov
- [T40 data never deleted](feedback-t40-data-never-deleted.md) — RULE: no T40 delete without owner's yes; BUT no garbage: once proven intact elsewhere, old copies/tables are deleted (Laravel migration, dump kept)
- [T40 main server](t40-main-server-decision.md) — 22 Nov: everything runs on the T40 (all 3 brokers work without static IP); MySQL on the SSD (1 GB cache); parallel collection day Mon 23 Nov, then the server stops collecting
- [Process layout R16](feedback-process-layout-r16.md) — RULE: one job per process (feed per venue, compute per market, one alerts, thin pages, Laravel scheduler/queue); never mix
- [Standing go-ahead 23 Nov](standing-go-ahead-plan-2026-11-23.md) — owner: follow the agreed plan without waiting; limits: no strategy-rule/money/unproven-delete/out-of-plan without asking
- [Ubuntu always up to date](feedback-ubuntu-always-up-to-date.md) — RULE: all sources auto-updated daily 03:35 IST, reboot-if-needed Sun 04:00; release upgrades to newest LTS (24.04 then 26.04) from 5 Dec
- [Never test in the live checkout](feedback-never-test-in-live-checkout.md) — RULE: 23 Nov a test run with cached config wiped the T40 MySQL; tests only in the work copy
- [GlobeTrader test links](feedback-globetrader-test-links.md) — RULE: every GlobeTrader result gets a laptop link and an other-machine link (hosts line → 100.76.137.95)
- [Telegram = conversation, not dashboard](feedback-telegram-conversation-not-dashboard.md) — RULE 24 Nov: daily report = ONE short message (market + me + what to improve), no tables, no back-and-forth; detail on the web
- [Shared state every session](feedback-shared-state-every-session.md) — RULE 27 Nov: many bots/accounts; start git pull + task.md, end update task.md + TODO line + push
- [Feed 100% every session](feedback-feed-100-every-session.md) — RULE 27 Nov: every session first checks market:health-json on the T40 is all ok (bars, sessions, futures quotes, front months) and fixes what is short; fixes go into the Feed Guard
- [No vendor mixing](feedback-no-vendor-mixing.md) — RULE 27 Nov, confirmed 4 Dec: live failover to Fyers is fine (labelled); backtests read only the canonical series (primary + proven-identical backups, doc 18), other minutes are gaps
- [EMA 5/9 cross hammer](ema-5-9-hammer-research.md) — 29 Nov: 1M/3M/5M scalp, no edge on 6 markets (596 configs, dev only); exp/ema-5-9-hammer ARCHIVED (owner will come back)
- [EMA20 reclaim 5M](ema20-reclaim-5m-research.md) — 30 Nov: no pass on 6 markets (163 configs, dev); crude + EMA50 v0.2 FAILED sealed one-shot 30 Nov; owner: delete/archive
- [Strategy research lessons](strategy-research-lessons.md) — RULES from the hammer + EMA20 studies for every new strategy: fees first, same-risk random control, islands, walk-forward, replicate on other markets, path study, let winners run
- [Trend Rider](trend-rider-research.md) — 30 Nov: doc 100 FAILED on 0 of 4 CME markets (dev); only lead gold + trend + 3R; sealed data untouched; owner: delete/archive
- [Auto trade = as tested](feedback-auto-trade-as-tested.md) — RULE 30 Nov: an automated strategy keeps its own entry, exit and filters; Sentinel follows the trade by the strategy's own management, never the panel's generic plan
- [Auto trading development rule](auto-trading-development-rule.md) — RULE doc 101, 30 Nov: stages paper → manual → DRY → One-click → Auto; one record chain per setup key; compare every track; reason code per deviation; LEARNINGS.md per strategy; optimise execution only
- [Restart viewers via Feed Guard](feedback-restart-viewers-via-feed-guard.md) — RULE 30 Nov: deploys restart chart viewers only with `feedguard restart-viewers` (one at a time, guard follows); never systemctl restart all six
- [FVG A2 void](fvg-a2-void.md) — 1 Dec: FVG after CHoCH pending limit VOID when target touched first; PENDING/ENTERED/VOID cards; chart lines start at setup — LIVE
- [Viewer restart vs Replay](feedback-viewer-restart-replay.md) — RULE: viewer/static changes need no restart (git pull only); a restart makes Replay 503 for ~5 min — batch Python restarts
- [Chart story doc 102](chart-story-doc102.md) — LIVE 1 Dec for all 5 strategies: 5 phases, numbered marks on candles, NOW sentence, only actions ring; Trading chip; Analysis Stories tab; new strategies must pass the story contract; 10 Dec header switch + Replay links (live), owner 10 Dec: no extra learning marks, only the strategy's numbered steps
- [Check what exists first](feedback-check-existing-first.md) — RULE 2 Dec: read docs/START_HERE.md + search docs/ and bots/ before building anything; never build outside the repo (a session rebuilt Sentinel's strategy factory in ~/work); 10 Dec repeat (news bracket): walk START_HERE → map docs → SC-1 §2 done list → doc 81 → deploy-procedure, tick each
- [Follow START_HERE, update as you go](feedback-follow-start-here.md) — RULE 10 Dec (owner): every thread follows docs/START_HERE.md and keeps it, the owning docs and docs/memory updated in the same commit; fix findings, don't park them in TODO
- [Ubuntu only](feedback-ubuntu-only.md) — RULE 2 Dec: system is Ubuntu (T40); no Windows links — never add/edit/test against .cmd/.ps1/.bat; all Windows scripts + the Windows pop-up REMOVED 2 Dec
- [Deploy procedure](deploy-procedure.md) — VERIFIED 2 Dec: pull live, Feed Guard restart-viewers, restart only units loading changed code (not auto/trail/feed), config:cache, health check
- [Folders: work / live / experiments](repo-layout-work-live-exp.md) — ~/work/tradegenome edit+test, ~/sentinel/tradegenome pull+restart only, tg-<name> experiments; two venvs, update both (uv)
- [NIFTY into Sentinel](nifty-into-sentinel.md) — NIFTY LIVE as a chart 4 Dec (doc 103 done; 8780 /s/nifty/; BTC/ETH viewers PAUSED for T40 memory until RAM upgrade); NEXT gate report → alerts
- [Live speed-ups and engine changes](live-speedups-and-engine-changes.md) — READ before changing a facts/regime/zone/setup rule: which doc 96 speed-ups hold a 2nd copy (regime scanners!), all checked live every 15 builds
- [SMC OB + fib zone](smc-ob-ote-research.md) — 5 Dec: sweep→CHoCH→OB+OTE 15M FAILED on NIFTY 5y (PF 0.60, below random) + 4 markets; OB worse than plain fib; owner: archive/delete
- [NIFTY edge scan](nifty-edge-scan.md) — 5 Dec: 72 pre-registered cells, no confirmed edge (overnight drift failed confirmation); intraday NIFTY drifts down; next = daily trend following / option premium
- [RSI 52/32 NIFTY](rsi-5232-nifty.md) — LIVE ON PAPER 7 Dec (doc 104): 1H RSI, quarterly strike by delta 0.30 + monthly hedge; backtest confirmation FAILED after costs; Kotak orders wait for Kotak's SEBI answers; trade Story view for every backtest + paper trade BUILT 6 Dec (doc 104 §3); v0.2 (sit out after a ≤5-day flip) on paper beside 0.1 from 7 Dec
- [Asia box breakout](asia-box-breakout.md) — gold doc 105: LIVE ON PAPER 9 Dec (124 trades +51.9R; holdout +12.4R); auto trade with its own 16:00 London time exit (built 8 Dec)
- [Bias record rule](bias-record-rule.md) — RULE 9 Dec (doc 106): every market stores MTF label runs, every strategy setup stores its bias + card line + Strategies page tables; record only, never a filter; grade A/B/C per strategy × market with a dynamic page table + daily drift alert (10 Dec)
- [Chart memory / W2](chart-memory-w2.md) — 10 Dec: history ~1.25 KB/minute (per-field Decimals); shared values on parse save 146–182 MB per market; step 1 BUILT 10 Dec in read_cache (gold 465→273 MB); step 2 worker + thin page BUILT 10 Dec, not switched (crude first, doc 96 §7)
- [Take it late](late-entry.md) — doc 109, 10 Dec: missed ▶ Place once more (button / reply "take") while the strategy trade is open, PIN; LIVE 10 Dec (20:07, then 20:17: no chase limit, size cut at the PIN)
- [Speed watch](speed-watch.md) — 10 Dec: Feed Guard watches viewer memory/swap/slowness/CPU hogs every 30 s; restarts a heavy viewer by itself (Feed Guard roll), reports slow-but-not-heavy with numbers; py-spy how-to
- [Speed rule](speed-rule.md) — RULE 10 Dec (owner): no heavy work in viewers/pages; one history owner per market; one shared strategy runner; numbers only on trade close; heavy jobs queued; public never on T40; measure before/after (doc 110 §7)
- [Asia sweep FVG](asia-sweep-fvg-research.md) — 1M FAILED everywhere (fees); 11 Dec 5M grid5 #1 passed gold (48, +22R, beats 99.7 %, but 3M/15M lose) → LIVE ON PAPER gold 11 Dec (doc 112, engine asiafvg); T40 has no Asia-hours gold before Jan 2026
- [Truth Lab](truth-lab.md) — RULE 11 Dec (owner): public strategy-test site (doc 111) is education only: no recommendations, no live public signals, no paid alerts/automation for others; visitors never on the T40
- [Public site on Hetzner](public-site-hetzner.md) — thetradegenome.com Lab: git checkout, update.sh only, T40 pushes lab files; owner 12 Dec
- [Grade every strategy](feedback-grade-every-strategy.md) — THUMB RULE 10 Dec: every live strategy × market has a grade study (recipe or dated 'studied' line) the day it goes live; page table + drift alert follow; test enforces
- [Strategy builder direction](strategy-builder-direction.md) — owner 14–16 Dec: ONE general builder, crypto first then India pack + options, other users on our data, go slow (review each piece), NIFTY private, Zerodha charges
