# PROGRESS — how TradeGenome got here, and where every part stands

**Last updated:** 27 Dec 2026. **Keep it current:** when something ships, goes live, is paused or is retired,
change its row in the status board and add one line to the timeline, in the same commit.
Day-to-day detail is in `docs/TODO.md` (dated lines) and `docs/task.md` (now / next). This page is the big picture.

---

## 1 · Status board (27 Dec 2026)

### Live and in use
| What | Where | Doc |
|---|---|---|
| **Market data platform**: 1-minute candles (`instrument_bars`), NIFTY option chains, NSE bhavcopy back to Aug 2021, trading calendars, three brokers side by side (SmartAPI, Kotak, Fyers), nightly reconcile into one checked series | Laravel `app/Domain/MarketData/` + Feed Guard | `api-work/` (02, 18), `MD-2_OPTION_CHAIN_WAREHOUSE.md` |
| **Sentinel chart viewers**: gold, silver, crude, natural gas (CoinDCX) and NIFTY (NSE, since 4 Dec) | `bots/tradegenome_sentinel/`, home page :8760 | Sentinel docs 11, 31, 103 |
| **Live strategies (alerts + paper record)**: EMA5 snap-back (gold, silver, crude), EMA buy 15M (gold), EMA200 trendline F1 (gold), FVG after CHoCH (natgas, crude) | Sentinel | docs 47, 50, 67, 58, 78, 85 |
| **RSI 52/32 NIFTY options**: on paper from Mon 7 Dec (first option strategy) | Sentinel | doc 104 |
| **Bias record** (RULE): every market's MTF label runs + every strategy setup's bias, card line, Strategies page tables (9 Dec) | Sentinel + MySQL | doc 106 |
| **Asia box breakout** (gold): on paper from Wed 9 Dec · alerts, Strategies page, story, trade tag; One-click since 8 Dec with its own 16:00 London exit | Sentinel | doc 105 |
| **Asia sweep FVG 5M** (gold): on paper from 11 Dec · 13–17 NY box sweep → 5M shift + FVG limit, target the other box side; alerts, Strategies page, story, trade tag; not automated | Sentinel | doc 112 |
| **News bracket** (gold + silver): on paper from 10 Dec 12:00 IST · Fed / CPI / jobs OCO bracket, alerts, Strategies page, story, trade tag, order-book recorder; auto not yet (resting stop entries) | Sentinel | doc 107 |
| **Telegram**: one card per setup, Took / Left buttons, Place SL, close and trailing SL with PIN, `/price`, `/trades`, `/news`, `/stop` | Sentinel | docs 60, 61, 63, 64, 86 |
| **Strategy tracking**: backtest vs paper vs real, by session and by period | Sentinel `/strategies` | docs 48, 49, 76 |
| **Speed** (10 Dec): home cards every 10 min, viewer self-checks cut, loader value sharing, market sheet cache, Feed Guard speed watch (restarts a heavy chart by itself); RULE speed for every agent; strategy factory plan for 100+ strategies | Sentinel | doc 110, memory `speed-rule`, `speed-watch` |
| **Chart story**: every mark on a candle explained; trade Story view | Sentinel | docs 89, 102 |
| **Journal, executions, analytics, insights, calendar, replay, Today cockpit** | Laravel `/admin/...` | `ANALYTICS_FOUNDATION`, `INSIGHT_LAYER`, `CAL-1A`, `REF-1A`, `DL-1` |
| **Broker import + broker connections** (Kotak Neo primary, SmartAPI, Fyers; CoinDCX account sync) | Laravel + `sidecar/` + Sentinel `account/` | `IMP-1`, `KN-1`, `SA-1`, Sentinel 36, 38 |
| **Account ledger**: money in/out, P&L, fees, by market | Laravel `/admin/account` | `ACC-1_ACCOUNT_LEDGER.md` |
| **News Risk Engine** | Sentinel job `news` | doc 62 |
| **Strategy Truth Lab, public** (education only): leaderboard, strategy pages, rule sheets, pictures, replays, guess / challenge / comments — open since 12 Dec 2026 23:11 IST, at https://thetradegenome.com since 13 Dec (Hetzner, lab-only mode; files pushed from the T40 every 5 min); Telegram channel @tradegenomelab (each post after the owner's tap); backtest queue + Test now (doc 113) | `/lab` (Laravel) + `publiclab` (Sentinel) | doc 111 |
| **One-click trading, crypto only**: ▶ Place + PIN on 8 cells (EMA5 gold, silver, crude; FVG natural gas, crude; EMA buy, EMA200 trendline, Asia box gold); checks, size, SL, crash recovery, lease, `/stop`; 24 trades 30 Nov to 22 Dec. Master switch DRY: nothing is sent by itself, ▶ Place still sends a real order | Sentinel `auto/` + Laravel `/admin/auto-trade` | docs 114, 98, 99, 109 |
| **Lens bot** (evening review, weekly strategy review Mon 07:30 IST): running on the T40; whether its old token was replaced (AB16) is not known | Sentinel `lens/` | doc 97 |
| **Strategy builder** for NSE, MCX and crypto: pick a market, build in steps or legs, backtest, trades as a Story, versions side by side, Find a better version, paper | Laravel + `sentinel@builder`, `sentinel@public-lab` | SB-5 |
| **Libraries** (one owner each): sessions, marks (indicators, structure, zones, trend lines), options, option price, charges, margin, crypto fees and leverage | `config/` + Sentinel + Laravel readers | SC-1 R17 to R19 |
| **Docs compulsory**: a push without its docs is stopped; every approved mockup listed and linked (27 Dec) | `docs/docs_check.py`, `.githooks/` | SC-1 R20 |

