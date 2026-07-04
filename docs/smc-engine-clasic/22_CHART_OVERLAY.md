# 22 · Chart Overlay

## 1 · Purpose

Render structure on a chart by **drawing stored facts** — never by re-detecting in the browser. The
picture the trader sees is the exact structure the strategy traded and the Coach explained.

## 2 · Why this exists

Every other SMC tool redraws structure client-side, so the chart, the backtest and any alert disagree
(and repaint). Drawing from the fact store guarantees the chart == backtest == explanation, and never
repaints.

## 3 · What belongs here

- **Read-only fact rendering** — query facts as-of the visible range (`07`/`30`), draw by `price_ref`
  shape (level → line, zone → box, span → segment) and `direction` (color).
- **State-aware styling** — an OB drawn `live` vs `mitigated` reflects the projection as-of the
  cursor/replay bar (`05`) — moving the replay cursor re-projects state honestly.
- **Provenance on demand** — clicking a fact reveals its Structure-Graph lineage (`04`) and Knowledge
  (`31`).
- **Replay** — scrub time; facts appear exactly at their `confirmed_at` (no look-ahead on the chart).

## 4 · What explicitly does NOT belong here

- Detection or any candle scanning in the client.
- Interpretation logic — labels come from the Lens (`08`); the overlay only renders.
- Drawing tools / user annotations (a separate charting concern).

## 5 · MVP implementation

- Render the MVP fact types (swings, BOS/CHoCH, trend, FVG, OB + mitigation) for one `(symbol,
  timeframe)` over the visible window, state-styled, with `confirmed_at`-gated appearance. Static
  (non-replay) first.

## 6 · Future evolution

- **Phase 2:** replay scrubbing; provenance/Knowledge popovers; multi-timeframe overlay.
- **Future:** multi-engine overlay (option structure + price structure on one chart) via UTQL — a new
  data source, not a new renderer (CTO rule → Future).

## 7 · Dependencies

`03` price_ref shapes · `05` state · `07`/`30` Query · `04`/`31` (popovers). Reuses the schema-driven
SVG approach already shipped for Strategy-Library setup diagrams.

## 8 · Risks

- **Temptation to re-detect client-side** for "responsiveness." Mitigation: hard rule — overlay is a
  pure fact renderer; performance solved by windowed queries + projections (`17`).
- **Visual clutter** at low timeframes. Mitigation: filter by fact scope/size attributes; layer toggles.

## 9 · Acceptance criteria

- No fact appears before its `confirmed_at` at the current replay bar.
- The overlay issues zero candle-structure computation (facts only).
- An OB's drawn state matches its as-of projection at the cursor.
- Chart, backtest and Coach cite identical fact ids for the same moment.
