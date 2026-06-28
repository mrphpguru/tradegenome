# Strategy Builder — Architecture Review & Design of Record

> **Status: design approved; implementation started (Phase 1 — Process model + compiler).**
> This supersedes the Rules-page authoring model in `STRATEGY_LAB_UX.md` §5. It does NOT
> replace the validation spine (Thesis → Backtest → Verdict → Ledger), which is kept as-is.

## The question this answers

*Is the current Rule-Authoring model the correct abstraction for discretionary trading
strategies?* **No** — it is correct for *systematic, single-bar* strategies, but those are a
**special case** of the right model. So this is an **evolutionary** change: keep the spine,
generalise the model, replace one UI.

## 1 · Current architecture assessment

| Component | Verdict | Why |
|---|---|---|
| Strategy Intent | **Keep** | Orthogonal to authoring. |
| Thesis (Phase 2) | **Keep** | Pre-registration spine; sits above rules. |
| Rules Authoring (UI) | **Replace** | A 1:1 mirror of the parser — the actual defect. Demote to an "advanced/raw" editor. |
| Rule DSL | **Modify (extend)** | A fine *compilation target*. Add vocabulary (OHLC, anchors, structural risk); old rulesets still parse. |
| Rule Engine (`StrategyEvaluator`/`ConditionEvaluator`) | **Modify (extend)** | `ConditionEvaluator` is reused unchanged as the per-transition *guard*; only the entry/exit loop generalises to a state-machine walker. |
| Backtest Engine | **Keep** | Consumes `TradeEvent`s; indifferent to how entry was decided. |
| Capital Simulator | **Keep** | Pure costs/sizing. |
| Verdict Engine (Thesis-vs-Reality, PF-by-regime, Ledger) | **Keep** | Sits above the ruleset. |
| Expressibility / Coverage probe | **Modify** | Validate a *sequence* compiles, not just a flat rule. |

**One replacement, four extensions, the rest kept** — the bulk of the investment is preserved.

## 2 · Root cause

Ranked: **Domain model (root) → Rule engine (stateless) → DSL (missing primitives) → UI (exposes
the wrong model).** The model treats a strategy as a *stateless boolean predicate*
`{entry, exit-barriers}`; a discretionary strategy is a *stateful, ordered sequence with named
bar anchors* ("the rejection candle", "the previous candle"). Missing primitives + a stateless
engine + a parser-shaped UI are all symptoms of that one model choice. **It is not, primarily,
a UI problem.**

## 3 · Canonical strategy model — a guarded finite-state machine over bars

Source of truth = a **directed graph of states with guarded transitions and named anchors**,
terminating in entry → managed position → exit. Boolean rules are the **1-state degenerate
case** (which is why migration is evolutionary). It subsumes every required future:

- **discretionary** → sequential setups with anchors + invalidation (native).
- **systematic** → a 2-state machine (Flat → InPosition on a boolean) = today's engine.
- **options** → an `Enter` transition builds a multi-leg position; the machine governs *when*.
- **multi-timeframe** → guards reference conditions on another timeframe.
- **AI-generated** → the AI emits a state graph — a structured, deterministic target.

The DSL ruleset becomes the **serialisation/compilation** of this machine.

## 4 · The grammar (what the trader composes)

A tiny, fixed set of **step-verbs** — every strategy is a different arrangement:

`Context · Wait-for · Mark (anchor) · When → Enter · Stop/Target/Exit` + two modifiers
(`reset`/invalidation, `timeout`). The **vocabulary grows** (operands: OHLC, colour, indicators,
levels, anchors, cross-TF; risk: structural / ATR / % / RR-multiple; a reusable **Glossary** of
defined terms like "rejection candle"). The grammar, builder, and downstream spine never change;
only the vocabulary grows — that is the evolutionary property.

### Worked example — "EMA-5 rejection short" (NIFTY 5m)
```
① CONTEXT   Short · NIFTY · 5m · EMA(5)
② WAIT FOR  price extended above EMA5; candles close without their low touching it
③ MARK      the first "rejection candle"  → «rejection»   (defined via wick/body sliders)
④ WHEN      next candle is red AND closes below «rejection».low  → ENTER SHORT
⑤ STOP      high of the candle before entry
⑥ TARGET    1 : 6
   reset: if price touches EMA5 before ④;  timeout: 5 bars
```
The same six verbs express a 15m pullback long, an EMA crossover (3 cards), an ORB (time-window
anchors + session exit), and a multi-timeframe filter — see the archetypes in the review thread.

## 5 · Final recommendation

1. **Original direction:** right for the validation spine, wrong for the authoring model.
2. **Correct assumptions:** pre-registration + immutable thesis + grade-against-reality;
   DSL-as-compilation-target; descriptive/evidence-gated; definition separate from outcome.
3. **Wrong assumptions:** strategy = stateless boolean; traders should author the DSL; *more
   operators* would close the gap; single-bar/single-timeframe.
4. **Smallest unlock:** one new layer (**Strategy Process** / state graph as source of truth) +
   generalise the evaluator to a guarded state machine + add the **named-anchor** primitive.
