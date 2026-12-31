# TradeGenome — Project Context

> Auto-loaded by Claude Code on any machine that has this repo. Keep it
> short and current — this file is the "what does Claude need to know
> the moment it walks into this repo" briefing. Detail lives in `docs/`.

## ★ Before building anything: read `docs/START_HERE.md`

One page that lists what already exists (strategy lifecycle, library, backtest/paper/real tracking, data,
brokers, paused designs, known gaps). **Search, then extend. Never build a parallel copy, and never create
project folders outside the repo.** Why: memory `feedback-check-existing-first` (2 Dec 2026).

## What this is

TradeGenome is an AI-powered trading-intelligence platform for retail and
semi-professional traders on MCX, NSE, crypto, and forex. The product
proposition is "your trading DNA, decoded" — turning a trader's own
execution history into behavioral pattern detection and reflective
learning loops.

**Tech**: Laravel 13 (PHP 8.5 on the T40), Livewire 3, Tailwind, MySQL 8 = the product shell and system of
record. **Sentinel** (Python, `bots/tradegenome_sentinel/`) = every engine and worker: chart viewers, strategies,
Telegram alerts, auto trade, Feed Guard. Broker sidecars: `sidecar/` (Kotak Neo), `sidecar-fyers/`.
Single-tenant (the owner), optimising for proven edge and accuracy.

## Product principle — the Decision Spine (FROZEN 2026-07-05)

Every user-facing decision surface walks the trader down one ordered conversation:

> **Day → Focus → Trust → Trigger → Self**
> (What kind of day? → What deserves my attention? → Why trust it? → What am I waiting for? → Am I ready?)

This is the **primary navigation of TradeGenome** and ranks above any engine/schema/UI —
each answer is the premise of the next, so the trader closes the app *positioned, not searching*.
It is frozen: the **order** does not change without a deliberate recorded reversal. Every engine
maps to a beat (Day=Breadth/regime · Focus=Strategy · Trust=structure facts+Journal edge ·
Trigger=live condition eval · Self=Journal+risk). Canonical: `docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`.

## Where to read (the docs map)

| Need | Read |
|---|---|
| What the project is, the two halves, machines | `README.md` |
| **Now**: active, waiting on the owner, next | `docs/task.md` (read first, update last) |
| The one to-do list (dated lines, never rewritten) | `docs/TODO.md` |
| Timeline + status board (live / waiting / paused / retired) | `docs/PROGRESS.md` |
| "I want to… → it exists here" | `docs/START_HERE.md` |
| Every doc by status, incl. "read before touching `app/Domain/X`" | `docs/INDEX.md` |
| Rules for every line / every screen | `docs/SYSTEM_CODING.md` (SC-1) · `docs/DESIGN_SYSTEM.md` (DS-1) |
| Laravel vs Sentinel ownership | `docs/ONE_PRODUCT_PLAN.md` |

**Keeping the docs tidy (6 Dec 2026):** a new doc gets a line in `docs/INDEX.md` in the same commit; something
shipped / paused / retired changes `docs/PROGRESS.md`; to-dos go ONLY in `docs/TODO.md` (no area `todo.md`,
`task.md` or `HANDOVER.md` files); stale briefs and scratch go to `docs/archive/` with links fixed. Sentinel docs
are numbered: next is 117. The old doc table and June–July state are in `docs/archive/CLAUDE_md_until_2026-12-06.md`.

## Docs are compulsory (THUMB RULE, owner 27 Dec 2026, SC-1 R20)

No development is finished without its docs, in the same commit: a dated line in `docs/TODO.md` AND the owning doc or a
`docs/memory/` file; a START_HERE / PROGRESS / INDEX line when it applies. An approved mockup is saved in
`docs/AiBot/TradeGenomeSentinel/mockups/`, listed there with the owner's words, and linked both ways with its doc.
`docs/docs_check.py` stops a push without them. **Once per clone: `git config core.hooksPath .githooks`.** Never bypass it.

## Sentinel handles every live trade (owner, 27 Dec 2026)

NSE, MCX and crypto: signals, Telegram, orders, order management and risk run in Sentinel only, on one path. **Agreed for
all three.** Crypto is live; NSE / MCX orders are built for Kotak and switched off (doc 115). Read
`docs/AiBot/TradeGenomeSentinel/114_SENTINEL_LIVE_TRADING.md` before touching any of it.

## Shared-state rule (owner, 27 Nov 2026)

Several bots and Claude accounts work in this repo, on several machines. Nobody works their own way.
**Start:** `git pull`, read `docs/task.md` and the newest dated lines of `docs/TODO.md`, then check the feed is
at 100% (`php artisan market:health-json` in the T40 live checkout, read-only) and fix what is short first.
**End:** add a dated line to `docs/TODO.md`, update `docs/task.md` (and `docs/PROGRESS.md` if the big picture
changed), commit and push to `main`. Unpushed work does not exist for the other sessions.
**Every piece of work (owner, 20 Dec 2026):** update the shared memory (`docs/memory/`) in the same commit, for every
agent: memory `feedback-update-memory-every-work`.

