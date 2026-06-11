# MD-3 — Institutional OI-Migration Terminal

> Canonical for the OI-migration analysis program (`docs/optionchaintask.md` is the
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

## Remaining

- **Phase 4D / future** — KN-3 websocket (finer replay frames + live ticks), LLM
  commentary engines (Claude/OpenAI behind the existing `CommentaryEngine` interface),
  exportable EOD summary.

## Operational note

The terminal/capture are only live when the **scheduler runs** — `composer dev` /
`composer dev:kotak` now include `php artisan schedule:work`, so captures (5-min) +
commentary snapshots (15-min) flow during market hours (gated by
`MARKETDATA_CAPTURE_ENABLED`). A bare `php artisan serve` does not run the scheduler.
