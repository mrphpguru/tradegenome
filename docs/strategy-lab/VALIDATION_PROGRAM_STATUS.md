# Validation Program — Status & Freeze (Mode B MVP)

> Milestone: **Validation Mode B MVP** (git tag `validation-mode-b-mvp`, commit `6c1b5b2`).
> 137 tests green across Dataset + Validation + MarketData. Short status of record before
> any new implementation. **Dataset Context and Validation V1–V4 APIs are FROZEN** (below).

## Dataset Context — ✅ COMPLETE & FROZEN

The single source of truth for market data. Every consumer reads through `DatasetGateway`;
the boundary guard fails the build on any bypass.

- **P1–P4:** enums/DTOs/contracts + gateway; `datasets` catalog + deterministic CoverageScanner
  + registrar; option_chain / oi_derived / future readers; SSOT enforced (guard) + DatasetPrecondition + ReplayFrameStream.
- **P5 candles:** `market_candles` store + CandleReader + SmartApiHistoricalProvider +
  `dataset:ingest-candles` / `dataset:backfill-futures` / `dataset:build-continuous`. MCX
  first-class (active-contract resolution, continuous front-month roll); jwt re-login +
  rate-limit backoff + request chunking; centralized exchange→segment→session mapping.
- Canonical: `docs/DATASET_EXPLORER_DESIGN.md`, `_ROADMAP.md`, `_DEPENDENCY_GRAPH.md`,
  `DATASET_PHASE5_CANDLE_DESIGN.md`.

## Validation Context — ✅ V1–V4 + reporting, APIs FROZEN

Turns influencer calls (Mode B) into regime-conditioned, sample-honest evidence.

- **V1** primitives (enums, DTOs, value objects, contracts).
- **V2** registries: `influencers`, `influencer_calls` (raw facts only, source_url required,
  future-proofed call_type/confidence_note/metadata_json), `strategy_definitions`.
- **V3** Mode B scoring: `CallScorer` (direction-aware, 0.1% deadband), Validation-owned
  `CandleRegimeClassifier`, `CallScoringService` (gateway-only, configurable window).
- **V4** rollup: `MetricsCalculator` (win rate, expectancy, profit factor, drawdown,
  confidence tier) + `ValidationScorecard` (overall + per-regime split, basis auto-detect).
- **Reporting:** `ValidationReport` + `ValidationReportBuilder` + `validation:report` —
  proven live (ABC Trader: 8 calls, 37.5% win, PF 0.53, regime split, Low confidence).
- Canonical: `docs/strategy-lab/VALIDATION_CONTEXT_DESIGN.md`.

## Completed milestones
Dataset SSOT (P1–4) → historical candles incl. MCX continuous (P5) → Validation primitives
(V1) → registries (V2) → Mode B scoring (V3) → metrics + regime scorecard (V4) → **first real
influencer report from actual code** (Mode B MVP).

## Freeze policy
- **Dataset Context** and **Validation V1–V4 public APIs** (the enums, DTOs, value objects,
  contracts, and the `MetricsCalculator`/`ValidationScorecard`/`CallScorer` signatures) are
  **frozen**: stable contracts that downstream work may depend on. Changes require an explicit
  unfreeze decision, not incidental edits.
- New work is **additive** behind these seams (e.g. Mode A implements the existing
  `StrategyEvaluator` interface; a dashboard reads the existing report builder).
- The boundary guards stay authoritative — no consumer reaches past `DatasetGateway` or the
  Validation public surface.

## Remaining roadmap (not started)
- **V5 — Mode A strategy validation**: `StrategyEvaluator` (ruleset → signals over candles),
  `ValidationRunEngine`, `validation_runs` / `_trades` / `_metrics` tables, reproducible runs.
- **Influencer Dashboard** (read-only): leaderboard + per-influencer drill-down over the report.
- **Replay**, **Backtest**, **Research Notebook**, **AI Research Layer** — all consume
  `DatasetGateway` (+ Validation) and remain later phases.

---

## Next three highest-value options (for review — pick one)

### A. Collect & score real influencer calls
- **Effort:** Low — no new domain code (manual entry via the existing schema; optionally a small
  CSV-import command, ~½–1 day). The pipeline already scores them.
- **Risk:** Low. Data-entry effort; bounded to the 6 covered instruments; older calls need candle
  depth (run `dataset:backfill-futures`/ingest first).
- **Value:** **High / immediate.** This is the bottleneck the whole design pointed at —
  confidence tiers only reach Medium/High with volume, and it produces the actual proof
  ("does this influencer have an edge?") on real people. Nothing else is trustworthy without it.

### B. Influencer Dashboard (read-only)
- **Effort:** Medium (~2–3 days) — a Livewire/Blade surface over `ValidationReportBuilder` +
  `ValidationScorecard`: leaderboard, per-influencer report, regime heatmap. No new domain logic.
- **Risk:** Low–Medium. UI over frozen components (boundary stays clean). Main risk: building it
  **before** data exists → empty / all-Low-confidence screens (depends on A).
- **Value:** High for demonstrability — makes the evidence visible/shareable to stakeholders, but
  low until there's data behind it.

### C. Mode A strategy validation (V5)
- **Effort:** High (~4–6 days) — rule-DSL evaluator over a candle stream, run engine,
  `validation_runs/_trades/_metrics`, deterministic reproducible runs.
- **Risk:** Medium–High. Rule-DSL scope creep; intraday candle coverage gaps; overbuilding before
  Mode B has proven value with real calls.
- **Value:** Medium now / High long-term. Expands validation to codified strategies, but Mode B
  already delivers the core influencer-validation value.

**Recommendation:** **A → B → C.** A is cheap and unlocks real, trustworthy evidence + the
confidence tiers; B makes it visible once data exists; C is the big build, best deferred until
Mode B is proven in anger.
