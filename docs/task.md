# task.md — the live hand-over (read first, update last)

**Last updated:** 16 Dec 2026 (docs checked against code and the T40: START_HERE, PROGRESS, INDEX, doc 109) (14 Dec 2026: strategy control panel phase 1: Test now, SB-3 §4c) (13 Dec: Truth Lab live on thetradegenome.com; backtest queue next) (11 Dec: Asia sweep FVG 5M live on paper) (10 Dec: Story header switch on branch; News bracket live on paper) (8 Dec: Asia box breakout live on paper) (docs organised: README, PROGRESS, INDEX, archive; RSI 52/32 trade story; NIFTY chart fix; RSI 52/32 NIFTY live on paper) · **Rule (owner, 27 Nov):** several bots and Claude accounts work here on
several machines. Everyone works from this page. **Start:** `git pull`, read this file, then the newest
dated lines of `docs/TODO.md`, then check the feed is at 100% (`php artisan market:health-json` in the T40 live checkout, read-only; fix what is short). **End:** add a dated line to `docs/TODO.md`, rewrite the sections below
so they're true, commit and push to `main`. Don't start work that isn't listed here or in `TODO.md`
without the owner's yes.

Previous brief (11 Jul, Trader OS preview page): `docs/archive/task_2026-07-11_trader_os_preview.md`.

## Active now
- **15 Dec (owner "check monthly and update if any changes occur"): monthly Zerodha charges check BUILT**, timer `tradegenome-charges-watch` (1st of each month 04:10 IST, first run 1 Jan 2027); START_HERE charges row, TODO 15 Dec.
- **14 Dec 20:24 IST (owner "build skeleton, wait for review, go slow; build and use what we have"): strategy builder skeleton BUILT** (SB-3 §4e, mockup 117, `/admin/system/strategy-builder`, crypto only, existing blocks). Waiting for the owner's review before anything more (chart preview, templates, new blocks, India pack, optimise all wait).
- **14 Dec (owner "Ok do let me see", mockup 115): strategy control panel on Ideas and rule drafts, in phases.** Phase 1 BUILT (Laravel): stage bar, Test now with a period, test runs, result, history (SB-3 §4c, `strategy_test_runs`, `strategy:test-runs`). Test now worker LIVE on the T40 (f2b73e0b). Phase 2 paper: Laravel BUILT (SB-3 §4d, `strategy_stage_changes`, `strategy:stages`); Sentinel runner next, then (needs the block-rule live runner), then live alerts / One-click / Auto through the Auto trade page. Open owner questions: NIFTY tests private only; paper → live gate 30 paper trades within the backtest range.
- **13 Dec (owner): Truth Lab is LIVE at https://thetradegenome.com (Hetzner, lab-only mode, HTTPS; doc 111 §10; memory `public-site-hetzner`).** Telegram channel @tradegenomelab live (owner's tap before each post). NOW: the **backtest queue** only (visitor request → rules → test on our data → page + paper). 13 Dec night: Python side BUILT (doc 113: test bench, v9 tested-only/testing pages, nightly queue note); Request #1 (London open pullback, Tradesharpe) benched 23:40 IST: did not hold up (gold 24 trades -7.7R, sealed -4R, random 8.7 %, silver -0.5R); page on the T40 only, Hetzner after the owner looks. 14 Dec 03:10 IST: **rule blocks (SB-3, owner approved)**: Laravel side built (blocks, rule format v1, drafts, approval page); next the Sentinel evaluator (London pullback must match) and Gemini drafts in blocks. Everything else parked in `docs/TODO.md` (2026-12-13 23:00 LATER list); then a new module, then back to that list.
- **11 Dec: public strategy lab (doc 111) wave 1 BUILT both sides** (public since 13 Dec, line above). Sentinel publisher (job `public-lab`, not enabled) + Laravel `/lab` (doc 111 §8–9). On the T40 privately; 11 Dec evening: backtest trade list + each trade told by Sentinel's own Story view on `/lab/{market}/{id}/trade/{ms}` (owner's ask). Next: owner review on the T40; publisher replay window must keep the exit; publish only on the owner's word.
- **11 Dec: crude W2 switch tried and rolled back** (memory gate 1,323 > 1,179 MB, doc 96 §7); next: find why the thin page grows to 219 MB before retrying. Gold Asian sweep/MSS/FVG: 1M failed on all T40 history (9 Jan–10 Dec 2026, the longest there is); the 5M reading is live on paper from 11 Dec (doc 111).

