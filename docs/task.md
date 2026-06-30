# Active focus — Strategy Lab · discretionary-strategy authoring (Phase 3 polish)

## Product direction (reconciled 2026-06-30)

TradeGenome is **two co-equal products** sharing one data / execution / analytics spine
(canonical: `PRODUCT_VISION.md` §1):

- **Systematic track** — build → **backtest** → **paper / forward-test** → **compare** →
  (endgame) **automate & deploy to broker**. Market data **India-first, global later**.
- **Discretionary track** — journal, execution review, descriptive behavioral insight
  (MSC / "trading DNA"). Stays **descriptive**; the systematic track is allowed to be
  **prescriptive** (`DeployVerdict` etc. are correct, not invariant breaches — the
  forbidden-vocabulary guard governs the *behavioral* surfaces, not the Strategy Lab).

**Near-term focus: harden the validation loop** (backtest → paper → compare) — data quality,
MFE/MAE, honest verdicts — before pushing on global data or broker automation. The Strategy
Lab · Phase 3 work below *is* that focus and is correctly aligned. (The earlier "deviation"
concern was the docs lagging the code, now reconciled.)

---

> MSC Validation Day 1 is **paused**. On 2026-06-27, while trying to encode a real
> discretionary strategy (Short NIFTY · 5m · EMA-5 rejection-candle setup), the current
> Rules page proved to be the wrong abstraction. The architecture review and design of
> record are in `docs/strategy-lab/STRATEGY_BUILDER.md`. This is now the active workstream.

## Where we are

The Strategy Builder migration (evolutionary, keeps the Thesis → Backtest → Verdict → Ledger
spine) is well underway — see `STRATEGY_BUILDER.md` §6 for the phase ledger:

- **Phase 1 ✅** — `StrategyProcess` model + `ProcessCompiler` → existing DSL (round-trip proven).
- **Phase 2 ✅** — `SequenceEvaluator` (state-machine walk, named anchors, structural stop,
  R-multiple target), routed through `LabBacktestService`.
- **Phase 3 v1 ✅** — Strategy Builder sequence canvas at `/admin/lab/strategies/build`, thesis
  pre-registration in the builder, Process strategies on the Definition tab, live plain-English
  narrator, Trade Inspector indicator overlay.

## Next — Phase 3 polish (the remaining authoring gaps)

From `STRATEGY_BUILDER.md` §6:

- ✅ invalidation (`reset`) / `timeout` controls in the builder — shipped 2026-06-28 (+ engine fix, §7.1)
- ✅ the candle-pattern **Glossary** ("rejection candle" wick/body sliders) — shipped 2026-06-28 (§7.2):
  candle-geometry primitives + named defined terms (`process->glossary`, `{term:name}` references)
- ✅ operand pickers (instead of free text) — shipped 2026-06-28: grouped `<select>` for the left side
  + `<datalist>` for the right (`StrategyBuilder::operandGroups()`); typo-proof, discoverable

## Two authoring paths — "one model, two ceremonies" (PO/CTO decision 2026-06-28)

Decision: do NOT keep two divergent rule models. The engine is one guarded state machine; a flat
single-bar rule is its 1-step degenerate case. Converge on the sequence/Process model everywhere,
but keep BOTH entry points so the trader chooses **shorter vs longer ceremony** (not weaker vs
stronger rules). Demote the old flat editor to the 1-step case, never a co-equal inferior path.

- **Phase 1 ✅ shipped 2026-06-28** — the short-vs-long chooser. New `lab.create` route +
  `admin/lab/create.blade.php`: two cards, **Quick build** (→ `lab.build`, the sequence canvas) and
  **Guided setup** (→ `lab.wizard`, the 9-step pre-registration). Lab home's "New strategy" now
  routes through it. Both paths already fully functional. Tests: `StrategyCreateChooserTest` (2).
- **Phase 2 (next, heavier)** — converge the rule model: bring the sequence/Glossary authoring into
  the Wizard's Rules step so the guided path is as expressive as Quick; keep the standalone Builder;
  migrate the Wizard's save/diagnostics/fingerprint carefully, preserving every saved strategy.

(Superseded line) folding the builder into the wizard's Rules step = Phase 2 above.

Then optionally **Phase 4** — AI "describe-it" (NL → state graph) on top of the deterministic
compiler.

## Helper

`php artisan lab:seed-verdict-demo {email}` seeds one complete NIFTY·m5 strategy + locked thesis
so the whole pipeline (Definition → Backtest → Verdict → Ledger) is populated for live testing.
