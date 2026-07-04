# Classic Candle-SMC Engine — Architecture (design of record)

> Status: **Phase 1, in build.** Layer 1 (Swing Engine) is the first slice.
> Scope: classic **candle** Smart-Money-Concepts (price-action structure). This is **not** the
> MSC option-chain engine (`PrimitiveBuilder` / walls / archetypes) — that reads the option chain;
> this reads OHLC candles. The two never share primitives; they may later share a chart surface.

## 1 · The core idea — a Price Structure Store, not an indicator

We do **not** build an SMC "indicator" that redraws BOS/order-blocks on a chart. We build a
**deterministic engine that detects price-structure facts and stores each one as a first-class,
immutable entity.** Higher layers and consumers then *query* those facts instead of re-scanning
candles.

```
Candles (OHLC, one instrument · one timeframe)
    │
    ▼
Structure Engine  (pure, deterministic detectors — Layers 1→5)
    │  emits immutable facts
    ▼
Price Structure Store  (Swing · Structure · Liquidity · Imbalance · OrderBlock rows)
    │
    ├───────────────┬──────────────┬────────────────┐
    ▼               ▼              ▼                ▼
Strategy Factory   AI Coach   Chart Overlay   Forward/Backtest
(structure_smc)   (explain)   (render facts)  (query facts)
```

This mirrors the discipline already proven in MSC: **capture first, store immutable facts, let
higher layers interpret.** Detection is deterministic and reusable; interpretation lives in the
consumers. The Strategy Factory's `structure_smc` family is one consumer — it asks the store
questions ("is there an untouched bullish order block that price just entered?") and never runs
detection itself.

## 2 · Detection ≠ interpretation

| | Detection (this engine) | Interpretation (consumers) |
|---|---|---|
| Owns | *What happened*: a swing formed, BOS at 22,140, a bullish OB at 22,050–22,075 | *What to do*: enter, avoid, grade, explain |
| Property | Pure, deterministic, versioned, re-derivable, **no look-ahead** | Strategy-, coach-, or UI-specific |
| Output | Rows in the Price Structure Store | Signals / trades / prose / drawings |

Because detection is deterministic and stored, a strategy backtest and a live forward-test and an
AI explanation all read the **same canonical facts** — they can never disagree about "was there a
BOS here."

## 3 · The five layers (strict dependency chain)

Each layer consumes **only the previous layer's facts** (plus the raw candles). This is what lets
every layer be built and tested in isolation.

```
Layer 1  Swing        Swing High · Swing Low · Internal · External
   ↓
Layer 2  Structure    HH · HL · LH · LL · BOS · CHoCH · Trend
   ↓
Layer 3  Liquidity    Equal High · Equal Low · Liquidity Pool · Liquidity Sweep
   ↓
Layer 4  Imbalance    FVG · Inverse FVG · Gap · Balanced Range
   ↓
Layer 5  Order Flow   Order Block · Breaker · Mitigation Block · Rejection Block
```

Phase 1 delivers the layers bottom-up. Layer 1 first, because everything else stands on swings.

## 4 · Non-negotiable properties

1. **Deterministic.** Same candles + same config version → byte-identical facts. No randomness,
   no wall-clock, no floating drift beyond bcmath/`round` discipline.
2. **No look-ahead (confirmation lag).** A swing at bar *i* uses *k* bars to its right to confirm.
   It becomes *knowable* only at bar `i + k`. Every stored fact records the index at which it was
   confirmed, so a backtest as-of bar *T* sees only facts with `confirmed_at_index ≤ T`. This is
   the property that stops SMC "repainting" and keeps backtests honest.
3. **Re-derivable & versioned.** Facts carry `detector_version` + `params_version`. Bump a version
   → recompute; never silently mutate. Facts are cheap to rebuild from candles, so the store is a
   cache of truth, not a source of truth.
4. **Null over fabrication.** A primitive that cannot be computed is absent (with a reason), never
   a guessed value — same rule as the MSC PrimitiveBuilder.
