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

**Tech**: Laravel 13 (PHP 8.3), Livewire 3 (^3.6.4), Tailwind, MySQL 8. Python
FastAPI AI sidecar planned but not built. Single-tenant, pre-PMF, optimising
for validation speed.

## Product principle — the Decision Spine (FROZEN 2026-07-05)

Every user-facing decision surface walks the trader down one ordered conversation:

> **Day → Focus → Trust → Trigger → Self**
> (What kind of day? → What deserves my attention? → Why trust it? → What am I waiting for? → Am I ready?)

This is the **primary navigation of TradeGenome** and ranks above any engine/schema/UI —
each answer is the premise of the next, so the trader closes the app *positioned, not searching*.
It is frozen: the **order** does not change without a deliberate recorded reversal. Every engine
maps to a beat (Day=Breadth/regime · Focus=Strategy · Trust=structure facts+Journal edge ·
Trigger=live condition eval · Self=Journal+risk). Canonical: `docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`.

## Read these docs before making non-trivial changes

The `docs/` folder is the canonical source of truth. There is no README.

| Doc | When to read |
|---|---|
| `docs/PRODUCT_VISION.md` | Anything touching product positioning, user persona, monetisation, module scope |
| `docs/SYSTEM_ARCHITECTURE.md` | High-level architecture, domain layout, queue/event design |
| `docs/CODING_STANDARDS.md` | Before writing new domain code — DTOs, Actions, Services, Repositories, Enums, Livewire, validation, naming |
| `docs/DATABASE_DESIGN.md` | Schema design, indexes, FK relationships |
| `docs/ROADMAP.md` | Phase planning, anti-patterns list, tech-debt watchlist |
| `docs/WORKFLOW_INSTRUMENTATION.md` | `workflow_events` table — what's tracked vs deliberately not tracked |
| `docs/ANALYTICS_FOUNDATION.md` | **Canonical for the AN-1 analytics layer.** Read before adding any metric, query, or report. |
| `docs/INSIGHT_LAYER.md` | **Canonical for the AN-2 insight surfaces.** Read before adding any card, builder, or embedded analytical surface. |
| `docs/LEGACY_CUTOVER.md` | **Canonical for Phase 5.** Read before touching `app/Domain/Migration/`, legacy `trades`, or anything that affects write chokepoints (migration-freeze mode). |
| `docs/SEED_LAYER.md` | **Canonical for the SD-1 seed substrate.** Read before adding a scenario, persona, fixture, or modifying the verifier. |
| `docs/CANONICAL_SCENARIOS.md` | Per-scenario behavioral specs — read before changing what a scenario asserts. |
| `docs/IMP-1_BROKER_IMPORT.md` | **Canonical for the IMP-1 Broker Import Workspace.** Read before touching `app/Domain/BrokerImport/` or changing how broker CSVs map onto executions. |
| `docs/IMP-2_CONTRACT_NOTE_IMPORT.md` | **Canonical for IMP-2 · Secure Contract Note Import (design complete, no code).** Read before adding PDF decryption, contract-note parsing, or fill-aggregation to `app/Domain/BrokerImport/`. |
| `docs/CAL-1A_PORTFOLIO_CALENDAR.md` | **Canonical for CAL-1A · Portfolio Calendar (design complete, no code).** Read before touching `app/Livewire/Calendar/`, adding a calendar query, or changing how the calendar surface integrates with `AnalyticsService`. |
| `docs/TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md` | **North-star 12-phase trader lifecycle + the reconciliation/execution plan (Part II).** Read before any strategic/sequencing question. Records the feed-first decision (§8) and the data-collection model (§7). |
| `docs/SA-1_SMARTAPI_CONNECTION.md` | **Canonical for SA-1 · Angel One SmartAPI broker connection (SHIPPED 2026-06-06).** Read before touching `app/Domain/BrokerFeed/`, broker auth/session, or anything that pulls live broker/market data. |
| `docs/DL-1_TODAY_COCKPIT.md` | **Canonical for DL-1 · Today Cockpit & Preparation context (SHIPPED 2026-06-06).** Read before touching `app/Domain/Preparation/`, `app/Livewire/Today/`, or the `/admin/today` daily-loop surface. |
| `docs/KN-1_KOTAK_NEO_FEED.md` | **Canonical for KN-1 · Kotak Neo feed via Python sidecar (PRIMARY broker; connection verified live end-to-end 2026-06-07, live-data-pending a real fill).** Read before touching `sidecar/`, `app/Domain/BrokerFeed/Providers/KotakNeo/`, or the `BROKER_FEED_DEFAULT` provider switch. |
| `docs/marketdataarchitecture.md` | **North-star for the market-data / backtest / strategy-validation program (no code yet — `app/Domain/MarketData/` does not exist).** Read before adding any candle/instrument/option/snapshot storage, a `MarketDataProviderInterface`, or backtest/MFE-MAE work. The Reconciliation Note at the bottom is binding: seam-first (provider interface + on-demand candles for MFE/MAE) before any warehouse; historical-store sourcing/licensing is an open decision. Separate from broker/execution data. |
| `docs/api-work/` | **Canonical operational source of truth for the market-data SYNC program (backfill once + continue live).** Read before touching the candle pipeline (canonical `instrument_bars` via `BarWriter`, `futures:sync-bars`, `market:backfill-history`, `CoverageScanner`; the legacy `market_candles` writers were removed 21 Nov 2026, TODO G12), adding an instrument to the watch set, or changing how historical/live data meet. `00_GOALS` (what) · `01_DATA_SYNC_ARCHITECTURE` (the two-store model, batch-fed candles vs live-fed chains, continuous-vs-expiry, WatchSet) · `02_CURRENT_STATE` (coverage + the 2026-06-28 bug fixes) · `03_OPEN_DECISIONS` (D1–D6 owner decisions). **`18_THREE_SOURCES_ONE_TRUTH` (27 Nov, plan): all 3 APIs, one canonical series per instrument per day, equivalence proven per field — read before any fallback, gap fill or backtest dataset work.** **Employee onboard UI:** `MARKET_ONBOARD_PAGE.md`. Reconciles `docs/marketdataarchitecture.md` (north-star) with the code as built. |
| `docs/MARKETS_INSTRUMENT_COCKPIT.md` | **Canonical for MK-1 · Instrument Cockpit (MVP slice 1 SHIPPED 2026-06-16; wireframes in `docs/MK-1_WIREFRAMES.md`).** Read before adding a per-instrument market page, a market-data assembler, or wiring `/admin/markets` into the option-chain warehouse. Built on **one principle — "TradeGenome understands both the market and how YOU behave inside it"**: every market signal carries a personal annotation or it doesn't ship. Spine = the **Market Match Score** (your edge × current regime, new `MarketMatchService`). Time-aware (LIVE/DEBRIEF) + Simple/Pro, read-only assembler, no new tables. §11 records the CTO reframes: no market calls (your-record traffic light, not "longs favorable"), no institution mind-reading (factual Structure Translator), no decision *grade* (descriptive breakdown). 2-week MVP = GPS + Match Score v0 + No-Trade only. |
| `docs/MK-1_PHASE1_ARCHITECTURE_REVIEW.md` | **START HERE for the MSC (Market Structure Coach) series — the development-authorization gate (2026-06-23).** Read before any MSC Phase 1 work. Reconciles the whole stack, holds the dependency graph, the true Phase-1 scope, and the final GO/NO-GO (verdict: Conditional GO — build Primitive Layer + Registry + Stamping now in parallel with MSC-0; surface nothing until band constants are calibrated). |
| `docs/MK-1_MARKET_STRUCTURE_COACH.md` | **Canonical north-star for MK-1 · Market Structure Coach (design, no code).** The doctrine (no market calls), the Verdict-card five-slot surface, the five layers, the moat (structure × execution × outcome), and the phase plan. Supersedes the Instrument-Cockpit framing. |
| `docs/MK-1_ARCHETYPE_ENGINE.md` | **Canonical for the archetype classifier** (the named market-structure buckets + ordered cascade + configurable registry). Primitive defs here are superseded by Primitive Layer v2; Phase-1 activation = the 4-archetype MVA set. |
| `docs/MK-1_PRIMITIVE_LAYER_V2.md` | **Authoritative for the option-chain primitives the Archetype Engine consumes** (directional + band-relative walls, band-relative concentration, gap-safe spotPos, defend/cover, instrument-specific band calibration). Read before building any primitive — it replaces the original (proven-wrong) definitions. |
| `docs/MK-1_SALIENCE_ENGINE.md` | **Canonical for the salience rule** (which facts surface, relevance-never-probability, logged-model). Score components are band-relative; cadence 5 min. |
| `docs/MK-1_PHASE1_BUILD_PACKAGE.md` | **Canonical for the Phase-1 build specs (no code):** execution stamping, archetype registry, salience logging, structure-event taxonomy. |
| `docs/MK-1_PHASE1_READINESS_REVIEW.md` | **The "do we have the data?" gate.** Warehouse-state assessment + the Gate-0-first build order. Primary blocker = capture continuity (→ the planned **MSC-0 Market Data Reliability Initiative**, not yet written). |
| `docs/MK-1_ARCHETYPE_VALIDATION.md` | **Quantitative validation of the archetypes against the real 2026-06-12 corpus.** Why the primitives needed v2, which archetypes are validatable now vs need weeks, the calibration plan, and the MVA set. |
| `docs/kotackneowork.md` | **Working doc for the broker-integration reconciliation + phased plan (P1–P3 shipped, P4 live-blocked).** The canonical env-vs-provenance rule lives in `docs/IMP-1_BROKER_IMPORT.md` §15. |
| `docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md` | **FROZEN product principle — the Decision Spine (Day → Focus → Trust → Trigger → Self).** Read before designing any decision surface or deciding where a new feature belongs. Ranks above any engine. |
| `docs/TX-1_BEAT_01_DAY.md` | **FROZEN — Beat #1 (Day) of the Decision Spine.** The "what kind of day am I walking into" frame: glance+explain modes, inform-never-instruct discipline. Do not revisit unless real user feedback proves it failing. |
| `docs/TX-2_BEAT_02_FOCUS.md` | **FROZEN — Beat #2 (Focus) of the Decision Spine.** The "Opportunity Board": opportunities only (Ready/Building/Quiet), NEW/UPDATED badges + silence, strategy-aware recency, standing landscape stateless-legible. Responsibilities live in Self, not here. Do not revisit unless real user feedback proves it failing. (Beat #3 Trust next.) |
| `docs/ACC-1_ACCOUNT_LEDGER.md` | **Canonical for ACC-1 · Trading account ledger (basic, SHIPPED 2026-11-19).** Read before touching `app/Domain/Account/`, `/admin/account`, or the CoinDCX wallet-entry feed (`bots/tradegenome_sentinel/account/capital.py`). |
| `docs/SYSTEM_CODING.md` | **★ SC-1 · The System Coding Standard (owner, 21 Nov 2026): the rule for every line of PHP and Python.** One owner per concept (search both sides before writing), Laravel = product, every engine/worker = Python, four contracts, accuracy-first (prove identical), versions for every rule, nothing hard-coded, Laravel migrations, tests, no garbage, one to-do. Definition of done in §2. |
| `docs/TODO.md` | **★ THE one to-do list for the whole product.** Every finding and "do later" decision is ADDED as a dated line under its item; never rewrite or delete earlier lines. |
| `docs/ONE_PRODUCT_PLAN.md` | **★ TradeGenome as ONE product (owner, 21 Nov 2026, plan):** Laravel = product shell + system of record (users, journal, executions, analytics, strategy registry, market-data platform); Sentinel = the Python engine service (market engines, charts, strategy evaluation, alerts); one owner per concept, four contracts, convergence road C1–C8, owner decisions D-1…D-6. Read before adding anything that exists on the other side. |
| `docs/DESIGN_SYSTEM.md` | **DS-1 · The design system: the rule for every screen in every project here (owner, 20 Nov 2026).** Read before ANY UI work. Ten standards (tokens, space-not-devices layout, components, gallery, one system for Sentinel + Laravel, WCAG 2.2 AA, visual tests at 400/1366/2560/3840, performance budget, interaction rules, recorded decisions) + the definition of done. Doc 83 (look) and doc 90 (layout, multi-chart panes) are its chapters. The phone is not exempt. |
| `docs/task.md` | **The live hand-over: what is active now, what is waiting on the owner, what is next.** Read first, update last, every session. |

