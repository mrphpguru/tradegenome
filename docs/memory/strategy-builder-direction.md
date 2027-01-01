---
name: strategy-builder-direction
description: Owner's direction for the general strategy builder (14-16 Dec 2026): scope, order, limits
metadata:
  type: project
---
- 14 Dec 2026 (owner): stop one block per video. Build ONE general, user-friendly way to create, change / optimise
  and test most strategies. Mockup 117 (`docs/AiBot/TradeGenomeSentinel/mockups/117_strategy_builder_mockup.html`):
  Build, India pack with options, Optimise (optimise only on dev months, never the sealed 2 months).
- Order: crypto (CoinDCX) first; India pack (NIFTY, MCX, options as the trade instrument; options can NOT be left
  out) after. Other users will build too and see results on OUR collected data, with no broker.
- Go slow: skeleton → owner review → next piece. "No coding" until he says go in words; he said go for the skeleton
  (14 Dec) and for candle pair, transcript, Ask for this piece, NIFTY private tests, day limits, charges (15 Dec).
- Not yet (needs his go): chart preview, templates from the SB-3 blocks, optimise, India pack UI, user accounts.
- Live engines (asiabo, asiafvg, emabuy, ema5, trend200, fvg, newsbr, rsi5232) stay as they are; one moves to the
  builder only after trade-for-trade parity + his yes. Fit check 14 Dec: ngfvg (cancel-if), trend200 (trendline),
  newsbr (news time + bracket) need small general pieces.
- 15 Dec (owner): NIFTY tests on our data are fine PRIVATELY: TradeGenome is first for his own trading; only
  free-to-publish things go public, decided at launch. Licence questions (Fyers terms, NSE feed) wait for the lawyer.
- Charges (15 Dec): Zerodha's published rates for every broker; only brokerage differs (Kotak 10, Fyers 20, other 20).
- 16 Dec (owner "implement this on builder", TLM Strategy Pro video): a video request = draft it (`publiclab draft <url>`
  on the live copy), add the missing GENERAL pieces (EMA touch, candle shapes, run-first ATR, no-zigzag built 16 Dec,
  SB-3 §4e), test the builder on phone + laptop, deploy only on his yes, then finish the draft in the builder.
- 16 Dec evening (owner): wants (1) the strategy shown on the chart while building (2–3 example trades from our data)
  and (2) a 'start from a video link' box on Build a strategy. "Plan first": plan sent 16 Dec 20:45 IST (Show on chart =
  unsaved rule → Sentinel → 3 examples in the shared Story chart; video box = same Gemini draft, cap 5/day); waits for go.
  16 Dec 20:50 IST owner: "No code, only discussion, once finalized then coding". Wants chart SIDE BY SIDE with the builder
  (proposed: laptop two columns, phone Rules|Chart switch, auto redraw ~2 s after a change, tap a step to light it up) and
  each rule line marked 'from the video (m:ss)' vs 'our choice' (amber).
- 16 Dec evening: owner "Ok let's do it, keep user friendly and easy to understand what he is building" → BUILT
  (SB-3 §4f): chart beside the rule (3 examples, 30 days, auto redraw), video box, origin tags. Deploy waits for his yes.
- 17 Dec (owner, after draft 11): "it is next to impossible to build"; wants what the AI read shown as a PICTURE.
  Proposed (no code yet): a program-drawn rule sketch per draft (one small drawing per block, numbered, video times,
  red dashed 'missing' parts with one-tap fixes), above the real chart and the dropdowns; AI drafts self-check refs.
  Offered a mockup first; waits for his answer.
- 17 Dec: owner approved mockup 118 → BUILT (SB-3 §4g): rule picture, checks that jump + fix, AI drafts self-mend.
  Lesson: the owner judges the builder by whether a layman can finish a video draft; plain words + one-tap fixes first.