**Always ask first:** strategy-rule / alert-threshold changes, real-money or broker-order actions, deleting data
not proven intact elsewhere, anything outside the agreed plan (standing go-ahead of 23 Nov covers the plan).
Schema changes only as Laravel migrations. Run only the touched module's tests. Never test in the live checkout
(a cached-config test run wiped live MySQL on 23 Nov).

Still load-bearing from the Laravel phases: Phase 5 legacy cutover is paused after 5a (`MigrationFreezeGuard`
blocks writes during a user's migration; `WorkflowSmokeTest` is the post-migration check). Dev seeds:
`php artisan seed:golden-set`, log in as `carol@tradegenome.test` / `password`.

## ★ Builder = workshop, Sentinel = the job (RULE, owner 29 Dec 2026)

Research (ideas, tests, versions, the builder's Story) stays in the builder and never disturbs Sentinel. From **Start paper** on,
Sentinel does everything for that version: signals, Telegram, coach, chart, Story, record, orders, risk. Not on paper or live = it
does not appear in Sentinel. Stop = he is finished with it. **Read Sentinel doc 116 first** (rule, what the code does today, what waits for his yes).

## Load-bearing invariants (do NOT violate)

These rules are enforced by tests. Breaking them fails CI.

**Analytics + Insights layer**:
- **Analytics is read-only.** No writes, no events fired, no mutations.
- **Derive-on-read.** No `analytics_snapshots` table yet. No caching. No snapshots.
- **Insights consume `AnalyticsService` ONLY.** If you need new data, extend the facade — never bypass to queries or models.
- **Cohort splits, never statistical correlation coefficients.** Sample sizes always prominent.
- **Insufficient sample → explicit "Not enough data yet (n=X, need Y)" copy** — never silently hidden (except single-version strategy pages, where there is genuinely nothing to evolve).
- **Descriptive language only, never causal or interpretive.** Every report and every insight surface has a forbidden-vocabulary test guard. Adding `causes`, `because`, `should`, `bad`, `aggressive`, `disciplined`, `tend`, `habit`, etc. fails the build. Surface 4 (Workflow Reflection) has the strictest list — surveillance and trait-language words are also forbidden there.
- **Self-exclusion structural** for per-execution insight cards: baseline period ends at `execution.closed_at` (exclusive). The target trade is excluded by construction; no "exclude this id" filter needed.
- **Per-surface baseline windows** are allowed and in production: 90 days (per-execution), 365 days (per-strategy), 7 days (workflow rhythm). Constants live on per-surface `*BaselineFactory` classes.

**Execution lifecycle**:
- **`ExecutionLifecycleOrchestrator` is the only legitimate cause of `realized_pnl` / `realized_r` mutation.** Replay is idempotent and deterministic. If it changes a previously-closed execution's outcome (e.g. after a leg edit), it fires an `execution.replay_mutated` workflow event with before/after context — that's the audit trail.
- **State machines for finance state changes** — never raw status assignment.

**Workflow events**:
- **`WorkflowEventRecorder::EVENTS` is an explicit allowlist.** Unknown event types are silently dropped. Adding a new event type means adding it to that constant.
- **`subject_type` on `workflow_events` stores a logical alias** (`'execution'`, `'journal'`), never the model FQN. Tests querying events must use the short name.

**Sessions (THUMB RULE, owner 17 Dec 2026)**:
- **Every session, market hours, range or time window comes from `config/sessions.json` (doc 75)** — strategies, engines, pages, charts, the strategy builder, AI drafts. A missing one is added to the catalog first (own city time zone, cross-language test). Never a clock time in code. SC-1 R17.

**Mark Library (THUMB RULE, owner 19 Dec 2026)**:
- **Every indicator, structure level or zone (EMA, ATR, VWAP, swings, round numbers, fib, FVG, order blocks, volume profile …) comes from the Mark Library** (`config/marks.json` + one Python calculator in `bots/tradegenome_sentinel/marks/`, SB-4 §7d). A missing one is added there first; never a private copy. SC-1 R18. **It serves the whole project** (TradeGenome, Sentinel, bots, research), never one feature only; a piece is connected to a chart / alert / engine only when the owner asks, and then from the library (owner 28 Dec 2026).

**Library first (THUMB RULE, owner 20 Dec 2026)**:
- **One builder, one engine; every reusable piece (sessions, marks, option strike / expiry rules, position templates, pricing, charges, rule blocks) is built in its library first, then used** — catalog + one calculator + a Laravel reader. SC-1 R19, plan + mockup 119.
- **One Greeks calculator (owner 20 Dec 2026):** option price / IV / delta / Greeks only from `options/pricing.py` (Sentinel), `MarketData\Greeks\Black76` (Laravel) and `resources/js/option-payoff.js` (pages), settings in `config/option_rules.json › pricing`, kept equal by a cross-language test.

**General**:
- **Every UI change follows `docs/DESIGN_SYSTEM.md`** — tokens only (no raw colours/sizes in a page), shared components, layout by space never by device, visual tests at the six widths (tablet too), owner-approved mockup first.
- **All repository queries scope by `user_id`** — single-tenant invariant.
- **bcmath truncates, never rounds.** `2/3` at 4 dp is `0.6666` not `0.6667`. Tests assert truncation, not rounding.
- **Livewire 3 component blades MUST have a single root element**, even when conditional rendering inside might produce nothing. Wrap in a stable `<div>` root or Livewire throws `RootTagMissingFromViewException`.
- **Laravel 13 idioms preferred** — the project was upgraded from 12 → 13 on 2026-05-16. v12-era guidance from search results often won't apply.

## Local development

- **Ubuntu (the T40) is the system** (owner, 2 Dec 2026: no Windows). Shell is bash; services run under systemd (`bots/tradegenome_sentinel/ops/linux/`). Work copy `~/work/tradegenome`, live copy `~/sentinel/tradegenome` (never test there). Never add Windows scripts (memory `feedback-ubuntu-only`).
- **`composer dev`** runs the full stack concurrently: `php artisan serve` + `queue:listen` + `pail` (log viewer) + `npm run dev` (Vite HMR).
- **Queue / cache / session** use the `database` driver in dev (zero external deps). Redis is the production target — don't switch in dev without being asked.
- **MySQL 8** for app data. **SQLite in-memory** for tests (configured in `phpunit.xml`).

## Testing

- `php artisan test` runs the suite.
- Test patterns vary by ring: pure unit tests on `Collection` fixtures for metric calculators; integration tests with `RefreshDatabase` for queries; `Livewire::test()` end-to-end for Livewire components.
- 10 tests fail at baseline — these are Laravel 12 → 13 upgrade fallout in `Auth/*`, `ProfileTest`, `ExecutionStateMachineTest` (Volt's `assertSeeVolt` macro and PHPUnit 12 dataProvider semantics). Not regressions — predate AN-1.
- Every analytics report and every insight surface has a **forbidden-vocabulary test guard**. Adding interpretive or judgmental language to a description / observation / title fails the build. Don't disable the guard; fix the language.

## How Claude should work in this repo

- **Speed rule (owner, 10 Dec 2026, every agent):** no heavy work in a viewer, page or request; one history owner per market; one shared strategy runner on candle close; numbers recompute only when a trade changes; heavy jobs queued at low priority; public traffic never on the T40; measure before/after. Doc 110 §7, memory `speed-rule`.

- **Follow `docs/SYSTEM_CODING.md` (SC-1) for every change and add findings to `docs/TODO.md`** — one owner per concept, no duplicates, Laravel = product, Python = engines/workers.
- **Always `git pull`, then check `docs/task.md` + the newest `docs/TODO.md` lines first** when starting a session; **before ending, update `docs/task.md` + `docs/TODO.md` (and `docs/PROGRESS.md` if the big picture changed), commit and push** — other bots/accounts rely on it.
- **Update `docs/task.md` references when phases change** — the active phase shifts more often than this file gets updated. Source of truth for "what's active right now" is `docs/task.md`, not this file.
- **Prefer extending existing DDD bounded contexts** under `app/Domain/<Context>/` over creating new top-level structure.
- **Default to writing no comments.** Add one only when the WHY is non-obvious (a hidden constraint, a subtle invariant, a workaround for a specific bug).
- **Memory is SHARED and lives in the repo: `docs/memory/`** (owner, 27 Nov 2026). Its index is loaded below. Write every new or corrected memory there (not in the per-machine `~/.claude/.../memory/` folder), then commit + push so every bot and account sees it.



  ---

## Engineering Collaboration

When working in this repository, do not immediately start coding.

For every non-trivial task, first think as the Chief Technology Officer (CTO):

- Validate that the requested implementation aligns with the product vision.
- Check whether an existing module or service should be extended instead of creating something new.
- Identify architectural, scalability, security, and maintainability risks.
- Suggest a simpler or more reusable design if one exists.
- Explain trade-offs before implementation when appropriate.

After the architectural review, switch to the appropriate specialist role (Backend Engineer, Frontend Engineer, Quant Developer, QA Engineer, etc.) and implement the approved solution.

Avoid unnecessary complexity. Favor domain-driven design, reusable components, and long-term maintainability over short-term convenience.

## Shared memory (auto-loaded)

@docs/memory/MEMORY.md
