# 01 · Engine Overview

The 10,000-ft picture. Details live in the referenced docs; this is the map.

## 1 · The pipeline

```
             ┌───────────────────────────────── detection (deterministic, no consumers known) ──┐
Candles ──►  Detector L1 ─► Detector L2 ─► Detector L3 ─► Detector L4 ─► Detector L5
(OHLCV,        Swing         Structure      Liquidity      Imbalance      Order Flow
 1 symbol ·      │  emits facts   │              │              │              │
 1 timeframe)    ▼               ▼              ▼              ▼              ▼
             ┌───────────────────────── Price Structure Store (append-only fact log) ───────────┐
             │  immutable, versioned, event-sourced facts  +  materialized projections          │
             └──────────────────────────────────┬────────────────────────────────────────────── ┘
                                                 │  temporal, as-of-T queries (no look-ahead)
                                    ┌────────────▼─────────────┐
                                    │  Structure Query Engine  │
                                    └────────────┬─────────────┘
        ┌──────────────┬───────────────┬─────────┴────────┬───────────────┬──────────────┐
        ▼              ▼               ▼                  ▼               ▼              ▼
   Strategy       AI Coach        Chart Overlay     Backtest/Forward   Automation     Research
   Factory        (Lens:          (renders facts)   (as-of-T facts)    (as-of-T)      (queries)
   (Lens: SMC)    explanations)
```

Two hard boundaries:

- **Detectors know nothing downstream.** No detector imports Strategy Factory, AI, automation, or
  even the store's projections. A detector is: *(candles + lower-layer facts) → new facts*. Pure.
- **Consumers never scan candles.** Every consumer reads facts through the Query Engine. The chart
  draws stored facts; the backtest reads stored facts; the strategy asks the store questions.

## 2 · The five detection layers

Strict dependency chain — each layer consumes only the layer below (plus raw candles). This is what
lets each be built, versioned and tested in isolation (`09`–`13`).

| Layer | Engine | Emits (fact types) |
|---|---|---|
| 1 | Swing | SwingHigh, SwingLow (Internal / External) |
| 2 | Structure | HigherHigh, HigherLow, LowerHigh, LowerLow, BOS, CHoCH, TrendState |
| 3 | Liquidity | EqualHigh, EqualLow, LiquidityPool, LiquiditySweep |
| 4 | Imbalance | FVG, InverseFVG, Gap, BalancedRange |
| 5 | Order Flow | OrderBlock, Breaker, MitigationBlock, RejectionBlock |

Layers 3–5 do **not** re-derive swings; they query Layer-1/2 facts. A liquidity sweep is defined in
terms of an equal-high fact and a swing that pierced it — never in terms of raw candles alone.

## 3 · Facts

Everything the platform produces is a **Fact** (`03`): a typed, immutable, versioned record scoped
to `(symbol, timeframe)`, stamped with the bar it formed on and the bar it became *knowable* on
(`confirmed_at`). Facts reference lower facts, forming the **Structure Graph** (`04`). Facts are
never mutated; a later development (an order block getting mitigated) is a *new* fact, and current
state is a **projection** over the fact log (`05`).

## 4 · Store & query

- **Store** (`06`): an append-only fact log (the truth) plus materialized projections (the fast
  path — e.g. "latest unmitigated bullish order block per symbol/timeframe").
- **Query Engine** (`07`): the only way in. All queries are **temporal** — evaluated *as of* a bar
  index / timestamp — and the engine refuses to return any fact whose `confirmed_at` is later than
  the as-of point. No consumer can accidentally look ahead.

## 5 · Methodologies as Lenses

A methodology (SMC, ICT, Wyckoff, …) is a **Lens** (`08`): a registered interpreter that composes
fact queries into methodology-specific meaning. SMC is Lens #1. Lenses live *outside* detection;
adding one touches no detector and no fact.

## 6 · Cross-cutting properties (all enforced centrally)

Deterministic · versioned · immutable · re-derivable · reproducible · backtest-honest · no
repainting · no look-ahead · methodology-neutral · horizontally expandable (new fact types) ·
vertically extensible (new layers, new Lenses). Each has an owning doc in Tier 3.

## 7 · Where it sits

The Price Structure Store is one instance of the shared **Fact Substrate** (`24`) that also underlies
the Option Structure (MSC), Behavior, Execution and AI stores — same envelope, versioning and
temporal query contract across all five.
