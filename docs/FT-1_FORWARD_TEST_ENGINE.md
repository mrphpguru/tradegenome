# FT-1 · Forward Test Engine — Design (no code)

> **Status: design complete, no implementation.** Pillar 3 (Strategy
> Validation). Reviewed before any code per the phase brief. Read this before
> touching `app/Domain/Validation/` for forward-testing, adding a
> `forward_tests` table, or scheduling a forward-advance command.

## What this is

A **forward test** deploys a codified strategy and measures how it would have
performed on candles that arrived **after** deployment — out-of-sample, going
forward in time — and compares that live behaviour against the in-sample
backtest it was deployed on. It is **paper trading**: simulated fills and
modelled costs (the Mode-A pipeline), **not** live order routing.

The whole point of Pillar 3 is to expose strategies whose in-sample edge does
not survive contact with new data. The CapitalSimulator already showed the EMA
strategy is gross-positive / net-negative in-sample; forward testing asks the
next question — *does even that gross behaviour hold up out-of-sample?*

It must satisfy the brief's six requirements: (1) deployment, (2) signal
generation on new candles, (3) open-position tracking, (4) closed-trade
tracking, (5) daily performance updates, (6) comparison against backtest
expectations. Outputs: active forward tests, signals generated, trades
completed, current performance, deviation from backtest.

Out of scope (brief): UI, dashboards, notifications, optimization, AI.

---

## 1. Architecture

**Core decision: re-run, don't accumulate state.** The Mode-A pipeline
(`StrategyEvaluator → BacktestEngine → CapitalSimulator`) is already pure,
deterministic, and idempotent over a `Bar[]` window. A forward test is
therefore **not** a new stateful engine — it is *orchestration + storage* around
the existing pipeline, run over a window that only grows forward from the
deployment instant.

Each daily update re-evaluates the **entire post-deployment window** against the
**frozen** ruleset and re-derives the current open position, the closed-trade
stream, and performance. This matches the codebase's existing "replay is
idempotent and deterministic" stance and avoids a second source of truth for
trade state. The cost is a re-scan each update — bounded and cheap (a year of
1-min ≈ 90k bars; the evaluator scans 7,500 in ~26 ms, so a full year is still
sub-second).

```
                          ┌──────────────────────────────────────────┐
   deploy  ──────────────▶│ forward_tests  (frozen ruleset + baseline)│
   (freeze ruleset,       └──────────────────────────────────────────┘
    capture baseline)                       │
                                            │  forward:advance --all  (scheduled, IST)
                                            ▼
   DatasetGateway.read([deployed_at − warmup … now])   ← SSOT, never touches tables direct
                                            │  Bar[]
                                            ▼
   StrategyEvaluator → BacktestEngine → CapitalSimulator   (existing, pure, frozen ruleset)
                                            │
              count only signals/trades with ts ≥ deployed_at (warmup bars prime indicators only)
                                            ▼
   ┌────────────────────────────┐     append one row
   │ forward_test_snapshots      │◀──────────────────────  (daily performance time-series)
   └────────────────────────────┘
                                            ▼
   read model: active tests · signals-to-date · trades-to-date · open position ·
               current performance · deviation vs baseline   (derived by re-running)
```

**New domain pieces** (all under `app/Domain/Validation/`, reusing the DSL path):

- `Models/ForwardTest` — the deployment (Eloquent, `user_id`-scoped).
- `Models/ForwardTestSnapshot` — append-only daily performance row.
- `Enums/ForwardTestStatus` — `active | paused | stopped` (state machine; the
  codebase mandates state machines for finance state changes, never raw status
  assignment).
- `Services/ForwardTestDeployer` — freezes the ruleset + cost model, runs the
  in-sample backtest to capture the **baseline expectation**, writes the
  `forward_tests` row.
- `Services/ForwardTestAdvancer` — for one active test: read post-deploy candles
  via `DatasetGateway`, run the pipeline, write a snapshot, bump
  `last_evaluated_at`. Idempotent per (test, as_of_date).