5. **Build first:** the Process model + a **compiler that round-trips the existing strategies to
   the current DSL** with identical backtests — prove "1-state = today" before any new primitive
   or UI. **AI is NOT required to deploy a first strategy** — a deterministic guided/visual
   builder suffices; AI is an optional later accelerator that *depends on* this deterministic
   foundation.

## 6 · Migration phases

- **Phase 1 (current):** `StrategyProcess` model + `ProcessCompiler` → existing DSL, proven by a
  round-trip test (a Process backtests identically to a hand-written ruleset). No UI, no AI, no
  new engine primitives. *De-risks everything.*
- **Phase 2 (evaluator done):** **named anchors + the sequential state-machine walk + structural
  stop + R-multiple target** — `SequenceEvaluator`, a sibling to `StrategyEvaluator` that runs a
  multi-step Process directly and emits the same `TradeEvent[]`. (OHLC operands + candle colour
  already existed — the engine series carries `open/high/low/close/volume/time`, so `close < open`
  etc. work today.) Remaining Phase-2 integration: route sequential Processes through the
  evaluator inside `LabBacktestService`.
- **Phase 3 (v1 done):** the **Strategy Builder** sequence canvas — `/admin/lab/strategies/build`
  (`Lab\StrategyBuilder`): stack Wait-for · Mark · Enter-when step-cards + a Risk plan, save → a
  stored `StrategyProcess` → backtests via the state-machine evaluator. *The trader deploys their
  real strategy here, no AI.* **Invalidation/timeout controls shipped 2026-06-28** (reset-if-ANY
  condition rows + a "give up after N bars" field → `process->reset` / `timeoutBars`; gated on the
  engine fix in §7). **Candle-pattern Glossary shipped 2026-06-28** (§7.2): candle-geometry
  primitives (`body` · `range` · `upper_wick` · `lower_wick` + range-relative `*_pct`) as engine
  operands, plus reusable **defined terms** — name a candle shape («rejection») once via wick/body
  sliders, reference it from any step as `{term:name}`, expanded to those primitives at evaluate
  time (`process->glossary`). **Operand pickers shipped 2026-06-28**: the left side of every
  comparison is a grouped `<select>` (Price · Candle shape · your Indicators · Marked candles, via
  `StrategyBuilder::operandGroups()`), the right side a `<datalist>` of the same operands that still
  accepts a typed number — so a misspelled operand can't silently compile to a dead rule. Remaining
  Phase-3 polish: folding the builder into the wizard's Rules step.
- **Phase 4 (optional):** AI "describe-it" — NL → state graph, on top of the deterministic
  compiler + clarify loop.

Nothing downstream of the ruleset changes across any phase. Existing rulesets keep running.

## 7 · Known findings (surfaced encoding the real EMA-5 rejection short, 2026-06-28)

Encoding the owner's own strategy end-to-end (now persisted as strategy #9 for `carol`,
faithful: `low > ema5` wait · red rejection candle · `close < open AND close < rej.low`
enter · stop `previous.high` · target 1:6) confirmed the model works — 11 trades over the
available NIFTY m5 candles — and surfaced two concrete Phase-3 specs:

1. **`reset` (invalidation) was self-defeating — FIXED 2026-06-28.** `SequenceEvaluator` checked
   `reset` *before* the step on every pre-entry bar. For a short rejection setup, `reset = price
   touches EMA5` produced **0 entries**: by the time the entry candle *closes below* `rej.low`,
   its low has already crossed back through EMA5, so the reset fired on the very bar the entry
   should trigger and tore the setup down. **Fix:** the entry trigger now has *priority over
   invalidation on its own bar* — if `EnterWhen` fires this bar, neither `reset` nor `timeout`
   may pre-empt it; reset/timeout still tear down the setup on any *non-triggering* bar (including
   while parked on `EnterWhen` awaiting the trigger). On the real corpus this filtered the EMA-5
   short from 12 → 3 disciplined setups (only the clean extensions). Regression-tested:
   `SequenceEvaluatorTest::test_entry_trigger_has_priority_over_an_overlapping_invalidation` +
   `…tears_down_a_half_built_setup_before_the_trigger`.

2. **"Rejection candle" is only approximable as a red candle (`close < open`). — ADDRESSED
   2026-06-28 (Glossary).** The engine now carries candle-geometry primitives — `body`, `range`,
   `upper_wick`, `lower_wick`, and the range-relative `upper_wick_pct` / `lower_wick_pct` /
   `body_pct` (each in [0,1], since the evaluator compares operands/constants but can't multiply
   two operands, so proportion is the slider-addressable form). On top of them sits the **Glossary**:
   a `process->glossary` map of named terms (e.g. «rejection» = `upper_wick_pct ≥ 0.5 AND
   body_pct ≤ 0.3`), authored in the builder with wick/body sliders and referenced from any step as
   `{term:'rejection'}`. `SequenceEvaluator::expandGlossary()` lowers each reference to its tree
   before parsing (recursive, cycle-guarded; an unknown term → empty ANY group → never fires).
   The rejection-short example now Marks a real «rejection» candle, not just a red one. Tested:
   `SequenceEvaluatorTest::test_candle_geometry_primitives_gate_a_wick_rejection_mark` +
   `…glossary_term_expands_to_candle_geometry_conditions`.
