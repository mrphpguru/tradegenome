# 49 · Strategy tracking — `/strategies` on the Sentinel viewer

Status: **built 2026-11-01** (owner: "list all the strategies which we are going to track and implement in Sentinel
… see the rules … track how a strategy is working in the market, any deviation from past results, what the trader
really did"). Owner decisions 2026-11-01: real trades come from the journal with auto-link; EMA5 first with slots for
more; live EMA5 switched to rule 0.6 (47 §10.19). Read-only: nothing here places an order or changes a live process.

**Mockups:** [49](mockups/49_strategy_page_compact_mockup.html) compact strategy page (built). Owner's words: [mockup list](mockups/README.md).

## 1 · The idea: three measurements per strategy and market

| Track | What | Source |
|---|---|---|
| **Backtest** (expected) | the live engine's own code run over the stored history | `strategies/baselines/<id>_<version>_<market>.json` |
| **Paper live** | the same code on the live recorder's settled 1M candles, trades entering **after the backtest data ends** | `storage/bot-sentinel/live/1m/*.jsonl` |
| **Real** | the trader's journal executions of that market (verified UTC times), linked to a paper trade | `viewer/journal.py trades_between` |

Gap backtest → paper = **the market changed** (or the backtest flattered the rule). Gap paper → real = **execution**:
skipped signals, entry slippage, exits different from the rule. Because backtest and paper run the same code, a
difference never comes from the code.

## 2 · Where things live

| What | Where |
|---|---|
| Registry (strategies, rules in plain words, settings, markets, evidence, versions) | `bots/tradegenome_sentinel/strategies/registry.json` |
| Tracker (measures, linking, health, views) | `bots/tradegenome_sentinel/strategies/tracker.py` |
| Baselines | `bots/tradegenome_sentinel/strategies/baselines/` — build: `bots/.venv/Scripts/python.exe -m bots.tradegenome_sentinel.strategies.tracker build <id> <market>` |
| Page | `viewer/static/strategies.html` + `strategies.js`; `GET /strategies`, `/api/strategies`, `/api/strategies/detail?id=&market=` |

Markets in the registry: gold, silver, natural gas, crude oil, bitcoin and ether (all connected). A strategy without
a baseline on a market shows "not tested". A market can carry its own settings for a strategy (`markets.<key>.settings`;
EMA5 on silver, doc 78).

## 3a · Builder strategies on the same page (28 Dec 2026)

A strategy made in the builder shows here like the hand-written ones, no second screen (owner, 28 Dec: one project, the
same thing never in two places). Rows come from `strategy-paper/stages.json`, which the alerts job writes from
`php artisan sentinel:strategy-stages`; the page never calls Laravel.

- **Which:** on paper first, then paused, then tested. The version on paper is the one shown.
- **Numbers:** in ₹ after charges (options have no R). Backtest = the newest finished run (`run-<id>.json`),
  paper = the runner's record (`alerts/irpaper.py`), an open trade = its legs and the money now.
- **Markets:** a market the Sentinel charts don't have (MCX) gets its own column as soon as a strategy uses it. Its
  trading day comes from `contracts/venues/mcx.json`; its cards link to the trade's Story.
- **Telegram:** ready → entered → one message for each leg that closes or is entered again → result.

## 3 · The page

- **One market** (28 Dec 2026, mockup 136): the home server's `/strategies?market=<key>` (doc 83 §3); a chart's `/strategies` leads there.
- **List** (`/strategies?grid=1`): strategy × market matrix; each cell: status, health light, backtest / paper / real headline.
- **Speed** (28 Dec 2026): the strategy page is drawn after its own answer alone; the market list, the versions and a live option price fill
  their places later. The builder's files are read once per answer (`tracker.one_reading`).
- **Strategy** (`/strategies?id=…&market=…`): market tabs; a red warning when the live engine's saved settings differ
  from the version's; the health banner with every check; rules, backtest evidence, verdict and version history;
  expected vs live table (backtest · paper after the backtest · since the version went live); backtest by period;
  real trades vs the rule; month by month (IST); sessions (UTC hours); every live setup with your linked trade and a
  **chart ↗** link that opens the chart on that setup in one click (`/?mode=live&ema5past=30&e5sel=<entry ms>`; within
  the chart overlay's 30 days); your other trades on that market (not linked to a signal).

## 4 · Health checks (paper vs backtest; real vs paper)

Each check is ok / too early / watch / alert; the banner shows the worst (too early when fewer than 10 paper trades).

| Check | Watch | Alert |
|---|---|---|
| Live settings = version settings | — | differ |
| Win % within backtest p ± 1.96·√(p(1−p)/n) | — | below the range |
| Points per trade within backtest mean ± 1.96·sd/√n | — | below the range |
| Worst drawdown vs backtest worst | > 100 % | > 150 % |
| Longest losing run | > backtest longest | — |
| Trades a week (after ≥ 1 week) | < 50 % or > 150 % of backtest | — |
| Average stop (candle size) | < 70 % or > 130 % of backtest | — |
| Last 20 trades, points per trade | below the range | — |
| Entry slippage (≥ 5 linked trades) | > 0.5 pts worse | — |
| Real result vs paper (≥ 5 linked trades) | < −1 pt a trade | — |

**Linking:** a journal trade links to a paper trade on the same side opened within 6 minutes of the paper entry
(nearest first, each journal trade once). Results compare points before fees.

## 5 · Adding a strategy or a market

1. Give it a live engine (`ema5`, `emabuy`; listed in `tracker.ENGINES`) and backtest it on that market.
2. Add it to `registry.json` (rules in plain words, settings, `markets.<key>` with status, `since`, `baseline`).
3. Build the baseline (command above), commit the registry + baseline on main.
4. Crude oil: add the instrument profile, recorder and alerts market first; then step 1–3.
5. **Session analysis is required (doc 76):** every strategy gets the by-session table (backtest, paper, since live, your trades). A rule with its own time window also needs `HAS_WINDOW`, `past_all()` and an all-session baseline (`tracker build-sessions <id> <market>`).

## 6 · State on 2026-11-01

EMA5 0.6 on gold: baseline 494 trades, 54.5 % won, +0.84 pts a trade, +$165.78 over 33 weeks, worst drawdown $73.64.
Paper after the backtest (recordings 13 Oct → 31 Oct): 35 trades, 68.6 % won, +1.79 pts a trade, +$25.00 — every
check in line. Real: 33 journal trades in the period, 1 linked (discretionary trades, not EMA5).

## 7 · EMA buy 15M added (2026-11-01)

Second strategy: `ema-buy-15m` 1.0 (engine `emabuy`, 50_EMA_BUY_15M.md), live on gold from 2 Nov. Baseline (stored
history to 10 Oct): 83 trades, 55.4 % won, +8.58 pts a trade, +$285.00 over 33 weeks, worst drawdown $78.56, 2.5
trades a week. Its paper rows also list ATR skips (filter "ATR skips"); its chart ↗ links open
`/?mode=live&ebpast=30&ebsel=<entry ms>`. Real-trade linking is per side, so a journal buy near an EMA buy entry links
to this strategy and a journal sell to EMA5.

## 8 · Cache (2026-11-01)

Inside the viewer a detail took 8 s and the list 17 s: the viewer's background threads share the CPU with it (alone
it takes about 0.5 s). `tracker.detail_cached` keeps every strategy × market answer and serves it at once; an answer
older than 60 s is still served while a background thread computes a fresh one. A change of the engine's live
settings, the registry or the baseline file computes at once. The gold viewer warms the cache at start
(`tracker.warm`); a request during the warm-up waits for it instead of computing twice. The page shows
"updated hh:mm:ss IST". Measured after a restart: first request 5.9 s (the warm-up), then 0.2–0.6 s.

## 9 · Report periods (5 Dec 2026)

Owner: "give option to select yesterday, this week, last week, current month, last month, a day range"; "5:30, for the
Indian market nifty 3:30"; default = Since live.

- **Selector** on the list and on every strategy page: Since live (default, the page as before) · Today · Yesterday ·
  This week · Last week · This month · Last month · From–to. The page remembers the last choice on that device
  (`localStorage tg.strategies.period`); the link carries it (`&period=last-week`, `&period=custom&from=2026-12-01&to=2026-12-03`),
  so Lens or a message can open exactly that view.
- **Trading day** = the market's own: `trading_day_end_ist` in `contracts/venues/<venue>.json` (CoinDCX 05:30, NSE
  15:30). Day D is the 24 h between two day ends that holds D 12:00 IST (a CoinDCX trade at 01:06 IST counts on the
  evening before). Weeks Monday–Sunday, months by calendar, as trading days. Yesterday = the last weekday before today.
  Code: `strategies/periods.py`.
