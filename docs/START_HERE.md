# START HERE: what already exists (read before building anything)

One page. Its job is to stop sessions rebuilding what is already here. **Keep it current:** when you add,
pause or retire a capability, change its line here in the same commit.

Last checked: 16 Dec 2026 (docs checked against code, commits and the T40). New here? `README.md` says what TradeGenome is; `docs/PROGRESS.md` how it got here and
what is live / paused; `docs/INDEX.md` lists every doc by status.

## Every session, in this order (about 2 minutes; then work)
**RULE (owner, 10 Dec 2026): every thread, bot and Claude account follows this page, and keeps this page, the owning
docs and `docs/memory/` updated as it works — not only at the end.** A capability added, changed, paused or retired
changes its line here in the same commit; a fact a later session would have to ask again goes into memory the same
turn. Before building, also walk `docs/SYSTEM_CODING.md` §2 "Definition of done".
**THUMB RULE (owner, 16 Dec 2026): check every screen / chart change in light AND dark mode, on phone AND laptop, on the
live page, before reporting done; colours only from theme tokens** (SYSTEM_CODING §2 item 6). Memory `feedback-follow-start-here`.
**THUMB RULE test like the owner (owner, 21 Dec 2026): a button he presses is tested the way he presses it (twice, page
reopened, result shown) in a real browser on MySQL, not only in SQLite PHP tests: `tests/e2e/save_and_backtest.sh` on a
throw-away `tg_test` database (SYSTEM_CODING §2 item 5). One-time setup on a machine: a MySQL database + user `tg_test`, and
as MySQL admin `SET PERSIST log_bin_trust_function_creators = 1` (the append-only triggers).**
**THUMB RULES for reuse (owner, 17 + 19 Dec 2026): every session / window from the session catalog (SC-1 R17); every
indicator, structure level or zone from the Mark Library (SC-1 R18, SB-4 §7d). Missing = add it there first, then use.**
**THUMB RULE library first (owner, 20 Dec 2026): one builder, one engine; every piece a strategy needs (options legs, strike
/ expiry rules, templates, pricing too) is built in its library first, then used (SC-1 R19, memory `feedback-library-first`).**
1. Work in `~/work/tradegenome` (edit + test). The live copy `~/sentinel/tradegenome` only gets `git pull` + restarts.
   Experiments: `~/sentinel/tg-<name>`. Memory `repo-layout-work-live-exp`.
2. `git pull`, then read `docs/task.md` ("Active now", "Next, in order") and the newest dated lines of `docs/TODO.md`.
3. Feed check (read-only, live copy): `php artisan market:health-json`; fix what is short first.
4. **Speed rule (owner, 10 Dec 2026):** nothing heavy in a viewer, page or request; one history owner per market;
   one shared strategy runner; numbers only when a trade changes; measure before/after. Doc 110 §7, memory `speed-rule`.
   Find the topic in the map below; read ONLY the docs and memory it names. Search before writing anything new.
5. End: dated line in `docs/TODO.md`, update `docs/task.md` (+ `docs/PROGRESS.md` if something shipped / paused /
   retired, + a `docs/INDEX.md` line for a new doc), commit + push to `main`. Deploy only with the owner's yes
   (memory `deploy-procedure`).

## Where we are (16 Dec 2026, in short)
- **Direction (owner, 14 Dec):** ONE general, user-friendly strategy builder for most strategies (no more one block
  per video): build, change / optimise, test. Crypto (CoinDCX) first; India pack (NIFTY, MCX, options as the trade
  instrument) after. Other users will build and see results on OUR data, no broker. Go slow: skeleton → owner review → next.
  Live engines stay untouched; one moves to the builder only after trade-for-trade parity + the owner's yes.
- **Done 14–15 Dec:** builder skeleton (mockup 117), candle pair piece, day limits, video transcript + "Ask for this
  piece", NIFTY as a PRIVATE test market, India / MCX / equity charges (Zerodha standard, brokers differ only in
  brokerage) with a monthly check, charts restart card + Telegram /restart, Test now + paper for block rules.
