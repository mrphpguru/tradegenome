# MD-3 — Institutional OI-Migration Terminal

> Canonical for the OI-migration analysis program (`docs/archive/optionchaintask.md` is the
> brief + the owner's approved decisions). Tracks where call/put writers move from
> the session open to now, on top of the MD-2 capture warehouse. Read with
> `docs/MD-2_OPTION_CHAIN_WAREHOUSE.md`.

## Approved decisions (owner, 2026-06-11)

- **Commentary** behind `CommentaryEngineInterface` — `RuleBasedCommentaryEngine` for
  V1, `Claude`/`OpenAI` engines later; UI/services stay implementation-agnostic.
- **Real-time = polling** (30–60s) off the 5-min captures; true tick streaming is KN-3.
- **UI = a dedicated dark terminal** (Bloomberg/Opstra feel), not the AdminLTE shell.
- **Immutable daily baseline** — migration references a frozen baseline record, never a
  re-derived "first available capture", so analysis survives a failed intraday capture.
- **Transparent weighted score** — ATM 25 / Net flow 25 / PCR 20 / Support 15 /
  Resistance 15; every score explainable.
- **Adaptive alerts** — top-5% OR 3× avg ΔOI, plus wall/ATM migration; scale-free
  across NIFTY/BANKNIFTY/MCX.

## Phase 1 — engine — SHIPPED & unit-tested 2026-06-11

- **Baseline**: `option_chain_daily_baselines` (instrument, trade_date, capture_id,
  opening_spot/atm/pcr, captured_at; unique per instrument+day). `DailyBaselineRecorder`
  freezes it from the **first OK capture** of the session (immutable; whereDate check,
  not firstOrCreate, since the date cast stores 00:00:00). Wired into
  `OptionChainCaptureService` so every session self-baselines.
- **`OptionChainMigration::today($instrument)`** → `OiMigrationView`, derive-on-read
  from baseline + latest capture:
  - **ATM shift** (open vs current ATM).
  - **Writer detection** per strike — CE↑ Call Writing / CE↓ Call Covering / PE↑ Put
    Writing / PE↓ Put Unwinding (`MigrationStrike`).
  - **Wall migration** (`WallMigration`) — highest-OI strike per side, open→current
    (CE = resistance, PE = support).
  - **Flow aggregation** (`FlowAggregation`) — written/covered/unwound + net per side,
    bias line.
  - **Bull/Bear score** (`BullBearScore`) — the weighted model; `drivers[]` carries each
    factor's weight, −1..1 value, and signed contribution (no black box).
  - **Market structure** (`MarketStructure`) — Bullish/Bearish Expansion/Compression,
    Range Bound, Neutral, from ATM + wall shifts.
  - **Adaptive alerts** (`MigrationAlert`) — surges + wall/ATM migration.
  - **Intraday timeline** (`MigrationTimelinePoint`) — CE wall / PE wall / ATM / PCR per
    capture time.
  - Support/Resistance surfaced both **by OI** and **by OI addition**.
- Tests: `DailyBaselineRecorderTest` (immutability, failed-capture skip),
  `OptionChainMigrationTest` (full view: signals, walls, flow, score, alerts, timeline).
- **Live verification awaits a trading session** — the view needs the day's baseline +
  ≥2 intraday captures, which accrue once forward capture runs (markets open 09:00/09:15).

## Phase 2 — commentary intelligence layer — SHIPPED & unit-tested 2026-06-11

- **`CommentaryEngine` interface** + **`RuleBasedCommentaryEngine`** (bound in
  `DomainServiceProvider`; Claude/OpenAI engines slot in behind it later). Produces a
  structured **`CommentaryResult`** (headline, summary, bullets[], opportunities[],
  risks[], confidence, marketStructure, generatedAt) — not a text blob, so the UI can
  render it many ways.
- **Evidence-gated**: every bullet/opportunity/risk only appears when the migration
  data supports it; opportunities/risks are observations ("Bullish continuation favored
  while 24,800 support holds"), never naked directional calls.
- **Confidence (0–100)**: score↔structure agreement (40%) + wall-migration strength
  (20%) + ATM-shift magnitude (20%) + PCR consistency (20%).
- **Snapshot store** for replay/validation: `option_chain_commentary_snapshots`
  (instrument, trade_date, capture_id, headline, summary, confidence, bull/bear score;
  unique per instrument+capture). `CommentarySnapshotRecorder` (idempotent) +
  `market:snapshot-commentary` command, scheduled every 15 min in market hours →
  "what was the read at 10:30 vs what happened by close".
- Also fixed: strikes absent from the full-chain baseline are now measured vs **0**
  (genuinely new OI = writing), so newly-listed strikes' migration is captured.
- Tests: `RuleBasedCommentaryEngineTest` (structured output, evidence bullets,
  deterministic confidence, snapshot idempotency).

## Phase 3 — institutional dark terminal — SHIPPED 2026-06-11

- **Dedicated dark layout** (`layouts/terminal`, not the AdminLTE shell); full-page
  Livewire `App\Livewire\Market\OiTerminal` at **`/admin/terminal`** (sidebar "OI
  Terminal"), `wire:poll.30s`, desktop-first. Instrument tabs + live capture-time.
- Above-the-fold in the spec'd order: **Row 1** Market Structure header (instrument,
  spot, opening/current ATM, ATM shift, structure badge, last capture) · **Row 2**
  Commentary panel + Bull/Bear score bars + confidence + transparent drivers · **Row 3**
  Alert strip (colour-coded badges) · **Row 4** Institutional Flow + **Wall Migration
  card** (open→current) · **Row 5** Support/Resistance (by OI and by addition) · **Row 6**
  OI Migration table (sticky header, sticky+highlighted ATM row, **heatmap ΔOI via
  inline styles**, sortable columns, strike search, CW/PW/ATM markers) · **Row 7**
  Migration timeline · **"OI Replay (Coming Soon)"** placeholder.
- **Colour rules**: bullish emerald / bearish rose / neutral amber, consistent. Heatmap:
  CE writing red, PE writing green, intensity ∝ |ΔOI|.
- Verified live: NIFTY 09:22 baseline → 09:48 current renders real migration (put
  writers +2.8M at 23,100, 10 alerts, timeline, commentary "Range-Bound 52%").

## Phase 4 — OI Replay — SHIPPED 2026-06-11 (before KN-3, per owner)

- **Engine**: `OptionChainMigration` split into `today()` (latest) + `asOf($instrument,
  $captureId)` (reconstruct any past frame) sharing `assemble()`; the timeline is scoped
  to ≤ the frame. Plus `frames($instrument,$date)` (scrubber positions) and
  `availableDates()`. **Persisted data only** — reconstruction is deterministic from the
  stored capture + that day's baseline (no live recalc).
- **Page** `/admin/terminal/replay` (full-page Livewire `OiReplay`, dark layout, sidebar
  "OI Replay"): instrument + date selectors, speed 1/2/5/10x, play/pause/step, a timeline
  **scrubber** (every position = a stored capture), and per-frame reconstruction of all
  the terminal panels (via the shared `_oi-panels` partial). **Commentary timeline**
  (stored snapshots, click to jump) and an **End-of-Day Summary** at the final frame.
  **Sharable URLs** (`?instrument=&date=&time=` via `#[Url]`). Playback = 1s Alpine timer
  → `step()` (advances by speed). Future-compatible: frames are source-agnostic, so KN-3
  ticks can later feed finer frames with no UI change.
- Refactor: shared table logic extracted to `Concerns\RendersOiMigration` (trait, used by
  terminal + replay); panels extracted to `livewire/market/_oi-panels.blade.php`.
- Tests: `OptionChainMigrationTest::test_replay_reconstructs_a_past_frame_as_of_a_capture`.

## Phase 4B — Replay Validation + Commentary Accuracy — SHIPPED 2026-06-11

Measures whether stored signals were predictive (per `docs/archive/phase3reply.md`).

- `CommentaryValidation` service + `ValidationOutcome` DTO: for each commentary snapshot,
  compares the front-future price at the signal vs **+30 min** and the **session close**,
  derives the bull/bear expectation from net score, and scores **Correct / Incorrect /
  Flat** (0.1% deadband; neutral calls unscored). `accuracy()` aggregates overall +
  high-confidence (≥70%). Persisted data only.
- `market:backfill-commentary` — generates a commentary snapshot for **every captured
  frame** of past sessions, turning the archive into a historical signal dataset
  (idempotent). Backfilled 247 snapshots on dev.
- **Commentary Accuracy page** `/admin/terminal/validation` (`OiValidation`, dark,
  sidebar "Commentary Accuracy"): accuracy tiles (overall, high-conf, signal counts) +
  a research table (Date · Time · Commentary · Conf · Bull/Bear · +30m · Close · Result),
  filterable by result. NIFTY dev sample: 60% accuracy.
- **Replay integration**: a "What happened after this signal" callout for the current
  frame + an outcome column (Close% + Correct/Incorrect) in the replay commentary timeline.
- Tests: `CommentaryValidationTest` (bull-correct, bear-incorrect, accuracy aggregate).

## Phase 4C — OI Pattern Library — SHIPPED 2026-06-11

Converts replay history into statistically validated patterns ("what usually happens
when this OI structure appears"), per `docs/archive/phase4.md`.

- `PatternLibrary` — 10 rule-defined `PatternDefinition`s (name, direction, conditions,
  matcher over an `OiMigrationView`): the four structure classifications + composite
  wall/flow patterns (Resistance/Support Migration, Support Weakening, Put/Call Writing
  Dominant). A frame can match several. Designed so discovered (ML) patterns slot in later.
- `PatternDetection` — evaluates a frame, records each match in
  `option_chain_pattern_occurrences` with forward outcome (reuses `CommentaryValidation::
  forwardReturns` for +30m/close/MFE/MAE + `resultFor`). Idempotent per (instrument,
  capture, pattern). `market:detect-patterns` backfills across all frames (879 on dev).
- `PatternStats` — per-pattern aggregates: occurrences, direction-aware win rate (30m +
  close), avg returns, avg MFE/MAE, last seen.
- **Pattern Library page** `/admin/terminal/patterns` (`OiPatterns`, dark, sidebar):
  sortable pattern table + detail (conditions, stats, recent occurrences **linking into
  Replay** at the exact moment). Dev: NIFTY "Put Writing Dominant" 14 occ / 77% close-win.
- Tests: `PatternDetectionTest`.

## Phase 4D — Research Scorecard — SHIPPED 2026-06-12

TradeGenome's own report card — "can the market interpretation be trusted?" — per
`docs/archive/phase4d.md`. One place that evaluates the accuracy of every intelligence system.

- **Pattern category tagging** unifies alerts into the pattern dataset (no separate alert
  table): `PatternDefinition` gains a `category` (`structure | flow | alert`). The four
  classifications are `structure`; four **new alert-category patterns** were added —
  `Fresh Put Wall`, `Fresh Call Wall` (adaptive CE/PE OI-addition alerts), `ATM Shift
  Up/Down` (≥1-strike ATM migration); the composite wall/flow patterns stay `flow`.
  Re-run `market:detect-patterns` after changing the library (dev: 1562 occurrences,
  incl. Fresh Call Wall 254 / Fresh Put Wall 169 / ATM Shift Down 211 / Up 38).
- `IntelligenceScorecard` — derive-on-read aggregator. Per-category directional accuracy
  (Correct ÷ scored over that category's occurrences) → a **transparent weighted
  Intelligence Score**: Commentary 30 / Pattern 30 / Alert 20 / Structure 20 (weights are
  normalized over present components, so a missing category never zeroes the score). Also:
  commentary correct/incorrect/flat, **confidence calibration** (buckets 50–60…90–100,
  accuracy per bucket — does higher confidence actually pay off?), pattern rows ranked by
  close-win (min 5 samples) with direction-adjusted expectancy, alert + structure tables,
  and a monthly accuracy **trend**.
- **Research Scorecard page** `/admin/terminal/research` (`OiResearch`, dark, sidebar):
  executive metric cards + score-formula breakdown, commentary calibration bars, and the
  pattern/alert/structure/trend tables. Instrument tabs (All + per-underlying). **CSV
  export** of the full commentary series via `streamDownload` (PDF later).
- Tests: `IntelligenceScorecardTest` (category weighting + min-sample filter).

### Phase 4D+ — Regime Breakdown + Statistical Confidence (2026-06-12)

Reading the live 89 surfaced a dataset problem, not an intelligence one (all evidence from
one trending-down session). Per `docs/archive/phase4d.md`, two lenses were added so a high score
can't masquerade as validated intelligence:

- **Market Regime breakdown** — `RegimeClassifier` labels each session from the front-future
  path (net open→close move + intraday range): Trending Up/Down (|net| ≥ 0.5%), Volatile
  (range ≥ 1.5%), Low Volatility (range ≤ 0.4%), else Range Bound. `IntelligenceScorecard::
  regimeBreakdown()` tags every commentary outcome with its session regime and scores
  accuracy per regime — answering *"where does the intelligence actually work?"*. The page
  shows a prominent amber section + a single-regime warning. **Live finding:** Trending Down
  201 scored / **100%**, Range Bound 12 scored / **42%** — the 89 was a bearish-trend score.
- **Statistical Confidence** — every pattern/alert/structure row carries a tier by sample
  size (High ≥ 100, Medium ≥ 30, else Low), so a 73% on n=43 doesn't read like 73% on n=1400.
- Tests: `RegimeClassifierTest` (label logic + breakdown ordering), `IntelligenceScorecardTest`
  (tier assertion). Next per owner roadmap: Pattern Decay Analysis, Cross-Instrument Comparison.

### Phase 4D++ — Dataset quality over model complexity (2026-06-12)

Owner directive (`docs/archive/phase4d.md`): the bottleneck is **regime coverage, not intelligence**.
Build data-collection infrastructure, not features. Shipped:

- **Hands-off accumulation** — `market:detect-patterns` now runs on the scheduler nightly
  (23:50 IST, after MCX close, gated by `MARKETDATA_CAPTURE_ENABLED`), so pattern occurrences
  + forward outcomes compound each day without manual runs (idempotent; re-patches partials).
  Joins the existing 5-min capture + 15-min commentary-snapshot cron.
- **FINNIFTY added** to the capture + backfill watch sets (NSE FUTIDX) for regime diversity.
  Watch set is now NIFTY, BANKNIFTY, FINNIFTY, SENSEX (NSE/BSE) + NATURALGAS, CRUDEOIL (MCX).
- **Coverage Dashboard** on the scorecard — `IntelligenceScorecard::regimeCoverage()` counts
  distinct captured sessions (instrument × day) per regime; the page shows a card grid with a
  "need N more" flag against the **≥20-sessions** floor. Live: 0 Trending-Up, 0 Volatile — the
  gaps are now explicit. **Research thresholds** (`THRESHOLDS`: pattern ≥50 occ, regime ≥20
  sessions, confidence bucket ≥30 scored) drive warnings across the page; the statistical-
  confidence tier floor moved to 50 (Medium+ = enough to weigh). Thin confidence buckets are
  flagged with `*`.
- **Retention** — captures are never purged (the only delete is an idempotent same-key bhavcopy
  re-import upsert); historical data is treated as a compounding strategic asset.
- Tests: `IntelligenceScorecardTest` regime-coverage test (+ existing tier). 42 MarketData green.
  Re-run analysis after 20+ sessions across regimes; the goal is per-regime pattern accuracy
  (e.g. "Bullish Compression: Trending Up 72% / Trending Down 31% / Range Bound 48%").

> **Owner directive (2026-06-12):** after 4D, *pause major feature dev* and analyze the
> research output — the moat is validated market intelligence backed by historical
> evidence, not more streaming. KN-3 stays deferred until the scorecard has been read in anger.

## Dataset Explorer — SHIPPED through Phase 5 (candles) 2026-06-13

A separate bounded context (`app/Domain/Dataset/`) that became the **single source of
truth** for all market data. The OI surfaces above read raw MD-2/3 storage directly;
everything *new* (Backtest, Validation, AI, Notebook) must read through `DatasetGateway`.
Canonical docs: `docs/DATASET_EXPLORER_DESIGN.md`, `_ROADMAP.md`, `_DEPENDENCY_GRAPH.md`,
`docs/DATASET_PHASE5_CANDLE_DESIGN.md`.

- **Phases 1–4** — enums/DTOs/contracts + `DatasetGateway` (the seam); `datasets` catalog
  registry + deterministic `CoverageScanner` + `DatasetRegistrar` (`dataset:scan`);
  option_chain / oi_derived / future **readers** (read() real); **SSOT enforced** by a
  boundary guard test (a consumer importing a storage model / MD-3 service fails the build),
  plus `DatasetPrecondition` + `ReplayFrameStream`.
- **Phase 5 — historical candles (SHIPPED, live-verified).** `market_candles` (append-only,
  never purged) + `CandleReader` + `SmartApiHistoricalProvider` (wraps the MFE-2 historical
  login) + `dataset:ingest-candles`. SmartAPI **Historical Data access confirmed** (the
  earlier "Invalid API Key" was a probe bug: login must use the historical app key).
- **MCX first-class:** candles live on the dated FUTCOM contract (the COMDTY/continuous
  token has no history); `--front-month` resolves the **active** contract by data recency
  (nearest expiry rolls off early on MCX); `contractExpiry` pins one contract; a **continuous
  front-month** series (`contractExpiry='front'`) supports multi-month backtests (owner chose
  front-month roll). `dataset:backfill-futures` loops all contracts + chunks each fetch under
  SmartAPI's per-interval caps; re-login on jwt expiry + backoff on rate-limit; exchange→
  segment→session mapping centralized on the `Segment` enum (incl. CDS, no silent mis-map).
- Verified live: NIFTY/RELIANCE daily 100% fresh; CRUDEOIL 6 contracts → 128 continuous
  front-month bars. **51 Dataset tests green.**
- **Deferred (designed, not blocking):** option-*price* candles (needs a historical
  options-data vendor — SmartAPI lacks expired-option history); deep multi-year depth
  (bounded by currently-listed contracts → run backfill periodically, the store compounds);
  optional roll-offset knob + candle-driven historical regime.

## Remaining (owner priority)

- **Phase 5 — KN-3 websocket** (finer replay frames + live ticks).
- **Phase 6 — LLM commentary** (Claude/OpenAI behind the `CommentaryEngine` interface).

## Operational note

The terminal/capture are only live when the **scheduler runs** — `composer dev` /
`composer dev:kotak` now include `php artisan schedule:work`, so captures (5-min) +
commentary snapshots (15-min) flow during market hours (gated by
`MARKETDATA_CAPTURE_ENABLED`). A bare `php artisan serve` does not run the scheduler.

### Hands-off capture on Windows (Task Scheduler) — no terminal to babysit

`composer dev:kotak` works but dies the moment you close the terminal or reboot, so the
capture page goes stale. For an always-on box (e.g. the office machine), register three
Task Scheduler jobs so the cadence survives logoff/reboot. **Three things must all be up
for a capture to succeed: (1) the Laravel scheduler ticking, (2) the Kotak Python sidecar
on :8765, (3) a valid Kotak session.** The jobs below cover all three.

Adjust the two paths per machine — find PHP with `(Get-Command php).Source`; the project
root is wherever the repo is cloned (home box: `C:\laragon\www\tradegenome`). Run the
registration in **PowerShell as the logged-in user** (no admin needed for `-RunLevel
Limited`). `KOTAK_TOTP_SECRET` must be set in `.env` for the session refresh to be hands-off.

```powershell
$php  = "C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"  # (Get-Command php).Source
$root = "C:\laragon\www\tradegenome"
$set  = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

# 1) Scheduler tick — every minute, indefinitely. The market-hours/weekday gating lives in
#    routes/console.php, so running every minute is correct; it only captures inside the window.
$t1 = New-ScheduledTaskTrigger -Once -At (Get-Date) `
        -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)
Register-ScheduledTask -TaskName "TradeGenome Scheduler" -Force -Settings $set -Trigger $t1 `
  -Action (New-ScheduledTaskAction -Execute $php -Argument "artisan schedule:run" -WorkingDirectory $root)

# 2) Kotak sidecar — start at logon, keep alive (uvicorn on 127.0.0.1:8765).
$t2 = New-ScheduledTaskTrigger -AtLogOn
Register-ScheduledTask -TaskName "TradeGenome Sidecar" -Force -Settings $set -Trigger $t2 `
  -Action (New-ScheduledTaskAction -Execute "$root\sidecar\.venv\Scripts\uvicorn.exe" `
           -Argument "main:app --host 127.0.0.1 --port 8765 --ws none" -WorkingDirectory "$root\sidecar")

# 3) Daily Kotak session refresh — weekdays ~08:55 IST, before NSE open (hands-off via TOTP).
$t3 = New-ScheduledTaskTrigger -Daily -At 8:55am
Register-ScheduledTask -TaskName "TradeGenome Kotak Connect" -Force -Settings $set -Trigger $t3 `
  -Action (New-ScheduledTaskAction -Execute $php -Argument "artisan kotak:connect" -WorkingDirectory $root)
```

Verify anytime with `php artisan market:capture-status` (or `/admin/capture-status`): all
open markets should read **● live**. If a market is **⚠ STALE** during hours, check in order —
session (`broker session: connected`?), sidecar (`curl http://127.0.0.1:8765/health` or the
"TradeGenome Sidecar" task is Running), then the "TradeGenome Scheduler" task's Last Run
Result in `taskschd.msc`. To stop everything: `Unregister-ScheduledTask -TaskName "TradeGenome *"`.

Notes:
- Set the daily-refresh time in the box's **local** timezone so it lands ~before 09:15 IST.
- Task #1 runs only while the user is logged on (`-RunLevel Limited`, no stored password). For a
  truly headless server, re-register with `-User <acct> -Password <pw> -RunLevel Limited` and an
  `-AtStartup` trigger instead — but for a normal desktop, logon-scoped is the simplest safe setup.
- These tasks are **machine-local config, not repo state** — re-run this block on each new box
  (the office machine after `git pull`). See [[project_local_dev]].