- 17 Dec: sessions come only from the global catalog (thumb rule); builder steps pick 'A session' (SB-3 §4h).
- 18 Dec: SB-4 strategy factory plan (docs/strategy-builder/SB-4_STRATEGY_FACTORY_PLAN.md, Claude Doc "Strategy factory
  plan"). DECISION (owner asked me to decide as product owner): Passed strategies go to PAPER automatically (max 5 at
  once, daily note with Stop, grade card + drift alert); Promising waits; one-click / auto (money) ALWAYS the owner's yes.
- 18 Dec: owner: "it must mark Globex and Tokyo IB … I want this properly" → `marks` block (SB-4 §7a.2). Lesson: a level
  the video names must show on the chart WITH ITS NAME, and P1 is checked on real days (winter + summer) before saying live.
- 19 Dec: owner: "We will not have NQ; we will test strategy on our data gold silver etc" — no Nasdaq market, no outside
  reference history; P4 fidelity counts only video examples that fall on our markets and dates (SB-4 §7e).
- Open: paper → live gate (30 paper trades within the backtest range?).
- 20 Dec (owner, on the deployed multi-leg page d4537f3d): "very complicated and totally differ from mockup". The options part was bolted into the long single-leg form (video, market and time, steps, tall leg cards, entry/stop/target) instead of mockup 119's cockpit (market strip, Build/Replay/Test/Paper, 1 When · 2 What you trade · 3 Close, payoff beside). Live page 3,839 px vs mockup 1,426 px at 1366. Rule: compare the built page with its approved mockup side by side BEFORE shipping; same order, same density. Comparison: /mnt/project-files/multi-leg/compare/. Architecture doc (owner asked for it after "we are lost"): https://claude.ai/artifact/Nc1wvdsevpMcAKKSPvySQH; MCX = data + charges + sessions only (no market entry, chart or underlying yet).

