# Recent work: 24–28 Dec 2026, for the next agent

**Last updated:** 29 Dec 2026 18:40 IST. The owner asked for this page on 28 Dec: "update doc and git so that other agent can
understand what we did in few days". It summarises; the detail is in the dated lines of `docs/TODO.md` (24–28 Dec) and in
the docs named below. Correct this page when something below changes, especially after the 28 Dec afternoon deploy.

## 1 · What is live on the T40, and what is not yet
- **31 Dec 18:00 IST: live at `b494aaf8`**: a trade finished today opens on its own candles in the phone Trading view (owner 17:59 IST "Yah"; one static file, no restart).
- **31 Dec 17:54 IST: live at `395fd52c`** (owner 17:49 IST "Yes, put it live"): the phone Trading view of drawing 140 (running trades, today's finished ones, options as table or graph). Static files + `coach/trades.py`; `sentinel@home` restarted, no chart restart. The phone Story and Analysis of the drawing are not on main.
- **31 Dec 14:56 IST: live at `22a1bd18`**: leg rows on a phone give the candles their room, names off the candles, RSI 52/32 v0.2's story key fixed (owner 15:00 IST "Yes do it" in the builder thread; static files + one line in `viewer/server.py`, ff-merge, no build or restart). At 360×700: NIFTY Trading view candles 340 px, leg rows 164 px (class `one ph`), no page error; gold unchanged (504 px, no rows). **v0.2's money needs the owner's NIFTY chart restart** (the server.py line); NIFTY viewer before: RSS 867 MB, swap 291 MB, up 24 h.
- **31 Dec 14:00 IST: live at `91df4481`**: 116-3, a button per open trade under the candles of the NIFTY chart (owner 13:44 IST "Complete part 3"; `viewer/static` only, ff-merge, no restart). Checked: `/legs.js` has `lgopen`; NIFTY Trading view shows 2 buttons (RSI 52/32 v0.1 −₹3,891, v0.2) at 1366 and 390 px with no page error; gold has no rows, no error.
- **31 Dec, checked 12:47 IST: live at `c90f8aef`**: the loader is now "ticks become the logo" (mockup 139), the same whole screen on every tap (page files only, no restarts).
- **31 Dec, checked 12:08 IST: live at `26185c80`**: the one animated loader on every tap that waits (mockup 138); `npm run build`, `sentinel@home` restarted, no chart restart.
- **31 Dec 08:14 IST: live at `549b6930`**: tablet faults fixed on the Story page, the strategy page, the top bar and the Sentinel chart header (page files only, no restarts). Tablet sizes are part of every design test now.
- **31 Dec 07:52 IST: live at `21282e9a`**: the On paper list shows each strategy's paper numbers beside its backtest (page files only, no restarts).
- **31 Dec 07:10 IST: live at `aebde4bb`**: the chosen stage name on a strategy's screen has no box (page file only).
- **31 Dec 06:59 IST: live at `d03d8b15`**: Backtest, Paper and Live each show the full numbers on a strategy's screen (page files only, no restarts).
- **30 Dec 23:54 IST: live at `16fde996`**: a pull-up sheet under the chart on the trade Story page (page files only, no restarts).
- **30 Dec 23:33 IST: live at `3f65e08c`**: the trade Story page takes the whole screen (page files only, no restarts).
- **30 Dec 19:25 IST: live at `d0271c0b`**: the Story page of a trade with option legs gives the candles the room (page files only, no restarts).
- **30 Dec 19:09 IST: live at `59aff70b`**: the Story page of a chart rule's trade (result first, big chart, why it hit the SL) and the "‹ Story" button off the candles on every chart; sentinel@builder + sentinel@stories restarted, no chart restart.
- **30 Dec 15:12 IST: live at `c037e1d0`**: bald candle, stop at the nearer level, re-enter the same way (video 2 pieces, SB-4 §7h); a closed paper trade's Story uses the record's fills; the search page counts in $ / R.
- **30 Dec 14:13 IST: live at `8c98897c`**: the Story of a legs trade keeps an open leg open, says the wait after a stop, a missed re-entry and a last "Now" step; Replay starts on the day's candles. sentinel@stories + sentinel@builder restarted; the NIFTY chart shows the new step list only after the owner restarts that chart (viewer/legs_rows.py).
- **Live checkout `~/sentinel/tradegenome` was at `b1fba2b4`** (30 Dec 2026 13:01 IST `4de4b110`, 13:20 IST the page fix; owner "Yes" 12:58 IST to all of main going live together; builder / YouTube-video thread, TODO 30 Dec 13:20): Find a better version for chart rules (every video rule), entry on a smaller timeframe, exits on their own timeframe, "Lost N × your risk today", old-read mends on import, and other threads' finished work (116-2 Sentinel stories, the job `sentinel@stories` enabled 13:22 IST after the owner's chart restart; nightly-test bot). Restarted builder, public-lab, alerts, legs, home; charts NOT restarted (owner). Before that `2b3e728a` (29 Dec 2026 18:31 IST, owner "Yes" in the T40 thread 17:44 IST on his 16:35 choice "Yes, put main live": doc 116 item 116-1, each leg and Your money under the NIFTY chart's candles (drawing 137), plus the bias timeframes 80a17911; ff-merge to exactly 2b3e728a; npm build, view:clear, config:cache; restarted builder, public-lab, alerts, legs, home. Before: 60 saved rules, 8,317 trades identical old against new engine; v69 / v78 paper days 21–29 Dec identical. Charts restarted by the owner's "Sentinel charts" press 19:30 IST; checked 19:37: `/legs.js` 200, `/api/story?id=irpaper|v69|1798431000000` 202 then 200 (tf 1M, 3 legs, net −2,143.04), RSI 52/32 open story 200 with 2 legs, leg rows on the NIFTY chart (phone + laptop, no page error), gold chart without rows and without errors. **On main, NOT live:** 3446e1b7 (entry on a smaller timeframe), 31b98acd (exits on their own timeframe), dea25e96 (day stop after N × risk lost), and Sentinel's own Story job 116-2 (TODO 116-2, new unit `sentinel@stories`); they need their own yes and the engine check). Before that `ab897d47` (29 Dec 2026 15:36–15:38 IST, owner 15:30 IST "Put main ab897d47 live on the T40", deployed by the builder / YouTube-video thread): the video → builder screens 1–6, 1M / 3M / 4H, Range between two times, "don't trade when" checks, Sentinel's bias decides the way, rejection-or-engulfing candle check, volume + VWAP checks (NIFTY / BANKNIFTY volume from their futures), stop after a win, RSI in a band, room to the next level with Sentinel's liquidity levels; `f918d354` (an open held trade names its last day in the Story and Today); `0a62fff9` (dry runs not stopped by lot limits). BEFORE: all 60 saved rules in `strategy-ir` over their whole window (10,736 trades) identical row for row, old `64b18472` against new; NIFTY v69 and natural gas v78 paper starts identical; RSI 52/32 loads no changed code; no search or test running. Steps: pull, npm build, view:clear, config:cache; restarted builder, public-lab, alerts, legs, home (one at a time, all active, 0 restarts). No sidecar or chart restart (the owner restarts the charts). AFTER: natural gas v5 trade still open, legs the same (sold 310 CE at 8.00, sold 235 PE at 8.70, 2 lots each, expiry 21 Jan); Today and the Story say "Mon 18 Jan" as its last day (the Story's day-old cache of this trade was dropped so it rebuilds); real orders still off (no `*_ORDERS_ENABLED` set). Before that `64b18472` (28 Dec 21:15–21:24 IST, owner "1 yes 2 yes", deployed by the builder / YouTube-draft thread, see its TODO line: faster Sentinel pages, Markets counts as links and MCX "Chart coming soon", Mark Library gaps / range size / zones in a session, AI-draft defaults, charts use about a third less memory, Feed Guard judges low memory by available memory; npm build, config:cache, restarted builder, public-lab, alerts, home, feedwatch and others, all five charts rolled). Checked by the T40 thread 29 Dec 07:55 IST: charts 0.80–1.14 GB after 10.5 h (were 1.2–1.36 GB), available 6.7 GB, no low-memory incident, no old card resent, RSI 52/32 0.1 still open, saved backtests unchanged. Before that `b442a114` (28 Dec 18:12 IST, owner "Yes put it": the Markets page with NSE, MCX and crypto and one Strategies page per market, mockup 136, `/s/markets`, `/s/strategies?market=…`; the straddle strategy page fix; builder rules skip NIFTY minutes outside 09:15–15:30, which loads in alerts / builder / public-lab only at their next restart; home restarted). Before that (28 Dec 17:31 IST: the Today page that stays short with any number of strategies, mockup 135, owner "Ok build it"; home restarted. 16:49 IST `ad6bd4a3`: the Feed Guard's CoinDCX store check no longer alerts for NIFTY after the NSE close; feedwatch restarted). Before that `7e163f5f` (28 Dec 16:35 IST, owner "Yes"; restarted alerts + home: a rule taken off paper finishes its open trade and starts no new one (stage `ending`), Today and Alerts load faster). Before that `a092d29f` (28 Dec 16:24 IST, owner "Yes"; restarted alerts + home: every step of every strategy in Today's "What happened" and in All alerts, and phone links to builder Stories fixed). Before that `7cc6782c` (28 Dec 15:40 IST, owner "Yes"; restarted alerts, leg-watch, legs, builder, public-lab, home: the coach on Today covers every strategy trade with a month record beside the backtest average, a Telegram line per leg close / re-entry, builder strategies on the Strategies page, the coach card + open trades on the chart pages, Story legs in rupees day by day. The chart-page parts show only after the owner restarts the charts). Before that `93e9d1ea` (28 Dec 14:26 IST; restarted alerts, leg-watch, legs, builder,
  public-lab; no sidecar, ticks or chart restart). It brought: paper that follows a trade of any length on NSE, MCX and crypto (an
  open trade stays in the legs feed until it closes); every option leg with strike, entry, exit, money and distance from the
  strike; strikes nobody quotes skipped; the leg trader's overnight fixes L1–L6; holding a trade overnight, orders over the
  registered IPv4 only, every leg's price checked before the first order; a paper result card always sent (on 28 Dec the
  NIFTY result card was skipped as "late"); a clock start seen in its own minute (was ~2 min late). Earlier: Find a better
  version for held trades (`3c16623b`, `60aa1949`).