- **Next / open:** owner reviews the builder; draft 9 (Traffic light, NIFTY) finished in the builder then Test now;
  draft 8 waits for the builder; block-rule paper is LIVE (alerts job since 14 Dec 14:41 IST), next live alerts →
  One-click → Auto (phase 3, owner's go); open question: paper → live
  gate = 30 paper trades? Not before the owner's go: chart preview, templates, optimise, India pack UI, other users.
- **Never public:** NIFTY / India results (owner 15 Dec: TradeGenome is first for his own trading; what is free to
  publish is decided at launch). Licence questions (Fyers, NSE feed) on hold with the lawyer list.
- **Running state (16 Dec):** all five charts restarted 14–16 Dec, so they run the block-rule Strategies page + Story
  code; Telegram `/restart` LIVE since the `sentinel@decisions` restart 16 Dec 16:28 IST (owner "Ye").
- **Lesson:** after any restart read the job's log, not only "active" (public-lab crash-looped 29 h, 14–15 Dec).
- Detail: `docs/task.md` "Active now", SB-3 §4c–4e, memory `strategy-builder-direction`.

## Multi-leg builder (20 Dec 2026: owner "build it end to end"; M1–M3 built, LIVE on the T40 since 20 Dec 16:03 IST, d4537f3d; first screen + Hybrid live 22:10 IST, 2dc5e9bf; per-market views live 22:45 IST, 581ee0df; step 2 fixes live 23:03 IST, e89be1f8; chain multi-pick + IV / delta live 23:13 IST, 8393b070; OI bars + expiry tabs live 21 Dec 07:46 IST, f17024c5; Step 3 "When should the trade start?" (mockup 120) live 21 Dec 11:30 IST, d989a1b3; "Which way?" Buy if / Sell if boxes live 12:27 IST, 02eb736a; Step 4 "When to exit?" built 21 Dec, deploy asked)
**Architecture in one place (20 Dec 2026, owner asked "we are lost"):** Claude Doc "TradeGenome universal builder and engine:
architecture" https://claude.ai/artifact/Nc1wvdsevpMcAKKSPvySQH: shared core (rule format, ir_eval), libraries, market packs
(crypto / NSE / MCX), legs, exits, risk layers, each marked live / built / planned. Keep it in step with this page.
Builder FIRST SCREEN (owner 20 Dec "build it first screen", no mockup, his photo): pick NSE / MCX / Crypto, then that pack's
asset, what you trade, timeframe, optional name → the builder for that market. Library `config/market_packs.json` (packs,
assets built / planned, trades, timeframes; hours from sessions.json) read by `StrategyCompiler\Blocks\MarketPacks`; partial
`livewire/admin/partials/builder-market`; "Change market" goes back (steps stay, legs restart). A missing asset goes into
market_packs.json first. MCX BUILT 22 Dec (owner "full cycle of mcx"): commodity → trade → CONTRACT SIZE → timeframe. Only the
main contracts are collected (GOLD, SILVER, CRUDEOIL, NATURALGAS); every size (mini, ten, guinea, petal, micro, lite…) is
priced from the main contract's chart + chain, scaled by its own `per_point` (₹ per 1.00 move of the main price) in
`config/option_underlyings.json › sizes` (options:false = futures only); strike step inferred from the chain
(catalog.step); expiry / day end = MCX close from sessions.json (23:30 / 23:55 with New York's clock, never 15:30);
chart = rolled front-month future (`options/series.py`, roll_days_before_expiry); MCX futures = a position with one
`signal_future` leg (template future_signal) so results are ₹ with size; MCX paper = rule-only markets in the alerts loop
(no viewer). Story chart for MCX not built yet (no viewer). Memory caps (22 Dec incident, an MCX test reached 6.6 GB):
`options/history.Chain` keeps only KEEP_DAYS capture days + KEEP_SNAPS chains; every Test-now child is capped at 2,500 MB and
30 min (`publiclab/testruns`), and `strategy:test-runs stale 45` fails runs left 'running'. Never cache a whole test window. Trades per asset: options, futures, hybrid
(owner 20 Dec: a future hedged with options; templates with group 'hybrid' in config/positions.json: future + put / call
hedge, covered call, collar), NSE and MCX alike.
Builder STEP 2 = one view per market (owner 20 Dec: "different view for nse mcx and crypto", same engine + libraries):
`partials/markets/{nse,mcx}.blade.php` (Opstra-style: price strip, templates of the trade's group, compact legs
`markets/legs-card`, payoff with tabs Payoff · Greeks · Costs · Adjust · Replay, chain pop-up with a B / S future row);
`markets/crypto` = a header on the steps page (crypto has no step 2). Stages in StrategyBuilder: market → trade → build;
on the build page option legs show only as a summary + "Change the legs". Adjust (IF / THEN) and Replay tabs say "next".
Chain pop-up (owner 20 Dec): pick several B / S at once then "Add N legs" (Livewire `builder-add-legs` → addLegs); each price
shows IV and delta from Sentinel's builder job (`publiclab/builder._est`, the one calculator options/pricing.py).
OI bars (owner 20 Dec): `options/history.py` snapshots carry each quote's open interest (ce_oi / pe_oi); the chain draws
call OI and put OI as bars scaled to the largest OI shown.
Builder page: owner 20 Dec "very complicated and totally differ from mockup"; side-by-side list in
/mnt/project-files/multi-leg/compare/; rebuild to mockup 119 waits for his yes.
Use these, never a copy (SC-1 R19):
- Libraries: `config/option_underlyings.json`, `config/option_rules.json` (strikes, expiries, rolls, prices, fills),
  `config/positions.json` (templates) → Python `bots/tradegenome_sentinel/options/{catalog,pricing,strikes,expiries}.py`,
  Laravel `App\Domain\StrategyCompiler\Blocks\OptionCatalog`, page maths `resources/js/option-payoff.js` (cross-language tests
  in `test_sentinel_options_library.py`). RSI 52/32 uses the same pricing.
- Rule format v2: `position` {instrument options, underlying, legs[], exits[], prices}; sample
  `contracts/samples/strategy_ir_v2_straddle_920.json`. New step "At a time" (`at_time`), stop `none` (option legs only).
- Stored chain: `options/history.py` (intraday captures, at most 10 min old, or NSE daily closes; no price = no trade).
  Legs over chart trades: `options/position.py` (fills, position exits, expiry, charges in ₹). Builder preview and
  Test now price option rules in rupees (no verdict for legs yet: the R bench / R paper skip them via coverage()).
- Builder: "What you trade" (partial `builder-position`), cockpit `BuilderPayoff` + `resources/js/builder-payoff.js`
  (payoff, sliders, Greeks est., costs, chain pop-up), Sentinel builder job kind `legs`.
- On the T40 (owner "deploy", 20 Dec): only sentinel@builder + sentinel@public-lab restarted. sentinel@alerts, decisions and
  the chart viewers still run the pre-deploy code; their next restart loads the new option library + engine fix f48f9cbd.
- Still to build: RSI 52/32 parity as a v2 rule (needs an RSI mark + roll rules), replay a day, paper with legs, Story legs,
  roll / adjust, AI drafts writing legs.
Expiry tabs (owner 21 Dec): `publiclab/builder.legs` also returns `chains` (one per built expiry rule of the underlying, deduped by date, max 8); the chain pop-up shows them as tabs and picks can span expiries (each leg keeps its own expiry rule, e.g. week:0 + week:1 + month:0 = calendar spreads).
When should the trade start? (owner 21 Dec, mockup 120 docs/AiBot/TradeGenomeSentinel/mockups/120_trade_start_mockup.html): its own stage `start` (partials/builder-start + builder-pill) between What you trade and the exit page: a Story / JSON box on top (IrRenderer::trigger; JSON read-only + Copy), 1 Start tiles (At a time = one at_time step with a clock window; Indicator = one ema / rsi step; Price action and Options & VIX say soon), 2 Only if (`ir.only_if[]` + `only_if_join` all|any; blocks role only_if: price_vs_ema, ema_pair, rsi_level, atr_level, time_between, price_vs_level, expiry_day; each block's `short` template is its sentence, `labels` its short choices; two-tap picker: kind, then a list with examples), 3 Don't trade when (max trades, day_limits.max_losses, day_limits.wait_after_stop_min, day_limits.skip_expiry; news days soon). Engine: ir_eval ONLY_IF + run_day (a failed check waits for the next start; cool-down; skip expiry needs the chain's expiry list, so option tests only). India VIX IS collected (INDIAVIX bars, Laravel) but not read by Sentinel yet.
Which way? (owner 21 Dec, his card in the Remote Control thread): section 2 replaced Only if / All-Any with Buy-if / Sell-if boxes = `ir.ways[]` ({side long|short|any, all:[only_if blocks]}); every line in a box AND, boxes on one side OR, exactly one side true = the direction, neither or both = not this start (ir_eval.way in run_day). '+ and also…' = two-tap picker (Indicator, Price, Candle, Options & VIX, Day, Trend; pick, see its sentence, Add to the box); '+ Add another way in' asks Buy or Sell. `only_if` / `only_if_join` are gone (never deployed). New check: candle_colour.

When to exit? (Step 4, owner 21 Dec "I like it … build it", per-leg stop in this build): own stage `exit` after Start (builder-exit partial, Step 3 style, Story/JSON box with the whole rule). Options rules: "Count money on" ₹ whole trade (default) / % of premium / chart points; first visit gets profit ₹3,000, loss ₹2,000, out 15 min before the session ends (config/sessions.json). 1 Close the trade when (first wins): profit / loss (`position.exits` *_inr / *_pct_of_premium, or chart target / stop in points), NIFTY moves N points against (either way for fixed legs = stop + target points), at a time (time_exit), open N minutes (new exit block `time_in_trade`), the signal flips (new exit block `signal_flip`: a Which-way box of the other side turns true; needs a Buy-if and a Sell-if box). 2 While it's open: lock in profit (`lock_*` {value, keep}), a stop on each leg (`position.leg_stop` {pct, others_to_cost}), take half off (`half_*`, needs 2+ lots a leg); chart rules show breakeven / half off / trail here. 3 Near expiry: `before_expiry_days`. Engine: options/position.run (leg parts, charges per closing order), ir_eval.trade (target kind points, time_in_trade, signal_flip). Then "Next: check and test" = the old rule page.

Your trade, start to end (Step 5, owner 21 Dec "Exit ok … complete story, highlight the missing point, save and backtest, story view, paper, live" + "build now and deployee"): stage `review` after When to exit (builder-review partial). Top: Trade numbers (compact BuilderPayoff: prob. of profit = pricing.prob_profit / option-payoff.js probProfit, lognormal on the ATM vol, cross-language test; max profit / loss, max RR, breakevens, Total P&L ₹0, net credit / debit, Estimated margin "Coming soon" = not collected, never guessed). The same numbers sit under the payoff on Step 2. Story in 4 parts (what you trade, when it starts, when it ends, name); validator errors in red, tap = that step (goStep). Stages ① Save ② Backtest ③ Paper ④ Live: "Save and backtest" = SaveBuiltRule + DecideRuleDraft::approve + QueueTestRun 'all' (same rule = same version, official test once); results + trades with Story links (App\Domain\Strategy\Support\TestRunTrades, also used by the drafts control panel; ₹ rows for option legs); paper = ChangeStrategyStage (chart rules and, since 21 Dec, option legs: alerts/irpaper prices the legs on the live stored chain with options/position.run, the backtest's own evaluator; cards ready → legs filled → result in ₹; record `unit "inr"` {trades, win_pct, net_inr, charges_inr, worst_drawdown_inr}; closed positions priced once, the open one each new minute; one chain per underlying kept, conn.rollback() each minute). A trade's "story ›" for an option rule tells the legs (viewer `_story_irpaper` passes `price=` position.run on the stored chain to ir_eval.story → `_legs_story`: legs sold/bought with fills, leg stops, result in ₹ after charges); trade rows name the position (template, e.g. "Short straddle"), and money exits carry `check_gap_min` (minutes between stored chain prices: a fast move between two closes past the limit; Step 5 says so). The option-leg story also has "Your money, minute by minute" (owner 21 Dec "ui ux must be easy to understand so that analysis why fails"): position.run(path=True) gives the money after charges at the start and at each stored chain price; ir_eval `_legs_story` adds the expiry ("expires tomorrow"), how ATM was picked (future → strike vs the index), a one-line why, and a `pnl_path` chart (limits as lines, the close point, "Crossed −₹700 between 09:21 (−₹517) and 09:23 (−₹1,544)…", a row per stored price) drawn by story.js `pnlPathHtml`; Live locked behind THE gate in `config/strategy_stages.json › live_gate` (owner 23 Dec: 30 paper trades, paper close to backtest, grade A/B, one config for every market; Laravel `Strategy\Support\LiveGate`).

### Earlier: plan (20 Dec 2026)
Owner paused the single-leg items and asked for a multi-leg plan: ONE builder with a "What you trade" part (legs), the
Opstra-style cockpit (chain pop-up B / S, templates, payoff + sliders, Greeks est., replay a day), every picker from a
library (SC-1 R19). Plan: Claude Doc "Multi-leg strategy builder plan" (https://claude.ai/artifact/5eATVibDt6GNAVDdPV7EDw);
mockup `docs/AiBot/TradeGenomeSentinel/mockups/119_multi_leg_builder_mockup.html`. Waiting: owner review of mockup 119.
Owner ticked: one builder (not a separate option page), NIFTY first. Paused single-leg items: deploy of f48f9cbd engine
fixes, Mark Library pieces from drafts 12–16. (The 3 failing test_sentinel_viewer_mtf tests were fixed 21 Dec: the harness lacked the autoPrice stub added by db9a1bd8.)

## The one rule
**Search, then extend. Never build a parallel copy.** If something here nearly fits, extend it. If you're not
sure, ask the owner. Mistake that created this page: [[feedback-check-existing-first]].

**Thumb rule (owner 17 Dec 2026): global sessions everywhere.** Every session, market open / close, range or time window
(strategies, engines, pages, the builder, AI drafts) comes from `config/sessions.json` (doc 75); a missing one is added
there first, never written in code. SC-1 R17, memory `feedback-global-sessions-everywhere`.

## Map: "I want to…" → use this

| I want to… | It exists here | Read first |
|---|---|---|
| Create or test a **strategy** | Sentinel lifecycle: plan → experiment (`exp/<name>` + `~/sentinel/tg-<name>`) → live → retired / deleted | `docs/AiBot/TradeGenomeSentinel/81_STRATEGY_CREATION_AND_DELETION_RULE.md`, memory `strategy-lifecycle`, `feedback-research-pattern` |
| Know the **bias** (MTF labels) at any moment / of any setup, any market | `market_bias_runs` (label runs) + `setup_biases` (per setup), `context/bias_record.py`; RULE: every new strategy + market records it. On the chart: the Higher-timeframe context panel (`viewer/static/mtf.js` + `context/trader_view.py`, doc 72); its 1D day follows the market's calendar (CME 18:00 New York, NSE 09:15–15:30, since 10 Dec); NIFTY 4H / 1H build from whole days since 7 Dec (4H about 16 Dec, 1D about end of Dec) | doc 106, doc 72, memory `bias-record-rule`, `mtf-bias-doc72` |
| **Grade** a strategy's setups A / B / C (every live strategy × market, THUMB RULE 10 Dec) | `config/setup_grades.json` (recipes + `studied`), `context/setup_grade.py`, Strategies page Grade A / B / C card (backtest · paper · your trades), drift checks `tracker.grade_checks` (health), daily drift alert Lens `grade_watch` (from 08:00 IST); every live cell studied 14 Dec (`strategy_library/GRADE_STUDY_2026-12-14.md`); going live = a grade study the same day | doc 106 §6, doc 81 §4 step 5, memory `feedback-grade-every-strategy` |
| Know **how to research** without fooling myself | 12 lessons: fees first, random control, pre-registration, sealed test, walk-forward, replication… | memory `strategy-research-lessons` |
| Work with **scheduled news** (Fed, CPI, jobs, EIA…): times, past reactions, actual numbers, the order book at the release | News Risk Engine `bots/tradegenome_sentinel/news/`: calendar `storage/bot-sentinel/news/calendar.json` (official + Forex Factory), past reactions `news/reactions.json` (per event × market), severity `news/impact.py`, actual numbers `sentinel_news_actuals` (`news actual`, entered by hand), order book −5 → +15 min around every release (job `news-book`, `news/book.py`, `storage/bot-sentinel/news/book/`). A strategy reads release times from here (example `alerts/newsbr.py events()`) — never its own list | doc 62, doc 107 §4, memory `news-risk-engine` |
| Store a strategy's versions, runs, reviews | Strategy library: `docs/AiBot/TradeGenomeSentinel/strategy_library/`, code `bots/tradegenome_sentinel/library/` | doc 48 |
| Compare **backtest vs paper vs real**, or report **a period** (yesterday, this week, last month, a day range) | Strategy tracking: `bots/tradegenome_sentinel/strategies/registry.json` + `tracker.py` + `periods.py`, page `/strategies` (period selector, 5 Dec) | doc 49 (§9 periods), doc 76 (sessions) |
| Show a **note on the chart** (an alert, an alert link's words, Replay notes) | `chartNote()` in `viewer/static/app.js` (`#alertbanner`): one solid line top left, ▾ opens, ✕ closes (owner 16 Dec: never over the candles). Dark / light on a phone: ☰ menu row | memory `feedback-chart-note-no-cover` |
| See **one trade as a story** (how it started, each day, the result; plain words) | The chart's Story view (doc 89 / 102): every strategy's engine sends `story()`; RSI 52/32 for every backtest trade + paper position (Strategies page "story ↗"); options parts (bet, legs, money by day) in `story.js` for any option rule. Header switch 🔬 Analysis · 📖 Story · 🎯 Trading + story links open in Replay (mockup 108 C; LIVE 10 Dec 2026). Owner 10 Dec: NO extra learning marks — only the strategy's numbered steps, chart clear, a layman's story; under the last step "Why it hit the SL / TP" from the path, news, trend and record (`viewer/story_why.py`, built 14 Dec, live since the 14 Dec viewer restarts) | doc 102 (§6, §7), doc 104 §3, mockup 108, memory `chart-story-doc102` |
| **Trading charges** (brokerage, STT/CTT, exchange, SEBI, stamp, GST) for NSE/BSE options + futures, MCX, equity; brokerage Kotak ₹10, Fyers ₹20, Zerodha as listed, any other ₹20 | `config/option_charges.json` (dated versions; Zerodha's published rates are the standard since 15 Dec, the owner's Kotak screens kept as records only) read by `bots/tradegenome_sentinel/options/charges.py` — the one owner; never write rates in code. Every India segment + broker since 15 Dec (Zerodha standard, brokers differ only in brokerage). **Monthly check** of zerodha.com/charges: `options/charges_watch.py`, timer `tradegenome-charges-watch` (1st, 04:10 IST); a change adds a dated version to `storage/bot-sentinel/charges/auto_versions.json` (read beside the config) + one Telegram note; unreadable page = no change + 'manual check' note | doc 104 §2 |
| **Auto / one-click** trading | Sentinel auto trade, always "as tested"; a missed ▶ Place expires after 5 min; ↻ Take it late / reply "take" offers it once more while the strategy trade is open (same SL/TP, no chase limit, size cut at the PIN if price ran) (doc 109, live 10 Dec 20:17 IST). PIN keypad: one kept-open Telegram connection, keys never lost, PIN sent as one message (fix d3022e05, 7 Dec, after the lost NATGAS Place) | doc 101, 98, 99, 109, memory `place-sl-pin` |
| See everything in one place | Sentinel home page: https://t40.taila10275.ts.net:8760/ (research folders list themselves) | memory `home-page` |
| The installed app's **launch screen** (eye + name "tradeGenome") | Android draws only the icon (`app-icon-*.png`, manifest `config/app_map.json`); the first app page of a launch then shows the eye + "tradeGenome" for 1.2 s: `launch()` in `home/static/tgshell.js` + `.tg-launch` in `tg.css` (theme tokens, light + dark), `?launch=1` shows it in a browser (17 Dec) | memory `app-launch-screen` |
| **Add a market** to Sentinel | `config/markets.json` (THE market registry: label, names, slug, port, alert distances, archive, account) read through `bots/tradegenome_sentinel/markets.py`; identity in `contracts/venues/<venue>.json`; engine facts in `instrument/profile.py`. Never a market list in code. A row with `"stage": "building"` (NIFTY until doc 103 step 7) is seen by `markets.get()` / `every()` only, never by what runs markets | test `test_sentinel_markets_registry.py`, doc 31 |
| Get **candles** (any market) | MySQL `instrument_bars` (1-min and up). NIFTY index 1-min from 20 Aug 2021; **India VIX** (NSE:INDIAVIX:INDEX, id 52935) 1-min collected live from 6 Dec 2026, history back to 21 Dec 2022 (filling to 5 years); BANKNIFTY / FINNIFTY / MIDCPNIFTY days from SmartAPI history (6 Aug–about 4 Dec) end at 15:14 (open owner question, TODO 9 Dec); MCX, CME, CoinDCX markets | `docs/api-work/` (02_CURRENT_STATE, 18_THREE_SOURCES_ONE_TRUTH) |
| Get **crypto funding rates** (perpetual funding per pair) | MySQL `market_funding_rates` (venue, pair, rate, estimated_rate, mark_price, captured_at UTC), recorded every 15 min since 23 Dec 2026 by `php artisan market:funding-rates` (`MarketData\Acquisition\Services\FundingRateRecorder`, CoinDCX public prices `fr` / `efr` / `mp`, pairs from contracts/venues/coindcx.json; switch `marketdata.funding.enabled`). Tests charge funding only from that day | Crypto builder plan https://claude.ai/artifact/79zVddmHsZKVeTvUdybKMr |
| Get **option chains** | MySQL `option_chain_captures` + `option_chain_strikes`: intraday (Kotak, SmartAPI) from 12 Jun 2026 for NIFTY, BANKNIFTY, FINNIFTY, SENSEX, CRUDEOIL, NATURALGAS; MIDCPNIFTY from 6 Jul, MCX GOLD / SILVER from 8 Jul, a few stocks from 20–31 Jul; nearest ~3 weekly expiries, plus monthly / quarterly ± N strikes per product from the Control Center (8 Dec); MCX captured as two parallel runs (7 Dec). Feed Guard repairs a partial chain itself (`feedguard/guard.py`) | `docs/MD-2_OPTION_CHAIN_WAREHOUSE.md` |
| Use a **session, market hours or a time window** (Asia / London / NY, Globex / pre-Tokyo range, initial balance, NSE / MCX hours, kill zones, the CME day) | THE session catalog `config/sessions.json` (doc 75): Python `session_catalog.py`, Laravel `SessionCatalog.php`, pages `session-catalog.js` + `sessions.js`; one cross-language test. THUMB RULE: never a clock time in code; add a missing session here first. Since 17 Dec (sess-1.2) also `named` anchors + windows (pre-Tokyo / Globex range, initial balances, NY cash, CME day, NSE / MCX day) read by `resolve()` in Python and PHP; the builder's "When: a session" lists them per market. Previous day / week / session LEVELS: `config/levels.json` + `strategies/levels.py` + `LevelRegistry.php` (SB-4 §7a); several levels at once (Globex range + Tokyo IB + previous day …, sweep / break of any): the `marks` block "Mark levels" (SB-4 §7a.2); the same ranges on the Sentinel chart: ⚙ → Sessions → Session ranges (`sessions.js namedRanges`, doc 75) | doc 75, SC-1 R17, memory `feedback-global-sessions-everywhere` |
| Use an **indicator, structure level or zone** (EMA, SMA, ATR, RSI, VWAP, swings, equal highs / lows, round numbers, trendlines, FVG, order blocks, supply / demand, volume profile, fib, pivots / CPR, open lines, options / event levels) | THE Mark Library (SB-4 §7d; skeleton + open lines + round numbers BUILT 19 Dec, the rest piece by piece): catalog `config/marks.json`, Python `bots/tradegenome_sentinel/marks/` (one calculator per mark), Laravel `MarkCatalog.php` (replaces `LevelRegistry.php`), JS copy only for marks the chart computes live. Today's copies to reuse until moved: EMA `strategies/ir_eval.ema_series`, ATR `state/indicators.atr_through`, swings `state/swings.py`, FVG / order blocks lq-0.5 zone facts. THUMB RULE: add a missing mark here first, never a private copy | SB-4 §7d, SC-1 R18, memory `feedback-mark-library-everywhere` |
| Know a market's **identity / trading days** | Laravel: `instruments` (tick, lot_size per contract, expiry; NSE from the Kotak scrip master), `trading_calendar` via `App\Domain\MarketData\Identity\Services\TradingCalendar` (NSE_IDX only from 25 May 2026, MCX_FUT from 8 Jul 2026), `php artisan` calendar keeper | `docs/api-work/` |
| Get **NSE/BSE EOD option prices (bhavcopy)** | `App\Domain\MarketData\Bhavcopy\*` + `BhavcopyBackfillService` → `option_chain_captures` source=bhavcopy: NIFTY EVERY expiry from 2 Aug 2021 (config `all_expiries`; legacy NSE format before 2024), other underlyings nearest expiry from 29 Jun 2026; daily job `market:backfill-bhavcopy` | `docs/MD-2_OPTION_CHAIN_WAREHOUSE.md` |
| Get **database access** | Credentials in `~/sentinel/tradegenome/.env` (DB_* names; read-only queries; strip `\r`) | — |
| Use a **broker** | NSE: Kotak Neo sidecar (`sidecar/`, KN-1). Crypto: CoinDCX (Sentinel `account/`). Alt: SmartAPI, Fyers | `docs/KN-1_KOTAK_NEO_FEED.md`, docs 36/38 |
| **Run tests** | Targeted files only (memory `run-targeted-tests-only`), in the WORK copy. Full real-history proofs are marked `slow` and skipped by default: run them with `--slow` (about 30 min or more); they run every night at 04:40 IST (`ops/linux/run_slow_tests.sh`, `sentinel-slowtests.timer`, log `storage/bot-sentinel/logs/slow_tests.log`, ops Telegram on failure). After `requirements.txt` changes, update the work copy's venv too: `uv pip install --python bots/.venv/bin/python -r bots/tradegenome_sentinel/requirements.txt` (the venv has no pip; experiments run on the live venv) | `bots/tradegenome_sentinel/tests/conftest.py` |
| See a chart's **live price** (forming candle moving) | CoinDCX markets: trade stream in the viewer (`live/ticks.py`); NIFTY: Fyers tick job `sidecar-fyers/ticks.py` → Redis `md:ticks` → viewer `BusTicks`; opt in per market with `live_ticks` in config/markets.json; display only | doc 11 §12, memory `live-price-stream` |
| Keep the **feed** whole (lost / partial minutes, stuck runs, broken chains, site down) | Feed Guard `bots/tradegenome_sentinel/feedguard/` (unit `sentinel-feedwatch`): incidents (`incident.py`), chain completeness (`chains.py`) and self-repair of a partial chain (`guard.py`: resyncs the broker's instrument list, never deletes), partial minutes = 'partial, data kept', stuck capture runs stopped, nightly dataset (`dataset.py`), public site uptime watch every 5 min (`public_site.py`, live 12 Dec), viewer restarts on request (`viewers.py`) | `docs/api-work/17_ZERO_LOSS_FEED_PLAN.md` (Self-repair), doc 18, memory `feedback-feed-100-every-session` |
| Keep Sentinel **fast** (slow pages, memory, swap, CPU hogs) | Feed Guard speed watch `feedguard/speed.py` (every 30 s, in `sentinel-feedwatch`): heavy chart / low memory → one-at-a-time viewer restart by itself; slow-but-not-heavy and CPU hogs → Telegram with numbers (code look). Profile with py-spy (work venv) | memory `speed-watch`, docs/TODO.md 10 Dec |
| Add **many strategies** (1 a day / 4 a week) without slowing Sentinel; public paper results | Strategy factory plan doc 110: contract `md:live:<market>` (worker, doc 96 step 2), one shared runner, numbers on trade close, backtest queue, public site. PLAN; step 1 BUILT 10 Dec: Strategies numbers come from job `sentinel@strategy-stats` (`strategies/stats_job.py`), viewers only read | doc 110, memory `speed-rule` |
| Show strategy tests to the **public** (YouTube viewers): claim vs test, verdict, replay, paper | Strategy Truth Lab plan doc 111 (education only: no recommendations, no live signals, no paid alerts); public section `/lab` (Laravel `app/Domain/PublicLab`, `app/Livewire/PublicLab`) LIVE at https://thetradegenome.com since 13 Dec (Hetzner, lab-only mode, memory `public-site-hetzner`); mockup 111 v2; a trade's replay = Sentinel's own Story view (`story.js` + `story.css`, hosted by `resources/js/lab-story.js`): change the story there once, both pages follow | doc 111, memory `truth-lab` |
| Publish strategy results **to the public site** (files the Laravel public section reads) | `bots/tradegenome_sentinel/publiclab` (job `public-lab`), contract `contracts/public_lab.schema.json`, config `config/public_lab.json` (SEBI 30-day lag, tags, forbidden words) | doc 111 §8, memory `truth-lab` |
| Test a **visitor-requested** strategy (backtest queue) | `strategies/bench.py` (fees, 1,000 same-risk random runs, sealed last 2 months, 2nd market) → `storage/bot-sentinel/public-bench/`; rules module `strategies/lab/<engine>.py`; queue note `publiclab/queue.py`; commands `publiclab bench` / `publiclab queue` | doc 113 |
| Turn a **YouTube strategy video** into a rule draft (AI drafts, owner approves) | `publiclab/draft.py` (Gemini API, key `~/.config/tradegenome/gemini.env` on the T40, model fallbacks, timed transcript, raw reply kept); `publiclab draft <url>` for the owner's own link, nightly queue for requests; Laravel `lab:draft-import` / `lab:draft-decide`; Telegram ✅ / ✖ / Reopen | doc 113 §1b, SB-3 |
| **Strategy factory**: a video's reading set tested in one go → verdict (passed / promising / failed, tries counted) | `publiclab/factory.py` (after every draft import), Laravel `BuildReadingSet` + `lab:factory readings|verdict|check`, `lab_rule_drafts.readings / verdict / family`, `ir_eval.past_irs` + `strategies/features.py` | SB-4 §7b–7c |
| **Test now** from the admin control panel (official or a 3m / 6m / custom look) | Laravel `strategy_test_runs` + `strategy:test-runs`; Sentinel `publiclab/testruns.py` in the public-lab job, `bench.explore` | doc 113 §1d, SB-3 §4c |
| A block rule **on paper** (cards + paper record) | `alerts/irpaper.py` + `pass_irpaper` (alerts job), `ir_eval.past_ir(live=True)`; Laravel `strategy:stages` | doc 113 §1e, SB-3 §4d |
| **Build or change a strategy** from dropdowns (strategy builder skeleton, crypto; mockup 117) | Laravel `App\Livewire\Admin\StrategyBuilder` at `/admin/system/strategy-builder` (menu Strategies › Build a strategy; `?draft=<id>` opens a draft), saves through `PublicLab\Actions\SaveBuiltRule` into `lab_rule_drafts` (model `builder`); same blocks (15 with `candle_pair`, 15 Dec; 16 Dec: EMA touch, candle shapes doji / hammer / strong, run-first ATR, no-zigzag filter) and rule format v1 (+ `day_limits`: stop after N losses / N in a row, or switch chart after N losses), checks by `IrValidator`, plain words by `IrRenderer`; replaces the raw block editor on the drafts page. Markets: CoinDCX + `nifty` (PRIVATE, never on the public lab). Drafts carry the video transcript (times link into the video); rules that don't fit show amber with "Ask for this piece" (`rule_piece_requests`, `php artisan lab:pieces list|added`); saving with unfitting rules adds a "Tested without" note. 16 Dec (SB-3 §4f): the rule's examples on a chart beside it (`BuilderChart`, Sentinel job `sentinel@builder`, 30 days, Story view) and "Start from a video" (`BuilderVideo`), LIVE 16 Dec; 17 Dec (SB-3 §4g, mockup 118): the rule as a picture (`RulePicture`), checks in plain words that jump to the setting and "Fix it for me" (`IrDoctor`), AI drafts mend a missing step on import | SB-3 §4e, §4f |
| Write a strategy's rules as **blocks** (AI draft → owner approval → test) | Laravel: `contracts/strategy_vocabulary.json` (the 15 blocks) + `contracts/strategy_ir.schema.json` (rule format v1, semantics in its description), `app/Domain/StrategyCompiler/Blocks` (validator, plain-words sheet, hash), `strategy_versions.ir` (never changed), `lab_rule_drafts`, `lab:draft-import` / `lab:draft-decide`, admin Test requests page (an approved draft = the strategy's control panel: Test now → `strategy_test_runs`, Sentinel via `strategy:test-runs`, SB-3 §4c; Start / pause paper → `strategy_stage_changes`, Sentinel via `strategy:stages`, paper record file, SB-3 §4d); Sentinel only evaluates approved exports in `storage/bot-sentinel/strategy-ir/` | SB-3 |
| **Restart the Sentinel charts** yourself (one click, or Telegram with PIN) | Operations Center card `App\Livewire\Market\SentinelChartsCard` + `App\Domain\MarketData\Services\SentinelCharts`: writes the Feed Guard's `storage/bot-sentinel/logs/viewer_restart_request.json` (same as `feedguard restart-viewers`); the guard restarts one at a time. Telegram `/restart` (`decisions/restart.py`, built 14 Dec) LIVE since the `sentinel@decisions` restart 16 Dec 16:28 IST | mockup 116, memory `feedback-restart-viewers-via-feed-guard` |
| **Deploy** a change to the T40 | Verified checklist: pull, Feed Guard viewer restart, only the units that load changed code, config:cache, health | memory `deploy-procedure` |
| Cut a chart viewer's **memory** / split the build into a worker (doc 96 W2) | Compute worker `live/compute_worker.py`: shadow, or `worker` = only history owner + `md:live:<m>` (contract `contracts/live_result.schema.json`) with the viewer as a thin `--role page` (switch `live/compute_markets.json`, procedure doc 96 §7), saved replay days `viewer/replay_store.py`; cache values shared on load (`data/loader.read_cache`, 10 Dec); measured costs + memory-neutral plan in doc 96 §7 | doc 96 §6–7, memory `chart-memory-w2` |
| Continue **NIFTY into Sentinel** (live like gold) | doc 96 speed work done; build per doc 103 (7 steps, per-market calendar first) | `docs/AiBot/TradeGenomeSentinel/103_NIFTY_LIVE_MARKET_PLAN.md`, memory `nifty-into-sentinel` |
| Build any **screen** | Design system DS-1 | `docs/DESIGN_SYSTEM.md` |
| Know Laravel vs Sentinel ownership | Laravel = product shell + system of record; Sentinel = every engine/worker | `docs/ONE_PRODUCT_PLAN.md` |

## Live now
Strategies on Sentinel (CoinDCX gold, silver, natgas, crude): EMA5 snap-back, EMA buy 15M, EMA200 trendline F1,
FVG after CHoCH, **Asia box breakout** (gold, paper from 9 Dec, doc 105), **Asia sweep FVG 5M** (gold, paper from 11 Dec, doc 112: 13–17 NY box sweep → 5M shift + FVG limit, target the other box side), **News bracket** (gold + silver, paper from
10 Dec, doc 107: Fed / CPI / jobs OCO bracket; not automatable in 1.0). Adding a strategy touches ~25 engine-name lists
(alerts, store, board, cards, decisions, protect, status, lens, viewer, home, tracker, registry, Laravel `SentinelSetup`,
tests): copy the newest go-live commit (Asia sweep FVG 11 Dec, news bracket `3e09463f`, Asia box `f1864026`) as the checklist. **NIFTY: RSI 52/32 options on paper from 7 Dec 2026** (doc 104; the first option strategy: live Kotak
option quotes + NSE daily closes `options/kotak_chain.py`, strike by delta `alerts/rsi5232.py` — extend these for the next
option rule). Every RSI 52/32 trade has a plain-words Story (doc 104 §3, 6 Dec). **Version 0.2 (sit out the signal after a ≤5-day
flip) runs on paper beside 0.1 from 7 Dec 2026** (doc 104 §7, registry `rsi-5232-nifty-02`; one engine, `rsi5232.VERSIONS`).
T40 is the only live server.

## Designed, NOT built or not used (don't start a parallel version; ask the owner first)
- Laravel Strategy Lab, the original Strategy Compiler design, Forward Test FT-1 (`docs/strategy-lab/`, `docs/strategy-compiler/`).
  The tables exist but backtests and forward tests are empty. In practice Sentinel replaced them. NOT paused: the SB-3 rule
  blocks (`app/Domain/StrategyCompiler/Blocks`, `strategy_versions.ir`) and the strategy builder skeleton, both in the map above.
- **Option Strategy Lab** (`docs/option-strategy-lab/OPTION_STRATEGY_LAB.md`): multi-leg legs, strike rules,
  expiry/rollover, payoff. Design only, paused 28 Jun 2026. **Reuse it for any option strategy.**

## Known gaps (the real to-do list for new work)
- **Kotak order placement is not built** (sidecar is read-only; the SDK has place / modify / cancel / margin). Needed
  for One-click / auto on NSE (doc 104 §5); SEBI retail-algo rules (static IP, algo id) to be confirmed with Kotak.
- Intraday option capture holds only the nearest ~3 weekly NIFTY expiries: next monthly / quarterly contracts have no
  intraday history (strategies holding them get live quotes on demand, doc 104).
- One-off study done outside the repo (2 Dec 2026): Nifty 1h RSI monthly credit spread, `~/work/nifty-rsi-backtest/`
  (about break-even after costs). Superseded by doc 104 / `strategy_library/entries/rsi-5232-nifty` (same signal).

## Finished experiments (lessons kept; don't redo)
EMA 5/9 hammer, EMA20 reclaim 5M, Trend Rider, FVG wait, EMA5 near, FCR break, SBR, gold up-moves, SMC OB + fib,
Asia sweep → 1M MSS + FVG (10–11 Dec): no edge on 1M (fees); the 5M reading went live on paper (doc 111).
Details in the matching `docs/memory/*-research.md` / `*-status.md`.
