# TradeGenome — System Coding Standard (SC-1)

**Owner, 21 Nov 2026:** *"Yes I agree. No duplicate. Laravel product and all engine workers Python, as rich in library.
First write our system coding md so that we always follow it: it will save redo work and duplicates. We will also
have one to-do file, updated with every finding and everything decided for later. We also need to clean garbage code."*

This is the rule for **every line of code in this repository**, PHP and Python. It sits above the chapters that
already exist; each chapter stays canonical for its own area:

| Chapter | Governs |
|---|---|
| `docs/ONE_PRODUCT_PLAN.md` | who owns what (the system design) |
| `docs/CODING_STANDARDS.md` | Laravel / PHP inside `app/` (DTOs, Actions, Services, Repositories, Enums, Livewire) |
| `docs/DESIGN_SYSTEM.md` | every screen (tokens, components, layout by space, checks) |
| `docs/engine-platform/` | every engine (Manifest, Contract, Checklist) |
| `docs/AiBot/TradeGenomeSentinel/81_…` | every strategy's life (experiment → live → retired / deleted) |
| `docs/api-work/14_ONE_FEED_PLATFORM.md` | market data and feeds |
| **`docs/TODO.md`** | **the one to-do list** |

If a chapter and this file disagree, this file wins and the chapter is corrected in the same commit.

---

## 1 · The rules

### R1 · One owner per concept: search before you write

- Every concept has **one** home (`ONE_PRODUCT_PLAN.md` §4).
- Before writing anything, search **both** sides (`app/`, `bots/`, `resources/`, `routes/`, `docs/`) for the concept by
  its name and by its meaning (e.g. "FVG", "fair value gap", "imbalance").
- **If it exists:** extend it, or call it.
- **If it exists twice:** the work is to remove one, not to add a third.
- **A copy is allowed** only as a cache or a projection of the owner's data. It must be rebuilt from the owner, never
  edited by hand, and named so (`*_cache`, `*_view`).

### R2 · Language by role

| Role | Language | Where |
|---|---|---|
| **Product:** users, auth, pages, journal, executions, review, analytics, account, strategy registry, instrument identity, calendar, history store, broker configuration, APIs the engines call | **PHP / Laravel** | `app/`, `resources/`, `routes/`, `database/migrations/` |
| **Workers:** every engine (market facts, structure, liquidity, zones, regime, sessions-in-use), strategy evaluation (backtest = paper = live, same code), feed handlers, alerts / Telegram, broker actions, research, long-running or CPU-heavy jobs | **Python** (rich libraries) | `bots/tradegenome_sentinel/` (the engine service) |

- **No new engine or worker in PHP.** Existing PHP engine code (Price Structure Engine, MD-3 OI engine, acquisition
  jobs) keeps running until its Python owner is proven identical or better (`ONE_PRODUCT_PLAN` C5). Then it is removed
  (R12), never kept beside.
- **No product records owned by Python.**
  - Python reads them through Laravel's API or read-only SQL.
  - Python writes through Laravel's API (the journal already works this way), or to its own `sentinel_*` tables
    (schema by Laravel migrations, R7).

### R3 · Contracts, written once

The two languages meet only through four contracts. Each is **one file in `contracts/`** (JSON Schema), read by tests
on both sides:
1. **Market record:** bar / quote / tick, keyed by `instruments.id` (feed doc 14 §3).
2. **Engine fact:** namespace, type, version axes, as-of time, payload (`docs/engine-platform/01`).
3. **Strategy:** strategy id + version, the same in registry, backtest, paper, live, journal tag.
4. **Execution:** a trade is a Laravel execution; legs, times in UTC.

- A contract change is a new version of the file.
- Both sides' tests run against it in the same commit.
- No field travels between PHP and Python outside a contract.

### R4 · Accuracy first

- A change to **how** something is computed (speed, memory, storage, process, language) must give **identical
  answers**. Prove it with the recorded answers before it goes live, not after:
  - `viewer/answers.py`;
  - `saved-vs-viewer`;
  - a parity test;
  - fact-by-fact comparison.
- A change to **what** is computed is a rule change (R5), never a side effect.
- A difference found is reported with its count and examples, never smoothed over.

### R5 · Versions for every rule