### Built, but switched off or waiting
| What | State | Doc |
|---|---|---|
| **Paper for builder rules** | Built; follows trades of any length on all three markets (28 Dec). **Not proven yet:** NIFTY straddle version 5 made its first paper trade on 28 Dec, natural gas version 5 starts on 29 Dec | SB-5 §3 |
| **Auto** (no approval) | Built, locked for every strategy. Needs a passed holdout, 20 One-click trades and the owner's yes | docs 101, 114 §7 |
| **Orders on NSE and MCX** | **Built for Kotak and Fyers, switched off.** One test order passed at Kotak (28 Dec) and at Fyers (29 Dec). Dry run for every rule on paper; One-click with PIN. What is missing: doc 115 §0 | doc 115 §0, §5 |
| **One-click for builder rules** | NSE / MCX: built, off. Crypto: not built, the auto job does not read them | doc 114 §4 |
| **BTC / ETH viewers** | Paused until the T40 has 32 GB RAM (alerts and account sync still run) | doc 68 |
| **Phase 5 legacy trades cutover** | Step 5a done; 5b–5f paused | `LEGACY_CUTOVER.md` |
| **Multi-leg Story** (mockup 131) | Built 27 Dec for option legs; waits for the owner's look | SB-5 §4 |
| **Loss analysis** (mockup 130) | Drawn; waits for the owner's yes, no code | SB-5 §2 |

### Designed, never built or no longer used (do not restart without the owner)
Laravel Strategy Lab, the original Strategy Compiler and Strategy Builder designs, Forward Test FT-1 (Sentinel replaced them in practice; the SB-3 rule blocks and the strategy builder skeleton of 14 Dec are built and in use) ·
Option Strategy Lab (reuse it for any option strategy) · MK-1 Market Structure Coach and its engines ·
MSE-1 Market State Engine · OE-1 Opportunity Engine · LE-1 Liquidity Engine · MB-1 Market Breadth ·
SMC engine (classic) · Option Structure Engine · Trader OS · IMP-2 contract-note import · Pillar 1 workspace.
Full list with links: `docs/INDEX.md` § Paused.

### Retired / tested with no edge (lessons kept, don't redo)
Senior EMA Coach (retired 21 Nov) · Sentinel Phase-1 opportunity engine P4/P6 (removed 21 Nov) · SBR (removed 18 Nov) ·
FCR break, EMA5 near, EMA 5/9 hammer, EMA20 reclaim 5M, Trend Rider, gold up-moves, SMC OB + fib, NIFTY edge scan
(see `docs/memory/*-research.md` and `*-status.md`).

---

## 2 · Timeline

