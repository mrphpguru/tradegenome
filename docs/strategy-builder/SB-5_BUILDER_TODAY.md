# SB-5 · The strategy builder as it is today

**Status:** LIVE on the T40, true on 27 Dec 2026. Read before any work on the builder, option legs, tests of builder
rules or the drafts page. History and older plans: SB-1 to SB-4, `docs/TODO.md`. The detail in §4 stood in START_HERE
until 27 Dec 2026.

**One builder, one engine, every piece from a library** (SC-1 R19). Page: `/admin/system/strategy-builder`; list of all
rules: `/admin/system/lab-requests`.

**Where the builder ends (owner, 29 Dec 2026):** it is the workshop. From Start paper on, Sentinel does everything for that version; Sentinel
doc [116](../AiBot/TradeGenomeSentinel/116_BUILDER_AND_SENTINEL.md). Nothing for a running strategy is added here.

## 1 · Built and live

| Part | Since | Mockup |
|---|---|---|
| First screen: NSE, MCX or Crypto, then instrument, what you trade, timeframe | 20 Dec | owner's photo |
| Rule written as steps, chart beside it, start from a video | 14 to 16 Dec | 117 |
| Rule as a picture, checks that fix themselves | 17 Dec | 118 |
| Option legs, chain pop-up (IV, delta, open interest, expiry tabs), payoff, Greeks | 20 to 21 Dec | 119 |
| When to start: at a time, indicator, price action (trend line, structure, levels, candles, zones, order blocks, supply / demand, Fibonacci) | 21 to 24 Dec | 120 |
| When to exit, money in ₹ | 21 Dec | 120's style |
| Each leg on its own: stop, target, trail, closing time, enter again | 26 Dec | 126 |
| MCX full cycle, every contract size, priced from the main contract | 22 to 23 Dec | |
| Crypto: six steps, size, leverage, wallet, fees | 23 Dec | 122 v2 |
| Same rule tested on other markets | 23 Dec | |
| Save, backtest, trades, paper | 21 Dec | 119, 115 |
| Trade told as a Story, MCX too | 21 and 24 Dec | 121 |
| Story that plays every leg and the money candle by candle | 27 Dec | 131 |
| Drafts list, archive and delete, details page | 26 Dec | 123, 124, 125 |
| Waiting screen with real progress; a test starts at once | 26 Dec | 127 |
| Versions side by side, each change tested on its own | 26 Dec | 128 |
| Find a better version (search with a hidden exam) | 26 Dec | 129 |
| Exam days on a version's page: its exam trades apart from the backtest, with a conclusion (`ExamDays`, `QueueExamDays`, run kind `exam`) | 27 Dec | none, built on his word |
| Trade report "Why it wins, why it loses" on the rule page, learning days only: entry hour, side, level or zone, how it ended, best move your way, time in trade, weekday, every trade (`TradeReport`, partial `trade-report`; Sentinel records `level` + `mfe_r` per trade; older runs: `strategies/trade_extras.py` side file) ; the market around each trade: last session's move, reaction candle in ATR, 1-hour EMA trend, day's volatility, `strategies/trade_context.py`, `config/trade_context.json`) | 1 Jan 2027 | none |

Rule engine version: `config/strategy_stages.json › rule_engine`. It changes when the maths changes; older results then ask for a new test.

## 2 · Waiting for the owner, no code
- Mockup 130 "Why it loses" and two stricter search checks.
- Pause and Stop in Sentinel, Sentinel's own Story of paper trades, an end to paper (Sentinel doc 116 §5).
- The gate from paper to One-click (Sentinel doc 114 §7).

## 3 · Not built
- **No builder rule on crypto reaches dry run or One-click, and none reaches Auto.** On NSE / MCX a rule on paper gets a dry run; One-click is built, switched off (Sentinel docs 114 §4, 115 §0).
- **Builder paper is not proven yet:** NIFTY straddle version 5 closed its first trades on 28 and 29 Dec, natural gas version 5 opened its first on 29 Dec; judge at about 30.
- India VIX, IV, PCR and OI as conditions; news days; funding inside crypto tests; the daily ₹ stop.
- RSI 52/32 as a builder rule, replay of a day, roll / adjust, AI drafts that write legs.
- Tests cover only the days we have option prices for: NIFTY since mid June 2026, the last 2 months kept hidden.

## 4 · How each part works (for whoever changes it)