## Current state — 27 Nov 2026 (EVERY session updates this before it ends)

> **Shared-state rule (owner, 27 Nov 2026):** several bots and Claude accounts work in this repo, on
> several machines. Nobody works their own way. **Start:** `git pull`, read this section, `docs/task.md`
> and the newest dated lines of `docs/TODO.md`. Then check the feed is at 100% (`php artisan market:health-json` in the T40 live
> checkout, read-only) and fix what is short first. **End:** add a dated line to `docs/TODO.md`, update
> `docs/task.md` (and this section if the big picture changed), commit and push to `main`. Unpushed
> work does not exist for the other sessions.

**Where things stand (detail and history: `docs/TODO.md`; active work: `docs/task.md`):**
- **One product** (`docs/ONE_PRODUCT_PLAN.md`, agreed 21 Nov, D-1…D-6 yes): Laravel = product shell +
  system of record; **Sentinel (Python, `docs/AiBot/TradeGenomeSentinel/`) = every engine/worker**
  (market engines, charts, strategy evaluation, Telegram alerts, Feed Guard, Lens). SC-1
  (`docs/SYSTEM_CODING.md`) for every line, DS-1 (`docs/DESIGN_SYSTEM.md`) for every screen.
- **T40 is the only live server** since 22–23 Nov (Hetzner being retired). This checkout is the
  **work copy** — never run tests in the live checkout (a cached-config test run wiped live MySQL on 23 Nov).
