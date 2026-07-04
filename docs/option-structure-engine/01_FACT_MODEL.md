# 01 · Fact Model — Option Structure facts

Answers **Q1 (what are the immutable facts)**, **Q3 (the Swing→BOS→OB equivalent)** and **Q5 (primary
vs derived)**. Every fact uses the shared envelope (`docs/smc-engine-clasic/03`) under the `option.*`
namespace; only the payloads differ from Price Structure.

## 1 · The unit of time is a capture, not a candle

Price Structure's atom is a bar. Option Structure's atom is an **OptionChainCapture** — one snapshot of
the chain at a cadence tick (5-min). A capture has an index (its ordinal in the session/series) and a
timestamp; facts anchor to it exactly as price facts anchor to a bar. Scope key: `(underlying, series/
expiry, cadence)`.

## 2 · The four layers (mirror of Price Structure)

```
Layer 1  Primitives     (one capture)      call/put walls · band · concentration · spot-pos · gap ·
   ↓                                        max-pain · PCR · DTE          ← PrimitiveBuilder already computes these
Layer 2  Dynamics        (across captures)  wall migration · defend/cover intent · gap-trend ·
   ↓                                        spot-crossed-wall · wall-broken
Layer 3  Regime          (archetype)        at_support · at_resistance · compression · expansion ·
   ↓                                        pinned · diffuse            ← MK-1 archetype engine
Layer 4  (Lens, not a fact) Salience — which facts surface (MK-1_SALIENCE); interpretation, not detection
```

Strict dependency, like Price Structure: Dynamics read Primitive facts + captures; the Regime reads
Primitive + Dynamics facts. No layer re-derives a lower one.

## 3 · The Swing → BOS → Order Block equivalent (Q3)

The intuition maps cleanly — the option chain has structure too, just expressed in open interest and
walls rather than swings and candles:

| Price Structure | Option Structure | Meaning |
|---|---|---|
| **Swing high/low** (a key level) | **Call/Put Wall** (`option.call_wall`, `option.put_wall`) | The structural levels — the highest-OI strikes that price respects |
| **BOS / CHoCH** (structure broke) | **Wall broken · Spot-crossed-wall · Wall migration** (`option.wall_broken`, `option.spot_cross`, `option.wall_migration`) | The chain's structure changed — a defended level failed or moved |
| **Order Block** (defended supply/demand zone) | **Defended Wall** (`option.wall_defend`) + the **band/gap** as the tradeable zone | Where dealers are defending — the option-chain "supply/demand" |
| **Trend / regime** | **Archetype** (`option.archetype`) | The current structural state (pinned, compressing, at support…) |

So: **Wall ≈ Swing**, **Wall-broken/migration ≈ BOS**, **Defended wall ≈ Order Block**, **Archetype ≈
Trend**. A trader's "price is pinned between the call and put walls" is the option analogue of "price is
ranging between structure."

## 4 · Primary vs derived (Q5)

**Primary — computed from a single capture (+ that day's frozen-open baseline):**
- `option.call_wall` / `option.put_wall` — level + OI (`price_ref` = level; attrs: oi, strike).
- `option.band` — the relevant strike band (`price_ref` = zone {low, high}; attrs: reason target/floor/cap).
- `option.concentration` — call-side / put-side OI concentration + clarity (attrs).
- `option.spot_position` — spot within [put_wall, call_wall] (attr: 0–1, out-of-band flag).
- `option.gap` — call_wall − put_wall (attr: points, moneyness).
- `option.max_pain` — level + distance from spot.
- `option.pcr` — put/call ratio.
- `option.dte` — days to expiry of the active series.

These are exactly the `PrimitiveSet` fields — each promoted to a fact.

**Derived — from multiple captures or lower facts:**
- `option.wall_migration` — a wall moved between captures (direction + magnitude; derives from two
  `call_wall`/`put_wall` facts).
- `option.wall_intent` — `defending` / `covering`, vs the frozen-open baseline (the existing intent calc).
- `option.gap_trend` — `narrow` / `widen` / `flat` across captures.
- `option.spot_cross` — spot crossed a wall since the prior capture (a structural event).
- `option.wall_broken` — a lifecycle fact: a defended wall failed.
- `option.archetype` — the classified regime (derives from primitives; MK-1 archetype engine).

Primary facts are pure per-capture; derived facts reference their inputs via the Structure Graph.

## 5 · Lifecycle & event sourcing

Same rule as Price Structure (`05`): a wall's life (built → defended → broken) is a sequence of
immutable facts, not a mutable flag. "Is this call wall still defended as of capture T?" is a
projection over `option.wall_defend` / `option.wall_broken` facts with `confirmed_at ≤ T`. An archetype
*transition* is a new `option.archetype` fact; the "current regime" is the latest one as-of-T. This is
what makes an as-of-T backtest over the chain honest and non-repainting.

## 6 · The two clocks for chain facts (no look-ahead)

- A **primary** fact `formed_at = confirmed_at = its capture` — a single-capture measurement is knowable
  the moment that capture lands.
- A **derived/dynamics** fact `formed_at =` the capture it describes, `confirmed_at =` the *later*
  capture that made it knowable (e.g. a migration is only known once the second capture exists).

The Query Engine enforces `confirmed_at ≤ as-of`, so a cross-engine strategy at price-bar T can only
see option facts whose capture was knowable by T (the alignment rule lives in `04 §4`).

## 7 · What is explicitly NOT a fact here

- **Salience / "what to show"** — a Lens (`MK-1_SALIENCE`), applied to facts; not detection.
- **Coaching language / verdict cards** — interpretation surfaces, downstream of facts.
- **Greek-flow / dealer-gamma** — a *future* fact family (`option.gamma_*`); left out of MVP until
  capture + a use-case earn it (CTO scope, `00 §6`).

## 8 · Reuse vs New

- **Reuse:** the universal fact envelope, two-clock model, event-sourced lifecycle, Structure Graph and
  layer discipline — all inherited from the Price Structure kernel unchanged. The primary-fact *math*
  is the existing `PrimitiveSet`; the archetype *math* is the existing MK-1 cascade.
- **New:** only the `option.*` fact **types and payloads**, and the Swing→BOS→OB *mapping* onto option
  structure (Wall/wall-broken/defended-wall/archetype). No new fact *mechanism* is introduced — this
  document defines a vocabulary on an existing model.
