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

## Remaining

- **Phase 3 — dark terminal UI**: migration table (sticky ATM, heatmap ΔOI, sortable),
  market-structure panel, migration timeline, flow panel, score gauges, alerts strip,
  commentary; `wire:poll` with prominent last-capture freshness; sidebar link.
- **Phase 4 (future)** — KN-3 websocket, OI replay, LLM commentary engines.
