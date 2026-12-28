# 104 · RSI 52/32 NIFTY options (paper, version 0.1)

Owner, 5–6 Dec 2026: a NIFTY options rule from an outside developer ("RSI 52,32", IBBM video + trade list), checked,
backtested and put live **on paper**, wired like gold's strategies. Library entry `strategy_library/entries/rsi-5232-nifty/`
(research, pre-registration, learning log). Registry id `rsi-5232-nifty`, engine `rsi5232`, market `nifty`.

**Mockups:** [134 v3](mockups/134_one_story/v3/README.md) the coach and the Story cover every trade, also RSI 52/32 (built 28 Dec: each leg in money, all legs together and day by day in the POSITION box) · [104](mockups/104_rsi5232_trade_story_mockup.html) story of an RSI 52/32 trade (built). Owner's words: [mockup list](mockups/README.md).

## 1 · The rule (version 0.1)
1. **Signal** — NIFTY 1-hour candles anchored at 09:15 IST (the NSE calendar's buckets, last one 15:15–15:30), RSI(14)
   Wilder on the closes. A candle closing with RSI > 52 → hold a short PE; < 32 → hold a short CE. Stop-and-reverse:
   the opposite signal closes both legs and opens the other side at that candle's close. Always in a position.
2. **Sold leg** — NIFTY option, strike a multiple of 500, out of the money; expiry = the first quarterly (Mar / Jun /
   Sep / Dec monthly) whose month is after the current month (Jan / Feb → Mar, Mar / Apr / May → Jun …). The strike whose
   |delta| is nearest **0.30** (Black-76 on that strike's own implied volatility; forward from put-call parity at the
   strike where call and put prices are closest; r 6.5 %). Owner 6 Dec: "think bigger: VIX, distance, probability" —
   the backtest compared six strike rules and picked delta 0.30 (§4).
3. **Hedge** — buy the monthly option 500 points further out of the money, same lots (this month's monthly before the
   roll moment, else next month's). If that strike has no price: the nearest one further out (≤ 1,000 points).
4. **Roll** — the 15:15 candle close of the first trading day on or after the 18th: the hedge rolls to next month's
   monthly (same strike); if the sold leg expires this month it rolls to the next quarterly (fresh strike by rule 2)
   and the hedge is chosen again.
5. **Events / news** — no filter in version 0.1 (owner: ignore in the backtest).

NSE facts the rule meets: far quarterly strikes are listed only every 1,000–1,500 points (500 in 2021), full strikes once
the contract becomes one of the three nearest monthlies; NIFTY options trade to 15:45 from 7 Dec 2026 (closing auction
15:30–15:40), so a 15:30 signal is acted on the same day.

## 2 · Paper record (live from 7 Dec 2026)
- **Prices**: live Kotak quotes (sidecar `/quotes`, 5-level depth) for the exact contracts; tokens from Laravel's
  `instrument_master` (Kotak scrip master). Sell at the **bid**, buy at the **ask**; the last price when the book side is
  empty (the card says "last price"). 1 lot (65). Points per lot after NSE charges — the owner's real Kotak rates
  (6 Dec 2026, `config/option_charges.json` version nse-opt-charges-2026-12-06, read by `options/charges.py`, the one
  owner for every NIFTY option calculation): brokerage ₹10 an order, exchange 0.03503 %, STT 0.15 % on the sell, SEBI
  0.0001 %, stamp 0.003 % on the buy, GST 18 % on brokerage + exchange + SEBI (all % of premium × quantity). Example,
  premium ₹100 × 65: buy ₹14.69, sell ₹24.24. Slippage is not a charge (backtest only: 2 / 0.5 pts a side).
- **Start**: the engine starts on the side the RSI already holds (last signal 9 Oct 2026: sell PE) — the first position
  is marked *joined*; every later one opens on its own signal.
- **Candles**: NIFTY 1M from `instrument_bars` (the canonical series, doc 18). An hourly candle takes the close of its
  last minute present (the 15:15–15:19 auction minutes are often missing since 3 Aug 2026) and is final when its last
  minute arrives, a later candle exists, or 10 minutes after it ends. Engine signals = research signals, 172 of 173
  identical (the one difference: the Sunday 1 Feb 2026 budget session, which the live calendar has).
- **Waiting**: an action without prices (sidecar down, no quote) waits and is retried every minute; the Alerts page says
  so once. Nothing is done outside 09:15–15:45 IST on NSE trading days.

## 3 · Cards and pages (the same as every strategy)
- **Telegram** (gold's chat, doc 86): one card per position — "Paper position opened / joined" (rings, Left / Took),
  "Hedge rolled to next month", "Rolled to the next quarterly", "Result" (net per leg and the trade, paper score).
- **Strategies page**: backtest (baseline `baselines/rsi-5232-nifty_0.1_nifty.json`, built from the research CSV) vs
  paper, money in ₹ for 1 lot, report periods. No R (no stop) and no session table (one NSE session).
- **Chart**: "Show on chart" opens the position's Story view on the NIFTY chart (8780), below.
- **Story (BUILT 6 Dec 2026; owner: "a story any layman understands", go-ahead "Sure please do end to end work")**:
  every backtest trade (173) and every paper position opens the NIFTY chart's Story view (doc 102) told in plain words —
  ① the signal candle (RSI and what the rule bets), ② the opening (the option SOLD = money collected, the cheaper one
  BOUGHT = insurance), one step per day held (NIFTY's open gap and close, distance to the sold strike, both options'
  NSE closing prices, money so far), each roll, the exit signal and the result (after charges; without the insurance).
  Panel: the bet in one look, result tiles, money-by-day and RSI charts, each option (= the backtest CSV to the paisa),
  what the rule saw, words used. Chart: the signal / exit candles outlined, each strike a segment from its opening to
  its closing candle. Mockup `mockups/104_rsi5232_trade_story_mockup.html` (trade 149); its 3 questions taken at the
  mockup's defaults (fill at the 3:30 PM close as the backtest does; mid-days before charges; all trades + paper).
  - **Key days / Every day / Hour by hour (owner 6 Dec: "yes … but sometime I want day by day, hrs by hrs"; "notes help
    others to understand"):** the story opens on its **key days** (rule `keydays-0.1`, `KEY_DAYS_VERSION` /
    `BIG_MOVE_PCT` in rsi5232.py): signal, opening, every roll, exit and close always; a held day when NIFTY closed or
    opened ≥ 1.5 % from the day before, the closest close to the sold strike, the best and the worst day for the money.
    Each key day says **why** ("Big move: NIFTY fell 434 points (1.7%) in a day.") and the quiet days before it are summed
    up ("7 quiet days: NIFTY closed between … and …; money between … and …"). **Every day** lists them all; **Hour by
    hour** lists NIFTY's 1H candles by day (close, change, RSI, distance to the sold strike) with each option's price
    only where one exists — a live capture that hour (option_chain_captures kotak, else smartapi; nearest expiries from
    Jun 2026) or NSE's close on the day's last hour; "—" otherwise (never filled in). Tap an hour: its 1H candle. A step or hour on another day than the one loaded opens that day in Replay first (6 Dec); NIFTY Play skips the closed hours and goes on into the next trading day by itself.
  - **The position as the trade goes (owner 6 Dec: "as a trader I must see the behaviour of the options and the P&L"):** a
    POSITION box at the top of the story panel follows the replay clock like a broker's positions screen — NIFTY and its
    distance to the sold strike; each option (1 lot of 65): entry, the latest REAL price at or before that moment with its
    source and time ("NSE close 18 Mar", "live Kotak 11:42", "opened / closed"), P&L in points and ₹; P&L now (before
    charges; the result after charges once closed), without the insurance, best and worst day-end so far; a small chart of
    both options and the P&L over the trade's life with a cursor at the replay time. The chart shows "P&L now ₹…" at its
    top left. Never filled in: best / worst and the P&L line use only fills and NSE closes (every option priced at the
    same moment). Panel chart "Option prices day by day". Data: story `position` (each leg's price points) + `charts`
    kind "prices".
  - **The story ends at the exit signal (owner 6 Dec 2026, trade 21: "what is point 5? The story ends at point 4. New
    entry we have to plan"):** the exit signal and the closing of both options are ONE step, "Exit signal · closed", on
    the signal candle. A backtest says its prices honestly: NSE's 3:30 PM close that day (only closing prices exist for
    these options before June 2026); paper closes at the signal with live bid/ask and shows the fill time. Then **"What
    next"** on the same candle (no second mark): the next trade the rule opens at that signal (no., sold option and
    insurance with prices; "Next trade's story ↗"), or for **v0.2** "sits this signal out: the signal before it was only
    N days earlier (≤ 5) … the next trade opens on <day>". Trade totals unchanged (tests). `rsi5232._what_next`; the
    viewer passes the next backtest trade.
  - **The paper trade on the live chart (owner 7 Dec 2026: "I can't see what the paper trade is doing, how the option
    premium is behaving, how RSI is doing — just staring at the chart"):** the NIFTY chart's footer line (the same line
    gold uses for its position) shows the open paper position: the sold option, its premium in → now, the P&L after
    charges and RSI. Tap it: a card per version — both options (in, now, change, source and time of the price: live
    Kotak, capture or NSE close; "no live price" when none), before charges / charges to open and close now (the owner's
    Kotak rates) / after charges in ₹ for 1 lot, plain words ("you sold a put and bought a cheaper one as insurance; it
    makes money while NIFTY stays above …"), RSI (1H) now, what ends the trade and the next 1H close, the roll day,
    the story link; v0.2 flat says why (sat out a quick flip). An **RSI 52 / 32 (1H)** strip under the candles (⚙,
    on by default on NIFTY; it takes the volume strip's place — an index has no traded volume). Data: viewer
    `/api/rsi5232/now` (the story's position_now, rsi5232.charges_pts, RSI on the engine's own 1H closes); e2e J9.
  - **Opens from:** Strategies page → "Every backtest trade, as a story" → "story ↗" (Replay on the trade's last day;
    trades before 2025 open without candles — the chart's history starts 1 Jan 2025) · the paper card's "Show on chart"
    (`rsi5232|<PE|CE>|<signal ms>`, Live). Trades before 2025 (6 Dec): the NIFTY viewer keeps candles from 1 Jan 2025 in
    memory; an older day is read from instrument_bars when opened (that day + the 30-day look-back, same session series,
    candles only — no facts / zones / regime on those days; 6 days kept; ~2.4 s). Ids: `rsi5232|bt|<trade n>` (CSV `trade` = baseline row n).
  - **Code:** `alerts/rsi5232.py` `story()` + `backtest_legs()` (pure) · `options/kotak_chain.py` `closes()` (bhavcopy,
    read-only) · viewer `/api/story` (`_story_rsi5232`; a backtest story is cached for the viewer's life) · `story.js`
    optional panel parts (`bet`, `result`, `legs`, `charts`, `words`, `note`, step `when` / `facts`, `no_bells`) any
    engine may send · `strategies.js` `rsi5232BacktestCard`. Tests: `test_sentinel_rsi5232.py` (trade 149 parity, step
    order and contract, all 173 numbers = baseline, open paper story, bhavcopy reader, card link).

## 4 · Evidence (research_nifty_rsi_5232_2026-12-06, PREREGISTRATION.md)
NSE closing prices, 173 signals 9 Sep 2021 → 9 Oct 2026, costs = charges + 2 pts slippage a side on the quarterly, 0.5
on the hedge. Delta 0.30: development 2021–24 +785, **confirmation 2025–26 −210 → FAIL** (net ≤ 0; above the coin-flip
median −431). Whole period +575 pts (₹37,400 a lot), deepest fall −1,253 pts, costs 70 % of the gross, 2026 −598.
With today's real charges (6 Dec 2026, applied to every trade; the baseline and stories use them): whole period
**+685 pts (₹44,536 a lot)**, development +847, confirmation −162 (still fails), costs 64 % of the gross. Of the
1,218 cost points, charges are only 171 (sold legs) + 112 (hedge legs); the assumed slippage is 935 — fills matter far
more than brokerage. Historical rates differed (e.g. STT 0.0625 % before Oct 2024, 0.1 % until 2026): not modelled.
The developer's own list (+5,321, no costs) has real prices but leaves out ~12 losing signals and one wrong price.

## 5 · Stages (doc 101)
| stage | state |
|---|---|
| 3 · Paper | **live from 7 Dec 2026** |
| 4 · Manual | the owner may trade from the card (Took / Left) |
| 5 · DRY / 6 · One-click | **not built**: needs Kotak order placement in the sidecar (place / modify / cancel exist in the SDK) and the SEBI retail-algo answers from Kotak (static IP, algo id) — the owner asks Kotak |
| 7 · Auto | only after ~30 paper trades positive after real costs, and the owner's yes |

Version changes (strike rule, roll time, event filter) are new versions with their own baseline (doc 81).

## 6 · Questions for Kotak (owner sends, 6 Dec 2026) — before any One-click / auto order on NSE
1. Under SEBI's retail algo framework, may we place NSE index-option orders through the Neo Trade API from our own
   program, below 10 orders a second, for my own account only? Does this need an exchange algo id / registration?
2. Does the Neo API require a registered static IP for order placement? Ours is a home connection (no fixed IP); is a
   VPN / cloud static IP acceptable, and how do we register it?
3. Must every API order carry a tag or algo id? Which field in place_order?
4. Is there a sandbox / UAT for testing order placement without real orders?
5. Margin for a short quarterly NIFTY option hedged by a long monthly option (different expiries): is the hedge
   benefit given when both legs are placed together, and in which order should the legs go (buy first)?

## 7 · Version 0.2 on paper beside 0.1 (owner's yes, 6 Dec 2026 20:58 IST)
Owner: "short trades are the real reason — how to avoid them" → the diagnosis study (library research
`research_rsi5232_why_2026-12-06`, part 2 pre-registered) found one entry filter that passed: **after a quick flip, sit
out one signal**. Registry `rsi-5232-nifty-02` (version 0.2, same engine `rsi5232`, setting `skip_short_days` 5, paper
state `rsi5232_v02`); 0.1 unchanged.
- **The rule (= 0.1 + point 3):** 1. signal = the 1H RSI(14) side change (> 52 → sell PE side, < 32 → sell CE side);
  2. on every signal the open position is closed (as 0.1); 3. **the new position is opened only if the previous signal's
  day is MORE than 5 calendar days before this signal's day; otherwise stay completely flat (no sold leg, no hedge)
  until the next signal, judged the same way (a sat-out signal counts as "the previous signal")**; 4–6 entry, hedge,
  roll, fills, charges, hours as 0.1. A re-cross of the same level while flat is not a signal.
- **Start:** the last two signals (8 Oct CE, 9 Oct PE) are 1 day apart → 0.2 starts flat on 7 Dec 2026 and waits; 0.1
  joins the running PE side.
- **Cards:** Telegram cards titled "… RSI 52/32 NIFTY options v0.2", ids `rsi5232|v0.2:<side>|<signal ms>`; a sit-out is
  recorded on the Alerts page (silent: nothing to do). Strategies page shows 0.1 and 0.2 side by side; stories work for
  both (backtest ids `rsi5232|bt0.2|<n>`).
- **Baseline (real Kotak charges):** 97 trades, +1,534.55 pts (₹99,746 a lot), 2021–24 +1,073, 2025–26 +461, deepest
  fall −461 (0.1 on the same basis: +685, −162, −1,240). From `results/backtest_v02_a1.csv` (the tested run, reproduced
  exactly; test). Caution: 2021–26 was seen; the 8-day neighbour failed; forward paper is the test.
- **Code:** `alerts/rsi5232_live.step(…, skip_short_days, tag)`, `rsi5232.VERSIONS`, `alerts/__main__.pass_rsi5232` runs
  every version; `strategies/tracker.rsi5232_state_key`, `rsi5232_backtest_rows(market, version)`.