- **What follows the period:** a period card first (the rule's trades, won, R, $, per trade, drawdown, the backtest's
  95 % range for that many trades and where the period sits, your journal trades, day by day, by 15M EMA200), the
  session table (backtest vs the period vs your trades), your trades vs the rule, every setup, setups not traded and
  why, your other trades. The backtest is never cut: it is the yardstick. The list page adds one table of every live
  strategy × market for the period with a total.
- **How:** `tracker.period_view()` cuts the rows the cached answer was built from (kept beside it, never sent) and runs
  the same functions as the full page; no second copy of any maths. API: `/api/strategies[/detail]?…&period=…`.
- Tests: `tests/test_sentinel_strategy_periods.py`.

## Compact page (owner, 6 Dec 2026 — mockup 49, approved "Ok")
Owner, with a phone screenshot: "the full page is options, nothing real to see — need compact design". One template for
every strategy page (`viewer/static/strategies.js` `detail()`): a one-line header (‹ Strategies · name · version · status ·
since · (i) with the page's purpose), two dropdowns — **Market** (only the markets where the strategy is tested or live;
the untested ones are named inside) and **Period** (presets + custom range) — then the first screen: health light (its
checks folded), **Position now** (options: each leg's latest real price with its source and time — a live Kotak quote for an open paper position — P&L per leg and the total ₹ before charges, from `rsi5232.position_now`; other strategies: entry · stop · target; or "Flat · waiting for the next signal"), **Backtest ·
paper · real** (trades · win · net · worst fall), **Versions** side by side when a strategy has more than one (matched by
name: "X" and "X v0.2"), **Latest trades** (paper, else backtest) with story / chart links. Everything else is kept and
folded (closed by default): rules + evidence + version history, expected vs live + your real trades, by month / by
session, every setup, every backtest trade, trades not from a signal, missed signals. Mockup:
`mockups/49_strategy_page_compact_mockup.html`.

## Every number → its trades → its story (owner, 6 Dec 2026)
Owner: "12-2021 · 5 trades — I want to analyse those five", then "do it for all tables of trade listing and for all
instruments; every trade or number must be analysed and open in story; easy navigation". One shared component in
`strategies.js` (no per-strategy copies):
- **`tap(html, filter, n)`** makes any count a link: numbers card (backtest / paper / real, backtest periods), versions
  (each version's backtest / paper list), month by month, sessions (backtest · paper · since live · your trades),
  expected vs live (trades), backtest by period, the period card (its trades, day by day, by condition), your real
  trades vs the rule (taken, not from a signal, by how), missed signals by reason, totals (all / buys / sells, won /
  lost), the health checks, and the overview's period table.
- **`showTrades(filter)`** opens the list the number counts — `f-bt` every backtest trade (now for every engine, EMA5 and
  EMA buy too), `f-paper` every paper trade, `f-real` your journal trades (following a signal or not, one list), `f-missed`
  setups not traded — shows only the matching rows with a bar "Showing Dec 2021 · 5 trades · net −₹1,372 · backtest ✕
  clear" (whole-list totals hide meanwhile). When the table's count and the list differ (e.g. FVG's session table reads
  the all-session backtest), the bar says so instead of hiding it.
- Every trade row carries the labels the tables count by, made by the server with the tables' own functions
  (`tracker.tag`: IST month, the market's session label, its trading day, its conditions), so the number and the list
  agree. Filters: `list month ses side res lo hi tday cond since took follow how reason lbl`.
- **The URL carries the filter** (shareable): e.g. `strategies?id=rsi-5232-nifty&market=nifty&list=bt&month=2021-12&res=done`.
  The first links (`&month=…&mf=bt|paper`) still work.
- **Every trade row opens its story** (`storyOf`): a recent one live from its card id; an older or backtest one in Replay
  on its day from the database minutes (`<engine>|entry|<entry ms>`, doc 102 §3b). Coverage checked 6 Dec: all 1,606
  backtest trades of EMA5 (gold, silver, crude), EMA buy, F1 trendline, FVG (natgas, crude) open a story; RSI 52/32 all
  173 + 97. Journal trades open the story of the signal they follow; a trade not from a signal has no rule story (its
  journal link stays).
- **Story navigation:** a story opened from a list gets ‹ Prev · n of N · Next › and ↩ List (the same filtered list,
  back to the row it came from, flashed) — `story.js navHtml`, kept in sessionStorage for the tab.