### May 2026: Foundation (Laravel journal app)
- 10 May: project started (Laravel). 16 May: Laravel 12 → 13.
- Journal, executions with legs and fills, reviews, screenshots/evidence (E-1), workflow events (U-1).
- **AN-1** behavioural analytics and **AN-2** insight cards (descriptive only, sample sizes always shown).
- **SD-1** seed layer (golden data set for tests). Phase 5 legacy cutover started (5a done, then paused).

### June 2026: Use it like a trader; connect brokers; market data
- **OV-1** operational validation: use the product, find friction.
- Shipped: **IMP-1** broker import, **CAL-1A** calendar, **REF-1A** replay, **DL-1** Today cockpit,
  **SA-1** SmartAPI, **KN-1** Kotak Neo sidecar (primary broker).
- Market data: option-chain warehouse (**MD-2**), OI migration (**MD-3**), candle storage.
- Big design programmes written (mostly never built): MK-1 Market Structure Coach, MSE-1, LE-1, OE-1, Pillar 1.
- 28 Jun: Strategy Lab architecture review; Option Strategy Lab designed then paused.

### July 2026: Strategy lab, the Decision Spine, market-data hardening
- 5 Jul: **Decision Spine frozen** (Day → Focus → Trust → Trigger → Self); TX-1 Day and TX-2 Focus frozen.
- Strategy Compiler sprint (SC-ENG-001…020), Strategy Factory, SB-1 strategy grammar (frozen 14 Jul).
- Option-chain intelligence analyst (OIA), multi-expiry capture, Trader OS preview, chart v5, PD-1 decision workspace.
- 27–28 Jul: market-data warehouse audit and domain-model review; Gate 0 (continuous capture) passed.

### August 2026: Canonical data
- Canonical option identity, canonical bar store, collection authority; Replay Foundation slice 1 (16 Aug).
- Quiet second half of the month.

### October 2026: The Python bots begin
- 10–13 Oct: Senior EMA Coach for CoinDCX gold (XAU-USDT): rulebook, simulator, ladder backtest.
- 13 Oct: **TradeGenome Sentinel** started: data-quality gate, Market Observer (Phase 1 passed), live viewer + replay.
- 14–24 Oct: opportunity engine experiments P4/P6 (later removed), zones (FVG/OB), multi-instrument (natural gas).
- 24–26 Oct: alerts, CoinDCX account sync, lots managed one by one.

### November 2026: Sentinel becomes the engine of the product
- 1–2 Nov: first live strategies (EMA5 snap-back, EMA buy 15M on gold); strategy library (doc 48).
- 5–9 Nov: Telegram decisions, Place SL with PIN, close from Telegram, trailing SL, two wallets, News Risk, EMA200 trendline F1.
- 8 Nov: Dell T40 bought; 22–23 Nov it becomes **the only live server**.
- 13–19 Nov: session analysis for every strategy, silver and crude added, decision coach plan, app design (doc 83), account ledger ACC-1.
- 20 Nov: **design system DS-1**. 21 Nov: **one product plan** (Laravel + Sentinel), **SC-1 coding standard**, one to-do list, big clean-up.
- 23–27 Nov: feed reliability (Feed Guard, calendar keeper, SmartAPI limiter), Lens bot v0, three sources one truth (doc 18).
- 26–30 Nov: **auto trade** control panel and execution (DRY run, One-click, kill switch, "automate exactly as tested").
- Several strategy ideas tested and dropped for no edge (hammer, EMA20 reclaim, Trend Rider).