- `Services/ForwardTestReadModel` — derive-on-read assembler: current open
  position, closed-trade stream, current performance, and deviation vs baseline.
- `DTOs`: `ForwardTestPerformance`, `BacktestExpectation` (the frozen baseline),
  `ForwardDeviation` (live − expected, with live `n`).
- `Console/Commands/ForwardDeployCommand` (`forward:deploy`),
  `ForwardAdvanceCommand` (`forward:advance [--all]`),
  `ForwardStatusCommand` (`forward:status`).

No new evaluation logic, no new market-data path. The engine is glue.

---

## 2. Storage design

Two tables. The snapshot ledger is the **only** durable record of
performance-over-time (it can't be re-derived if candles are later corrected);
everything else (signals, open position, closed trades **as of now**) is derived
by re-running, so it is never persisted twice.

### `forward_tests`

| Column | Type | Notes |
|---|---|---|
| `id` | big int PK | |
| `user_id` | FK → users | single-tenant scope (every query filters on it) |
| `strategy_definition_id` | FK → strategy_definitions | provenance only |
| `instrument` | string | e.g. `NIFTY` |
| `granularity` | string | `m1`…`d1` |
| `ruleset_snapshot` | json | **frozen copy** of the DSL at deploy — edits to the source strategy must NOT rewrite forward history |
| `cost_model` | json | frozen `CostModel` params |
| `starting_capital` | decimal | |
| `baseline` | json | frozen `BacktestExpectation` (in-sample numbers to compare against) |
| `warmup_bars` | int | how many pre-deploy bars to prime indicators (≥ longest indicator period) |
| `status` | string enum | `active \| paused \| stopped` |
| `deployed_at` | datetime (UTC) | window start for "live" signals |
| `last_evaluated_at` | datetime, nullable | last successful advance |
| `created_at / updated_at` | | |

Indexes: `(user_id, status)`, `(strategy_definition_id)`.

### `forward_test_snapshots`  (append-only)

| Column | Type | Notes |
|---|---|---|
| `id` | big int PK | |
| `forward_test_id` | FK → forward_tests | |
| `as_of_date` | date (IST) | one snapshot per market day |
| `bars_evaluated` | int | post-deploy bars in the window |
| `signals_to_date` | int | fresh entry edges since deploy |
| `trades_completed` | int | closed trades since deploy |
| `open_position` | json, nullable | the trailing open position (entry ts/price/direction) or null |
| `gross_capital` / `net_capital` | decimal | from the CapitalSimulator |
| `net_return_pct` / `net_max_drawdown_pct` | decimal | |
| `deviation` | json | live-vs-baseline deltas + live `n` |
| `created_at` | | |

Unique `(forward_test_id, as_of_date)` — makes the daily advance idempotent
(re-running a day upserts, never double-counts).

**Why a snapshot ledger and not pure derive-on-read?** Current state is
re-derivable, but the *historical performance curve* depends on the candles as
they existed each day; vendor backfills/corrections would silently rewrite a
pure re-run. The append-only ledger preserves what was observed. This is an
audit ledger, not a rollup cache of presently-derivable state — consistent with
the analytics "no snapshot cache" invariant (which forbids caching *derivable*
state, not recording history).

---

## 3. Workflow

**Deploy** (`forward:deploy <strategy> --instrument --granularity --capital --costs…`)
1. Resolve the strategy (ownership re-checked server-side); **freeze** its
   `ruleset` + cost model into the `forward_tests` row.
2. Compute `warmup_bars` from the ruleset's longest indicator period.
3. Run the existing backtest over the **pre-deployment** history → store the
   `BacktestExpectation` baseline (expected trade frequency / day, avg return %,
   net return %, max DD).
4. `status = active`, `deployed_at = now (UTC)`.

**Daily advance** (`forward:advance --all`, scheduled after IST close, gated by
a config flag exactly like `broker:sync-executions`)
1. For each `active` test, read candles for `[deployed_at − warmup_bars … now]`
   via `DatasetGateway` (honouring `DEFAULT_MIN_COMPLETENESS`).
2. Run `evaluate → backtest → simulate` on the frozen ruleset/costs.
3. **Warmup priming:** pre-deploy bars are loaded so indicators are valid at the
   first live bar, but only signals/trades with `ts ≥ deployed_at` are counted.
4. Compute deviation vs the stored baseline; **upsert** today's snapshot; set
   `last_evaluated_at`.

**Read** (`forward:status`)
- List active tests; per test show signals-to-date, trades-completed, open
  position, current net/gross performance, and deviation from baseline (with
  live `n` shown prominently).

**Lifecycle** — `active → paused → active`, `active|paused → stopped`, via the
status state machine. Stopped tests stop advancing but keep their ledger.

---

## 4. Risks discovered

1. **Forward testing is only as live as the candle feed.** It consumes
   `DatasetGateway`; if post-deploy 1-min candles aren't being ingested on a
   schedule (`dataset:ingest-candles` / `build:continuous-candles`), the test
   silently stalls. **This is the hard dependency** — FT-1 presumes a scheduled
   candle pipeline that does not yet run automatically. Per
   `docs/marketdataarchitecture.md`, Kotak supplies live quotes but **not**
   historical 1-min series; the forward feed must come from SmartAPI Historical
   or a vendor. Mitigation: the advancer records `bars_evaluated` and the window
   completeness so a stalled feed is visible, not silent.
2. **Re-run determinism vs candle corrections.** The re-run model assumes
   candles are immutable; a vendor backfill changes past results. The
   append-only snapshot ledger preserves what was observed each day, but the
   *derived* current view can shift — flag when a re-run disagrees with the last
   snapshot.
3. **Ruleset drift.** If the live strategy could be edited and that rewrote
   forward history, the test would be meaningless. The frozen `ruleset_snapshot`
   is load-bearing, not a convenience.
4. **Warmup look-back is a correctness seam, not an optimization.** Counting a
   signal that depended on pre-deploy bars for its *indicator* is fine; counting
   one whose *entry edge* sits before `deployed_at` is look-ahead. The
   `ts ≥ deployed_at` gate must apply to edges/trades, not to indicator input.
5. **Early deviation is noise.** With a handful of live trades, deviation from
   an in-sample baseline is dominated by variance; the read model must surface
   live `n` and resist "it's already underperforming" over-reading. The baseline
   itself may be overfit — which is exactly what forward testing exists to
   reveal, so don't treat the backtest as ground truth either.
6. **Contract continuity over long windows.** A multi-month forward test on a
   futures instrument spans contract rollovers; `front`-month stitching
   (`BuildContinuousCandlesCommand`) must be the candle source, and rollover
   gaps are a real discontinuity to flag.
7. **Paper ≠ live.** Fills and costs are modelled (Mode-A assumptions:
   signal-bar-close entries, barrier-price exits, flat-bps slippage). Real
   forward performance with live broker execution will differ; FT-1 measures
   *strategy* behaviour out-of-sample, not execution quality.
8. **"Daily" needs a defined anchor.** Snapshots key on IST market date; the
   advance runs after the NSE/MCX close. Intraday-during-session reads are
   derive-on-read against partial candles and must be labelled provisional.

---

## Boundaries honoured

- Reuses the **single Strategy DSL path** and the pure Mode-A pipeline — no new
  evaluation or market-data code.
- Reads market data **only** through `DatasetGateway` (Phase-4 SSOT seam).
- `user_id`-scoped; status via a **state machine**; descriptive deviation copy
  (no causal/judgmental language), sample size always shown.
- No UI, dashboards, notifications, optimization, or AI (brief).

**Next:** review this design, then implement FT-1 (tables + deployer + advancer
+ read model + commands). No implementation in this phase.