**Why:** one general builder scales to many strategies and users; per-video blocks dead-ended.
**How to apply:** extend `StrategyBuilder` / SB-3 blocks / `ir_eval`; a missing piece is asked for ("Ask for this
piece") and built as a general block, never a one-off; check START_HERE "Where we are" first.
- 20 Dec (owner, photo of a "Start building a strategy" screen): ONE builder, a different view per market. Built the first screen with no mockup at his word ("No mockup build it first screen"): market cards NSE / MCX / Crypto from config/market_packs.json (MarketPacks), then asset, trade (options / futures / perpetual), timeframe chips (15M preselected), optional auto name, Change market (steps stay, legs restart). Only step 1 changed; step 2 (the builder) still waits for his yes to match mockup 119.
- 20 Dec 21:57 IST (owner): trade choices are Options, Futures and **Hybrid** (buy/sell a future and hedge it with options), "same in MCX too". Built as trade 'hybrid' in market_packs.json + template group 'hybrid' in positions.json (future + put hedge, future + call hedge, covered call, collar).
- 20 Dec 22:30 IST (owner): step 2 for NSE / MCX like his Opstra-style tester (coordinator's slim layout, his "yes"), and a separate view per market ("better flexibility to manage"): partials/markets/nse|mcx|crypto, one engine and library underneath. Replaces the mockup 119 rebuild question.
- 20 Dec 23:15 IST (owner): chain pop-up allows multiple selection and shows delta / IV; IV and delta come from Sentinel (builder._est), never a JS copy of the IV solver.
- 20 Dec 23:30 IST (owner): OI bars in the chain pop-up (calls and puts, scaled to the largest OI shown); OI read by options/history.py.
- 21 Dec (owner "Bring expiry selection on option chain … buy sell from multiple expiry"): expiry tabs in the chain pop-up; picks span expiries; each leg keeps its expiry rule. Sentinel builder.legs `chains`.
- 21 Dec (owner "Yes Build ui ux very easy to understand for non tech people / Simplicity is the key of trade because every trade is a story"): Step 3 = Start (steps) + Only if (ir.only_if, own timeframe each, waits for the next start) + Guard rails, shown as a Start / Only if / On story. RSI step + only-if blocks in the vocabulary; India VIX not collected yet.
- 21 Dec (owner, mockup 120 approved with ONE Story/JSON box): Step 3 'When should the trade start?' is its own sentence screen (Start tiles, Only if All/Any, Don't trade when). Never bolt new sections onto the old rule page; build the approved picture.
- 21 Dec (owner): "Which way?" = Buy-if / Sell-if boxes (AND inside a box, OR between boxes of a side); the IR key is `ways`. Neither = no trade at that start.
- 21 Dec (owner): Step 4 "When to exit?" = Close the trade when (first wins) / While it's open / Near expiry; money on ₹ for the whole trade by default (also % of premium, chart points); a stop on each leg in the first build. IR: position.exits lock_*/half_*/before_expiry_days, position.leg_stop, exit blocks time_in_trade + signal_flip, target kind points.
- 21 Dec (owner): Step 5 "Your trade, start to end" = 4-part story with red missing points that jump to their step, Save → Backtest → Paper → Live (locked; gate defaults 30 paper trades / close to backtest / grade A-B until he sets them), plus Trade numbers (prob. of profit, max P/L, RR, breakevens, net credit; margin "Coming soon" because it is not collected: never a guessed number).
- 21 Dec (owner "Ok to go save and backtest and paper test"): option legs go on paper like chart rules (alerts/irpaper + options/position.run on the live chain, ₹ record `unit "inr"`). A clock start off the candle grid (09:20 on 15M) uses the 1M candle closing then. Paper for legs runs in the alerts job: deploy needs an alerts restart, which needs the owner's yes.
- 21 Dec: option-rule trade stories tell the legs and the ₹ result; trade rows name the position ("Short straddle"); a loss can close past its ₹ limit because the stored chain prices come every few minutes (shown on Step 5). A Python change to ir_eval reaches the chart's story only after the owner restarts that viewer.
- 21 Dec (owner: "ui ux must be easy to understand so that analysis why fails"): every option-leg trade story shows why: "Your money, minute by minute" (money at each stored price, limits, where a limit was crossed between two prices), the expiry, how the strike was picked, and one plain line on why it lost.

22 Dec 2026 (owner): NSE full cycle done; MCX full cycle next, own MCX view on the same engine. Plan (no code yet):
https://claude.ai/artifact/XXujjVVWcbtstdLRqcLdws — phases X0–X6, crude first. Waiting on his answers to 5 decisions.
22 Dec 23:02 IST (owner): MCX = collect main contracts only (GOLD, SILVER, CRUDEOIL, NATURALGAS); minis are priced from
the main contract, scaled by their own lot and price unit. The builder lists only instruments we collect; MCX close and
expiry time come from trading_calendar per date (23:30 / 23:55); "close options N days before expiry" is a setting.

- 22 Dec 23:25 IST: MCX full cycle LIVE on the T40 23:43 IST at 5c7598fb: size row on step 1, minis/petal/guinea priced from the main contract via `sizes[].per_point`, MCX close from sessions.json, rolled front future, signal_future leg for MCX futures, paper via rule-only markets. Story chart for MCX not built (no viewer). NIFTY paper candle bug fixed at the same time.
- 23 Dec 00:50 IST: after an MCX test reached 6.6 GB on the T40, the chain reader keeps only a few days and every test process is capped (2,500 MB, 30 min); stale 'running' runs are failed. Rule: never cache a whole test window in memory.
- 23 Dec 07:00 IST: crypto builder plan (doc https://claude.ai/artifact/79zVddmHsZKVeTvUdybKMr): own Step 2 for perpetuals (size, leverage, wallet, money after fees + funding), phases C0–C7, gold first; waiting on Austin's 6 decisions; no code.
- 23 Dec 07:25 IST owner's crypto decisions: size fixed or % (user picks), leverage user picks (default 1×), wallet default INR, funding rates collected now, live gate in config/strategy_stages.json for every market, no instrument order (any strategy, any instrument).
- 23 Dec 07:55 IST: funding rates collected from the deploy on (market_funding_rates, market:funding-rates every 15 min); tests can charge funding only from that day.
- 23 Dec 08:45 IST (owner "Ok build … use library, config, no hard coding; if not available add first"): crypto view built from mockup 122 v2. Library first: config/perp_rules.json (wallets, size modes, test wallet, leverage, liquidation 0.9, fees) read by PerpRules.php and perp_rules.py (bench.FEE and auto/gates LIQ_MM now read it, same values). ir.money on crypto rules. Six steps Market · Start · Which way · How much · Exit (day brakes + funding switch 'being built') · Check (before / testing / after: money, all-numbers table, bad days, real or luck, ladder). BacktestNumbers derives money from net R. Still being built: funding in tests, close-before-funding, day ₹ stop, manual/dry/one-click for builder rules. NSE/MCX unchanged (e2e passes all three).
- 23 Dec 15:30 IST: rule engine version in config/strategy_stages.json › rule_engine (raise by one when an ir_eval fix changes what it finds); an official test by an older engine can run once more ('Test again on the fixed engine'). Crypto ₹ figures are derived on the page from ir.money (result.money is only for option legs).
- 23 Dec 16:00 IST: crypto Start reads as one plain sentence ("a 15-minute candle closes above the 20-period average line (EMA 20)"), words from the vocabulary (timeframe_words, condition.plain), one writer IrRenderer::plainStart. Owner rule (23 Dec): everything goes in the library for all and everywhere, never a one-off fix: the EMA warm-up fix becomes ONE Mark Library EMA for chart, builder, backtest, paper; live strategies switch only after trade-for-trade parity + his yes.
- 23 Dec 17:30 IST: ONE library EMA (Mark Library ema-2) for chart, builder, backtest, paper; rule engine 3; warm-up 5 × period read back (a 15M EMA 200 now fires); short history is said in words on Step 6. engine_diff.py lists which saved rules move (to run on the T40).
- 23 Dec 16:50 IST (owner yes to the several-EMAs picture): crypto Start offers "EMA crosses EMA" and an "Only if" card (stored as the rule's one 'any' box; ir_eval.way gates on it after the direction). New library blocks ema_cross + price_between_emas; plain_words in the vocabulary give builder English.
- 23 Dec: `IrClashes` (library, vocabulary `one_side`) catches box lines that can never both be true, with a one-tap split into Buy if / Sell if (crypto; NSE/MCX need the owner's yes). Zero-trade tests say which step never came true (`ir_eval.funnel`, `RuleEngine::noTrades`). Test period starts on the market's first day of data.
- 23 Dec (owner "Yah like it"): crypto Step 6 tests the same rule on other markets in one tap (same version, its own official run per market, losers kept); price-point rules get a copy named "<rule> · <market>". BTC/ETH open in the builder (history from 2021/2022; tests use the same window as the others).
- 24 Dec (owner "Yes"): same-rule card on NSE + MCX too (list from market_packs, grows by itself; MCX = copy for the contract size); never-true (IrClashes) warning on every market; story says one-sided Only-if checks hold for buys and sells alike.
- 24 Dec: Mark Library indicators ATR (Wilder), SMA, VWAP, MACD, Bollinger, Supertrend, ADX built (Python + Laravel MarkMath, cross-language test); builder ATR = library Wilder ATR, rule engine 6; old Lab IndicatorEngine delegates. Builder blocks for the new indicators next.
- 24 Dec: builder checks MACD / Supertrend / ADX / Bollinger / SMA built (vocabulary + ir_eval.lib_rows, all library maths). VWAP check waits for volume in the test minutes.
- 24 Dec: library starts macd_cross / supertrend_flip / bands_break (fade) built (ir_eval.b_lib_start, StrategyBuilder::LIBRARY_STARTS, IrRenderer::plainStart).
- 24 Dec: the trade Story shows the rule's own indicators (owner "Yes, build it"): values in the start step + a Which way step, price lines (EMA/SMA/Supertrend/bands) in story.series, MACD/RSI/ADX panels in story.charts (ir_eval._indicator_story). No other marks.
- 24 Dec: a tested trade's Story is made by sentinel@builder (job 'story', ahead of previews, cached a day), page /admin/system/strategy-builder/story/{version}/{conf}; never in a chart viewer (speed rule; viewers read only 2 days so indicators were blank there).
- 24 Dec: one rule, one story: paper cards (Telegram, alerts board) and the Strategies page link the builder story page too (alerts/cards.rule_story_url, strategies.js storyOf 'ir:'); viewer /api/story irpaper only points there.
- 24 Dec: builder story words come from Laravel (IrRenderer::plainStart, passed as job 'words'); Python never writes its own start sentence. Story tf names are the chart's (1H, 4H); prices use markets.json display_decimals (ir_eval.price_words).
- 24 Dec 2026 (owner yes to mockup 121): MCX trade story built (contract name + roll in words, lot, every leg table, money note, Trade N of M nav). Same Story for every market without a viewer, made by sentinel@builder.
- 25 Dec 2026: option_chain_captures.future_ref is the FRONT future; MCX options can settle on the next one (natgas Jan options vs Dec future, 28 pts). One answer: options/position.expiry_price, used by the builder page, MCX backtests and paper (atm_from "expiry_future"; NSE "future"). strategies/atm_ref_diff.py compares old vs new.

**Leg by leg exits (owner 26 Dec 2026):** every NSE / MCX multi-leg trade needs its own exit controls per leg (his example: a leg loses 50 %, book it, the other continues) and entry again after a stop. Crypto has no legs. Mockup 126 approved ("Correct I love it"), BUILT the same day. One rule per leg: `config/option_rules.json › leg_exits` (library), `position.leg_rules` {all} or {sold, bought}, `legs[].exit` wins; read it only through `catalog.leg_rule` / `OptionCatalog::legRule`. The old `leg_stop` still runs and opens unchanged; the first edit writes the new form. Engine in `options/position.py`; a leg entered again is one more entry in `legs` with the same `n` and `again`, so filter `again` when counting legs or margin at entry. Page: `EditsLegRules` + `builder-legs-exit` / `builder-leg-rule`.

**Test windows are whole IST days (26 Dec 2026):** `bench.windows` is the one place that sets the end of a test and where the sealed months begin, rounded down to midnight IST. Results saved before that end at the clock time they were run, so compare them only over the same days.

**26 Dec 2026, waiting screen and list (mockup 127, BUILT the same day, details in [[rule-drafts-list]]):** he wants people to "love to wait" during a backtest, and finds the rule drafts list unprofessional (his words). Progress shown must be real. **He wants test analysis that helps a trader**: say which days earn and lose, what the stop buys and costs, whether it can be known at entry, and how sure we are.

**Versions side by side (26 Dec 2026, mockup 128, built 26 Dec on his "Build it as shown"):** he tunes one rule many times and gets lost ("totally blank what is happening"). Always tell him version numbers, what changed, and results on the days ALL versions traded; never compare totals over different days. A strategy is joined by its name, versions are `strategy_versions.version_number`. When he changes several things at once, test them one at a time to say which one did it.

**Find a better version (26 Dec 2026, mockup 129, no code yet):** he wants an algorithm to try the changes for him. Agreed: best = most profit for the smallest worst fall; settings first, then strikes / hedge / skip days; never brute force (~2,50,000 combinations on 78 days finds luck). Our own option minutes start 12 Jun 2026, but Fyers' Expired F&O Data API sells older ones (Prime, NSE from Oct 2018, no bid/ask), so "option history can't be got back" is no longer true. Details in docs/TODO.md 26 Dec 20:21.

**Mockup 129 redrawn (26 Dec 2026, 20:26 IST: "Concept is good but do not like the mockup need more expertise put brain bit hard"):** v1 was a settings form with toggles and many cards. v2 is ONE picture: every test is a dot (profit against worst fall), four checks remove the lucky ones, the winner gets the logo's eye. Mistake to avoid: a new idea drawn as a form of switches and text cards. Lead with one picture that explains the idea and one button; details come after the answer.

**Mockup 129, third pass (26 Dec 2026, 20:46 IST):** he liked the map ("now comes") but asked for three things, now drawn: (1) tiles show the exact combination being tried; (2) a tile opens its values, or keeps a setting fixed; the search picks in three rounds: one change at a time, mix only what mattered, small steps around the best; (3) "Search further from version 5" starts a second search from the last winner. Rule for repeats: tries on the same days add up, and the sealed exam is used once, so a later version takes its exam on 20 new trading days in paper trading.

**Find a better version BUILT (26 Dec 2026, 22:10 IST: "Yes it seems ok / But one thing is missing / It does not have the date range of data tested / Build it"):** rule for every result screen: always show the dates of the data a number comes from (days with prices, days left out, hidden exam days). Map in docs/START_HERE.md, contract doc 113 §1d. "Skip big-move days" was left out because nobody knows in the morning that the day will move big.
30 Dec 2026: library pieces from video 2 — bald candle (marks/candles), stop `nearer` a level (big breakout candle → range edge), `day_limits.same_side` (re-enter after a stop the same way). SB-4 §7h.
31 Dec 2026: poi-1 — Level start items poi:order_block / poi:fvg (untouched zones made before the window) + "Only during <session>" on the Level screen; owner builds an Asian-session gold rule by hand with Claude guiding screen by screen (New York 08:30–15:30 high/low = lvl:prev:ny_0830_1530).
31 Dec 2026 00:20 IST: the POI pills keep their full item names (poi:order_block, poi:fvg); a test checks every pill of the Level screen is a valid item.
1 Jan 2027: POI zones are worked out once per market history (_poi_day), never per day: per-day zones ran a search out of memory.
1 Jan 2027: never cache a whole day of small candles per test day in the engine (refine_entry did, 800 MB in a search); read only the minutes a step needs.
1 Jan 2027: Find a better version for chart rules tries the start's own settings and must beat 19 no-edge price worlds (search-luck-1); without that luck test the wide search "found" a winner in 6 of 15 no-edge worlds.
1 Jan 2027: loss / win analysis on the learning days only (never the exam days), in two halves; a pattern counts only if it holds in both. New checks session_move, candle_size; search settings breakeven, side. Draft 88 v2 idea (Tokyo IB + NY move + candle ≥ 0.8 ATR) waits for the owner to save and paper it.
1 Jan 2027: plan doc "From idea to paper" https://claude.ai/artifact/3bAjp32FsLvspk8HXaArFY (5 phases: trade report, context, two-halves patterns, patterns become search tries, paper with a pass mark). Acceptance test offered: run phases 1–4 blind on draft 88 and find the three filters of draft 89. Waits for the owner.
1 Jan 2027 split-guard-1: exam days hidden from pages and analyses until scored (search exam or paper); audit log storage/bot-sentinel/logs/exam-access.jsonl; a test with recent trades must pin its clock (travelTo) or mark the exam scored.
1 Jan 2027 cost-1: config/costs.json model simple (default) | real; real adds spread by hour + order-type slippage (strategies/costs.py, bench.priced). Every test result carries real_costs; the owner decides when real becomes the default. Job sentinel@spread-book records CoinDCX top of book every minute.
1 Jan 2027 cost-2: real costs are the DEFAULT (owner yes 20:53 IST). bench.priced(rows, mk, minutes=, ir=) everywhere (tests, search + luck worlds, preview, factory, random runs); paper trades carry fill_ranges; spread-book rebuilds the profile daily; ir_eval.net_r_after_fees (day-loss limits) stays fees only. Old stored results keep old numbers until retested.
