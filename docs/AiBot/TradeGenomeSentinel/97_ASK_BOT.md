# 97 · TradeGenome Lens: the evening tea bot

**Status:** design, no code. Owner 24 Nov 2026, final brief after five rounds:
*"At evening on tea I open the bot, ask a few questions and understand how things are going. What my account is
saying, what my trading is saying, etc. And close and relax."* · *"You take control."*
Mockup: `mockups/97_ask_bot_mockup.html`.

**Mockups:** [97](mockups/97_ask_bot_mockup.html) lens, the evening bot (built). Owner's words: [mockup list](mockups/README.md).

## 1 · What it is

A second Telegram bot, **TradeGenome Lens** (owner's name, 24 Nov 2026). You open it when you want, ask in your own words, and get a calm, short,
true answer. It never starts a conversation, never sends a report, never shows a table. When you close it, it is
quiet until you come back.

The existing bot is unchanged: alert cards, Left / Took, notes, /price, /trades, /bias, /news, Close, SL with PIN,
trailing, setup tags.

## 2 · How an evening goes

```
You:  how are things going?
Lens: Calm week. You're up ₹6,200 since Monday, the account is at its highest, and nothing is open.
       Gold trended down most of the week and your shorts did well in it.

You:  what is my account saying?
Lens: ₹1,84,300 in the account, ₹9,800 more than at the start of the month. Fees and funding took ₹1,140 of that.
       You've never been more than ₹4,100 below your peak this month.

You:  and my trading?
Lens: 18 trades this week, 11 won, +4.1R. Your rules would have made +5.0R, so you're close to them.
       The one thing costing you is closing early: 6 times this month, about −3.2R.

You:  what did gold do today?
Lens: Down all day, and the big drop came with CPI at 19:00. You were out for that part;
       your other 3 trades were shorts with the trend and made +3.8R.

You:  what should I work on?
Lens: Holding to your rule's exit. It's your largest repeating cost this month (6 trades, −3.2R).
       Next after that: trades against the daily trend (9 trades, −2.6R).

You:  👍
```

Five questions, two minutes, done.

## 3 · What you can ask (the bot understands any wording)

| You ask about | It tells you (2–4 sentences) | Read from |
|---|---|---|
| **How things are going** | the week in one breath: money, account vs its high, anything open, the market's shape, one thing worth knowing | all below |
| **My account** | balance, change today / week / month, fees and funding, distance from the peak, open risk | Laravel ACC-1 |
| **My trading** | trades, wins, R, close to the rule or not, the one largest cost | Laravel journal + tracker |
| **Today / yesterday / a day** | what the market did, and how your trades sat in it | regime, bias (doc 72), news, journal, tracker |
| **The market / gold / crude …** | trend or range, the big move and when, tomorrow's news | regime, bias, news engine |
| **A strategy** ("how is EMA5 doing") | its record, whether it matches its backtest, how you trade it | tracker, setup outcomes |
| **What to work on** | the costliest repeating pattern in your last 30 days, with its cost and count; a second one if there is one | journal + tracker + decisions |
| **A trade** ("my 14:20 short") | what happened, what the rule did, your note | journal, tracker, trade story |
| **Setups I left** | how many, what the rule made or lost on them | doc 60 decisions |
| **Anything else** | "I can tell you about your account, your trading, the market, a strategy or a trade." | — |

Every answer can end with one link, never more: *Open on chart* / *Open the account page*. The detail (tables,
timelines, charts) lives on the web; Telegram stays conversation.

## 4 · The voice

- Short: 2–4 sentences. Plain words. Indian number format for rupees.
- Calm: no alarm words, no exclamation marks, no praise, no blame. Facts said the way a friend who knows your
  numbers would say them.
- One exception to calm: **if something open needs attention** (a position near its stop, news within the hour on a
  market you hold), it is said first, in one line, whatever you asked.
- When the data is thin: "Only 4 trades so far this month, too few to say much."
- When it does not know: it says so. It never fills a gap.

## 5 · How it works (and why the numbers are always true)

```
your question
  → 1. understand: the AI picks a topic + details (market, period, strategy, trade)   [no numbers]
  → 2. facts: code reads the owners (Laravel API, tracker, decisions, regime, bias, news) → a fact sheet
  → 3. words: the AI writes 2–4 sentences from the fact sheet only
  → 4. check: every number in the reply must be in the fact sheet; words pass the guard   [else → plain template]
  → reply
```

- **Numbers are code.** The AI never computes, rounds, guesses or remembers a figure. Step 4 rejects any reply
  carrying a number that is not in the fact sheet, and sends the plain template instead.
- **"What to work on" is computed, not opined:** the largest repeating cost in your own last 30 days, among fixed
  patterns (early exits vs the rule, setups left, trades with no rule, trades against the 1D bias, trades soon after
  a loss, entry slip), shown only with n ≥ 5 and its cost. Never general trading advice.
- **Two kinds of result are never added:** your trades (journal) and the rule's record (tracker). The words say
  which is which ("your rules would have made").
- **Read-only:** the module imports no order, PIN, close, trail or SL code; a test fails the build if it does.
- **Only your chat** gets answers (chat id from the app map / `.env`).
- **What leaves the machine:** only the fact sheet (numbers and labels) and your question go to the AI. No keys, no
  broker ids, no email, no name.

## 6 · Decisions taken (owner: "you take control", 24 Nov 2026)

| # | Decision |
|---|---|
| D1 | A separate bot and process (`sentinel@lens`): Telegram allows one reader per bot, and the existing one moves money |
| D2 | Pull only: it never messages first, no daily report, no scheduled pushes |
| D3 | Conversation, no tables or dashboards in Telegram; detail via one link to the web |
| D4 | **"What to work on" is allowed in this bot only** (exception to SC-1 R9's "no should"), because the owner asked for it: only from his own record, with its cost and n, among fixed patterns |
| D5 | The AI understands and writes; code supplies every number; number-lock + fallback template |
| D6 | AI: the Claude API, key in the T40's `.env`; the model chosen at build time for speed and cost |
| D7 | Name **"TradeGenome Lens"** (owner); the owner creates it in BotFather and puts the token in `.env` |

## 7 · Where the facts live (one owner each, read, never copied)

| Facts | Owner | Today |
|---|---|---|
| Real trades, R, P&L, by setup / wallet / symbol | Laravel journal, `SetupOutcomesReport` | `GET internal/sentinel/analytics/setups` exists |
| Recent trades list | Laravel journal | **new** read route |
| Account: balance, flows, fees, funding, peak | Laravel ACC-1 (`CapitalOverview`, `AccountStatementBuilder`) | **new** read route |
| Max drawdown on real trades | Laravel `Analytics/Metrics/MaxDrawdown` | **add** to setup outcomes |
| The rule's record, health, real-vs-paper link, gap | tracker (`overview`, `detail_cached`, `link`, `execution_gap`) via the viewer's `/api/strategies` | exists (gap in points / USD; **R per trade to add**) |
| Setups left / taken / no decision + rule's result | `decisions.core.review()` | exists |
| Market shape: trend / range, bias 1D / 3M / 1M | regime engine, doc 72 bias | exists |
| News and its move | news engine (doc 62) | exists |
| Open positions and their stops | Sentinel trades / protect | exists |

## 8 · Build steps

| Step | What |
|---|---|
| 1 | Laravel read routes: recent trades, account summary; max drawdown in setup outcomes. Targeted tests |
| 2 | Fact sheets in code, one per topic (§3), each with a test on recorded data |
| 3 | `lens/` module + `sentinel@lens` service: understand → facts → words → check; plain templates as fallback; read-only import test; owner-only chat; live-build watch |
| 4 | "What to work on": the fixed patterns, R per trade from the tracker link, n ≥ 5 |
| 5 | The "needs attention first" line (open position near stop, news within the hour) |

## 9 · Not doing

- No pushes, no daily / weekly reports, no tables, no dashboards in Telegram.
- No trade actions, PIN or orders.
- No figure from the AI. No general trading advice.

## 10 · The bundle (owner 24 Nov 2026: "combine all your ideas and GPT's ideas"; then "no web page, focus on the bot, TradeGenome Lens")

Mockup 97 shows the bundle, **all inside the bot**. The core above (pull-only, calm sentences, numbers from code) is
unchanged; added:

| Added | From | Rule |
|---|---|---|
| 10 categories (Daily review, Trade analysis, Missed chances, Behaviour, P&L, Strategies, Account & risk, Instruments, Time & sessions, Learning) | GPT | Telegram reply keyboard under the message box; a tap = a question; the answer is 2–4 sentences |
| Daily review in five parts | GPT | one message: market · what you did · missed · matched your rule · what cost you · improve today |
| The Gap, found in your record, DNA, chapters | Claude | answers in sentences: "how is my journey?", "anything found in my record?", "what is my trading DNA?" |
| "Work on this" → one change at a time | Claude + owner | counted on every trade; "how is my change going?"; before vs after at the n chosen |
| After-trade tap, Sunday letter | Claude | **off by default**; the owner switches them on; otherwise the bot never messages first |

No web page (owner): links go only to pages that already exist (the chart / trade story, the account page).
Build after §8: step 6 journey answers (the Gap per month, pattern finder, DNA, chapters); step 7 the optional moments.

## 11 · Built: Lens v0, no AI (24 Nov 2026; owner: "AI part we will do later")

- **Laravel:** `GET internal/sentinel/account/summary` (`Account/Services/AccountGlance`: balance, result today /
  week / month with fees and funding, distance below the best result, the month's deepest drop; + INR total and what
  is open) and `GET internal/sentinel/trades/recent`. Tests: `tests/Feature/Domain/Account/LensReadRoutesTest.php`.
- **Sentinel:** `bots/tradegenome_sentinel/lens/` (understand = keywords + the 10 buttons; facts = the owners;
  words = sentences; `__main__` = the Telegram loop) and the job `sentinel@lens` (a live job: one machine only).
  Tests: `tests/test_sentinel_lens.py` (topics, money, every answer from a fake fact sheet, other chats ignored,
  judging-word guard, read-only import check).
- **Answers now:** how are things · account · trading / P&L · today / yesterday (market + your trades + setups asked)
  · last trades · missed chances · behaviour (rule-tagged share) · strategies (tracker health) · by market · the market.
  **Said plainly as not built yet:** time & sessions for your own trades, "what to work on".
- **Later:** the AI (understand + words, number-locked); what to work on; sessions; news within the hour in the
  "before anything else" line.

## History

v1 (menu + table answers) and v2 (journey coach with pushes, cards and grids) were drafted on 24 Nov 2026 and
replaced the same day by this design at the owner's direction. Working name "Ask" became "TradeGenome Lens".

## 12 · Strategies at a glance (owner 25 Nov 2026: "message is not well format" → "I like your idea")

- The list: per strategy at most three lines — health icon + short name (🟢 as backtest · 🟡 differs · ⚪ too
  early), the rule's paper record (trades · % won · whole $, sign but no colour), and one line for what differs
  (your gap with the rule first). One button per strategy opens its detail: paper beside backtest, every check,
  your trades.
- The tracker owns the words: every health check now carries `short` beside `text`
  (`strategies/tracker.py health()`), used by Lens and any small screen; the long text stays for pages.

## 13 · By condition and by version (owner 25 Nov 2026: "we have filter 15m 200 above / below, how it performs; other strategy may have other filter or version, so plan accordingly") — PLAN, not built

**What exists (checked 25 Nov):** the tracker already splits paper and backtest **by session** (`detail().paper.by_session`,
`baseline.by_session`). EMA5's **15M EMA200 side** is recorded on every live EMA5 trade at the setup (`alerts/ema5.py
ema200_side`, a recorded fact, never a filter, research 9 Nov: full data above −25.8R, below +10.6R) but only in the
alerts loop's trades: the tracker does not read it, the backtest baseline trades do not carry it, and no other
strategy stamps any condition.

**The design (one owner: the strategy registry + tracker; Lens only shows):**

1. **Each strategy declares its conditions** in `strategies/registry.json` (code-as-config, versioned with the
   strategy), e.g. EMA5: `ema200_15m` (above / below), `session`; EMA buy: `session`, `atr_skip`; Trendline: `session`,
   strong break; FVG: `session`. A new strategy or version adds or drops conditions there, nowhere else.
2. **One stamping function per condition** (engine side), the same code for backtest, paper and real, run at the
   setup's time on closed candles only; the stamp carries the condition's version.
3. **The tracker splits every record by every declared condition**: backtest (baselines rebuilt with the stamps, off
   market hours, R11), paper (since live) and your real trades (through `tracker.link`). Per value: trades, % won,
   net, avg; n always shown; "too few" below the bar; paper compared with backtest per value.
4. **Versions:** the registry keeps each version's settings, conditions and live dates; the detail can compare
   versions (backtest of each, paper since each went live). Turning a condition into a filter = a new version
   (doc 81 lifecycle, owner's decision), never automatic.
5. **Lens detail** gets a "BY CONDITION" section, glanceable, plus buttons:
   ```
   15M EMA200
   ▲ Above · 📄 40 · 55% won · −$12 · 📊 250 · 50%
   ▼ Below · 📄 49 · 67% won · +$91 · 📊 244 · 58%
   [ By session ] [ Versions ] [ Your trades ]
   ```

**Build order:**
- **C1 (no new data):** Lens detail shows **By session** (paper vs backtest, exists) and EMA5's **15M EMA200** split
  of the live paper trades (exists in the alerts records), each with n.
- **C2:** `conditions` in the registry + the tracker's generic split; EMA5 `ema200_15m` and `session` first.
- **C3:** stamping in the baseline builders → backtest per condition (rebuild off hours); then EMA buy, Trendline, FVG.
- **C4:** your real trades per condition (via the link).
- **C5:** versions view.

**C1 + C2 built (25 Nov 2026):** `registry.json` declares `conditions` per strategy (EMA5: `ema200_15m`, `session`;
EMA buy, Trendline, FVG: `session`); `tracker.by_condition()` splits the paper trades by each (+ the backtest for
`session`), served in `/api/strategies/detail` as `by_condition`. EMA5's side comes from `ema5.ema200_sides()`, the
alerts' own computation in batch: identical on all 38 live gold trades that carry the alerts' tag, and proven
identical to `ema200_side` in `tests/test_sentinel_lens_conditions.py`. Lens: a tapped strategy ends with
"BY 15M EMA200" and "BY SESSION" (📄 paper · 📊 backtest, ⚪ under 10 trades). First live reading, EMA5 gold paper
since the backtest: above 35 trades +$37 · below 48 trades +$46 · 6 not known (too few candles recorded then).
Next: C3 (the baselines carry `ema200_15m` → backtest per side), C4 (your trades per condition), C5 (versions).

**C3 + C4 built, and the detail's look settled (25 Nov 2026):** backtest conditions files beside the EMA5 baselines
(`tracker conditions <id> <market>`; gold 245 above / 249 below, silver 263 / 273, crude 126 / 93 / 8 not known), never
changing the baselines; your real trades per condition through their rule trade. Look (owner: "still messed", "I do
not like the format"; Telegram does not keep `<pre>` columns aligned on his phone and adds a COPY CODE bar): no tables.
The strategy detail stays short (paper · backtest · you · differs · as backtest) with one button per condition; each
condition is its own message, a small section per value: 📄 paper / 📊 backtest / 👤 you, one line each.

**C5 built (25 Nov 2026):** a "📜 Versions" button on every strategy detail: each version newest first, when, what
changed (the registry's `history` in its own words, references stripped), and for the live version its paper record on
each market. The tracker's overview now serves `history` and `conditions`. Older versions have no live record of
their own (only the results written in their history). **Later (C5b):** when a new version goes live, keep the old
version's baseline and paper record, so two versions can be compared on the same markets and dates.


## 14 · The weekly strategy review (owner 30 Nov 2026: "that must go to TradeGenome Lens"; doc 101 §6)

The one message Lens sends without being asked (an exception to "pull only", by the owner's decision): every week
from Monday 07:30 IST, and any time on request ("weekly review", "what deviated?"). Per live strategy × market the
tracker's own facts — market (paper vs backtest), execution (real − paper R by hand / One-click / Auto), setups not
traded with their reasons and paper R — then **What deviated · Why · What we do**. Nothing is judged under 20 trades.
Code: `lens/review.py` (the first run only marks the week, so a deploy sends nothing).
