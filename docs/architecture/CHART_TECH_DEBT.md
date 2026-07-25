# Chart Platform — Technical Debt

> Scoped list for the Chart Platform baseline (Sprint 9 + Lightweight Charts v5). Deliberately short:
> only items consciously deferred out of the baseline. The chart engine is now **infrastructure** —
> extend it, don't redesign it.

## 1 · Option Walls legend toggle
The overlay legend chip (`resources/js/market-detail-chart.js` → `toggleLayer`) does not hide/show its
layer on click during the v5 smoke — the chip's visual state and the drawn price lines don't respond.
`removePriceLine` itself works (proven by the timeframe switch correctly swapping overlays), so this is
an interaction-wiring issue (click handler / z-index over the canvas), not a rendering or migration
defect. Non-gating; deferred from the baseline.

## 2 · Future overlay visibility manager
Per-overlay visibility is currently ad-hoc client state on the single chart component (`this.layers` +
`toggleLayer`). As the Overlay Platform grows (Price Structure, Liquidity, Trade Markers, Journal,
Risk, AI), visibility needs a real manager: persisted per-user layer preferences, a shared toggle
surface, defaults driven by each provider's `defaultVisible`/`capabilities`, and cadence-aware
redraw. Design it once when the second and third overlays land — not per overlay.

---

## Sprint 10 findings

### 3 · Price Structure zone density
`PriceStructureOverlayProvider` emits every FVG/order-block zone in the visible window — ~100+ on the
1h/4h/1d timeframes — which stack into near-solid colour bands. Rendering is correct (verified), but
the *reading* is noisy. A later refinement should thin them: prefer still-open zones, cap count, or
fade by age. Not a rendering bug; a salience decision that belongs with the overlay-visibility work
(item 2) or a per-overlay density control.