- **Live strategies:** EMA5 (gold, silver, crude), EMA buy 15M (gold), Trendline F1, FVG — Telegram
  cards, Left/Took, SL + TP with one PIN, close from Telegram, trailing SL.
- **Newest work:** 27 Nov doc 18 three sources, one truth (all 3 brokers collected side by side, nightly
  reconcile + one checked series for backtests, run by the Feed Guard itself; `docs/api-work/18_THREE_SOURCES_ONE_TRUTH.md`);
  26 Nov auto-trade control panel `/admin/auto-trade` (doc 98) — built, 13 tests,
  **not yet deployed**; 24–25 Nov TradeGenome Lens bot v0 (no AI; by condition + versions);
  23–24 Nov feed reliability (Feed Guard repairs + pre-open readiness, calendar keeper, SmartAPI
  shared limiter/login, Kotak pacing).
- **Rules that still apply:** owner's standing go-ahead (23 Nov) covers the agreed plan; ALWAYS ask
  first for strategy-rule / alert-threshold changes, real-money or broker-order actions, deleting data
  not proven intact elsewhere, anything outside the plan. Schema changes only as Laravel migrations.
  Run the touched module's tests only.

### Older history (June–July 2026, kept for reference)
The MSC (MK-1 Market Structure Coach) design program, Gate 0 (passed 2026-07-27), and the OV-1
foundation below are still valid background, but they are no longer the active focus.

