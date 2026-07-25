# Chart Library Decision (Sprint 8)

> Phase 1 + 2 of the Market Chart Foundation. Evaluates the realistic charting libraries against
> TradeGenome's actual roadmap and records the decision. The chart is not "a chart" — it is the
> canvas Price Structure, Liquidity, Option Walls, Trade Replay, Journal and AI annotations all
> render on, so the decision is judged on **overlay/custom-rendering headroom**, not just how a
> candlestick looks out of the box.

## Decision

**Use TradingView Lightweight Charts (Apache-2.0).** A project dependency since v4, now on
`lightweight-charts@^5.2.0` (migrated 2026-07-24), integrated across three surfaces (MD-4 Price
Terminal, the SMC Structure Validator, and the Market Detail chart) — and, critically, its primitives
API gives us the custom-rendering headroom every planned overlay needs, with no licensing friction.
The alternatives were rejected for concrete reasons below, not by default.

## FROZEN — permanent chart engine (2026-07-24)

Re-validated at the 3-year horizon (the freeze review below) and **frozen as TradeGenome's permanent
chart rendering engine at Lightweight Charts v5** (on v5.2.0 as of 2026-07-24, migration complete).
This is a platform decision, not an implementation convenience: no alternative beats it on the axis
that actually decides a visual-analysis platform — *Apache-2.0 licensing + a custom-primitive API +
native multi-pane + finance-native ergonomics, in a library we already ship*. The engine is not to be
swapped, nor the major version revisited, without a recorded reversal against the Revisit Triggers at
the bottom.

**Two consequences of the freeze:**

1. **v5 adopted — migration DONE (2026-07-24).** v5 makes **panes first-class**
   (`addSeries`/`addCustomSeries` on `IPaneApi`; add / move / resize / remove panes), the exact seam
   our reserved `PaneOverlaySet` concept anticipated (IV pane, OI-by-strike histogram, RSI, cumulative
   delta) — on v4 a hack, on v5 a supported branch, so the pane-overlay prerequisite is now satisfied.
   The migration was a **dedicated refactor with zero new features** — 3 JS files, 11 call sites:
   `addCandlestickSeries`/`addHistogramSeries` → `addSeries(CandlestickSeries|HistogramSeries, …)`,
   `series.setMarkers()` → the `createSeriesMarkers(series, …)` primitive; `series.createPriceLine()`
   (our Option Walls path), price scales, time scale and chart options **unchanged**. No data-model
   change. Verified: Vite resolves all v5 named exports, 23 chart-feeding server tests green, API
   deltas match the official v4→v5 guide, and the **full visual smoke passed on 2026-07-25** across
   all three surfaces (Market Detail, Price Terminal, Structure Validator) — candles, volume,
   IST axis, crosshair, zoom/pan/resize, Option-Wall price lines (`createPriceLine`) and structure
   markers (`createSeriesMarkers`) all render with a clean console. The smoke caught one real
   v5-surfaced defect — the live-poll `upsert` called `series.update()` with out-of-order bars
   ("Cannot update oldest data") every 15s — now fixed in `resources/js/market-detail-chart.js`
   (guard against updating a bar older than the last drawn bar). **Migration DONE and smoke-verified;
   the v5 freeze is FINALIZED.**
2. **The one binding licence condition — attribution.** Apache-2.0 is free and redistributable, but
   the licence additionally requires attribution: either keep the built-in `attributionLogo` (a small
   tradingview.com link on the main pane, **on by default**), **or** add the NOTICE text + a
   tradingview.com link elsewhere on the page. This is a link, not a per-seat cost — accepted as a
   condition of the freeze. Do not strip the logo without providing the alternative link, or we fall
   out of licence compliance.

### Freeze review — the seven criteria at the 3-year horizon

| Criterion | Verdict | Evidence / caveat |
|---|---|---|
| Performance at scale | ✅ | Canvas, built for streaming tape; 10k+ bars smooth. We show a few hundred–~1000 (own windowing: `LOOKBACK_DAYS` + `MAX_BARS`). Canvas-2D not WebGL — irrelevant at our visible-bar counts. |
| Custom overlays | ✅ (partly proven) | `ISeriesPrimitive`/pane-primitive API expresses lines, markers, zones, segments. Lines + markers proven in Sprint 9; **zones/segments still to be exercised** (the one open part of the headroom claim → Sprint 10 Price Structure). |
| Replay | ✅ | No built-in replay UI (that's the heavyweight Charting Library) — but replay for us = truncated `setData` to T + a playhead line, which the library does trivially and our `ChartMode` already models. |
| Multi-chart sync | ✅ | Crosshair + visible-range sync across instances is a documented pattern (`subscribeCrosshairMove`, `subscribeVisibleLogicalRangeChange`). And **v5 panes remove most of the need**: IV/OI/RSI panes share one chart's time axis natively; only multi-*instrument* comparison needs cross-chart sync. |
| Mobile | ✅ | Canvas touch (pinch/scroll) + responsive `autoSize`/ResizeObserver (already used). Per-primitive tap hit-testing we build via `subscribeClick` + the primitive `id`/`meta` seam. |
| Licensing | ✅ | Apache-2.0, self-hosted, redistributable — the decisive axis vs the proprietary/commercial alternatives — subject to the attribution condition above. |
| Architectural limits | ✅ (fit) | It is a *rendering* library, not an analysis suite — correct: our moat is our engines drawn on a canvas we control. No built-in drawing-tools UX (build via primitives if ever needed); canvas-2D ceiling far above our use. |

**Verdict: PASS on all seven.** Freeze confirmed.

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

## Validation (Sprint 9)

The primitives-API bet was **proven** in Sprint 9: the Option Walls overlay renders via
`series.createPriceLine()` end to end (MarketContext → provider → registry → read model → Livewire →
JS), and the marker path (`series.setMarkers()` → v5 `createSeriesMarkers`) alongside it.

**Sprint 10 closed the last gap:** the Price Structure overlay renders `zones` (FVG / order blocks)
and `segments` (BOS / CHoCH) via a v5 **`ISeriesPrimitive`** (`series.attachPrimitive` +
`useMediaCoordinateSpace`), a single reusable renderer that tracks pan/zoom and draws zones beneath
the candles / segments above. Visual smoke on NIFTY (2026-07-25) confirmed both, clean console through
timeframe switches, pan and a live poll. **All four primitives — lines, markers, zones, segments — are
now live with zero library friction.** The headroom claim is fully demonstrated; the KLineCharts
fallback trigger is closed.

## Revisit triggers

The engine is **frozen** — reopening requires a recorded reversal against one of these, not a
preference. Reopen only if: (a) an overlay needs rendering the primitives API genuinely cannot express
(→ evaluate KLineCharts, then custom canvas for that layer); (b) the product pivots from
"our engines drawn on a chart" to a **generic trading terminal** where TradingView's built-in
indicator/drawing/replay suite would outweigh our own engines (→ re-evaluate the proprietary Charting
Library under its licence); (c) the attribution terms change materially (→ re-check licence
compliance); or (d) Lightweight Charts' maintenance stalls. None apply today.
