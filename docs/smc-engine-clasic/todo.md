STATUS (2026-07-04): Architecture design-of-record written → `00_ARCHITECTURE.md`. Engine lives at
`app/Domain/MarketData/Structure/` (methodology-neutral facts; `structure_smc` family interprets).
- ✅ Layer 1 · Swing Engine (detection) — `SwingDetector` (strict fractals, Internal/External via two
  strengths, **no look-ahead** via confirmation lag) + `Swing` DTO + `SwingKind`/`SwingScope` enums.
  Pure & deterministic. Tests: `SwingDetectorTest` 5 green.
- ⬜ Next: persist Layer 1 (`structure_swings` table + writer + `structure:build`), then Layer 2
  (Structure: HH/HL/LH/LL → BOS/CHoCH → Trend) from swing facts.

--- original Phase 1 spec below ---

Phase 1

I would intentionally keep Phase 1 very small.

Layer 1 — Swing Engine
Swing High

Swing Low

Internal Swing

External Swing
Layer 2 — Structure Engine
Higher High

Higher Low

Lower High

Lower Low

BOS

CHoCH

Trend
Layer 3 — Liquidity
Equal High

Equal Low

Liquidity Pool

Liquidity Sweep
Layer 4 — Imbalance
FVG

Inverse FVG

Gap

Balanced Range
Layer 5 — Order Flow
Order Block

Breaker

Mitigation Block

Rejection Block

Notice something important:

Every layer depends only on the previous layer.

Swing

↓

Structure

↓

Liquidity

↓

Imbalance

↓

Order Block

That means each layer can be tested independently.

This is where TradeGenome can become very different

Don't build an "indicator."

Build a Price Structure Database.

Instead of just drawing BOS on a chart, store every detected structure as a first-class entity.

For example:

Swing
---------
id
symbol
timeframe
price
type

Structure
---------
type = BOS

direction = Bullish

broken_level

strength

created_at

Liquidity
----------
Equal High

Sweep

Pool Size

OrderBlock
-----------
origin BOS

range

mitigated

invalidated

Then the Strategy Factory doesn't need to recalculate anything.

A strategy simply asks:

BOS occurred

AND

Untouched Bullish Order Block exists

AND

Price entered block

AND

No liquidity sweep above

THEN

Buy

The engine answers those queries from structured data rather than repeatedly scanning candles.

One architectural refinement

I would also separate detection from interpretation.

Candles
    │
    ▼
Primitive Engine
    │
    ├── Swings
    ├── BOS
    ├── FVG
    ├── Order Blocks
    ├── Liquidity
    │
    ▼
Primitive Store
    │
    ├──────────────┬───────────────┐
    ▼              ▼               ▼
Strategy Factory  AI Coach   Chart Overlay

This is the same philosophy you've already adopted for MSC:

Capture first
Store immutable facts
Let higher layers interpret them

That separation is one of the strongest architectural patterns in your project. It keeps the detection engine deterministic and reusable while allowing multiple consumers (backtesting, forward testing, AI explanations, chart rendering, and future strategy generation) to build on the same canonical dataset.