**Architecture in one place (20 Dec 2026, owner asked "we are lost"):** Claude Doc "TradeGenome universal builder and engine:
architecture" https://claude.ai/artifact/Nc1wvdsevpMcAKKSPvySQH: shared core (rule format, ir_eval), libraries, market packs
(crypto / NSE / MCX), legs, exits, risk layers, each marked live / built / planned. Keep it in step with this page.
Builder FIRST SCREEN (owner 20 Dec "build it first screen", no mockup, his photo): pick NSE / MCX / Crypto, then that pack's
asset, what you trade, timeframe, optional name → the builder for that market. Library `config/market_packs.json` (packs,
assets built / planned, trades, timeframes; hours from sessions.json) read by `StrategyCompiler\Blocks\MarketPacks`; partial
`livewire/admin/partials/builder-market`; "Change market" goes back (steps stay, legs restart). A missing asset goes into
market_packs.json first. "Don't trade when" / "Stop for the day when" also lists the Only-if checks that say when not to trade (range size, ADX, ATR), set in Only if (29 Dec 2026). Timeframes on every pack (28 Dec 2026, owner "Add 1 min 3 min 4 hrs"): 1M, 3M, 5M, 15M, 1H, 4H, 1D. Video drafts fill this screen from the video (`MarketPacks::fromVideo`, the assets' `aliases`; SB-4 §7h). MCX BUILT 22 Dec (owner "full cycle of mcx"): commodity → trade → CONTRACT SIZE → timeframe. Only the
main contracts are collected (GOLD, SILVER, CRUDEOIL, NATURALGAS); every size (mini, ten, guinea, petal, micro, lite…) is
priced from the main contract's chart + chain, scaled by its own `per_point` (₹ per 1.00 move of the main price) in
`config/option_underlyings.json › sizes` (options:false = futures only); strike step inferred from the chain
(catalog.step); expiry / day end = MCX close from sessions.json (23:30 / 23:55 with New York's clock, never 15:30);
chart = rolled front-month future (`options/series.py`, roll_days_before_expiry); MCX futures = a position with one
`signal_future` leg (template future_signal) so results are ₹ with size; MCX paper = rule-only markets in the alerts loop
(no viewer). MCX trade Story built 24 Dec (mockup 121; made by sentinel@builder, no viewer needed). Memory caps (22 Dec incident, an MCX test reached 6.6 GB):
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
Builder page: owner 20 Dec "very complicated and totally differ from mockup"; step 2 was rebuilt per market the same evening. Lesson: the built page must match the approved mockup.
Use these, never a copy (SC-1 R19):
- Libraries: `config/option_underlyings.json`, `config/option_rules.json` (strikes, expiries, rolls, prices, fills),
  `config/positions.json` (templates) → Python `bots/tradegenome_sentinel/options/{catalog,pricing,strikes,expiries}.py`,
  Laravel `App\Domain\StrategyCompiler\Blocks\OptionCatalog`, page maths `resources/js/option-payoff.js` (cross-language tests
  in `test_sentinel_options_library.py`). RSI 52/32 uses the same pricing.
- Rule format v2: `position` {instrument options, underlying, legs[], exits[], prices}; sample
  `contracts/samples/strategy_ir_v2_straddle_920.json`. New step "At a time" (`at_time`), stop `none` (option legs only).
- Stored chain: `options/history.py` (intraday captures, at most 10 min old, or NSE daily closes; no price = no trade).
  Without a stored bid / ask (MCX before 7 Aug 2026) a test fill is the last price moved against us by `fills › slip_points`,
  one row per market from measured quotes: check that row when a new market's options are cheap (natural gas, 27 Dec 2026).
  A rule with option legs and no closing time is **held** (`ir_eval.held_position`, 27 Dec 2026): to N trading days before the
  expiry (`expiries.close_day`: a Monday expiry is left on Friday) or to the expiry itself, one trade at a time (`position.waits`: a leg stop or limit
  that closes it early frees the next start), and a trade still open
  when the data ends is no result. Its Story draws one price every few minutes (`position.thin`; every price was still checked, and each order's charges are worked out once per trade)
  and names its days. MCX has monthly expiries only: `OptionCatalog::expiryDays` decides what the page offers. Find a better version works on it (doc 113 §1d).
- **A trade may stay open any length of time** (owner 28 Dec 2026: "A trade can run intraday, some day, weekly, monthly … true in all market"), on NSE, MCX and crypto, in a test and on paper.
  The exit page takes a number and minutes / hours / days / weeks / months (`OpenFor`, up to 180 days). A chart rule longer than 3 days has one trade at a time (`ir_eval.long_trade`); a rule with no closing time at all closes after 3 days (`CAP_DAYS`).
  A chart trade over an MCX contract change moves its levels to the new contract, and the jump between the two is no profit or loss (`bench.rolls`, one more round trip of charges). Exchange holidays: `config/sessions.json › holidays`, **add the new year's list each December**.
  How paper follows it: doc 113 §1e. One-click refuses a rule that may stay open overnight (`BuilderRuleCatalog`).
  A quote too wide to be a price opens and closes nothing, in a test, on paper and in the every-second check (`pricing.wide`,
  `option_rules.json › fills › wide_quote`, 27 Dec 2026: MCX's first second at 09:00); the next stored quote decides.
  A strike picked by its price skips strikes with no bid and ask when others have them: their last price may be days old (28 Dec 2026).
  Legs over chart trades: `options/position.py` (fills, position exits, expiry, charges in ₹). Builder preview and
  Test now price option rules in rupees (no verdict for legs yet: the R bench / R paper skip them via coverage()).
- Builder: "What you trade" (partial `builder-position`), cockpit `BuilderPayoff` + `resources/js/builder-payoff.js`
  (payoff, sliders, Greeks est., costs, chain pop-up), Sentinel builder job kind `legs`.
Expiry tabs (owner 21 Dec): `publiclab/builder.legs` also returns `chains` (one per built expiry rule of the underlying, deduped by date, max 8); the chain pop-up shows them as tabs and picks can span expiries (each leg keeps its own expiry rule, e.g. week:0 + week:1 + month:0 = calendar spreads).
When should the trade start? (owner 21 Dec, mockup 120 docs/AiBot/TradeGenomeSentinel/mockups/120_trade_start_mockup.html): its own stage `start` (partials/builder-start + builder-pill) between What you trade and the exit page: a Story / JSON box on top (IrRenderer::trigger; JSON read-only + Copy), 1 Start tiles (At a time = one at_time step with a clock window; Indicator = one ema / rsi step; Price action built 24 Dec; Options & VIX says soon), 2 Only if (`ir.only_if[]` + `only_if_join` all|any; blocks role only_if: price_vs_ema, ema_pair, rsi_level, atr_level, time_between, price_vs_level, expiry_day; each block's `short` template is its sentence, `labels` its short choices; two-tap picker: kind, then a list with examples), 3 Don't trade when (max trades, day_limits.max_losses, day_limits.wait_after_stop_min, day_limits.skip_expiry; news days soon). Engine: ir_eval ONLY_IF + run_day (a failed check waits for the next start; cool-down; skip expiry needs the chain's expiry list, so option tests only). India VIX IS collected (INDIAVIX bars, Laravel) but not read by Sentinel yet.
Which way? (owner 21 Dec, his card in the Remote Control thread): section 2 replaced Only if / All-Any with Buy-if / Sell-if boxes = `ir.ways[]` ({side long|short|any, all:[only_if blocks]}); every line in a box AND, boxes on one side OR, exactly one side true = the direction, neither or both = not this start (ir_eval.way in run_day). '+ and also…' = two-tap picker (Indicator, Price, Candle, Options & VIX, Day, Trend; pick, see its sentence, Add to the box); '+ Add another way in' asks Buy or Sell. `only_if` / `only_if_join` are gone (never deployed). New check: candle_colour.

When to exit? (Step 4, owner 21 Dec "I like it … build it", per-leg stop in this build): own stage `exit` after Start (builder-exit partial, Step 3 style, Story/JSON box with the whole rule). Options rules: "Count money on" ₹ whole trade (default) / % of premium / chart points; first visit gets profit ₹3,000, loss ₹2,000, out 15 min before the session ends (config/sessions.json). 1 Close the trade when (first wins): profit / loss (`position.exits` *_inr / *_pct_of_premium, or chart target / stop in points), NIFTY moves N points against (either way for fixed legs = stop + target points), at a time (time_exit), open N minutes (new exit block `time_in_trade`), the signal flips (new exit block `signal_flip`: a Which-way box of the other side turns true; needs a Buy-if and a Sell-if box). 2 While it's open: lock in profit (`lock_*` {value, keep}), a stop on each leg (`position.leg_stop` {pct, others_to_cost}), take half off (`half_*`, needs 2+ lots a leg); chart rules show breakeven / half off / trail here. 3 Near expiry: `before_expiry_days`. Engine: options/position.run (leg parts, charges per closing order), ir_eval.trade (target kind points, time_in_trade, signal_flip). Then "Next: check and test" = the old rule page.

Your trade, start to end (Step 5, owner 21 Dec "Exit ok … complete story, highlight the missing point, save and backtest, story view, paper, live" + "build now and deployee"): stage `review` after When to exit (builder-review partial). Top: Trade numbers (compact BuilderPayoff: prob. of profit = pricing.prob_profit / option-payoff.js probProfit, lognormal on the ATM vol, cross-language test; max profit / loss, max RR, breakevens, Total P&L ₹0, net credit / debit, estimated margin from the margin library since 26 Dec, always labelled broker or estimate). The same numbers sit under the payoff on Step 2. Story in 4 parts (what you trade, when it starts, when it ends, name); validator errors in red, tap = that step (goStep). Stages ① Save ② Backtest ③ Paper ④ Live: "Save and backtest" = SaveBuiltRule + DecideRuleDraft::approve + QueueTestRun 'all' (same rule = same version, official test once); results + trades with Story links (App\Domain\Strategy\Support\TestRunTrades, also used by the drafts control panel; ₹ rows for option legs); paper = ChangeStrategyStage (chart rules and, since 21 Dec, option legs: alerts/irpaper prices the legs on the live stored chain with options/position.run, the backtest's own evaluator; cards ready → legs filled → result in ₹; record `unit "inr"` {trades, win_pct, net_inr, charges_inr, worst_drawdown_inr}; closed positions priced once, the open one each new minute; one chain per underlying kept, conn.rollback() each minute). A trade's "story ›" for an option rule tells the legs (viewer `_story_irpaper` passes `price=` position.run on the stored chain to ir_eval.story → `_legs_story`: legs sold/bought with fills, leg stops, result in ₹ after charges); trade rows name the position (template, e.g. "Short straddle"), and money exits carry `check_gap_min` (minutes between stored chain prices: a fast move between two closes past the limit; Step 5 says so). The option-leg story also has "Your money, minute by minute" (owner 21 Dec "ui ux must be easy to understand so that analysis why fails"): position.run(path=True) gives the money after charges at the start and at each stored chain price; ir_eval `_legs_story` adds the expiry ("expires tomorrow"), how ATM was picked (future → strike vs the index), a one-line why, and a `pnl_path` chart (limits as lines, the close point, "Crossed −₹700 between 09:21 (−₹517) and 09:23 (−₹1,544)…", a row per stored price) drawn by story.js `pnlPathHtml`; Live locked behind THE gate in `config/strategy_stages.json › live_gate` (owner 23 Dec: 30 paper trades, paper close to backtest, grade A/B, one config for every market; Laravel `Strategy\Support\LiveGate`).

**Changing a saved version (28 Dec 2026, owner: "every data is not filed in of previous version"):** a saved rule opens with
everything it has in view: two legs' own stop / target cards are both open on a phone too (`legOpen = 'saved'`), the full rule
page names every exit and lists the legs' own rules, "Change market" and back keeps its weekdays and clock, and "When it ends"
puts no ₹3,000 / ₹2,000 into a saved rule that has no exits. "Count money on" wraps inside its buttons on a phone, never cut. Test: `TG_E2E_JOURNEY=change_in_builder`.

**Payoff picture (28 Dec 2026):** it reaches every strike and the breakevens beyond the outer strikes (within half of spot). The MCX
tile shows the future the options settle on (`spot`), never the stored front month.

**Each leg on its own (26 Dec 2026, mockup 126, NSE + MCX):** stop, target, trail, closing time, what the others do, entering
again after a stop. Settings `config/option_rules.json › leg_exits`, engine `options/position.py`, checks + words
`options/catalog.py` = `OptionCatalog.php`, page `EditsLegRules` + `partials/builder-legs-exit`, journey `tests/e2e/leg_exits.mjs`.

**Tested trades and versions (26 Dec 2026):** list rows `PublicLab\Support\RuleDraftList`, versions `StrategyFamily` and
`VersionComparison`, search `publiclab/search.py`; contracts in Sentinel doc 113 §1d.
- **Last day of a held trade (29 Dec 2026).** An open trade whose rule closes N trading days before the expiry names that day in the Story and in
  the coach ("on Mon 18 Jan, 3 trading days before the expiry"): `options/expiries.py last_day()`, by the exchange's own holiday list.

## 5 · Mockups
Story player (owner 27 Dec: "how legs are moving how profit and lose happening … how legs are getting closed and how reentry", "play candel by candel … in diff timeframe", mockup 131): A trade of several days also has "Day by day, with each week's total" (28 Dec, mockup 134 v3, `story-player.js byDay`): a tap on a day goes there; the days add up to the result.
the trade Story page plays candles, each leg and the money on one clock. Sentinel's story job (`sentinel@builder`) adds `story.play`, made by
`strategies/legs_play.py` from `position.run(path=True)`: prices, stop as it moved, closes, the price a closed leg waits for, limits, steps in plain
words. It only retells; its legs add up to the trade's own result (tested). Page: `resources/js/story-player.js` on top of `lab-story.js` and Sentinel's
`story.js` (no second Story), partial `story-player.blade.php`. The clock is a closed 1-minute candle, so another timeframe keeps the same moment. Every leg row says side and strike, entry, exit or price now, money, and how far
the price was from the strike at the start and is now (owner 28 Dec 2026); the lists of trades and the open paper trade say the same (`LegWords`, partial `leg-lines`). A
one-day trade opens on 5M, a longer one on the rule's own. Browser test: `TG_E2E_JOURNEY=play_story bash tests/e2e/save_and_backtest.sh` (made-up day).
**Backtest, Paper, Live (owner 31 Dec 2026):** on a strategy's screen the three names in the stage bar are buttons (the chosen one bold and underlined, no box: his ask, 07:09 IST); each shows the same table of numbers from its own trades
(`StageTrades`), on the backtest's capital. Live reads only real trades, never dry runs. The On paper list (`?status=paper`) puts paper beside the backtest with the difference, for each strategy (`StageTrades::compare`). Browser test: `TG_E2E_JOURNEY=strategy_details`.
**A chart rule's trade on the same page (owner 30 Dec 2026, "Make this page usable"):** the first line is the result in R after charges; the
chart is the main thing and opens on the whole ended trade; under it why it hit the SL or TP (the charts' `viewer/story_why.py`), what price did in
the 24 hours after a stop, and the charges when they took 0.1R or more. Replay starts at the entry; between steps the card says points and R so far
and the distance to SL and TP. Steps tell what happened in this trade; the rule's own sentence stays in the data as `rule`. The page takes the whole screen as a Sentinel chart does: one thin line (menu, result, ‹ ›)
instead of the site's header, side menu and footer. On a narrow page the reason, steps and tables are in a sheet under the chart (one line, half, full: `story-player.js sheet`,
the heights of Sentinel's `sheet.js`); on a wide one they are the side panel, folded away with ◨. Trades with option legs (same day): on a
narrow page one row stands under the candles, picked from "Your money" and the legs, each with its money; a wide page shows every row. Browser test:
`TG_E2E_JOURNEY=chart_trade_story`; `TG_E2E_TRADES=<folder>` plays real trades from files.
A rule without legs keeps its step list and gets the play keys; its own rows are not drawn yet. An MCX option trade uses the same code (crude checked live 27 Dec). Prices stored seconds into a minute count as that minute on the page.

**Mockups:** [134](../AiBot/TradeGenomeSentinel/mockups/134_one_story/index.html) one trade story for every strategy (waits for his yes) · [133](../AiBot/TradeGenomeSentinel/mockups/133_paper_live/index.html) paper trades live (waits for his yes) · [131](../AiBot/TradeGenomeSentinel/mockups/131_multi_leg_story/index.html) story of a multi-leg trade (built) · [130](../AiBot/TradeGenomeSentinel/mockups/130_why_it_loses/index.html) why a strategy loses: losses sorted by reason (waits) · [126](../AiBot/TradeGenomeSentinel/mockups/126_leg_exits/index.html) each leg on its own (built) · [125](../AiBot/TradeGenomeSentinel/mockups/125_strategy_details/index.html) strategy details page, tidied (built) · [124](../AiBot/TradeGenomeSentinel/mockups/124_archive_delete_strategy_mockup.html) archive, restore, delete a strategy (built) · [123](../AiBot/TradeGenomeSentinel/mockups/123_rule_drafts_list_mockup.html) ideas and rule drafts as a list (built) · [122 v2](../AiBot/TradeGenomeSentinel/mockups/122_v2/index.html) crypto builder, one step at a time (built) · [122 v1](../AiBot/TradeGenomeSentinel/mockups/122_guided_builder_mockup.html) first guided builder (rejected) · [121](../AiBot/TradeGenomeSentinel/mockups/121_mcx_trade_story_mockup.html) story of an MCX trade (built) · [120](../AiBot/TradeGenomeSentinel/mockups/120_trade_start_mockup.html) when should the trade start? (built) · [119 legs](../AiBot/TradeGenomeSentinel/mockups/119_multi_leg_builder_mockup.html) multi-leg builder, chain and payoff (built). Owner's words: [mockup list](../AiBot/TradeGenomeSentinel/mockups/README.md).

30 Dec 2026 (owner): the first screen has no "Or start from" dropdown any more, only the video link; a saved draft opens from Ideas and rule drafts.

1 Jan 2027: the rule page has a ✎ beside the strategy name to rename it (the strategy and its drafts; saved versions keep theirs).