5. **One instrument · one timeframe per run.** Multi-timeframe confluence is a *consumer* concern
   (query two timeframes' facts), not a detector concern.

## 5 · The store (data model — designed, built per layer)

One table per layer, each row an immutable fact scoped by `instrument` + `timeframe`. Additive
migrations, one per layer as it lands. Sketch (final columns finalized at each layer's build):

- **`structure_swings`** — `instrument, timeframe, bar_index, ts, price, kind(high|low),
  scope(internal|external), strength, confirmed_at_index, detector_version, params_version`.
- **`structure_events`** — HH/HL/LH/LL/BOS/CHoCH: `from_swing_id, to_swing_id, type, direction,
  broken_level, confirmed_at_index, …`.
- **`structure_liquidity`** — equal highs/lows, pools, sweeps: `price/zone, kind, swept(bool),
  swept_at_index, …`.
- **`structure_imbalances`** — FVG/gap: `top, bottom, direction, filled(bool), filled_at_index, …`.
- **`structure_order_blocks`** — `origin_event_id, top, bottom, direction, mitigated, invalidated,
  …`.

Foreign keys point *down* the layer chain (an order block references the BOS event that created
it; an event references its two swings), never up. Deleting/rebuilding a layer cascades cleanly.

Storage lands **when a layer has consumers**; Layer 1 ships the detector + DTO first (pure,
testable), then persistence. We do not build all five tables up front (YAGNI).

## 6 · Placement & naming

- Engine lives at **`app/Domain/MarketData/Structure/`** (candle-derived, sits beside candles and
  the existing MSC primitives). Named `Structure` — the *facts* are methodology-neutral price
  structure; "SMC" is the strategy family that interprets them (`ExecutionFamily::StructureSmc`).
- **Reconciliation with existing code:** `MarketData/Liquidity/` already detects swing pivots, but
  emits them as `LiquidityZone` candidates coupled to the MK-1 liquidity cockpit — not reusable
  structure facts. The new `Structure` engine is the canonical swing/structure source; the
  Liquidity cockpit can later consume `Structure` swings instead of its own detectors. We do **not**
  fork a second liquidity model — Layer 3 here is SMC liquidity (equal highs / sweeps), distinct
  from the OI-liquidity cockpit.

## 7 · Strategy Factory integration (the payoff)

Registering `structure_smc` = one `CapabilityProvider` + one `Cloner` (the Factory seam is already
built). An SMC strategy is expressed as a **query over stored facts**, e.g.:

```
BOS bullish confirmed
AND untouched bullish Order Block exists
AND price entered the block
AND no liquidity sweep above since the BOS
THEN long
```

The state-machine that already powers `sequential_process` evaluates this — the new work is the
**fact vocabulary** (structure operands/terms), not a new execution engine. Backtesting reuses the
existing candle warehouse (1.8M candles, 8 instruments) — this family is validatable today.

## 8 · Phase 1 build order

1. **Layer 1 · Swing Engine** — `SwingDetector` (pure, strict-fractal, internal/external, no
   look-ahead) + `Swing` DTO + tests. ← *first slice, in build.*
2. Persist Layer 1 (`structure_swings` + writer + a `structure:build` command).
3. **Layer 2 · Structure Engine** — HH/HL/LH/LL → BOS/CHoCH → Trend, from swing facts.
4. Layers 3→5 in order, each: detector → tests → persistence.
5. Register `structure_smc` in the Strategy Factory (provider + cloner + fact vocabulary) once
   Layers 1–2 (and enough of 3–5 for a real setup) exist.

## 9 · Explicit non-goals (Phase 1)

- No chart-rendering UI yet (facts first; the overlay is a later consumer).
- No multi-timeframe confluence engine (a consumer concern).
- No AI explanations yet (AI Coach consumes the store later).
- No probabilistic "strength scores" beyond deterministic, defined measures (e.g., swing strength =
  confirmation bars). No machine-learned weights.
