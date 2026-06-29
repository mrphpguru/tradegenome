# Product Validation Finding #1 — Strategy execution: one engine, two evaluators, a stale CLI

> Surfaced during V3 Journey 1 (Strategy Lab). Backtesting the only real strategy —
> #12 "EMA5 Rejection Short" (NIFTY) — via `strategy:backtest` threw
> *"Ruleset has no entry block."* Per the CTO directive, this is a **root-cause analysis
> and architecture presentation**, not a patch. Investigation only; no code changed.

---

## TL;DR

There is **one backtest engine** and **one canonical pipeline service** (`LabBacktestService`),
but **two evaluators** (legacy flat-`ruleset` + new `process_json` state-machine) and a **stale CLI
command** that only knows the legacy one. The Process model is already the decided canonical
representation; the convergence onto a single evaluator is started but unfinished. Strategy #12 is
a *sequential* Process strategy with an empty `ruleset`, so the legacy-only CLI cannot run it.

---

## The five questions, answered

**1. Is the Lab UI using a different execution path than the CLI?**
Yes — at the *evaluator-selection* step only. `LabBacktestService::run()` (the UI path) branches:
`process_json ? SequenceEvaluator : StrategyEvaluator`. The CLI `StrategyBacktestCommand`
hardcodes the legacy `StrategyEvaluator` with `$strategy->ruleset` and never inspects
`process_json`. The CLI is a **stale partial path that predates the Process work**; the UI path is
the complete one. Downstream (`BacktestEngine` → simulator) is **identical** for both.

**2. Is the Process Builder compiling into a different representation than the legacy engine expects?**
Yes. Process = `process_json` (a `StrategyProcess`: state-machine — steps, anchors, glossary,
`reset`, `timeout_bars`). Legacy = `ruleset` (flat single-bar `ConditionGroup`s). `ProcessCompiler`
*can* compile Process→ruleset, **but only for a systematic single-trigger strategy** — it explicitly
**rejects sequential strategies** (`ProcessNotYetCompilableException`). #12 is sequential
(`reset` + `timeout_bars` + sequence steps), so it cannot be compiled to a ruleset and **must** run
on `SequenceEvaluator`. That is exactly why its `ruleset` is `[]` and the CLI fails.

**3. Is this simply a missing adapter between the Process model and the existing backtest engine?**
The **engine** already accepts both — both evaluators emit the same `EvaluationReport`, which
`BacktestEngine` consumes uniformly. The genuinely-missing piece is narrower: the **CLI does not
route through the canonical service** (`LabBacktestService`); it re-implements a stale subset. So it's
a missing *routing*, not a missing engine adapter.

**4. Are we accidentally maintaining two strategy execution engines?**
**No to "engines"; yes to "evaluators", and it is *planned*, not accidental.** One `BacktestEngine`,
one canonical service (`LabBacktestService`). But **two evaluators** (`StrategyEvaluator` flat +
`SequenceEvaluator` sequence) as a transitional state of the "one model, two ceremonies" decision
(CLAUDE.md / `docs/strategy-lab/STRATEGY_BUILDER.md`). The risk the CTO named — two long-term
engines — is **real only if the convergence stalls**. The stale CLI is a symptom of that
unfinished convergence.

**5. Which representation should be canonical?**
**The Process / Sequence model (`process_json` / `StrategyProcess`).** Already the decision of
record: a flat single-bar rule is the **1-step degenerate case** of a sequence. The legacy `ruleset`
should become a **compatibility layer**, not a second long-term execution model.

---

## Existing architecture involved

```
StrategyDefinition
  ├─ process_json (StrategyProcess — CANONICAL) ──► SequenceEvaluator ─┐
  └─ ruleset (flat DSL — legacy/compat)         ──► StrategyEvaluator ─┤
                                                                       ├─► EvaluationReport
ProcessCompiler: StrategyProcess ──► ruleset DSL                       │     │
   (systematic 1-trigger only; rejects sequential)                     ▼     ▼
                                                              BacktestEngine ─► BacktestReport ─► CapitalSimulator

Entry points:
  • Lab UI  → LabBacktestService.run()  ← branches on process_json (CORRECT)
  • CLI     → StrategyBacktestCommand   ← legacy ruleset only (STALE)
```

## Business impact

- **The Lab's core promise — "backtest my real strategy on real data" — is unproven via the CLI/test
  surface** for any Process (discretionary/sequential) strategy, which is now the *primary* authoring
  path. The UI almost certainly works (it branches correctly), but our scripted/regression validation
  used the stale path and hit a wall.
- Risk if ignored: divergent behaviour between what a trader sees in the UI and what automation/tests
  assert — and, longer term, two evaluators drifting apart (the six-month-maintenance fear).

## Technical root cause

`StrategyBacktestCommand` was written for the legacy ruleset engine and **never updated** when the
Process path + `SequenceEvaluator` + the `process_json` branch were added to `LabBacktestService`.
It is duplicated pipeline-assembly logic that fell out of sync — not a second engine.