- Every market rule, fact, regime, zone or strategy has a version (`lq-0.5`, `struct-0.1`, `zone-0.1`…).
- Once live, a version is **frozen**.
- A change is a new version **beside** it, compared on the same data. Switching is an owner decision, recorded in the
  rule's doc.
- Facts and results carry the version that made them.

### R6 · Configuration, never hard-coding

- **Hosts, ports, paths:** from the app map only.
- **Instruments, tick sizes, lots, sessions, holidays, expiries:** from instrument identity and the calendar.
- **Thresholds of a rule:** in the rule's versioned parameters.
- **Secrets:** `.env` / secret store only; read by feed handlers and broker-action workers, never by engines or pages.
- **No market is special in code:** no `if symbol == "XAU"` outside a profile or identity row.

### R7 · Data

- **Every schema change, both languages,** is a Laravel migration (recorded in `migrations`). Never raw DDL.
- **Every query that touches user data** is scoped by `user_id`.
- **Facts and market records are append-only.** A later different copy is a revision: kept and counted, never applied
  silently.
- **Times:** UTC in storage; the trader's zone only on screen.
- **Money:** exact decimals (bcmath in PHP, `Decimal` in Python); truncation rules as documented.

### R8 · Tests

- Every change runs the tests of the module it touches (full suite only when asked or truly required).
- **Every bug fixed gets a test** that fails before the fix.
- Guard tests stay on and are never weakened to pass:
  - vocabulary;
  - raw colours;
  - contracts;
  - engine conformance;
  - P3 freeze.
- **Any failing test found is fixed,** whoever broke it. A stale test is corrected to the current truth, with the reason
  in the commit.

### R9 · Words on screen and in alerts

Descriptive, never a market call, never causal or judging (the doctrine + vocabulary guards). Sample sizes always
shown; "not enough data yet (n = X, need Y)" instead of hiding.

### R10 · Experiments are isolated

- Research and new strategies live on `exp/<name>` branches, in their own worktree and folder (doc 81).
- Nothing in main imports, runs, schedules or shows an experiment.
- A reusable piece an experiment needs goes into main under a **neutral name**.

### R11 · Resources (the T40)

- **Measure before and after** any change to a live process: memory, CPU, latency.
- **No extra full-market process beside the live ones** without checking free memory first (lesson, 20 Nov).
- Long or heavy jobs run at low priority, one at a time.
- **Speed rule (owner, 10 Dec 2026, every agent):** no heavy work in a process that answers a page; recompute only on
  an input change (closed bar, trade opened / closed, backtest done), never on a timer over a whole history; a page
  never waits for another process (background-refreshed cache, timeouts); budgets: page answer < 1 s worst, viewer
  ≤ 2.6 GB (speed watch); public traffic never reaches the T40. Memory `speed-rule`, doc 110.

### R12 · No garbage

| Kind | Rule |
|---|---|
| Dead code | deleted, never commented out or left "for later" (git keeps it) |
| Unused imports, functions, classes, routes, views, assets, tables | deleted with their tests and docs references |
| Duplicates | one removed (R1) |
| A feature removed | removed completely: code, tests, jobs, scheduler entries, routes, pages, settings, data folders; one line in its doc's record (SBR, 18 Nov, is the example) |
| An experiment ended | per doc 81: branch, worktree and folder deleted, one line kept |
| Debug output, temporary files, scratch scripts | never committed; scratch lives in the scratchpad |
| A frozen legacy store | kept only while a written plan needs it (e.g. legacy `trades` for Phase 5); otherwise removed |

Every deletion is checked first:
- **Search for references:** code, templates, routes, scheduler, systemd units, docs.
- **Run the touched tests.**

### R13 · Comments and names

- **Comments:** none by default; one line only for a WHY that the code cannot say (a hidden constraint, a measured
  fact, a workaround).
- **Names:** say what a thing is, in the trader's words where the trader sees it.
- **No strategy names on shared pieces** (R10).

### R14 · Docs and the one to-do

- **One canonical doc per concept;** CLAUDE.md lists them.
- **One to-do list:** `docs/TODO.md`.
  - Every finding, open question and "decided to do later" is **added** there as a dated line under its item.
  - Earlier lines are never rewritten or deleted; only ticked `[x]` or marked in progress `[~]`.
- **Decisions** are recorded in the owning doc with the date and the owner's words.

