# 116 · The builder is the workshop, Sentinel does the job

**Status:** RULE, owner 29 Dec 2026. Read this before any work on the builder, paper trading, a Story, the chart, alerts or a
strategy's stage. §1 to §3 are the rule. §4 says what the code does **today** and what still breaks the rule. §5 is a
proposal: **no code for it before the owner says yes.**

**Owner, 29 Dec 2026**
- 12:29 IST: "in builder we have story and it help to understood during the research and experiment. At the time of R&D we will do lots of but … I do not to distrube sentinal. But once deployee to paper and live sentinal must take care every thing."
- 12:56 IST: "Stop means I do not want to work on strategy any more before any further research."
- 13:25 IST: "create proper doc … so that every agent understand the clear logic of workshop builder and sentinel job."

---

## 1 · The rule

1. **The builder is the workshop.** Ideas, rules, legs, backtests, versions, Find a better version and the exam live there. Any
   number of tries, and Sentinel notices none of them: no alert, no row in Today or Markets, no load on a chart or on the alerts job.
2. **Start paper is the only door.** It hands one version on one market to Sentinel. That version never changes again; a change is a
   new version with its own paper record.
3. **From Start paper on, Sentinel does everything** for that version, on paper and with real money: the signal, Telegram, the coach,
   the live trade, its Story on the chart, the record against the backtest, One-click, orders and risk (doc 114).
4. **Nothing twice.** One rule engine, one paper runner, one alert card system, one drawing of legs. A page that needs a piece the
   other side has uses that piece.
5. **Coming back is a new piece of research.** What paper taught goes to the builder and becomes a new version. The running one is untouched.

**Ask yourself before you build:** *is this version on paper or live?* No = it belongs to the builder. Yes = it belongs to Sentinel.

## 2 · Who does what

| Stage | Where he works | What Sentinel shows |
|---|---|---|
| Idea, rules, legs | Builder `/admin/system/strategy-builder` | nothing |
| Backtest, versions, search, exam | Builder `/admin/system/lab-requests` | nothing |
| Understanding an old test trade | Builder's Story (replay only, every leg and the money) | nothing |
| **Start paper** | Builder, one button | the version appears |
| Paper | Sentinel | Today, Markets, coach, alerts, chart, Story, record |
| One-click, Auto | Sentinel, switches on `/admin/auto-trade` | the same pages, with orders |
| Improve it | Builder, new version | the running version goes on |

**Two Stories, one way of telling.** The builder's Story is for learning from test trades. Sentinel's Story (docs 89, 102) is for the
trades Sentinel ran, live and in replay, with the coach, sessions, levels and drawings around it. Legs look the same in both: the
rows, words and colours of `resources/js/story-player.js` are the reference (mockup 131). The chart keeps one page and three views;
leg rows go under the candles (owner, 29 Dec 12:26 IST: his tap on "a separate legs view" was a mistake).

**"Builder" the page and "builder" the job are two things.** The page is Laravel. `sentinel@builder` and `sentinel@public-lab` are
Sentinel programs that do the workshop's calculations at low priority. Research may load those two, never `alerts`, `legs`, `leg-watch`, the
charts or the home server.

## 3 · Pause, Stop, Delete

| Word | Meaning | Afterwards |
|---|---|---|
| **Pause** | A break. No new trade; an open trade goes on to its own end | Stays with Sentinel, marked paused. Start again = the same record goes on |
| **Stop** | He does not want to work on it any more | Gone from Sentinel: no trade, alert, coach or reminder. Kept in the builder's Archived list. Only he opens it again, for new research |
| **Delete** | Never again | Builder only; one line stays |

The words are the rule; what the buttons do today is in §4, where they will stand in §5.

- The legs of one trade are never stopped separately: closing only the option would leave the future without its protection.
- Never suggest work on a stopped strategy, and never start it again by yourself.

## 4 · What the code does today (29 Dec 2026, main 79998bbf)