**Program: MK-1 · Market Structure Coach (MSC) — design/architecture phase COMPLETE;
implementation authorized (Conditional GO).** The OV-1 operational-validation foundation
(IMP-1, CAL-1A, DL-1, REF-1A, SA-1, KN-1 — all shipped, all still load-bearing) is intact and
is what surfaced the need for a market-structure layer. The MSC design program ran 2026-06-22
→ 2026-06-23 and is now reconciled. As always, the live source of truth for "what's active
right now" is `docs/task.md`; MSC entry point is `docs/MK-1_PHASE1_ARCHITECTURE_REVIEW.md`.

### 1 · Current State
- The full **MSC architecture is designed and internally consistent** (7-doc stack, reconciled
  2026-06-23 in `MK-1_PHASE1_ARCHITECTURE_REVIEW.md`). **No MSC code exists yet** — design only.
- **Primitive Layer v2 adopted** as authoritative: the original archetype primitives
  (full-chain concentration, global-max walls) were **proven wrong against the real 2026-06-12
  capture corpus** (they misclassified 100% of boards as `diffuse`); v2 redefines walls as
  **directional + band-relative** and makes concentration band-relative.
- **Archetype validation complete** (`MK-1_ARCHETYPE_VALIDATION.md`) and **architecture review
  complete** — the development-authorization gate, verdict **Conditional GO**.
