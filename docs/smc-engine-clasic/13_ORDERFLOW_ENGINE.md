# 13 · Layer 5 · Order Flow Engine

## 1 · Purpose

Detect **supply/demand origins** and their fate: order blocks, breakers, mitigation blocks and
rejection blocks. This is the top of the structure stack — the zones traders enter from — and it
consumes every layer below.

## 2 · Why this exists

The order block is the flagship SMC entry object. Detecting it deterministically (as the last
opposing candle before a displacement that broke structure) — and tracking its mitigation/inversion
as immutable lifecycle facts — is what makes "untouched bullish order block" a precise, backtestable
query instead of a hand-drawn box.

## 3 · What belongs here

Fact types (`orderflow.*`), derived from `structure.*` (`10`), `imbalance.*` (`12`), `liquidity.*`
(`11`) + bars:

- `orderflow.order_block` — the last opposing candle (or refined zone) before a displacement leg that
  produced a `structure.bos`. `price_ref` = zone; `direction`; `derived_from` = the BOS (+ optional
  FVG confirming displacement). Bullish OB = last down-candle before an up-move that broke structure.
- `orderflow.mitigation` — lifecycle fact: price returned into an OB's zone (first touch). Projects
  the OB to `mitigated` (`05`).
- `orderflow.breaker` — an OB that was **violated** (price closed through it) and then flips polarity
  (failed demand → supply). Derived from an OB + its violation.
- `orderflow.mitigation_block` — a block formed from a failed swing that price returns to.
- `orderflow.rejection_block` — a wick-based rejection zone (long wicks marking refusal).
- `orderflow.invalidation` — lifecycle fact: OB/breaker structurally invalidated (e.g. CHoCH against
  it) → projects to `invalidated`.

Parameters (versioned): displacement qualifier (min move / FVG-present), OB refinement (full candle
vs body vs FVG overlap), violation rule.

## 4 · What explicitly does NOT belong here

- The lower facts it stands on (Layers 1–4).
- Whether an OB is a *good* trade — Playbook/strategy concern (`32`/`20`).
- Rendering the box — Chart Overlay (`22`).

## 5 · MVP implementation

- `orderflow.order_block` (bullish/bearish, BOS-anchored, displacement-qualified) + `mitigation` +
  `invalidation` lifecycle. This trio makes "untouched OB", "OB mitigation", "breaker retest"
  (with breaker in Phase 2) expressible.
- Breaker, mitigation block, rejection block = Phase 2.

## 6 · Future evolution

- **Phase 2:** breaker, mitigation block, rejection block; OB refinement modes.
- **Future:** volume-profiled order blocks, propulsion/ mitigation-strength attributes — additive.

## 7 · Dependencies

`10` Structure (BOS — the anchor) · `12` Imbalance (displacement/FVG) · `11` Liquidity (sweep-origin
OBs) · `03`/`05`/`06`/`07`. The richest consumer of the graph (`04`). Feeds Playbooks directly.

## 8 · Risks

- **OB definition variance** (full candle vs body vs FVG). Mitigation: one documented MVP rule,
  versioned; alternatives as coexisting versions, compared by validation.
- **State explosion** — many OBs, most quickly mitigated. Mitigation: projections keep only `live`
  OBs hot (`06`); the log keeps all for audit/backtest.
- **Cascade cost on rebuild** — OBs depend on four layers. Mitigation: graph-driven cascade (`04`,
  `15`) recomputes only affected facts.

## 9 · Acceptance criteria

- A bullish OB emits only when a displacement leg produced a `structure.bos(up)`; `formed_at` = the
  origin candle, `confirmed_at` = the BOS confirmation bar (no look-ahead).
- `mitigation` emits on first re-entry into the zone; OB projects `live` before, `mitigated` after,
  as-of-T.
- `invalidation` on a CHoCH against the OB projects it `invalidated`.
- All `derived_from` edges (BOS, FVG, swings) resolve; rebuilding a lower layer cascades correctly.