- 10 Dec 22:46 IST (owner "Plan yes"): doc 110 strategy factory. Step 1 = Strategies numbers only on trade close, out of every viewer. Speed rule (memory `speed-rule`) binds every agent.
- **10 Dec: Sentinel speed (owner "every page slow", "Fix").** LIVE: home strategy cards every 10 min (21:03 IST); viewer round 21:13-21:18 IST (loader value sharing, tracker cache 600 s, MTF checks every 3rd / extras every 15th). Viewers ~1.6 GB less, CPU -10-25 %. Market sheet cache LIVE 21:48 IST (worst 3.9 -> 1.4 s). Memory: no leak; gold +~600 MB per 10-min tracker refresh (option: tracker in its own process, owner to decide). Feed Guard speed watch LIVE 22:28 IST (memory speed-watch). docs/TODO.md 10 Dec lines.
- **Auto trade (doc 98, `docs/AiBot/TradeGenomeSentinel/98_AUTO_TRADE_CONTROL_PANEL.md`).** The control
  panel `/admin/auto-trade` is built (bd8abfa5, 13 tests) and **DEPLOYED to the T40 27 Nov 12:58 IST** (migrated,
  master switch OFF, Sentinel endpoint answers, `auto-trade:apply-due` scheduled). First cell: EMA buy 15M ·
  gold · USDT · One-click. MCX auto trading is blocked until SEBI's retail-algo rules are checked with Kotak.
- **Owner 27 Nov: "coach is a different module and auto trade a different module".** Do NOT merge coach
  `storage/bot-sentinel/coach/rules.json` into the panel (doc 98 §0 said the panel *is* doc 79 §6; owner has
  corrected that). Open: confirm that auto trade reuses the coach's *calculators* (`coach/size.py` sizing, brake
  maths) with its own settings — one owner of the maths, two owners of the settings.

