# 12 · Layer 4 · Imbalance Engine

## 1 · Purpose

Detect **price inefficiencies** — Fair Value Gaps (FVG), inverse FVGs, gaps and balanced ranges —
the zones price tends to return to. These are the entry-refinement facts that make order-flow setups
precise.

## 2 · Why this exists

"Price left an imbalance and came back to fill it" is a core entry idea across SMC/ICT and price
action. Detecting imbalances once, deterministically, gives Playbooks exact zones (not eyeballed
rectangles) and lets fills be tracked as immutable lifecycle facts.

## 3 · What belongs here

Fact types (`imbalance.*`):

- `imbalance.fvg` — a three-bar inefficiency: bullish when `bar[i-1].high < bar[i+1].low` (a gap the
  middle bar's expansion left); bearish mirror. `price_ref` = zone `{top, bottom}`; `direction` set.
- `imbalance.fill` — lifecycle fact: price traded back through an FVG's zone (partial/full per
  attribute). Marks the FVG mitigated via projection (`05`), never a mutable flag.
- `imbalance.inverse_fvg` — an FVG that was filled and then **holds as opposing** support/resistance;
  derived from an FVG fact + its fill + a rejection.
- `imbalance.gap` — a session/candle gap (open away from prior close).
- `imbalance.balanced_range` — a zone of overlapping candles with no net imbalance (equilibrium),
  the complement of an FVG.

Parameters (versioned): min gap size (ticks/ATR), fill definition (touch vs 50% vs full),
balanced-range window.

## 4 · What explicitly does NOT belong here

- Order blocks / breakers (Layer 5) — an FVG is geometry, not order-flow origin.
- Swing/structure/liquidity (Layers 1–3).
- "This FVG is the entry" — that is a Playbook decision (`32`).

## 5 · MVP implementation

- `imbalance.fvg` (bullish/bearish) + `imbalance.fill` lifecycle. These two carry ~90% of the entry-
  refinement value.
- Inverse FVG, gap, balanced range = Phase 2 (each additive, referencing FVG facts).

## 6 · Future evolution

- **Phase 2:** inverse FVG, gaps, balanced ranges; partial-fill gradations.
- **Future:** volume-imbalance and multi-timeframe imbalance nesting — additive attributes/edges.

## 7 · Dependencies

Candles + (optionally) `10` Structure for directional context · `03`/`05`/`06`/`07`. Feeds order-flow
qualification (`13`) and entry zones in Playbooks (`32`).

## 8 · Risks

- **Noise on low timeframes** — tiny FVGs everywhere. Mitigation: min-size (ATR-relative), versioned;
  consumers filter by size attribute.
- **Fill ambiguity** (touch vs 50% vs full). Mitigation: one documented default (MVP = full-fill for
  mitigation; touch recorded as attribute), versioned.
- **Overlap with order blocks** — an FVG often coincides with an OB. Mitigation: keep them distinct
  fact types; Playbooks compose them (confluence), the engine does not merge them.

## 9 · Acceptance criteria

- A bullish FVG emits iff `bar[i-1].high < bar[i+1].low` and gap ≥ min size; `formed_at` = middle bar,
  `confirmed_at` = bar `i+1` close (no look-ahead).
- `imbalance.fill` emits on the first bar that satisfies the fill rule; FVG state projects to
  `mitigated` as-of that bar and `live` before it.
- Sub-min-size gaps emit nothing.
- Graph edges to constituent bars/structure resolve.