### December 2026: NIFTY joins Sentinel
- 1 Dec: chart story rule (doc 102); FVG A2.
- 2 Dec: Ubuntu only (Windows dropped); **one market registry** `config/markets.json`.
- 4 Dec: **NIFTY live as a Sentinel chart** (doc 103).
- 5 Dec: strategy report periods (yesterday, this week, a range); NIFTY edge scan and SMC OB + fib: no edge.
- 6 Dec: **RSI 52/32 NIFTY options on paper** (doc 104) with a Story for every backtest trade; NIFTY chart shows NSE closed hours.
- 6 Dec: docs organised: this page, `README.md`, `docs/INDEX.md`; stale to-do / hand-over / scratch files moved to `docs/archive/`.
- 8 Dec: **Asia box breakout** (doc 105): researched in one day (reversal failed; breakout with the 15M EMA 200 trend passed validation and holdout on gold, not on silver), live on paper for gold.
- 10 Dec: **News bracket** (doc 107): after the FOMC night (gold −$68 then +$136), a pre-registered study of 41 US releases; the release bracket passed on gold (+15.6R / 29), silver sealed (+7.6R / 11) and MCX gold; live on paper for gold and silver.
- 10 Dec: **Story view** (mockup 108): 🔬 Analysis · 📖 Story · 🎯 Trading in the header; story links open in Replay with Play; the chart shows only the strategy's numbered steps, a plain story (no extra marks).
- 10 Dec: **Grade A / B / C** card on every strategy page + daily drift alert (doc 106 §6); **↻ Take it late** for a missed One-click (doc 109); Feed Guard speed watch.
- 11 Dec: **Asia sweep FVG 5M** (doc 112) on paper for gold.
- 13 Dec: **Strategy Truth Lab public at https://thetradegenome.com** (doc 111 §10), Telegram channel; backtest queue (doc 113).
- 14 Dec: grade study of every live strategy × market; Story "Why it hit the SL / TP" box (doc 102 §7); rule blocks (SB-3) with Test now and paper for block rules; strategy builder skeleton (mockup 117); restart the charts from the admin panel (mockup 116).
- 15 Dec: India + MCX + equity charges for every segment and broker (Zerodha standard, brokers differ only in brokerage; doc 104 §2) with a monthly check (timer `tradegenome-charges-watch`); day limits and the candle pair piece in the rule format; builder shows the video transcript and "Ask for this piece"; NIFTY 50 as a private Test now market.
- 16 Dec: builder: chart beside the rule, start from a video; rule: every screen checked in light and dark, on phone and laptop.
- 17 Dec: **global sessions everywhere** (R17); the rule as a picture with checks that fix themselves; launch screen with the name.
- 18 to 19 Dec: **strategy factory** (SB-4 P1 to P4): one level list, shared feature store, a verdict for each video's rule; **Mark Library** (R18).
- 20 to 21 Dec: **option legs in the builder** (R19 library first): first screen per market, chain pop-up, payoff in ₹, when to start, when to exit, save and backtest, paper for legs, trades told as a Story.
- 22 to 23 Dec: **MCX full cycle** (every contract size priced from the main contract); tests capped at 2,500 MB after one filled the T40's memory; crypto builder in six steps, funding rates recorded; the paper gate moved to one config.
- 24 to 25 Dec: trend lines, structure, levels, candles, zones, order blocks, supply / demand and Fibonacci in the builder (tested side by side: none holds up alone); MCX trade Story; Asia box, News bracket and RSI 52/32 read the library, every trade the same; Start step checked piece by piece (rule engines 8 to 11).
- 26 Dec: drafts list, archive and delete, details page, each leg on its own, margin library, waiting screen, versions side by side, **Find a better version**.
- 27 Dec: a combination that failed the hidden exam can no longer win a later search. **Agreed: Sentinel handles every live trade on NSE, MCX and crypto** (doc 114). **Docs compulsory** (R20), every mockup listed and linked, status pages brought up to date. **Kotak orders and trades with several legs built, switched off** (doc 115).
- 28 Dec: **trades held for days or weeks** (option legs to near expiry, any market): backtest, Find a better version (a trade begun on every day, averaged, open losses counted) and paper; every leg says strike, entry, exit, money and distance. Natural gas mini version 5 is the first found by the search. The Kotak test order passed.
- 28 Dec: **Sentinel shows every strategy in one place**: Today, Markets (NSE, MCX, Crypto) and one Strategies page per market read one list, builder rules and older strategies alike (doc 83 §3).

---

## 3 · What comes next (detail in `docs/task.md`)
1. The owner's answers: mockup 130, the paper gate, the Auto gate, ₹ limits, the fixed internet address.
2. Prove builder paper with one rule that runs to closed trades.
3. Live trading for all markets in the order of doc 114 §9: the gate, builder rules on CoinDCX, then the first NSE order at the smallest size (doc 115 §5), then Fyers.
4. Backlog: `docs/TODO.md` (contracts as JSON Schema, PHP to Python engines, NIFTY gate report, chart worker split).