### R15 · Git

- Commit straight to `main` in this repo (owner rule); experiments on `exp/*` only.
- The message says what changed and why.
- Commits end with the attribution line; no model names in commits, code or docs.
- Data the owner wants on both machines is committed (bot data rule); secrets never.

---

### R16 · Processes: one job per process, then split by market (industry pattern, owner 23 Nov 2026)

Every running piece belongs to exactly one of these jobs. A process never does two jobs, and a job never hides inside
another job's process.

| Job | Processes | Does | Never does |
|---|---|---|---|
| **Feed handler** | one per venue (CoinDCX, Kotak, Fyers, Angel …) | talks to the broker, writes the standard market record (R3) to the bus and the store | compute, alerts, pages |
| **Compute engine** | one per market; later a pool (≈ one per CPU core) each owning a list of markets | runs the engines and strategy rules, writes results (facts, zones, setups, steps) | talk to a broker, serve a page, send an alert |
| **Alerts / signals** | one | reads compute results, sends Telegram / pop-ups, records steps | compute anything itself |
| **Pages / APIs** | thin, any number | read results and send them to the browser | compute, hold history in memory |
| **Database writers + scheduled jobs** | Laravel scheduler + queue workers | copies, archives, nightly checks | sit on the live path |

- **New work goes to the job it belongs to.** A new venue = a new feed handler; a new market = a new entry in the
  compute assignment list; a new strategy = rules inside compute; a new screen = a thin page. Ask "which job?" first.
- **Jobs talk only through the bus (Redis streams) and the store (MySQL)**, in the contract shapes (R3), never by
  calling into another process's memory.
- **Split by market, not by function.** One market's slow build must not delay another; one crash stops one market.
  Not finer than that: every extra Python process costs memory (R11).
- **Python uses one core per process**, so the heavy jobs (compute) are several processes, never one big worker.
- **Supervised:** every process is a `sentinel@<job>` (or Laravel) service that restarts by itself and logs to its own
  file; its health shows on the home page.
- **Moving a job out of a process** (as doc 96 does with the chart's builds) is done shadow first, proven identical
  (R4), then switched one market at a time.

### R17 · Global sessions everywhere (THUMB RULE, owner 17 Dec 2026)

- Every session, market open / close, range or time window that a strategy, engine, page, chart, report, the strategy
  builder or an AI draft uses comes from the ONE session catalog: `config/sessions.json` (doc 75), read through
  `session_catalog.py` (Sentinel), `SessionCatalog.php` (Laravel) or `session-catalog.js` / `sessions.js` (pages).
- A session that is not there yet (a video's "Globex range", "initial balance", a new market's open) is ADDED to the
  catalog first, with its own city's time zone so daylight saving is right, and the cross-language test extended;
  then the code reads it. Never a clock time or a session list written in code or in a rule.
- Holidays, special sessions and breaks come from the market's calendar owner (Laravel `trading_calendar`, Sentinel
  `nse_calendar.py`, CME `definition.py`), never a list of its own.
