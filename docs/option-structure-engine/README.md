# Option Structure Engine (MSC) — Architecture Package

> **Design-only. Architecture first, code second.** This is the second core engine after the Price
> Structure Platform, and the one that differentiates TradeGenome: the ability to combine **Price
> Structure + Option Structure** facts in a single deterministic strategy. No code until this package
> is reviewed.

## The bet

Price Structure reads candles and emits immutable price-structure facts. **Option Structure reads the
option chain and emits immutable option-structure facts on the *same* Fact Substrate.** A strategy
then composes across both:

```
WHEN  Price.BOS(bull)  AND  Option.CallWallBuilding()  AND  Option.AtSupport()  THEN  BUY
```

The long-term moat is not automated execution — it is **fusing multiple deterministic market-
intelligence engines into one strategy**. This engine is the second of those.

## This is a reframe, not a greenfield build

MSC already exists as design (`docs/MK-1_*`, 11 docs) and partial code:
- `app/Domain/MarketData/Services/PrimitiveBuilder.php` — computes a per-capture `PrimitiveSet`
  (call/put walls, band, concentration/clarity, spot position, gap + gap-trend, wall defend/cover
  intent, DTE, max-pain, PCR). This is Layer-1/2 detection **already written**.
- `OptionChainCapture` model + capture pipeline (the "candles" of this engine).
- `MK-1_ARCHETYPE_ENGINE` / `PRIMITIVE_LAYER_V2` / `SALIENCE_ENGINE` — the classifier + salience design.

This package's job is to **express that work as immutable facts on the shared substrate** (the frozen
`docs/smc-engine-clasic/` kernel), so it becomes a UTQL provider and plugs into the Strategy Factory
exactly like Price Structure did — reusing the family-driven Strategy Builder, the fact-query
backtester and the backtest/forward parity guarantee.

## The six questions this package answers

1. **What are the immutable facts?** → `01_FACT_MODEL.md`
2. **What is the detector pipeline?** → `02_DETECTOR_PIPELINE.md`
3. **What is the equivalent of Swing → BOS → Order Block?** → `01_FACT_MODEL.md §3`
4. **What belongs in the Fact Store?** → `03_STORE.md`
5. **Which facts are primary vs derived?** → `01_FACT_MODEL.md §4`
6. **How does it integrate with Strategy Factory (cross-engine)?** → `04_CROSS_ENGINE_STRATEGY.md`

## Reading order

`00_RECONCILIATION_AND_VISION` → `01_FACT_MODEL` → `02_DETECTOR_PIPELINE` → `03_STORE` →
`04_CROSS_ENGINE_STRATEGY` → `05_ROADMAP`. Read the Price Structure kernel first
(`docs/smc-engine-clasic/03,05,07,24,30`) — this engine inherits it wholesale.

## Status

Architecture in progress. Price Structure Engine V1 is **complete** (detection · validation lab ·
strategy builder · backtest · forward test + parity). Option Structure is the next milestone;
Automation follows once cross-engine strategies are expressible.
