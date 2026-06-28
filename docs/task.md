# Active focus — Strategy Lab · discretionary-strategy authoring (Phase 3 polish)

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
- folding the builder into the wizard's Rules step

Then optionally **Phase 4** — AI "describe-it" (NL → state graph) on top of the deterministic
compiler.

## Helper

`php artisan lab:seed-verdict-demo {email}` seeds one complete NIFTY·m5 strategy + locked thesis
so the whole pipeline (Definition → Backtest → Verdict → Ledger) is populated for live testing.