- OV-1-era execution/feed/analytics platform unchanged and shipped (see "Recently shipped").

### 2 · Active Initiatives
- **MSC Phase 1 implementation** (authorized, not yet started): Primitive Layer v2 → Archetype
  Registry → Execution Stamping.
- **MSC-0 · Market Data Reliability Initiative** (Gate 0; design doc *not yet written*):
  guarantee continuous option-chain capture. Runs in parallel and gates Events + Salience.

### 3 · Architecture Status
- ✅ MSC design program complete: doctrine, Verdict-card surface, archetype engine, salience
  engine, primitive layer, build package, readiness review, validation, architecture review.
- ✅ Authoritative dependency graph: **Capture → Primitive Layer → Registry → Classifier →
  Execution Stamping → Events → Salience → Mirror.**
- ✅ **MVA archetype activation set** — Phase 1 activates 4: `diffuse`, `at_support`,
  `at_resistance`, `compression` (shadow-logged → active at ≥20 sessions); `expansion` /
  `pinned` registered but shadow-only.
- ✅ Canon reconciled: primitive defs point to Primitive Layer v2; capture/refresh cadence is
  **5 min** (live `*/5` scheduler); proven-wrong thresholds removed, experimental ones flagged.

### 4 · Next Approved Work (in order)
1. **MSC-0 capture continuity (Gate 0)** — start now, in parallel; the clock for everything downstream.
2. **Primitive Layer v2** (§1–6 frozen primitives) + the 5-day band-calibration sweep.
3. **Archetype Registry** (code-as-config, 8 ids registered / 4 active MVA).
4. **Execution Stamping** — **priority, non-backfillable**: stamp primitives + `entry_capture_id`
   always, archetype label version-tagged + re-derivable; goes live the moment capture is continuous.
5. *(Gated)* **Structure Events + Salience logging** — build the plumbing now, validate/surface
   only after MSC-0 data continuity holds.

### 5 · Known Gates / Risks
- **Gate 0 — capture continuity — PASSED (corrected 2026-07-27, audit F6).** ~11 consecutive dense
  NIFTY sessions since 2026-07-13, 82k captures, 15M strike rows, ≥89% minute coverage. The
  cadence is now 1-min (not `*/5`). MSC is no longer blocked here — it's blocked on the candle
  timebase (F2) and missing spot/OI-baseline facts (F4), both in progress. See
  `docs/audit/2026-07-27-market-data-warehouse-audit.md`.
- **Surfacing gate.** No archetype is shown to a user until its band constants are calibrated
  from the sweep and frozen at a `band_config_version`. Until then: classify + shadow-log only.
- **Execution stamping is non-backfillable** — every un-captured trading day is permanently
  unstampable; this is why stamping is sequenced first once capture is continuous.
