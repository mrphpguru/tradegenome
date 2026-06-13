# Mode A — Forward Test Engine (DESIGN ONLY)

CapitalSimulator approved and committed (`13dfd8b`). This phase is a
**design**, not code — per the brief: *"Stop after Forward Test Engine design.
No implementation yet."*

**Status: design complete, no code.** Full design lives in the canonical doc:
**`docs/FT-1_FORWARD_TEST_ENGINE.md`** (read that before implementing). Summary
of the four required deliverables below.

---

## 1. Architecture

A forward test = **paper-trading a deployed strategy on candles that arrive
after deployment**, compared against its in-sample backtest. **Core decision:
re-run, don't accumulate state** — the Mode-A pipeline
(`StrategyEvaluator → BacktestEngine → CapitalSimulator`) is already pure,
deterministic, and idempotent, so a forward test is *orchestration + storage*
around it, not a new stateful engine. Each daily update re-evaluates the whole
post-deploy window against the **frozen** ruleset (a year of 1-min ≈ 90k bars →
still sub-second). New pieces are glue: `ForwardTestDeployer`,
`ForwardTestAdvancer`, `ForwardTestReadModel`, two models, a status enum, three
CLI commands. No new evaluation or market-data code.

## 2. Storage design

Two tables (schemas in FT-1):
- **`forward_tests`** — the deployment: `user_id`, frozen `ruleset_snapshot` +
  `cost_model`, `starting_capital`, frozen `baseline` (in-sample expectation),
  `warmup_bars`, `status` (`active|paused|stopped`), `deployed_at`,
  `last_evaluated_at`.
- **`forward_test_snapshots`** — append-only daily performance row, unique
  `(forward_test_id, as_of_date)` (idempotent advance). The **only** durable
  record; current signals/open-position/closed-trades are derived by re-running.

The snapshot ledger records *history* (which depends on candles as they existed
that day); it is not a cache of presently-derivable state — consistent with the
"no snapshot cache" invariant.

## 3. Workflow

- **`forward:deploy`** — freeze ruleset + costs, compute warmup, run the
  in-sample backtest to capture the baseline expectation, `status=active`.
- **`forward:advance --all`** — scheduled after IST close (config-gated, like
  `broker:sync-executions`): read `[deployed_at − warmup … now]` via
  `DatasetGateway`, run the pipeline, **count only signals/trades with
  `ts ≥ deployed_at`** (warmup bars prime indicators only), upsert today's
  snapshot, compute deviation vs baseline.
- **`forward:status`** — active tests · signals/trades to date · open position ·
  current performance · deviation (live `n` shown prominently).
- Lifecycle via a status **state machine**.

## 4. Risks discovered

1. **Hard dependency: the candle feed.** Forward testing is only as live as
   `dataset:ingest-candles`; it presumes a scheduled candle pipeline that does
   not yet run automatically. Kotak gives live quotes but **not** historical
   1-min series (`docs/marketdataarchitecture.md`) — the forward feed needs
   SmartAPI Historical / a vendor.
2. **Re-run assumes immutable candles** — vendor backfills shift derived
   results; the append-only ledger preserves what was observed.
3. **Ruleset freeze is load-bearing** — editing the source strategy must not
   rewrite forward history.
4. **Warmup look-back is a correctness seam** — the `ts ≥ deployed_at` gate
   applies to entry edges/trades, not to indicator input (else look-ahead).
5. **Early deviation is noise** — show live `n`; the in-sample baseline may
   itself be overfit (the very thing forward testing exposes).
6. **Contract continuity** — long futures forward tests cross rollovers; use
   continuous (`front`) candles.
7. **Paper ≠ live** — modelled fills/costs, not real broker execution.
8. **"Daily" anchor** — snapshots key on IST market date; intraday reads are
   provisional.

---

**Mission context (per brief):** Pillar 1 Journal & Learning · Pillar 2 OI
Intelligence · Pillar 3 Strategy Validation. We are inside **Pillar 3**, on plan
— the Mode-A pipeline (signals → evaluate → backtest → simulate) is shipped, and
the Forward Test Engine is the next build once this design is reviewed.

**Next:** review FT-1 design → implement (no implementation this phase).