## Recommended long-term solution (converge, don't perpetuate)

**A · Single canonical entry point (the legitimate "adapter" — removes a path, adds none).**
Make `LabBacktestService` the *only* way to run a backtest. Route `StrategyBacktestCommand` **through
it** and delete the command's bespoke `evaluator->evaluate($ruleset)` call. The CLI then handles
`process_json` strategies automatically, identically to the UI. This **collapses** the CLI onto the one
pipeline — it does not keep two engines alive.

**B · One evaluator (the real convergence — Phase 2 of "converge the rule model").**
Introduce a `RulesetToProcess` lift so a legacy flat `ruleset` is read as a **1-step `StrategyProcess`**,
making `SequenceEvaluator` the **sole** evaluator and retiring `StrategyEvaluator` to a thin
compatibility shim (or deletion once parity is proven). Every future Strategy-Factory, imported, and
AI-generated strategy then executes through **one** canonical pipeline — the stated objective.

## Temporary workaround

Routing the CLI through `LabBacktestService` (solution **A**) is *itself* the correct minimal step and
introduces no debt, so **no throwaway workaround is warranted.** If a stopgap were ever needed, one
could compile systematic Process strategies via `ProcessCompiler` into `ruleset` before the legacy
call — but that is **lossy** (rejects sequential strategies like #12) and would entrench the legacy
path, so it is **not recommended.**

## Recommendation to the CTO

Implement **A now** (canonical entry point — small, removes the divergence, lets #12 backtest via the
proven path) and schedule **B** as the Phase-2 evaluator convergence (retire the second evaluator via
`RulesetToProcess`). Both move *toward* one pipeline; neither perpetuates two engines.

## Implemented — Solution A (2026-06-29, approved)

`LabBacktestService` is now the single canonical backtest entry point.

- **`LabBacktestService::run()`** gained an optional `?string $instrument` override (the only
  capability the CLI had that the service lacked — moved *into* the service, not duplicated).
  UI callers (6 args) are unchanged.
- **`StrategyBacktestCommand`** is now a thin client: it resolves the strategy + window and calls
  `LabBacktestService::run()`. Deleted its own `DatasetGateway` read, `StrategyEvaluator` call,
  `BacktestEngine` call, and the duplicated `MCX_FUTURES` front-month logic. **No evaluator
  selection in the CLI** — the service alone owns it.
- **Proof:** Strategy #12 ("EMA5 Rejection Short", sequential Process, empty ruleset) — which
  previously threw *"Ruleset has no entry block"* — now backtests via the CLI on **real NIFTY m1**
  (6,375 bars, 33 trades). Regression test `BacktestEntryPointParityTest` proves: legacy ruleset
  matches the service through the CLI; sequential Process executes via the CLI with identical trade
  detail. 111 Validation + Lab tests green; no behaviour changed.

## Remaining bypasses of the canonical pipeline (principle 7 — the convergence roadmap → Solution B)

Every place that still executes/selects a strategy evaluator outside `LabBacktestService`:

| # | Location | Kind | Risk |
|---|---|---|---|
| B1 | `ForwardTestAdvancer::evaluateForward()` | **Duplicated evaluator selection** (`process_snapshot ? sequence : legacy`) on *frozen* snapshots | The exact branch lives in two places — the primary convergence target. Operates on snapshots, so it's a sibling pipeline, not a trivial delegate. |
| B2 | `StrategySimulateCommand` | **Legacy-only** backtest (`evaluator->evaluate(ruleset)` + engine + simulator) | **Same latent bug as `strategy:backtest` had** — a Process strategy fails here. Output (gross/net capital) is already produced by `LabBacktestResult`; should delegate. |
| B3 | `StrategyEvaluateCommand` | **Legacy-only** evaluate (`ruleset` only) | Process strategies fail. |
| B4 | `StrategySignalsCommand` | **Legacy-only** signal/indicator inspection | Diagnostic, not a full backtest — lower priority. |

Non-bypasses (legitimately different operations — not execution): `SignalExplorer`,
`TradeInspectorAssembler` / `InspectableTrade` (trade-inspection display), and the
expressibility/display branches in `StrategyLabHome`, `StrategyDetail`, `ForwardTestPanel`.

## Solution B — next evolution milestone (DEFERRED; do not start yet)

Converge onto **one evaluator**: a `RulesetToProcess` lift so a legacy flat `ruleset` is read as a
1-step `StrategyProcess`, making `SequenceEvaluator` the sole evaluator and retiring
`StrategyEvaluator` to a compatibility shim. Then fold B1–B3 onto the single pipeline (the forward
path shares the same evaluator-selection; the simulate/evaluate CLIs delegate to the service).
**Gate (per directive): begin B only after the unified pipeline is proven through production usage.**
