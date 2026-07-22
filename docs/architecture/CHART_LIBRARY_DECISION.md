# Chart Library Decision (Sprint 8)

> Phase 1 + 2 of the Market Chart Foundation. Evaluates the realistic charting libraries against
> TradeGenome's actual roadmap and records the decision. The chart is not "a chart" — it is the
> canvas Price Structure, Liquidity, Option Walls, Trade Replay, Journal and AI annotations all
> render on, so the decision is judged on **overlay/custom-rendering headroom**, not just how a
> candlestick looks out of the box.

## Decision

**Use TradingView Lightweight Charts (Apache-2.0).** It is already a project dependency
(`lightweight-charts@^4.2.3`), already integrated in two surfaces (MD-4 Price Terminal, the
Liquidity chart modal), and — critically — its v4 primitives API gives us the custom-rendering
headroom every planned overlay needs, with no licensing friction. The alternatives were rejected for
concrete reasons below, not by default.

## What TradeGenome actually needs

1. **Custom rendering on the price/time plane** — our overlays (structure break lines, liquidity
   zones, option walls, FVG boxes, trade markers) are *our* engines' output drawn on the chart. We
   need a library that lets us draw arbitrary primitives anchored to (time, price), not a library
   with its own fixed indicator set.
2. **Large candle history + live streaming** — the warehouse holds ~1.8M m1 bars; a page shows a few
   hundred to ~1000, updated every minute. Needs efficient `setData` + incremental `update`.
3. **Multi-timeframe + replay** — swap the series for a timeframe; render "as of T" for replay.
4. **A license we can ship without approval or attribution friction**, self-hosted, no per-seat cost.
5. **Laravel/Livewire fit** — an npm module we bundle with Vite and drive from Livewire events; no
   iframe, no external runtime.

## Evaluation

Scored against the eleven criteria. ✅ strong · ⚠️ workable with effort · ❌ blocker for us.

| Criterion | Lightweight Charts | TV Charting Library | Apache ECharts | Highcharts Stock | KLineCharts | uPlot / custom D3 |
|---|---|---|---|---|---|---|
| Performance | ✅ canvas, built for tape | ✅ | ⚠️ heavier, SVG/canvas | ✅ | ✅ | ✅ uPlot / ⚠️ D3 |
| Large candle history | ✅ handles 10k+ smoothly | ✅ | ⚠️ needs tuning | ✅ | ✅ | ⚠️ you build windowing |
| Live streaming | ✅ `series.update()` | ✅ | ⚠️ manual setOption | ✅ | ✅ | ⚠️ manual |
| Overlay support | ✅ price lines, markers, **v4 primitives** | ✅ (their model) | ✅ custom series | ✅ | ✅ overlays API | ⚠️ all bespoke |
| Drawing primitives | ✅ via primitives API | ✅ built-in tools | ⚠️ graphic elements | ⚠️ | ✅ built-in | ⚠️ |
| Custom rendering | ✅ `ISeriesPrimitive` / pane views | ⚠️ constrained to their model | ✅ fully custom | ⚠️ | ✅ | ✅ total |
| Multi-timeframe | ✅ trivial `setData` | ✅ | ✅ | ✅ | ✅ | ✅ |
| Replay capability | ✅ data up to T + markers | ✅ built-in replay | ⚠️ DIY | ⚠️ | ⚠️ | ⚠️ DIY |
| Licensing | ✅ **Apache-2.0** | ❌ approval + agreement, not OSS | ✅ Apache-2.0 | ❌ commercial ($$) | ✅ Apache-2.0 | ✅ MIT |
| Laravel integration | ✅ already wired (Vite + Livewire) | ⚠️ heavy bundle, their loader | ✅ npm | ✅ npm | ✅ npm | ✅ npm |
| Maintainability | ✅ TradingView-maintained, already ours | ✅ but black-box | ✅ large community | ✅ | ⚠️ smaller community | ⚠️ we own it all |

## Why the alternatives were rejected

- **TradingView Charting Library** — the heavyweight sibling with built-in indicators, drawing tools
  and replay. Rejected because (a) **licensing**: it is not open source; it requires a signed
  agreement and TradingView approval, and cannot be freely redistributed — friction we don't want on
  the core surface; (b) **it's the wrong shape for us**: our value is *our* engines (Price Structure,
  Liquidity, Option Structure) drawn on the chart, not TradingView's indicator library. We want a
  drawing surface we control, not a black-box analysis suite we'd fight to override. Its built-in
  replay/tools would sit unused while our overlay engine does the real work.
- **Apache ECharts** — genuinely capable and Apache-2.0, with fully custom series. Rejected because
  it is **not finance-first**: we would rebuild candlestick ergonomics, streaming `update`, crosshair
  price/time labels and time-axis session handling that Lightweight Charts gives for free, for a
  larger bundle — and we'd be *switching away from a library already integrated and proven here*. Its
  custom-rendering strength is real but doesn't outweigh reimplementing the finance UX.
- **Highcharts Stock** — excellent finance charting, but **commercially licensed**. A per-developer /
  per-deployment cost is unjustified for a pre-PMF product when an Apache-2.0 option covers our needs.
- **uPlot** — superb performance but line/area-focused; candlesticks and rich overlays are bolted on.
  Too thin for the overlay roadmap.
- **Custom D3 / canvas** — maximum control, maximum cost. We'd own crosshair, axes, streaming,
  windowing and every primitive. Not warranted when a maintained library already gives the plane and
  a primitives API for the custom parts.
- **KLineCharts (MIT, finance-focused)** — the closest real contender: lightweight, candlestick-first,
  built-in overlay/annotation API. Rejected only on the margin: Lightweight Charts is **already
  integrated, more widely maintained, and its primitives API covers our overlay needs**, so switching
  buys little. **KLineCharts is recorded as the fallback** if Lightweight Charts' primitives API ever
  proves insufficient for a specific overlay.

## The headroom that clinches it

Our overlays reduce to four drawing primitives — horizontal lines, markers, zones (boxes), and
two-point segments (see `CHART_ARCHITECTURE.md`). Lightweight Charts covers them:

- **Lines** → `series.createPriceLine()` (built-in).
- **Markers** → `series.setMarkers()` (built-in) — trade entries/exits, journal, AI, replay steps.
- **Zones / segments** → the **v4 `ISeriesPrimitive` / pane-primitive API**, which lets us draw
  arbitrary shapes anchored to the time/price scales (FVG boxes, liquidity bands, BOS/CHoCH lines).

That means every named future overlay is expressible without leaving the library — the decisive
factor, and why this is an architecture decision rather than a cosmetic one.

## Revisit triggers

Reopen this decision only if: (a) an overlay needs rendering the primitives API genuinely cannot
express (→ evaluate KLineCharts, then custom canvas for that layer); (b) we need a full built-in
drawing-tool UX for users (→ re-evaluate the Charting Library under its license); or (c) Lightweight
Charts' maintenance stalls. None apply today.
