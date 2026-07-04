# 23 · Backtesting, Forward-Testing & Automation

## 1 · Purpose

Define how the three "run a strategy" consumers use the platform. They are one concern — **consume
facts as-of-T** — so one doc owns them; the only difference is which bar "T" is and whether an order
is placed.

## 2 · Why this exists

Backtest, forward-test and automation must produce identical decisions from identical structure,
or an edge that backtests won't survive live. Grounding all three on the same as-of-T fact queries
guarantees parity by construction.

## 3 · What belongs here

- **The shared pattern** — a strategy is a UTQL/Playbook query (`30`/`32`); to evaluate at bar T, ask
  the store as-of-T (`07`) and act on the boolean. Same code path for all three:
  - **Backtest** — T sweeps historical bars; stream facts by `confirmed_at` once over the range
    (`17`); no orders, just simulated fills. Reuses the existing `LabBacktestService`.
  - **Forward-test** — T = each newly closed live bar; simulated/paper fills; results feed reference
    stats.
  - **Automation** — T = live bar; a real order is placed (behind Execution-engine risk checks).
- **Parity guarantee** — because facts are immutable + no-look-ahead, backtest(T) and live(T) read the
  identical fact set.

## 4 · What explicitly does NOT belong here

- Detection, the query engine internals, or order-routing mechanics (Execution engine).
- Strategy authoring (`20`) or the Playbook model (`32`).
- Performance-stat aggregation for the marketplace (`34`).

## 5 · MVP implementation

- **Backtest** on stored facts over the warehouse (reuse LabBacktestService), zero candle scanning.
  Forward-test = the same evaluator on live closed bars (paper). **Automation is Future** (needs the
  Execution engine + real broker risk gating) — documented, not built.

## 6 · Future evolution

- **Phase 2:** forward-test result capture into reference stats (the marketplace pipeline seed).
- **Future:** live automation with Execution-engine risk gating and cross-engine conditions (UTQL) —
  addable without changing the evaluator (CTO rule → Future).

## 7 · Dependencies

`07`/`30` Query · `15` (backfilled facts to test over) · `20` Strategy Factory · existing
LabBacktestService / Forward-Test infra. Automation additionally: Execution engine (future).

## 8 · Risks

- **Backtest/live divergence.** Mitigation: single as-of-T evaluator; parity is a tested invariant.
- **Survivorship/look-ahead in ranges.** Mitigation: `confirmed_at` filter at the query layer; the
  backtest cannot see a fact early even in batch mode.
- **Automation risk** (real money). Mitigation: sequenced last, behind explicit Execution risk checks;
  not in MVP.

## 9 · Acceptance criteria

- Backtesting a strategy over a range uses only fact queries (no candle scan) and is reproducible.
- For any bar T, the backtest decision equals the forward decision from identical facts.
- No evaluation path can access a fact with `confirmed_at > T`.
- Automation remains gated and documented-only until the Execution engine exists.