- Live engines' frozen tested windows are moved onto catalog names only after trade-for-trade parity and the owner's yes.
- Why: the strategy builder shipped with its own clock times although the catalog existed (owner: "builder missed means
  we are not following doc and rule; reusability is very important"). Memory `feedback-global-sessions-everywhere`.

### R18 · One Mark Library for every indicator, structure level and zone (THUMB RULE, owner 19 Dec 2026)

- **The library serves the WHOLE project, never one feature** (owner 28 Dec 2026: "do not do the work for builder only,
  work must be for project; project includes all TradeGenome, Sentinel, bots etc"): Laravel pages and reports, Sentinel
  engines, charts, alerts, paper / live strategies, the strategy builder and factory, bots and research all read the
  same calculator. A piece is done when it is in the library (catalog + calculator + test). Being in the library does NOT
  mean it is added to Sentinel charts, alerts or engines (owner 28 Dec 2026: "if in future we need that feature, Sentinel
  can use that lab work"): a chart / alert / engine connects a piece only when the owner asks for it, and then reads the
  library's calculator, never a copy.
- Every line a strategy, engine, chart, alert, the strategy builder or an AI draft marks (indicators: EMA, SMA, ATR,
  RSI, VWAP …; structure: swings, equal highs / lows, round numbers, trendlines …; zones: FVG, order blocks, supply /
  demand …; volume profile; measured levels: fib, pivots / CPR …; options / events levels) comes from the ONE Mark
  Library (SB-4 §7d): catalog `config/marks.json`, ONE Python calculator per mark in `bots/tradegenome_sentinel/marks/`
  (pure, causal: closed candles only), a JS copy only where the chart must compute in the browser (cross-language test),
  Laravel `MarkCatalog.php` reads the catalog (builder choices, checks, plain words) and never calculates.
- Sessions stay in `config/sessions.json` (R17) and previous-session / day / week levels in `config/levels.json`; the
  library points at them, never copies them.
- A mark that is not there yet is ADDED to the library first (catalog entry + calculator + test), then used. Never a
  private EMA / ATR / swing copy in a strategy, engine or page (19 Dec 2026: EMA was computed in ~25 files, ATR ~12).
- One way for a rule to name a mark (`ema:200@15m`, `swing:high@1h`, `fib:0.618`, `round:50`, `vwap:session`,
  `session:<id>`, `lvl:<kind>`); each mark carries a version so a change never silently alters a live strategy.
- Live engines' own copies move to the library only after trade-for-trade parity and the owner's yes.
- Why: owner 19 Dec 2026 "as we have universal session, similarly we must have a library of indicators, structure etc
  so that when required we add and everywhere use the library … make project thumb rule". Memory
  `feedback-mark-library-everywhere`.

### R19 · Library first, one builder, one engine (THUMB RULE, owner 20 Dec 2026)

- One strategy builder and one engine (`strategies/ir_eval.py`) for every strategy: single-leg, multi-leg, options,
  futures. Nothing is built for one engine, one strategy or one page only.
- Every reusable piece lives in a LIBRARY before any strategy uses it. A library = one catalog in `config/` (or
  `contracts/` for rule blocks) + ONE Python calculator per item in Sentinel + a Laravel reader that never calculates
  + a JS port only where a page computes in the browser (cross-language test). Sessions (R17) and the Mark Library
  (R18) are the first two; the option libraries (underlyings, strike rules, expiry rules, position templates, pricing
  / Greeks / payoff, charges) follow the same shape (multi-leg plan, mockup 119).
- A strategy, video or page that needs a missing piece ADDS it to its library first (entry + calculator + test), then
  uses it. "Ask for this piece" requests land in a library, never in a strategy.
- Hand-coded engines (e.g. RSI 52/32's strike-by-delta and rolls) move into the libraries after trade-for-trade parity
  and the owner's yes; no second copy is kept.
- Why: owner 20 Dec 2026 "one builder and one engine but code must be library based … anything made can be universal
  like session, indicator; if anything is required for a strategy then first build in library and then use, not like
  previously. Follow our thumb rule and doc." Memory `feedback-library-first`.

### R20 · Docs are compulsory with every development (THUMB RULE, owner 27 Dec 2026)

- **Same commit, every time.** Code without its docs is not done, whoever wrote it and however small.

| When | Must change |
|---|---|
| any code change | a dated line in `docs/TODO.md` + the owning doc or a `docs/memory/` file |
| a capability is added, changed, paused or retired | its line in `docs/START_HERE.md` and `docs/PROGRESS.md` |
| a new doc | its line in `docs/INDEX.md` |
| a new or corrected fact | `docs/memory/<slug>.md` + its line in `MEMORY.md` |
| anything in live trading | Sentinel doc 114 §4 (built or only agreed) |
| a mockup | saved in `docs/AiBot/TradeGenomeSentinel/mockups/`, a row in its `README.md` with the owner's words, linked both ways with its owning doc |

- **Say only what is true:** agreed is not built, built is not live, live is not proven. Write which one it is.
- **Enforced** by `docs/docs_check.py`: the `pre-push` hook in `.githooks/` (once per clone: `git config core.hooksPath
  .githooks`) and the `docs` job in CI. Never bypass it (`--no-verify`). The script can only see that a doc changed; that the
  doc is right stays the author's job.
- A change that truly needs no owning doc (a spelling fix) says so in the commit: `Docs-not-needed: <why>`. The TODO line is still needed.
- Why: owner 27 Dec 2026 "many days we were developing lots of work but we are not following the rules to update docs
  regularly … on every development doc works required and compulsory"; "every approved mockup must saved in doc and link with
  doc". The status pages were 7 to 11 days old. Memory `feedback-docs-compulsory`.

### R21 · Look first, and write down what you looked at (owner, 27 Dec 2026)
"Why everytime we try to reinvent the wheel." Reading START_HERE was not enough: the thread that wrote "Settings: `/admin/auto-trade`"
in doc 114 still put the NSE / MCX limits in a new config file. So a push with a **new** config file, Livewire page, table or
Sentinel file needs a `Looked first:` line in `docs/TODO.md`: which existing page, config or module was opened, and why it could
not simply be extended. `docs_check.py` stops the push without it.
**Owner's settings have one home:** a switch, limit or mode he sets for trading goes on `/admin/auto-trade` (`RuleCatalog`, doc 98),
never in a config file and never asked in chat.

## 2 · Definition of done (every change)

1. **R1 search done:** no second owner created; **R17:** every session / window / market hours from the global session catalog; **R18:** every indicator / structure level / zone from the Mark Library.
2. **Right language and place (R2), right process (R16):** contracts respected (R3).
3. **Proven identical (R4)**, or a new version beside the old one (R5).
4. **Nothing hard-coded (R6):** migrations for schema (R7).
5. **The touched module's tests pass;** a new test for every fix (R8).
   **THUMB RULE (owner, 21 Dec 2026: "These are the basic testing why not these things are taken care"): a button the
   owner presses is tested the way he presses it, on the database the T40 runs (MySQL), before it is reported done.**
   PHP tests run on SQLite only (the safety guard in `tests/TestCase.php`, never loosened), and SQLite hides MySQL
   behaviour (the JSON column reorders keys: Step 5 "Save and backtest" saved a new copy on every click and never showed
   its result, 21 Dec). So a user flow also gets a browser run on a throw-away MySQL database `tg_test`, e.g.
   `TG_E2E_DB=tg_test DB_USERNAME=… DB_PASSWORD=… tests/e2e/save_and_backtest.sh` (press twice, reopen, result, paper;
   temp storage, refuses any other database, the live checkout and a cached config). New flows add a script beside it.
6. **Screens:** `DESIGN_SYSTEM.md` definition of done; words per R9. A page change runs `design/check.py --page <page>` (no page errors) **before** it is deployed (lesson, 21 Nov).
   **THUMB RULE (owner, 16 Dec 2026): every screen or chart change is checked in BOTH light and dark mode, on phone AND
   laptop, on the live page, before it is reported done** (screenshots of all four; theme cookie `tg_theme=light|dark`).
   Colours only from theme tokens (`var(--…)`, `PAL.k(...)` on canvases), never a fixed rgb or a see-through tint for text
   or a panel over the chart. Memory `feedback-chart-note-no-cover`.
7. **No garbage left (R12):** nothing commented out, no unused code from this change.
8. **Docs (R20, compulsory):** the owning doc or memory updated, a dated line in `docs/TODO.md`, the mockup listed and linked, `python3 docs/docs_check.py` ok, all in the same commit.
9. **Committed and deployed as the owner's rules say;** measured if a live process changed (R11).
10. **Speed rule (R11, memory `speed-rule`):** no new per-request or per-minute full recompute, no page waiting on another process; before / after numbers in the TODO line.

---

## 3 · Decisions

| Date | Decision |
|---|---|
| 27 Dec 2026 | R21 added: look first, and write down what you looked at. |
| 27 Dec 2026 | R20 added: docs compulsory with every development, approved mockups saved and linked, checked at every push. Sentinel handles every live trade on NSE, MCX and crypto (doc 114). |
| 17 to 20 Dec 2026 | R17 sessions, R18 Mark Library, R19 library first added. |
| 23 Nov 2026 | R16 added (owner: "we will follow the industry pattern, never mix up"): one job per process (feed per venue · compute per market · one alerts · thin pages · Laravel scheduler/queue), split by market, talking only through the bus and the store. Doc 96 is the road there. |
| 21 Nov 2026 | SC-1 adopted. Laravel = product; every engine and worker = Python; no duplicates; one to-do file; garbage cleaned (R12). `ONE_PRODUCT_PLAN.md` D-1 … D-6 agreed by the owner. |
