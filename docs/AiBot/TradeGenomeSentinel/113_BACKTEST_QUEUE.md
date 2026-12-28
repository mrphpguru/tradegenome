# 113 · Backtest queue: request → rules → test bench → public page

Owner, 13 Dec 2026: "We will only do backtest queue only" and, on the plan card, "Build as planned".
Part of the public Strategy Truth Lab (doc 111). Education only: nothing here goes on paper or live
without the owner's yes (doc 81).

**Mockups:** [129](mockups/129_find_better_version/index.html) find a better version (search) (built) · [128](mockups/128_strategy_versions/index.html) one strategy, all versions side by side (built) · [127](mockups/127_waiting_and_list/index.html) waiting screen with our logo, calmer list (built). Owner's words: [mockup list](mockups/README.md).

## 1. The flow

1. A visitor sends a strategy link on thetradegenome.com (`lab_test_requests`, status `queued`, votes).
2. The owner marks a request `testing` in the admin.
3. **Nightly queue check** (`publiclab queue`, T40, read-only): a SELECT on the Hetzner `lab_test_requests` as
   tgsync / MySQL `tg_archive` (SELECT on `tradegenome` only, the archive route of `archive/server_sync.py`). One
   short Telegram note to the owner from the Lab bot, only when something is new: a new queued request; a request
   marked testing with no strategy yet ("ready for rules"); a request whose bench result is ready ("check its page,
   then mark it tested in the admin"). What was said is kept in `storage/bot-sentinel/public-channel/queue.json`.
4. **Rules** are written by a session (never guessed from a title): `bots/tradegenome_sentinel/strategies/lab/<engine>.py`
   with the live engines' `past(minutes, since_ms=..., market=...) -> {"setups": [...]}` shape, a registry entry
   (`strategies/registry.json`) whose market has `status: "testing"`, `request_id: N` and optionally
   `bench: {"second": "<market>"}`, and the public rule sheet `publiclab/rules/<id>.json`. From then on the page shows
   "In the test queue" with the rules.
5. **Test bench** (`strategies/bench.py`; nightly `publiclab bench`, or by hand
   `python -m bots.tradegenome_sentinel.publiclab bench <id> <market> [--second <mk>] [--write]`), per the research
   lessons:
   * data: the market's CoinDCX 1-minute candles (canonical series) from 1 Jan 2026 to the last IST midnight at least one day ago (26 Dec 2026: whole days, so tests run on one day compare); other venues refused
     (Dukascopy/Fyers licences forbid public use, owner 13 Dec: "We will stick what we have");
   * fees worked out by the bench from entry and exit prices (gold 0.01 % a side, other CoinDCX 0.0118 %) plus 0.002 %
     slippage, whatever the engine says;
   * the last 61 days are sealed: reported on their own; a rule version is benched once (`done()`), a changed rule is a
     new version;
   * 1,000 same-risk random runs (random minute and side, the trade's own stop distance, target in R or holding time,
     same fees; stop first when both are touched in a minute) → `random_beaten_pct`;
   * second market, by session, by month.
   Verdict (`bench.verdict`): net ≤ 0 or random < 80 % → did_not_hold_up; random ≥ 95 % and sealed net > 0 → held_up
   (only_in when the second market lost); else mixed. The basis sentence is published with it.
   Output: `storage/bot-sentinel/public-bench/<id>__<market>.json` = {version, baseline (the existing
   tg-sentinel-baseline/1 format), public {verdict, verdict_basis, random_beaten_pct, test}}. The registry is never
   edited by the bench.
6. **Publisher** (contract v9): a registry market without a paper baseline but with a bench file for its version is
   published as `status: "tested"`, `on_paper: false`, empty paper (`stats.trades 0, since_ms null, trades [], what_if
   null`), the `test` block and the tag "Backtest · data to <date> · education only". A market with `status: "testing"`
   and no bench result is published with rules and status only (backtest, paper, verdict, why, risk null;
   `test: {request: {id}}`). Index rows carry `status` and `on_paper`. Testing entries are left out of the weekly post
   and the channel's new-test posts until tested. Bench engines have no viewer story yet: their trades are listed
   without replays (TODO).
7. The owner looks at the page, marks the request tested in the admin; paper or live only on the owner's yes (doc 81).

## 1b. Gemini drafts of requested videos (13 Dec 2026, owner gave a Gemini key)

`publiclab/draft.py`, run by the nightly queue job before its note: for each queued request with a public YouTube
link and no strategy yet, the Gemini API (video understanding, the YouTube URL as `file_data`; model
`gemini-flash-latest`, then `gemini-2.5-flash` / `gemini-pro-latest` when busy) returns the rule sheet in our parts with
video timestamps, every time window as stated ("not stated" when not), the points left vague, and testable yes/no.
Saved as `storage/bot-sentinel/public-drafts/request-<id>.json` (status draft): never published, never benched. One
at a time, at most 5 a day (IST), once per request. The owner's queue note carries a one-line summary; after the
owner (or the coordinator) approves, a session writes the exact rules (§1 step 4). Key:
`~/.config/tradegenome/gemini.env` (GEMINI_API_KEY, 600, typed by the owner; never printed). First real draft (request
#1, 13 Dec): the video gives no clock hours or time zone for the Asian session, pre-London hour or London open, so
those numbers stay our reading (rules/london-pullback.json).

## 1c. Rule blocks (SB-3; owner 13 Dec 2026: "The building block will be in laravel", then "Build as planned")

Laravel owns the blocks (contracts/strategy_vocabulary.json), the rule IR (contracts/strategy_ir.schema.json; the binding
semantics are its description), drafts (lab_rule_drafts) and versions (strategy_versions.ir + ir_hash): doc
docs/strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md. Sentinel's part:
* `strategies/ir_eval.py`: runs an approved version (storage/bot-sentinel/strategy-ir/<key>.v<version_id>.json,
  written by Laravel) over 1M candles in the engines' past() shape; bench engine "ir:<version_id>"; a block it cannot
  run is needs_person (coverage), never skipped. Acceptance: the sample London pullback IR gives exactly the
  hand-coded engine's trades (unit test on random data, and on real CoinDCX data: 24 trades, -7.68R, sealed 4 / -4R,
  random 8.7 %, silver 25 / -0.52R).
* `ir_eval.registry_entries()`: each key's newest approved version joins the bench and the publisher as a strategy
  (status testing, second market by SECOND); a key already in registry.json stays with that entry. The sealed one-shot
  keys on version + Laravel's ir_hash. The public rule sheet comes from the export's `sheet` (Laravel's plain words).
* `publiclab/draft.py`: Gemini writes rule draft v1 (contracts/rule_draft.schema.json: ir + choices + marks +
  not_fitting) with the vocabulary and the sample IR in its prompt; `php artisan lab:draft-import` stores it
  (pending | needs_person). The owner gets one Telegram card per draft from the Lab bot: ✅ Approve / ✖ Not testable
  (callbacks `dr:ok|np:<draft_id>`, handled in channel.approvals, which run `php artisan lab:draft-decide`) and
  "Open the draft" (/admin/system/lab-requests?draft=<id>). Schedule 03:40 IST and the cap of 5 a day unchanged.

## 1d. Test now (mockup 115 phase 1, SB-3 §4c; owner 14 Dec 2026)

The owner queues a test of an approved version on the draft's control panel (Laravel `strategy_test_runs`). The
public-lab job (`publiclab run`, now a 60 s tick; the publisher still rebuilds at most every 5 min) calls
`php artisan strategy:test-runs due`, `start`s one run at a time and runs it in a separate `nice -n 19` process
(`publiclab testrun <json>`, `publiclab/testruns.py`), which reports with `finish <id> <result.json>` or `fail <id> <why>`.
Official (period all) = the bench's whole window with sealed months, random control and second market; when this
version + ir_hash was already benched, the stored result is reported (the sealed months are looked at once). A key
owned by a hand-coded registry.json entry is reported only, never written over its public-bench file. Explore (3m / 6m /
custom) = `bench.explore`: the window always ends where the sealed months begin, no verdict, actual from_ms/to_ms in
the result. Deploy = git pull + restart sentinel@public-lab.

**Each change on its own (mockup 128, 26 Dec 2026).** When an official test of a changed version finishes, Laravel queues one run of kind `change` per changed setting (2 to 8):
the version before with only that change, in `storage/bot-sentinel/strategy-ir/changes/run-<id>.json` (`check: true`, never in the list Sentinel reads). `due` gives them last, so a test
the owner asked for always goes first. They run like an explore over the whole window (sealed months left out, no random runs, no verdict) and only their trades are kept.
Option tests also return `day_moves` (each day's first open to last close), so the page can split calm and big-move days.

**How far it is (mockup 127, 26 Dec 2026).** While a test runs, `publiclab/progress.py` keeps `storage/bot-sentinel/strategy-test-runs/progress-<run id>.json`
(phase, trades so far, last day), written at most once a second and removed when the test ends or its child is stopped. Laravel reads it through
`Strategy\Support\TestRunProgress` for the waiting screen `<x-tg.test-wait>`. Display only: no result is ever read from it.

**A queued test starts at once (26 Dec 2026).** Laravel (`Strategy\Support\TestRunWake`) puts one note on the Redis list `strategy-tests:wake`; the
public-lab loop waits on it (`publiclab/wake.py`) instead of sleeping, and the end of a test rings it too, so the next one starts straight away. The
note only means "look now": the database is the queue, one test runs at a time as before, and the 60 s check stays for a lost note or Redis away.

**Find a better version (mockup 129, 26 Dec 2026).** A search is one row in `strategy_searches`, queued and rung like a test, one at a time
(`testruns.tick_searches`, own process at nice 19, 1,500 MB and 120 minutes at most). Door: `php artisan strategy:searches due | start <id> | finish <id>
<file> | fail <id> <why> | stale <minutes>`. Laravel writes the whole input, `storage/bot-sentinel/strategy-searches/plan-<id>.json`: the rule, each setting
with its values as edits (`ops`) on the rule, the values chosen, the learning days, the hidden days (`exam`, null = used already) and the limits from
`config/strategy_search.json`. Sentinel answers with every test (`c` combination, `n` net, `f` worst fall, `k` the check it went out at, 5 = also passed,
9 = winner, `w` why), the lines of the winner, its months, calm and big-move days and the exam. Stop = the file `stop-<id>`.
1. Rounds: each value alone; mix the settings that moved the result; small steps around the best.
2. Checks: more profit and a smaller worst fall than the version (10 % clearer once these days were used before); neighbours earn too; most months and
   both calm and big-move days; the exam. The hidden days are the bench's sealed days, used ONCE for the best three. A later search has no exam left,
   so its winner takes it on 20 new trading days of paper.
   A day that one counted test has no price for is left out for all (a test that would cost more than 15 % of the days is left out itself), so the
   version's own number here can differ from its backtest; `own` holds that one, and must equal the backtest.
   Rules that did not pass an exam go along as `failed` (27 Dec 2026) and cannot win a later search; the version's page shows its **Exam days** (`ExamDays`): the exam trades are a run of kind `exam` (`QueueExamDays`, when a found rule is saved or by the button), apart from the backtest, with a conclusion worded by `exam_reading`.
3. The edits are made by Laravel and applied by both: `contracts/samples/strategy_search_ops.json` is the shared test.
4. Speed on real prices, nothing recorded and the hidden days untouched: `php artisan strategy:searches plan <draft id> <file>`, then
   `publiclab search-trial <file>`.
Only option rules with a finished official test by today's rule engine. Not offered: "skip big-move days", which nobody can know in the morning.
While it runs the page shows `<x-tg.wait>` at the top (27 Dec, owner: "I pressed the button but nothing is happening"): `SearchReport::wait` hands it
the version's own days while phase `base` prices them (progress file: `share`, `day`, `trades`), then every test by its result. The map appears with the first test.
A search without a winner says "No better version found", that the version is unchanged, and shows it beside the best try with every changed setting (27 Dec). The same
values on the same days by the same engine never run twice (`SearchDesk::already`): the owner had pressed the same 274 tests twice.

**Trades held for weeks (owner 28 Dec 2026: "I am doing manual optimization why not algo do it").** A backtest of such a rule finishes only a few trades, one
after the other, and which ones depends on the day the first began. So the search prices a trade begun on **every** day (`search.Held`) and runs each
combination, one trade at a time, from each of the first days of a cycle (`search.chains`): net = the average of these runs, worst fall = the worst of any, open losses included (`search.way_down`; the backtest page counts closed trades only).
Begun on the first day only it is the version's own backtest (`own`). Only days whose trade could end before the hidden months count. Check 3 asks for most
**expiries** instead of months; calm and big days are not asked. The settings he changed by hand are tried: option price, out before expiry, leg target,
profit lock, wider leg stops, and as "the trade itself" a bought cheaper option (`held` in `config/strategy_search.json`). `search.held_days` keeps a month of
days in memory: about 270 MB and 3 to 4 s a test on made-up natural gas minutes. **Few expiries are little proof:** the page says how many, paper must confirm. Browser test: `TG_E2E_JOURNEY=search_held`.

## 1e. Paper for block rules (control panel phase 2, SB-3 §4d; owner 14 Dec 2026)

The alerts job (the one shared strategy runner) asks Laravel at most once a minute (`php artisan strategy:stages`; paused
entries are left out, so a pause takes effect at the next refresh) and runs every "paper" version on its market's
recorder minutes (last 3 days) on each new settled minute: `alerts/irpaper.py` + `pass_irpaper` in alerts/__main__.py,
the evaluator in live mode (`ir_eval.past_ir(live=True)`: an order still in time is "pending", a trade before its exit is
"open"). One card per setup (doc 86): Order placed (paper) → IN THE TRADE (paper) → Result; each step once. The paper
record for the panel: storage/bot-sentinel/strategy-paper/v<version_id>__<market>.json {since, updated_at, summary,
trades} with the bench's fees; closed trades are kept in the alerts state. Deploy = git pull + restart sentinel@alerts.
Strategies page: approved block rules join tracker.overview / find (`tracker.ir_strategies`, status paper / tested /
testing) and `_ir_detail` shows the bench result (backtest, by session) beside the paper record, read inline (no
strategy-stats job, no cache: two small files). Story view: card id `irpaper|v<version>|<signal ms>` →
`ir_eval.story` (each setup step where it was decided, Order placed, In the trade, Result; numbered steps only, doc
102), over the paper runner's own minutes (last 3 days). Deploy = git pull + Feed Guard restart-viewers.

**Trades that stay open for days, weeks or months (28 Dec 2026).** The 3 days are only the window for finding new starts. An open trade is
saved in the alerts state (`st["open"]`: its levels for a chart rule, `kept` from `options/position.run` for legs) and goes on from there,
so a restart, a pause or a week with the job off loses nothing; prices that were missing are read later, in order. Money and exits equal
the backtest's (`tests/test_sentinel_long_paper.py`, 1 hour to a month, three markets). The open trade is in the record as `open`.
Known limit: a long rule's start is missed if the job is off for more than 3 days while no trade is open.

## 2. Contract v9

`contracts/public_lab.schema.json` (v enum 1–9, status, on_paper, test); samples
`contracts/samples/public_lab_v9_tested.json` and `public_lab_v9_testing.json`; Laravel `config/public_lab.php`
`contract_versions` includes 9. Pages: doc 111 §10 (coordinator, 8a7698ae).

## 3. Jobs

`deploy/public-site/systemd/tradegenome-lab-daily.service` runs `bench` first and `queue` after the weekly post.
Tests: `bots/tradegenome_sentinel/tests/test_sentinel_publiclab_bench.py`.
