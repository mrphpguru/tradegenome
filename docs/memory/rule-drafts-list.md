---
name: rule-drafts-list
description: Ideas and rule drafts page as a list first (mockup 123), live on the T40 since 26 Dec 2026
metadata:
  type: project
---
Owner, 26 Dec 2026: the Ideas and rule drafts page "is not professional" and he is not sure how the listing should look.
Mockup 123, "Build it as shown" 06:29 UTC, built the same day: list first (status tabs with counts, search, market, sort, stage, backtest, one next step per row);
a tap opens the draft on its own screen with today's contents; video requests are a second tab.
**Why:** today's page opens on one draft, the list is a narrow side box of names, and only the newest 30 drafts load.
**How to apply:** rows come from `PublicLab\Support\RuleDraftList`; add a state or column there, never a second list. Money, dollars and R are never
compared: "Best result first" sorts each unit by itself, winners first. Browser check: `TG_E2E_JOURNEY=rule_drafts_list`. See [[feedback-design-system]].
31 Dec 2026: Backtest, Paper and Live in the stage bar each show the same table from their own trades (owner's ask); one table, never a second one (`StageTrades`, `BacktestNumbers::forRule`). The On paper list compares paper with the backtest; every trade count he sees must open those trades.

**Archive / delete (26 Dec):** live on the T40 since 26 Dec as mockup 124: `RetireRuleDraft` archives, restores, deletes. Archive stops paper and moves the rule's export to `strategy-ir/archived/`, which Sentinel does not list; restore leaves paper stopped. Delete keeps one line in `lab_rule_draft_deletions`. Never delete a `strategy_versions` row that has executions: it cascades to real journal trades.

**Details page (26 Dec):** owner found its space badly used on his phone. Rules for it: the result and next step on the first phone screen, no box inside a box, nothing cut off, say each thing once. Mockup 125.

**Margin (26 Dec):** owner wants the minimum margin worked out for any strategy, and it answers "which capital" for the return % rows. Plan and real figures are in `docs/TODO.md` (26 Dec 13:36 IST): Fyers' basket calculator first, Angel One spare, one shared margin library, never a private copy. A broker returns today's margin only, so say so beside an old test.

**Details page built (26 Dec, owner "Yes do"):** `partials/rule-draft` + `StrategyNumbers`. Numbers only from `BacktestNumbers` (`of` = crypto with a trade size, `ofResults` = option rules in Rs, or R with no % rows). Calmar = return a year / max drawdown.
A test's dates always come from `TestRunTrades::tested()`, never `result.from_ms` directly: option tests ask for Jan on, but our chains start in June.

**Waiting screen and calmer list (26 Dec, mockup 127, owner "Great implement it"):** he wants waiting to be enjoyable, with OUR logo in it. `<x-tg.test-wait>` shows only real progress (`progress-<id>.json` from `publiclab/progress.py`), never a fake bar. Its script sits on the page: `@vite` inside a part added by a poll never runs.
List rules: latest work first, one quiet line per strategy, at most one button in a row, the ⋯ menu only on wide screens, Select on a phone. An error keyed on something that is not a Livewire property disappears at the next poll, so say important things in `$done`.

**Tests start at once (26 Dec):** Redis note `strategy-tests:wake` (`TestRunWake` → `publiclab/wake.py`), 60 s check as fallback. A new kind of queued work for that loop rings the same note; never shorten the tick.

**One strategy, all its versions (26 Dec, mockup 128, owner "Build it as shown"):** versions of one strategy are one row and one screen (`StrategyFamily`, `VersionScreen`). A changed rule stays in its strategy even with a new name; a copy for another market is its own strategy; undecided drafts keep their own row.
Compare totals only on days every version was tested. Single-change checks (run kind `change`) are hidden from every query by a model scope, so they can never look like a result; use `StrategyTestRun::withChanges()` to see them.

**27 Dec 2026, Exam days (owner: "build it as seperate … usefull to come on conclusion"):** the days of a finished final exam are a test run of kind `exam` (`QueueExamDays`), hidden from every query of results; use `StrategyTestRun::withChanges()` to see them. `ExamDays` reads them on the version's page. Only days a search has already used are ever opened; never mix them into the backtest numbers.

**27 Dec 2026, option rules on paper:** a chain kept across minutes must call `history.Chain.refresh()` before each look, or an open trade never sees a new price (it did not from 24 to 27 Dec). Test paper code on the real `Chain` with stand-in tables (`StoredConn` in test_sentinel_options_paper.py), not on a stand-in chain.

**Loader on Find a better version (27 Dec 2026, 22:25 IST, owner: "I pressed the button but nothing is happening.. So a animated loadeder req as did earlier"):** a page that waits must move from the first second, in every step. The shared screen is `<x-tg.wait>`; the page scrolls to it after Start. Eleven minutes later: "I am pressing the button Again and again what changes happening from previous version": three searches had found nothing and the page did not say plainly that nothing changed. Every result must open with what changed from the version before, also when that is nothing.

**Trades of any length on paper, and what a leg must say (owner 28 Dec 2026):** "A trade can run intraday, some day, weekly, monthly etc. This is true in all market": never build a stage that only knows trades of a day. Then, on the Story: "In this or any screen proper info req": wherever legs are shown, say side + strike, entry, exit or now, profit or loss, and how far the price was from the strike at the start and is now. One formatter: `LegWords` (PHP), `strikeLine` in `story-player.js`.

**Find a better version on trades of weeks (28 Dec 2026, owner: "I am doing manual optimization why not algo do it"):** never answer "being built" when he would otherwise do it by hand. Few finished trades are no reason to refuse: begin the trade on every day and average the runs (doc 113 §1d), and say how many expiries stand behind the result.