- **Events + Salience are gated behind MSC-0** data continuity (build plumbing, don't validate).

### Current Program Focus
Where the team actually is **today (2026-06-23)**: the MSC *thinking* is done — design,
empirical validation against real warehouse data, and a full architecture review that resolved
every cross-document contradiction and issued a **Conditional GO**. The next concrete move is
**operational, not architectural** — make option-chain capture run continuously (MSC-0 / Gate 0)
while building the data-independent foundation (Primitive Layer v2 → Registry → Execution
Stamping). The OV-1 discipline still governs: build only what the data has earned, and surface
nothing uncalibrated.

Seeds are live in dev DB (`php artisan seed:golden-set` shipped) — log in
as `carol@tradegenome.test` / `password` to operate against the
richest behavioral substrate.

Still load-bearing but paused: Phase 5 (Legacy Trades Cutover) step
5a is done, 5b onwards is deferred. The legacy fixtures shipped in
SD-1 Sprint 2 are ready when 5b resumes.

Two operational additions still load-bearing for Phase 5:
- **`MigrationFreezeGuard`** — service that blocks writes (execution edits, legacy trade creation, non-migrator replay calls) while a user is being migrated. Chokepoint methods throw `MigrationFrozenException`.
- **`WorkflowSmokeTest`** — automated post-migration check that runs the full plan → open → add leg → close → review → evidence → workspace render → insight render sequence inside a transaction that rolls back. Schema correctness alone isn't enough.

Recently shipped, newest first:
- **KN-1 scaffolded** — Kotak Neo feed via a **Python FastAPI sidecar** (the owner trades on Kotak Neo, so it's now the **primary** broker; SmartAPI stays as the alt provider). Roadmap §8.3 fork resolved to **Option B**: `sidecar/` wraps the official `neo_api_client` SDK (Python 3.10–3.13 venv) and exposes an internal, shared-secret HTTP API (`/session/login` via TOTP+MPIN — hands-off if `KOTAK_TOTP_SECRET` is set — `/positions`, `/tradebook`, `/orderbook`, `/holdings`). Laravel side: `app/Domain/BrokerFeed/Providers/KotakNeo/` — `KotakNeoSidecarClient`, `KotakNeoPositionNormalizer` (clean JSON → `NormalizedRow`), `KotakNeoExecutionFetcher` (`BrokerExecutionFetcher`), `KotakNeoSessionProvider` (`BrokerSessionProvider`, `isConnected` proxies the sidecar). **Provider is config-switched** in `DomainServiceProvider` via `config('brokerfeed.default')` (`kotakneo`|`smartapi`) — so the existing "Fetch from broker" button + import workspace + row-level dedup all work unchanged. `kotak:connect` / `kotak:status` commands; `composer dev:kotak` runs the sidecar alongside the app. Canonical: `docs/KN-1_KOTAK_NEO_FEED.md`. Tests: `KotakNeoPositionNormalizerTest` 1 + `KotakNeoFeedTest` 3 (Http-faked). Connection verified live end-to-end 2026-06-07 (account empty, so exact field names still pending a real fill; normalizer has fallbacks + `?raw=1` for discovery). **Market-data scope (verified against the official Kotak Neo API docs 2026-06-07): Kotak DOES provide LIVE market data — Quotes API (LTP, current-day OHLC snapshot, depth, circuit limits) + NEO Websocket (streaming scrip/index/depth, ≤200 scrips), so KN-2/KN-3 are viable. Kotak does NOT provide HISTORICAL candle time-series — those (needed for MFE/MAE on past trades + backtests) must come from SmartAPI Historical Data (key-gated) or a third-party vendor.** See `docs/marketdataarchitecture.md`.
- **DL-1 shipped** — Today Cockpit & Preparation context (the front half of the daily loop). New `app/Domain/Preparation/` context: `daily_preparations` → `trade_plans` → `trade_plan_scenarios` (A/B/C), plus additive nullable `trade_plan_id` on `strategy_executions` (plan→outcome bridge). `PreparationService` (writes) + `TodayCockpitAssembler` (read-only integration hub stitching Preparation + Execution + Review + Journal + Analytics + AiInsight). Surface: `/admin/today` → `App\Livewire\Today\TodayCockpit`, rendering morning prep → live → evening review → trailing-90d snapshot, with per-plan **pre-trade intelligence** = the trader's own `AnalyticsService::outcomeBaseline()` for that strategy (descriptive, gated `n≥5`). No new analytics, no external data, derive-on-read. The **plan→execution link is wired**: `ExecutionPlanData` carries an optional `tradePlanId`; `PlanExecutionForm` has a deep-linkable `?plan=` picker that prefills instrument/strategy/levels from the chosen plan (ownership re-resolved server-side); the cockpit shows a "Plan a trade →" link per plan plus the executions taken against it (status + realized P&L). The **REF-1A replay now shows a "Morning plan vs outcome" panel** (`ReplayTradePlanComparison` DTO + `ReplayWorkspaceForTrade::tradePlanComparison()`): morning bias/conviction + the scenario you traded (nearest-entry match) + planned RR, beside actual entry / realized R / realized P&L — descriptive, passes the replay vocab guard. The **DL-4 daily process scorecard** is shipped (roadmap Phase 9, derive-on-read, no table): `DailyScorecard`/`ScorecardDimension` DTOs + `DailyScorecardBuilder`, rendered as the first cockpit section. Five process-completion dimensions (Preparation, Plan linkage, Risk plan, Plan adherence, Reflection), each N/A-aware; `overall` is the truncated mean of applicable dims; copy is descriptive (own vocab guard). The **DL-3 pre-trade checklist + readiness** is shipped: `execution_checklists` table (1:1 with execution, 5 fixed boolean items), `ExecutionChecklist` model + `checklist()` relation, `ExecutionChecklistForm` Livewire (auto-saves on toggle, ownership-scoped) embedded per open/planned trade in the cockpit Live section, and a sixth **Readiness** scorecard dimension (avg checklist completion). Also a robustness fix: `LegMatchingEngine` now **skips zero-quantity legs** (negative still throws) so a stray empty leg can't 500 the review/replay surfaces. `php artisan today:seed-demo <email>` provisions a populated "today" (prep + plan + closed + open trade with checklist) for live testing. Canonical: `docs/DL-1_TODAY_COCKPIT.md`. Tests: 30 green across the DL surface + `LegMatchingEngineZeroLegTest` 3. **Next: MFE/MAE on outcome side (gated on SA-3 market data); IMP-2 contract-note import.**
- **SA-1 shipped** — Angel One SmartAPI broker connection (feed-first foundation). New `app/Domain/BrokerFeed/` context: `broker_sessions` table (encrypted token columns, `user_id`-scoped), server-side RFC-6238 `TotpGenerator` (no daily OTP), provider-abstracted `BrokerAuthenticator`/`BrokerSessionProvider`, `SmartApiClient`/`SmartApiAuthenticator`, `BrokerFeedManager` (reuse-or-reauth), and `broker:connect` / `broker:status` commands. Live smoke test passes; 15 tests green. Canonical: `docs/SA-1_SMARTAPI_CONNECTION.md`. **SA-2b shipped 2026-06-06** (fake-tested, live-blocked on the Trading key): a **"Fetch from broker" source** in the IMP-1 workspace (`BrokerImportWorkflow::fetchFromBroker()`, `BrokerSource::SmartApiPositions`) — fills flow through the same row-level dedup gate (cross-source: a fetch dedups against prior CSV imports of the same day) into compose; trader still composes (auto-ingest only). Connecting a broker *is* the automation opt-in; manual users keep CSV/PDF. Scheduled `broker:sync-executions --all` (read-only, never auto-composes) registered in `routes/console.php`, gated by `config('brokerfeed.auto_sync')`. Tests: `BrokerFetchWorkflowTest` 4 + `BrokerSyncExecutionsCommandTest` 2. **Next live step: create a Trading API key → SA-2/SA-3 go live with no code change.** Credentials in gitignored `.env` (`SMARTAPI_*`); production must move the TOTP secret/MPIN to a secret store.
- **REF-1A shipped** — Unified Replay & Reflection Workspace. Evolves the calendar `GroupDetailView` (not a new route/table) into a "trading memory replay". Read model in the Execution domain: `ReplayWorkspace` + `ReplayTimelineEvent` + `ReplayReflection` + `ReplayPlanComparison` DTOs, assembled by `ReplayWorkspaceForTrade` (scoped by `user_id`, derive-on-read). Blade renders a typed narrative timeline (fills/evidence/signals/journal/review in one chronological story), evidence in-timeline + grouped gallery, a read-only reflection summary, and a compact Plan vs Outcome section, with sticky header + mobile touch targets. Canonical: `docs/REF-1A_REPLAY_REFLECTION_WORKSPACE.md`. Tests: `ReplayWorkspaceForTradeTest` (8) + `GroupDetailViewTest` (2), incl. a forbidden-vocabulary guard on replay copy.
- **CAL-1A v2 shipped** — Group-aware day panel. `CalendarDay` gained `groupCount`. New `CalendarDayTradeCard` DTO + `TradeCardsForDay` query + `AnalyticsService::tradeCardsForDay()` facade. `DayDetailPanel` rewritten to render one card per trade idea (ExecutionGroup or standalone). New `GroupDetailView` Livewire component shows the full structure across all days with timeline strip + per-leg accordion + signals/journals/evidence rollups; replaces day-panel content with back-link (no route nav). Cell + monthly copy switches to `"N trades · M legs"` when any structure is multi-leg. **24 calendar tests total**, no schema changes.
- **CAL-1A v1 shipped** — Portfolio Calendar. Two DTOs (`CalendarDay`, `CalendarMonthResult`), one query (`DailyRollupsInMonth`), one report (`PortfolioCalendarReport`), one facade method (`AnalyticsService::portfolioCalendarMonth`). Two Livewire components (`PortfolioCalendar`, `DayDetailPanel`), one route (`/admin/calendar`), one sidebar entry. Vertical week-stack mobile layout via responsive Tailwind. Anchored on `closed_at` in user TZ, derive-on-read. CAL-1B (Strategy Calendar) explicitly deferred.
- **IMP-1 shipped** — Broker Import Workspace (commit `1e9fcd4`). Kotak Neo Positions CSV. Trader-driven row → trade composition. Maps onto `ExecutionGroup` (= "trade") → `StrategyExecution` (= "leg") → `TradeLeg` (= "fill"). One additive migration adds `import_batch_id` + `imported_from` to `strategy_executions` for traceability. **Row-level dedup added 2026-06-06** (`docs/IMP-1_BROKER_IMPORT.md` §14): `dedup_key` column + unique `(user_id, dedup_key)` index, `ImportDedupChecker` (instrument-on-a-trading-day fingerprint, source-aware), already-imported rows greyed out + "Nothing new to import" + disabled CTA. Source-agnostic — the same gate will protect the future SA-2 auto-feed. Decision: automate ingestion only; composition + reflection stay human (IMP-1's core stance).
- **SD-1 Sprint 2** — DisciplinedScaler / OversizedPosition / StrategyEvolution / Legacy{Clean,Anomalous}Trader scenarios, EvidenceFixture + asset pack, ReplayIntegrityChecker, AnalyticsSnapshotTest, expanded verifier, `composer test:seeds` CI gate
- **SD-1 Sprint 1** — DeterministicClock, DeterministicUuid, ProvenanceRecorder, base fixture builders, AveragingLoserScenario, 5 personas, GoldenAnalyticalSet, 4 CLI commands, GoldenSetVerifier
- **AN-2** — Contextual Insight Layer (4 surfaces, ~9 cards, ~9 builders, 4 mount points) — 214 tests
- **AN-1** — Behavioral Analytics Foundation (5 reports + facade + CLI)
- **Phase E-1** — Execution evidence / screenshots
- **Phase UX-2** — Execution Review form
- **Phase U-1** — Workflow instrumentation (`workflow_events`)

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

**General**:
- **Every UI change follows `docs/DESIGN_SYSTEM.md`** — tokens only (no raw colours/sizes in a page), shared components, layout by space never by device, visual tests at the four widths, owner-approved mockup first.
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

- **Follow `docs/SYSTEM_CODING.md` (SC-1) for every change and add findings to `docs/TODO.md`** — one owner per concept, no duplicates, Laravel = product, Python = engines/workers.
- **Always `git pull`, then check `docs/task.md` + the newest `docs/TODO.md` lines first** when starting a session; **before ending, update `docs/task.md` + `docs/TODO.md` (and "Current state" above if it changed), commit and push** — other bots/accounts rely on it.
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
