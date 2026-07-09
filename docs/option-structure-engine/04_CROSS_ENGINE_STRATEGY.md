# 04 · Cross-Engine Strategy Integration

Answers **Q6 (how it integrates with Strategy Factory)** — and this is where the whole bet pays off.
Because Price Structure was built family-driven on the shared substrate, Option Structure plugs in as a
second fact provider and **cross-engine strategies become expressible with almost no new strategy
machinery.**

## 1 · The three seams that already exist

The Price Structure build deliberately created exactly the seams this needs:

1. **Family-driven condition schema** — the Structure Strategy Builder already renders its condition
   forms from a `FamilyConditionSchema` resolved by family. Option Structure = one more schema.
2. **Fact-query strategies** — a strategy is a set of conditions evaluated as-of-T against the store,
   never candles. Adding option conditions = adding evaluators, not a new engine.
3. **Backtest ≡ Forward parity** — one shared `StructureStrategyEvaluator::step()` drives both. Extend
   the evaluator to resolve option conditions and cross-engine strategies inherit parity for free.

## 2 · The Option condition schema

Register an `option_structure` (or fold into a cross-engine) `FamilyConditionSchema` exposing option
conditions over the facts of `01`, e.g.:

```
Option.CallWallBuilding()       call-wall OI rising vs baseline (wall_intent = defending, call side)
Option.PutWallDefending()       put-wall defended (support)
Option.AtSupport() / AtResistance()   archetype = at_support / at_resistance
Option.Pinned() / Compression() / Expansion()   archetype = that regime
Option.GapNarrowing() / GapWidening()   gap_trend
Option.SpotCrossedWall(dir)     spot_cross event within lookback
Option.PcrExtreme(side)         pcr beyond a band
Option.MaxPainAbove/Below()     spot vs max-pain
```

Each compiles to an as-of-T query over the Option Structure Store — exactly like the price conditions
compile over the Price Structure Store.

## 3 · Cross-engine strategies (the differentiator)

A strategy's condition list may mix namespaces:

```
name: "Support Reclaim (cross-engine)"
entry:
  Price.BOS(bull, lookback: 4)          # price broke structure up
  Price.PriceInOrderBlock(bull)         # into an unmitigated demand OB
  Option.AtSupport()                    # chain says we're at a put-wall support regime
  Option.PutWallDefending()             # dealers defending the level
  Behavior.NotRevengeTrading()          # (future engine)
logic: all
risk: 1:2 RR
```

This runs on the **existing** `StructureStrategyEvaluator` + `FactBacktester` / `ForwardEvaluator` —
the same builder, backtest, forward, parity. The only additions are (a) the option evaluators and
(b) the temporal-alignment rule below. **No new strategy engine, no new backtest UI.**

## 4 · Temporal alignment — the one genuinely new rule

Price bars (m5) and option captures (5-min) tick on different clocks and cadences. A cross-engine
strategy is evaluated on the **price strategy's bar T**; option conditions must resolve against the
**latest option capture whose `confirmed_at ≤ T`'s wall-clock**. This is the multi-scope alignment
already anticipated for Price Structure (`docs/smc-engine-clasic/16`, `30 §4`) — extended across
engines. The rule (frozen here):

> A cross-engine condition at price bar T sees only facts (from any engine) with `confirmed_at`
> wall-clock ≤ T's close. No option fact from a capture that had not yet landed at bar T is visible.

This preserves the no-look-ahead guarantee across engines and is what keeps cross-engine backtests
honest. It is enforced at the UTQL/evaluator layer, once, for all cross-engine strategies.

## 5 · How it reaches the substrate: UTQL provider

Option Structure implements the Fact Substrate contract (`docs/smc-engine-clasic/24`) — namespace
`Option`, a fact/condition catalog, and an as-of-T resolver (its Query Engine). It registers as UTQL
provider #2 (Price Structure is #1). The Strategy Factory depends on UTQL, not on either engine — so
adding Option Structure changes no strategy code; every strategy can immediately use `Option.*`.

## 6 · Honest gaps to close (in build order)

1. **Extend the evaluator to resolve conditions from a family/namespace registry**, so `Option.*`
   conditions dispatch to the option evaluators (today `StructureConditionEvaluator` is price-only).
2. **Implement the temporal-alignment resolver** (§4) — align capture clock to bar clock.
3. **Cross-engine backfill for backtests** — both stores must have facts over the test window; option
   coverage is gated on MSC-0 capture continuity, so early cross-engine backtests run on the dense
   captured sessions only.
4. **Option condition schema + evaluators** — the new detection-consuming code.

None of these is a rearchitecture; each is an additive extension of a seam that already exists.

## 7 · Why this is the moat

A single deterministic strategy that says *"price broke structure into a demand zone, the option chain
is defending support, and I'm not revenge-trading"* — backtested honestly, forward-tested with parity,
across three independent market-intelligence engines — is something essentially no retail platform can
express. The architecture makes it additive. That is the payoff of building Price Structure the way we
did.

## 8 · Reuse vs New

- **Reuse:** the family-driven Strategy Builder, the fact-query `StructureStrategyEvaluator`, the
  `FactBacktester` / `ForwardEvaluator`, the Backtest ≡ Forward parity, and UTQL — every strategy-side
  component, unchanged. A price-only strategy behaves identically to today.
- **New (additive, not a change):** an Option `FamilyConditionSchema` + evaluators, condition-namespace
  dispatch, and the cross-clock temporal-alignment resolver (`§4`). These extend the evaluator with a
  strict superset of behaviour; they modify no existing path (`09`).