## Waiting on the owner
- **11 Dec: Asia sweep FVG 5M (gold, doc 112) LIVE ON PAPER** (owner "Ok let's deploy, today data as paper live"): 1M readings all failed; 5M grid5 #1 passed (48 trades +22.0R, beats 99.7 %; 3M/15M lose, candle-start avg +9.6R). Paper from 11 Dec IST; DEPLOYED 15:03 IST (5aaea9b1); paper trade 1 = 11 Dec BUY +5.54R (time exit). Judge at ~30 trades. `exp/asia-sweep-fvg` deleted 11 Dec (research in the library).
- **10 Dec: ↻ Take it late (doc 109) — DEPLOYED 10 Dec 20:07 IST (4640001c); late take without chase limit + size cut at the PIN (50e81efb) DEPLOYED 20:17 IST.** A missed market ▶ Place comes back once (button or reply "take") while the strategy trade is open (no chase limit since 20:13 IST, owner; size cut at the PIN if price ran from the SL); PIN; Place SL hand match ≤ 0.3 R late (D4).
- **10 Dec: Story view header switch (mockup 108 C) — DEPLOYED 17:03 IST (owner "Merge and deploy"; merge 17af77d1).** 🔬 Analysis · 📖 Story · 🎯 Trading in the header; story links open in Replay with Play; live strip / deck / other markets' cards / Alert-Size hidden in Story; ● Live or Play pressed while the day loads wins (doc 102 §6). Live journeys 247/247. Owner to try a story link on the phone. Owner 17:00 IST: NO extra learning marks — only today's numbered strategy steps (entry, exit…), chart always clear, each trade a simple story a layman understands; learning marks / mockup 108 A/B dropped. **14 Dec: "Why it hit the SL / TP" under the last step BUILT (doc 102 §7, viewer/story_why.py), not deployed — needs viewer restarts, waiting on the owner's yes.**
- **10 Dec: News bracket (gold + silver, doc 107) — LIVE ON PAPER (paper from 10 Dec 00:00 IST; the 10 Dec Fed trade is paper trade 1, in-sample)** (TODO 2026-12-10 line). First release: US CPI 10 Dec 19:00 IST (armed card 18:55). Order book around every release: job `sentinel@news-book` (news/book.py). Random-direction control (added 10 Dec): gold NOT significant (p 10.8 %), silver p 1.9 % — doc 107 §2. Not automatable in 1.0; owner to decide a tiny CoinDCX stop-entry test before any auto build.
- **10 Dec: setup grade per strategy × market** — EMA5 gold (9 Dec) and EMA5 silver (10 Dec, provisional) recipes in `config/setup_grades.json`; 14 Dec: every live strategy × market studied (`strategy_library/GRADE_STUDY_2026-12-14.md`; new provisional recipes asiabo|xau, trend200|xau; cells with no fact yet listed there), deployed 14 Dec 11:38 IST. Review all on ~9 Jan 2027.
- **8 Dec: Asia box breakout (gold, doc 105) — LIVE ON PAPER from 9 Dec** (TODO 2026-12-08 line). Auto trade built 8 Dec 23:xx IST (time exit at 16:00 London by the reconciler); owner to set the panel cell DRY → One-click. Check the first cards Wed 9 Dec 11:30 IST (box) and the Strategies page.
- **8 Dec: quarterly + monthly option storage (Control Center) — LIVE for NIFTY 11:44 IST** (TODO 2026-12-08 line). Next, owner to choose: the option chart on top of this data (premium strip under NIFTY / split screen).
- **7 Dec 21:30: One-click PIN slow + NATGAS Place not placed — DEPLOYED 21:48 IST** (TODO 2026-12-07 line). Owner to test the PIN keypad on the phone.
- **Docs (6 Dec):** organised so anyone can follow the project: `README.md` (what it is), `docs/PROGRESS.md` (timeline + status board), `docs/INDEX.md` (every doc by status), stale to-do / hand-over / scratch files in `docs/archive/`. Owner to look and say: (1) Phase 2, move docs into status folders, yes/no; (2) any of the Sentinel checklist items not carried over should come back (TODO 6 Dec line).
- **RSI 52/32 NIFTY options — LIVE ON PAPER (doc 104, deployed 6 Dec 01:00 IST).** First paper position joins the running PE side Mon 7 Dec 09:15 (live Kotak bid/ask). Check that first card + the Strategies page Monday. Waiting on the owner: Kotak's answers to doc 104 §6 (SEBI algo rules, static IP) before building Kotak order placement; delete exp/nifty-rsi-5232 + worktree (research moved to the library).
- **CoinDCX 3 Dec:** positions view old 15:21–15:57 IST was CoinDCX's HTTP 500 outage (their side). Guard now says so instead of restarting our job; sync keeps working markets current. Deployed 3 Dec.
- **Doc 102 chart story (approved 1 Dec):** stages 1–3 live for all 5 strategies (Story view, Trading chip, Analysis Stories tab). Tap a candle → its stories (LIVE 1 Dec 16:40, all markets). Open: forming in the funnel.
- **FVG after CHoCH A2 (1 Dec, deployed):** void-on-target + PENDING/ENTERED/VOID cards + chart lines from the setup are live. Watch the next crude/natgas setups' cards; the paper record counts A2 from 1 Dec.
- **Deploy rule 30 Nov:** restart chart viewers ONLY with `python -m bots.tradegenome_sentinel.feedguard restart-viewers` (Feed Guard, one at a time) — see docs/memory/feedback-restart-viewers-via-feed-guard.md.
- **Feed 30 Nov:** MCX 09:01/09:03 lost to a capture run stuck on new-contract registration (deadlocks) — fixed and deployed 30 Nov (TODO 2026-11-30 line): registration queued off the capture path, Feed Guard stops a stuck run itself. Nothing for the owner to do.
- **Trend Rider (doc 100, 30 Nov):** researched — FAIL on 0 of 4 CME markets (report on `exp/trend-rider`). Owner to choose delete / archive; gold + trend filter + 3R is the only lead (needs its own plan).
- **EMA20 reclaim 5M (30 Nov):** no pass on 6 markets (163 configs, dev only; `research_ema20_reclaim_5m_2026-11-30/REPORT.md` on `exp/ema20-reclaim-5m`). Crude + EMA50 v0.2 sealed one-shot FAILED 30 Nov (PF 0.98); deep study + drill (report §10–11, LEARNINGS.md): crude v0.3 (prior run ≥ 0.75 ATR + 4R) does NOT replicate on 5 other markets → partly overfit. Owner to choose next: 15M-trend + wide-target cross-market test / redesign as trend following / forward paper of crude v0.3 / archive.
- **EMA 5/9 cross hammer (29 Nov):** no edge (596 configurations, 6 markets, dev only; report `research_ema_5_9_hammer_2026-11-29/REPORT.md` on `exp/ema-5-9-hammer`). ARCHIVED 29 Nov (owner: "we will come back to test again"; doc 81 §7).
- **Doc 18 built + deployed 27 Nov 21:00 IST** (recommended D1–D5 taken; owner can reverse any). The Feed Guard keeps the dataset nightly by itself. First Fyers NSE spare chains: Mon 30 Nov 09:15 — check the Fyers request counter that day.
- **Feed 27 Nov:** futures quotes lost 24–27 Nov (SmartAPI 50-token limit) — fixed; Dec index futures mapped (token reuse); 52,198 wrong-contract rows removed (backup kept); Feed Guard watches futures quotes + front months. **20:00 IST: quote fallback deployed** (SmartAPI → Kotak with every field → Fyers price only; Feed Guard says when a backup carries) and the CONT noise stopped. Open: the onboarding re-activates continuous series (deactivating the 4 rows needs the owner's yes).
- **Kill switch built (doc 99 §13):** Telegram `/stop`, panel "■ Stop auto trading now", T40 `python -m bots.tradegenome_sentinel.auto stop`; restart only on the T40 (`… auto start`). Owner pressed the panel Stop at ~15:45 IST: master OFF, both waiting changes cancelled; no STOP file. To start: panel master → DRY (waits to 06:00) + a cell to One-click. Panel: one status card on every tab (OFF / DRY RUN / LIVE / STOPPED + facts; Stop only while on). Owner saved 15:12: master → DRY and wait → After 1 hour, both at 28 Nov 06:00 IST and "How to stop and start" on Overview.
- **AB16:** revoke the Lens bot token in BotFather and put the new one in the T40 `.env` as
  `SENTINEL_LENS_TELEGRAM_TOKEN` (not through chat). Then AB17: `systemctl enable --now sentinel@lens`.
- **Max quantity ceilings** for silver, crude and natgas (auto trade).
- ~~Bar holes from SmartAPI~~ owner 27 Nov 20:20: never fill from another vendor (accuracy rule); holes stay holes.
- **Fyers plan:** Standard or Prime (Standard is assumed: 50/min, 5,000/day).

## Next, in order
- **5 Dec: strategy report periods (owner: "yesterday, this week, last month, a day range"; day ends 05:30 CoinDCX / 15:30 NSE; default Since live).** Built on the Strategies page (doc 49 §9). NEXT (owner's plan): owner uses it during analysis and every new question goes into doc 49 §9 as a candidate view; then Lens answers "how did crude do yesterday" with the same period code; open gaps: many untaken setups have no reason, market condition (trend/range, news) not on every signal.
- **6 Dec: RSI 52/32 trade story — BUILT + deployed (owner: "do end to end work").** Every backtest trade (173) and paper position opens a plain-words Story on the NIFTY chart (doc 104 §3): Strategies page → RSI 52/32 → "Every backtest trade, as a story" → story ↗. Opens on its KEY DAYS (why each day, quiet days summed), with "Every day" and "Hour by hour" switches (owner 6 Dec). Trade 149 = the backtest CSV to the paisa (test).
- **NSE option charges (6 Dec): owner's real Kotak rates** in `config/option_charges.json` (one owner, `options/charges.py`); RSI 52/32 baseline now +685 pts (₹44,536 a lot); slippage (935 pts) is the big cost, not charges.
- **India VIX collected from 6 Dec** (1-min, SmartAPI + Fyers fallback, policy 91). 5-year history fills on weeknights (01:30 backfill); SmartAPI timed out on Sunday — check coverage Tue 8 Dec (TODO).
- **7 Dec: RSI 52/32 paper trade visible on the live NIFTY chart** (footer line, position card, RSI 52/32 strip; doc 104 §3).
- **7 Dec: Feed Guard repairs a partial option chain itself** (doc api-work/17 "Self-repair"): old re-issued contracts → instrument-list resync (never deletes), accurate per-underlying incident, fixed by guard.
- **7 Dec chart:** candle-close countdown in the status chip (doc 77); NSE session settings (doc 103); story Play end to end + e2e journeys (doc 102 §5, `node bots/tradegenome_sentinel/tests/e2e/story_journeys.cjs` before/after every viewer deploy).
- **6 Dec: Strategies page — every number → its trades → its story (doc 49, doc 102 §3b).** Any count on a strategy page is a tap showing the trades behind it (filter in the URL); every trade row of every engine and market opens its story (old + backtest trades from database minutes, all 1,606 checked); the story has ‹ Prev · Next › · ↩ List.
- **RSI 52/32 v0.2 ON PAPER beside 0.1 from Mon 7 Dec** (doc 104 §7): sits out the signal after a ≤5-day flip; starts flat. Check both on the Strategies page after the first signals.
- **RSI 52/32 why 2025–26 failed (6 Dec):** Feb–Mar 2026 chop; part 2 filter a1 (sit out the signal after a ≤5-day trade) passes: +685 → +1,535. Waiting on the owner: put 0.2 = 0.1 + a1 on paper beside 0.1? (research_rsi5232_why_2026-12-06/README.md)
- **RSI 52/32 stop 2× + no-3:15 test (6 Dec):** stop never triggers at a close (doubles only on exit days); no-3:15 +50 pts from 2 trades. Owner decides: real 2× stop on paper as risk protection? (research_rsi5232_sl_2026-12-06/README.md)
- **RSI 52/32 v0.2 study (6 Dec): no variant qualifies** (exp/rsi5232-v02, research_rsi5232_v02_2026-12-06/README.md): 0.1 stays on paper unchanged. Owner: archive or delete the branch; owner is finding the real insurance cost (next input).
- **Gold CLOSED at weekends: CANCELLED (owner 6 Dec 15:10 IST: "gold and others are not closed at weekend because I can trade on weekend").** CLOSED stays NSE-only; the CoinDCX charts were never changed.
- **6 Dec: NIFTY chart fix (owner screenshot: "CoinDCX", LIVE on a Sunday, London/Asia lines).** On main: label "NSE · Nifty 50", grey CLOSED chip, "NSE closed · opens Mon 09:15", no FX sessions / Asia H/L on NSE. Gold unchanged (owner question open: gold CLOSED at weekends?).
- **4 Dec: NIFTY LIVE as a chart (doc 103 steps 1-7 DONE, e124d52f).** /s/nifty/ on 8780: minutes from instrument_bars,
  NSE calendar, viewer from 1 Jan 2025. BTC / ETH viewers PAUSED (owner: the T40 swaps; price alerts, SL, close, trail,
  archive, account sync unchanged) until a RAM upgrade (16 → 32 GB). Nightly settle now replaces live Fyers minutes with
  SmartAPI's settled copy (26 Nov-3 Dec repaired). NEXT: Mon 7 Dec check NSE's new auction (15:30-15:40, F&O to 15:45)
  → calendar era; Feed Guard flag for a Fyers 15:29; gate report after a few days → level / zone alerts; health-json on
  expiry days.
- **2 Dec: NIFTY into Sentinel (owner: "nifty first"; doc 14 P5).** Owner chose the order: (1) ONE MARKET REGISTRY first, alone —
  DONE in the work copy 2 Dec: `config/markets.json` + `bots/tradegenome_sentinel/markets.py`; alerts store, archive, home names,
  feed watch, account, app-map slugs, install.sh and run_archive.sh read it; golden test `test_sentinel_markets_registry.py`
  proves every old table is identical (only change: archive runs btc before eth). DEPLOYED 2 Dec 18:12-18:25 IST. (2) then in parallel: doc 96 bar-by-bar B1→B4 (industry standard, frees CPU) + NSE prep (venue contract,
  calendar incl. Closing Auction Session since 3 Aug 2026, lot history 50→25→75→65, gate report). (3) NIFTY viewer in SHADOW
  only after B1 + B2 are proven and the T40 has room. BANK NIFTY after that. No strategy goes live on NIFTY without doc 81.
  2 Dec owner decisions: NEXT SESSION = Track A, doc 96 step B1 (zones + setups bar by bar). Track B decided: D-N1 NSE
  calendar backfilled to Aug 2021 from the data; D-N2 BhavcopyBackfillService keeps every expiry (memory nifty-into-sentinel).
- **2 Dec: Windows dropped (owner).** Ubuntu is the system: all .cmd/.ps1/.bat scripts, the Windows desktop pop-up and the
  page's "Windows" alert checkbox removed and replaced by a per-market "Pop-up (PC + phone)" checkbox (Web Push); tests check
  the Ubuntu setup (memory feedback-ubuntu-only). DEPLOYED 2 Dec 18:12-18:25 IST with the nightly slow-test timer (first run
  Thu 3 Dec 04:40 IST: check storage/bot-sentinel/logs/slow_tests.log) and the Feed Guard fix (open incidents close once healthy).
- **30 Nov 22:30: doc 101 (auto trading development rule, facts only) built + deployed:** opened_by hand/one_click/auto; strategy page "How you took it" + "Setups not traded, and why"; Lens weekly review Mon 07:30 IST (first 7 Dec). Owner to look at: EMA5 gold 27 untraded setups with no record, 5 Took without a matching trade. Next: Connections phase 2; gate constants to the panel; EMA200 trendline library entry folder (doc 81), leftover sbr folder (owner's yes).
- **30 Nov 19:21: automation = AS TESTED (owner rule, memory feedback-auto-trade-as-tested; doc 99 §17) deployed**; journal opened_by deployed (crude #298 tagged). Next: crash reconciler + lease (doc 99 §4–5), then Connections phase 2, then the 3 gate constants onto the panel.
- **30 Nov 19:15: auto trade step 1b DONE + deployed** (doc 99 §16): every gate wired, fail closed; checked live on the T40. First live One-click Place worked (crude FVG INR, SL + target on CoinDCX). Next: journal record `opened_by: sentinel_auto` + trail hand-over → crash reconciler + lease → Connections phase 2.
- **30 Nov 17:10: One-click ▶ Place (PIN) built** (EMA5 market + FVG resting limit; doc 99 §15). Blocked: CoinDCX keys refused since 29 Nov (IP changed; owner re-binding; the Feed Guard reminds every 30 min). First live test after that: smallest size, owner's PIN. Default min R:R → 1 from 1 Dec 06:00.
- **30 Nov: DRY RUN ON** (owner set master DRY 13:13 IST; OFF ↔ DRY now at once, LIVE still waits). One-click cell: EMA5 · gold · INR.
  Owner: the auto answer goes on the strategy's own "↪ Setup ready" message, no second card (built `auto/card.py`, doc 99 §7).
  Built, not deployed: that card edit + the panel "▶ Start dry run" button (c1142fe7).
0. **Strategies tab = Automate switch only (owner 27 Nov):** Off / One-click / Auto (locked); alerts + paper untouched; market-entry strategies only; LIVE markets only; FVG "not available yet". Built + deployed 17:45 IST. **Rules per cell + size methods + per-wallet max qty built 19:15 IST** (doc 98 §2 note). **In-place editing + Trade/Skips/Then summary + change list before save built 20:30 IST.** Next for the settings view (owner yes, order): size preview on real balance + last signals (Sentinel sizing via a read endpoint) → DRY decision log → account strip → evidence beside each switch → 30-day what-if.
1. ~~Doc 79 §4.5–4.6 sizing + brakes~~ already built in Sentinel (`coach/size.py`, `coach/beats.py`, doc 82).
2. Doc 99 execution design written; owner answered Q1–Q4 (doc 99 §11). **Build step 1 (DRY only) BUILT +
   deployed 27 Nov (doc 99 §12): job `sentinel@auto`.** To start seeing decisions the owner sets on the panel:
   master = DRY (at once since 30 Nov: DRY sends nothing; only LIVE waits) and a cell to One-click (still waits until 06:00 IST; EMA5 · gold · INR is already One-click since 28 Nov). **Next: step 1b** — wire the
   not-wired gates (version+health, Feed Guard, spread, ATR, bias, spike, daily loss, streak, weekly brake, margin,
   open trades, open orders, your hand, one idea one risk), a DRY line on Telegram, then a week of DRY.
3. ~~A Telegram line + Undo for a riskier change that is still waiting~~ DONE + deployed 27 Nov 13:18 IST (10182d9d,
   doc 98 §11). Not yet seen live: first real riskier save on the panel will send it (owner to try: e.g. master
   OFF → DRY, then ↩ Undo).
4. C5b: keep a replaced version's backtest and paper record so versions can be compared side by side.

## Dated
- **Sat 28 Nov:** the collection policy becomes the one place that says which broker serves each option
  chain (`marketdata.capture.session_providers` goes). Prove derived runs == today's runs first.
- **About 29 Nov:** the old HDD MySQL copy (delete only after proof it's intact elsewhere, with the owner's yes).
- **From 5 Dec:** Ubuntu release upgrade to 24.04.

## Backlog (see `docs/TODO.md` for detail)
0c contracts as JSON Schema · 0e garbage clean (G13 `sidecar/engine/`) ·
0f engine convergence PHP → Python (proven identical first) · 6g data growth · doc 96 W2
(doc 96 §7: step 1 shared price values BUILT 10 Dec; step 2 worker/thin page BUILT 10 Dec, not switched: crude first by the doc 96 §7 procedure on the T40) · multi-chart / mockup 90 v2 · Kotak option-token reuse.

## Standing limits (always ask first)
Strategy-rule or alert-threshold changes · real-money or broker-order actions · deleting data not
proven intact elsewhere · anything outside the plan. Schema changes only as Laravel migrations. Never
run tests in the live checkout. Run only the touched module's tests.