| Part | Today | Fits the rule |
|---|---|---|
| Research calculations | own jobs, `builder` nice 10, tests and searches nice 19 (`publiclab/builder.py`, `publiclab/testruns.py`) | ✅ |
| Only versions on paper reach alerts and Today | `php artisan strategy:stages` leaves paused ones out → `alerts/irpaper.py` | ✅ |
| The door | `Strategy\Actions\ChangeStrategyStage`: paper needs a finished official test on that market; every change is a new row in `strategy_stage_changes` | ✅ |
| A version never changes | `strategy_versions.ir` + hash; a change is a new draft and version | ✅ |
| Off paper with an open trade | followed to its own end, no new start (`irpaper.ending`, stage `ending`) | ✅ for Pause |
| Same version on paper again | the closed trades are kept, the record goes on (`st["closed"]`) | ✅ |
| Archive, restore, delete | `PublicLab\Actions\RetireRuleDraft`; archive also takes it off paper | ✅ |
| Alerts, coach, Markets, record beside the backtest | the same as for the older strategies (memory `one-sentinel`, docs 83, 86) | ✅ |
| **Several open trades in one market** | 116-3 (live 31 Dec 2026 13:53 IST): `viewer/static/legs.js` `opens()` / `choose()` / `shown()`: one button per open trade under the candles, in Trading and in Live Story; the line below says what ends it (`app.js paperLine`); on a phone the rows take one line each and the level names stand by the price axis |
| **Story of a paper trade** | 116-2 (live 30 Dec 13:22 IST; 30 Dec fixes after the owner's "not clear where legs close, still open": an open trade's open leg stays open in `legs_play` (position.run prices it at the last look as an "exit"), the steps say the wait to come back, a missed re-entry and a last "Now" step naming every open, closed and waiting leg; the chart's step list is the play's own steps, numbered on their candles, no bells or setup phases; Replay starts on the day's own candles, never before the open): made by Sentinel's own job `sentinel@stories` (`alerts/stories.py`) with the builder's calculation (`publiclab/builder.py story`), shown in the NIFTY chart (`viewer/legs_rows.py`); a trade without a chart (MCX) or on candles only opens on the Story page, which reads Sentinel's Story first (`BuilderJobs::story`). Until it is live: made by `sentinel@builder` | ✅ once live |
| **Legs in the chart** | coach card only; no leg rows, no strikes for builder strategies | ❌ |
| **Tested, not running** on Sentinel's Strategies page | `home/desk.py` `tested`, from `strategy:stages --tested` | ❌ research inside Sentinel |
| **Pause and Stop** | only in the builder | ❌ belong on the strategy's page in Sentinel |
| **Stop with an open trade** | runs on to its own end, no way to close it now | ❌ |
| **Engine updates** | research and paper share `strategies/ir_eval.py`; paper gets a change at the next restart of `alerts`. `strategies/engine_diff.py` compares starts (old engine against new, option legs not priced), but nobody must run it | ❌ needs a fixed step |
| RSI 52/32 | its own program (`alerts/rsi5232_live.py`) | open: moves only after equal trades and his yes |

Until the fixed step exists: **when you change `ir_eval` or a library it reads, run `engine_diff <old git rev>` in the
work copy before the deploy, test the option versions on paper again on days they already traded, and write both results in the TODO
line. A different trade = do not deploy, ask him.**

## 5 · Proposed: item 1 approved, items 2 to 8 wait for his yes (no code before it)

**29 Dec 2026, 15:50 IST:** he approved drawing 137 and gave item 1 to the dev1 account. The builder stays with the mrphpguru account, the only one
that edits `strategies/ir_eval.py`. How the two work side by side: memory `two-accounts-split`.

On the to-do list since 29 Dec 15:24 IST (his words: "Include in to do with doc 116"): `docs/TODO.md`, lines 116-1 to 116-8, same order as here.

1. Drawing 137: leg rows and Your money under the candles on the real chart page. Approved 29 Dec, being built by dev1: [mockup 137](mockups/137_chart_legs/README.md)
   - Drawing 140 (31 Dec 2026, WAITS for the owner, do not build): Analysis, Trading and Story, one question for each screen, [mockup 140](mockups/140_trade_story_view/README.md)
   (options only, hybrid, weeks and months). The split itself (§1 to 3) he agreed 29 Dec 14:18 IST ("All good").
2. Sentinel makes and shows the Story of the trades it runs, inside the chart. Approved 29 Dec 21:54 IST ("Ok"), built the same evening, not live yet.
3. Trading view: strikes on the candles, a switch between open trades.
4. Pause and Stop on the strategy's page in Sentinel. Stop asks once, closes all legs together, marks the trade "closed by you" apart
   from the rule's own results, and archives. With real money it asks for the PIN and closes the protecting leg last.
5. "Tested, not running" leaves Sentinel.
6. The engine check as a fixed step before a deploy.
7. An end to paper: after 30 closed trades, or a date for slow strategies, the coach asks once: real money, improve or stop. Normally one
   version of a strategy on paper, two only to compare.
8. RSI 52/32 on the same leg rows; later leg and money panes in multi view.

MCX has no live chart (parked by him, 28 Dec): its trades keep the present Story page.

**For him, in plain words:** broad plan https://claude.ai/artifact/9aLhYJv8bsuKzGcrksefie · chart plan https://claude.ai/artifact/Hs1Ytv6KgrEUxXBx8fZnc7.
Change them when this page changes.

## 6 · Mistakes already made (don't repeat)
- A separate screen for builder strategies (mockup 133) and a separate Story page in another design (134 v1, v2): refused. Start from the real page and add to it.
- Building before the broad plan was agreed.

**Read next:** builder SB-5 · live trading 114, 115 · paper runner 113 §1e · Story 89, 102 · Today and Markets 83 · alerts 86 · older hand-written strategies 81.