- **Order (builder thread's advice, 29 Dec):** the waiting work goes live, or is held back on purpose, BEFORE the chart work of doc
  116 starts: both touch the chart's files, and a fault would have two possible causes.
- **The Kotak sidecar still runs its code from before `a5306ea6`** ("IPv4 only" is missing there; Fyers has it since 29 Dec 08:39). It needs a restart on the
  owner's yes before any Kotak order, about 08:40 before the 08:45 login; then check the session and a quote (doc 115 §0).
- **One file ahead of that commit since 30 Dec 11:16 IST:** `feedguard/pages.py` from `d5168eb2` (a routine contract roll fixed without a message, doc 17
  last section), owner's yes 11:16 IST; only `sentinel-feedwatch` restarted. It shows as a staged change in the live copy: normal, a fast-forward to
  main takes it over (if `pages.py` changed again on main: `git restore --staged --worktree` that file first). Same way since 11:26 IST:
  `ops/slow_report.py` + `ops/linux/run_slow_tests.sh` (what a failed test night means; no service restarted).
- **On main, not live (30 Dec):** two database readers moved out of `context/`, same results (TODO 30 Dec); they go with the next deploy.
- For NSE/MCX orders read **doc 115 §0** (take-over page: state, on, off, missing).

## 2 · Strategies built in these days (builder, `/admin/system/strategy-builder`)
| Strategy | Versions (draft → version id) | Where it stands |
|---|---|---|
| NIFTY 50 straddle intraday (strategy 52) | v64 (1), v65 (2), v67 (3), v68 (4), **v69 = version 5** | v69 on paper for NIFTY since 27 Dec 20:27 IST. It failed its exam (+6,019 against version 3's +9,448). First paper trade opened 28 Dec 09:40. |
| Natural gas mini straddle (strategy 54) | v70, v72, v73 | Losing in tests (v73 run 100: 8 trades, −1,241). Not on paper. |
| Crude oil mini straddle (strategy 55) | v71 | Run 82: +65. Not on paper. |
| **Natural gas mini, sell call and put to expiry** (strategy 56) | v74 (draft 75), v75 (76), v76 (77), v77 = version 4 (78), **draft 79 = version 5, version id 78** | Version 5 = the best find of a search (profit limit ₹2,000, ₹8 options, out 3 days before expiry, leg target 50%). Backtest run 106: 10 trades, 9 won, +15,066, worst fall 1,985 (version 4, run 105: 3 trades, +7,027). **On paper since 28 Dec 14:27 IST (stage change 12); first trade Tue 29 Dec 10:00 on January options.** It never sat a hidden-days exam (those days were used once by search 6), so paper must prove it. All its results rest on about 3 expiries of stored option prices. Its name still says ₹4; the legs are ₹8. |
| Crude oil mini, sell call and put, held for days | draft 81, version id 80 | Owner yes 28 Dec 09:31 ("Yes do"). Backtest run 113 (1 Jan–27 Oct): 13 trades, 10 won, +3,992 after 1,301 charges, worst fall 3,343. Search 7 (with its exam) done 28 Dec 14:42: winner = leg target 80%, out 1 day before expiry, loss limit ₹4,000, profit ₹1,300; avg +8,781 / fall 1,962 against +2,125 / 4,460; exam 27 Oct–24 Dec +3,748 against +3,126 (passed, narrowly). Not saved as a version, not on paper: the owner decides. |

Searches (`strategy_searches`): 3–5 on natural gas, no winner; **6** (owner pressed Start, version 77, 28 Dec 01:14 IST, old code):
no winner; its best try lost 4,242 in the exam against version 4's +5,817. Two trials outside the app (nothing recorded):
`/mnt/project-files/trial_result.json` (before the open-loss fix, do not use) and `trial2_*.json` (gave version 5).

## 3 · Broker and orders
- **Kotak test order PASSED on 28 Dec 09:30 IST** (doc 115 §9): buy 1 lot NIFTY26DEC25600CE at half the bid (₹247), open,
  cancelled, nothing bought. Record `storage/bot-sentinel/legs/try_order/kotak.json` (once per broker, ever).
  `KOTAK_ORDERS_ENABLED` is out of `sidecar/.env` again.
- **Fyers test order PASSED on 29 Dec 09:30 IST** on the owner's new Fyers app (live since 08:39): buy 1 lot NIFTY2710526150CE at half the bid (₹214), open, cancelled, nothing bought. Record `storage/bot-sentinel/legs/try_order/fyers.json`. `FYERS_ORDERS_ENABLED` is out of the app `.env` again.
- Real orders on NSE/MCX still need all of: page switches `fo_nse` / `fo_mcx` (on since 28 Dec 06:00), all six `fo_<venue>_<limit>`
  limits (only the two day-loss limits of ₹2,500 are set, so real orders are refused), One-click on the rule, the PIN, and the
  sidecar's own `*_ORDERS_ENABLED=true`. The dry-run leg trader runs for every rule on paper.
- Kotak facts learnt: a quote call takes at most 40 symbols; MCX quantity counts in units (crude qty 100 = 1 lot); tick size is
  stored in paise. Fyers Standard plan: 5 requests a second; the sidecar paces quotes at 2 a second.

## 4 · Known open points (the to-do lines themselves are in `docs/TODO.md`, the order in `docs/task.md`)
- NIFTY straddle v69, 28 Dec: one trade, −2,143 by the minute record (the same as the rule tested on that day), −1,421 checked
  every second. The dry run started at 09:42:20 and gave up (CE had moved 20%); the clock-start fix in `93e9d1ea` addresses it.
- Backtest pages count the worst fall from closed trades only (the search now counts open losses).
- Crypto funding is not charged on trades held for days.
- Waiting for the owner: mockup 130; judging the exam by profit and worst fall; what the gate beyond 30 paper trades must
  check; his other five limits per exchange; a fixed internet line (see `docs/task.md`).
- Later (live trading thread): RSI 52/32 into the leg trader, one risk total with crypto, Dhan, freeze quantities, delivery-margin
  days of MCX futures.
- **No strategy can send a real NSE or MCX order today**: the page switches are on, but both broker switches are off and other
  conditions are missing.
- In a backtest `trade_list`, a held option trade's `exit_ms` is the latest end the rule allows; the real close is the last
  leg's `exit_ms`.
- Kotak captured only the February natural gas chain on 28 Dec; January comes from SmartAPI (every minute).

## 5 · How the T40 is operated (lessons of these days)
- Deploys and restarts: memory `deploy-procedure`. Gate every `public-lab` restart on no search or test queued or running.
- Run every live-checkout step under umask 0022 (a `umask 077` shell made the build unreadable: pages lost their styles for
  7 minutes on 28 Dec). Changed routes need `php artisan route:cache`.
- Restarting the Kotak sidecar drops its session: run `php artisan kotak:connect` right after.
- The T40 safety check asks for the owner's own yes in the thread for live-folder changes and broker steps; another agent's
  report of his words is not enough.
- Result files stay out of git; they go to the project files.

## Read next
`docs/task.md` · `docs/strategy-builder/SB-5_BUILDER_TODAY.md` §4 · doc 113 §1d, §1e
(`AiBot/TradeGenomeSentinel/113_BACKTEST_QUEUE.md`) · doc 115 §2a, §9 (`AiBot/TradeGenomeSentinel/115_NSE_MCX_ORDERS.md`) ·
`docs/memory/rule-drafts-list.md` · `docs/memory/deploy-procedure.md` · the 24–28 Dec lines of `docs/TODO.md`.
