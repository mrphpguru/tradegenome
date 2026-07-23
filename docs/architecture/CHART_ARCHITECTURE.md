# Chart Architecture (Sprint 8)

> Phase 3 of the Market Chart Foundation. Defines the chart's layers and the **extension seam every
> future visual engine plugs into**. Library choice and rationale live in `CHART_LIBRARY_DECISION.md`
> (Lightweight Charts, Apache-2.0). The chart is the visual canvas for Price Structure, Liquidity,
> Option Structure, Trade Replay, Journal and AI Explanations — **none of which are built yet**. This
> sprint ships the candle foundation and the empty overlay pipeline they will each register into.

## 1 · The layers

```
MarketChart (Livewire)            app/Livewire/Market/Detail/MarketChart.php
   │  decides symbol + timeframe; owns nothing visual
   ▼
ChartReadModel                    app/Domain/MarketData/Chart/Query/ChartReadModel.php
   │  1. resolve the shared MarketContext (instrument · session · expiry · capture)
   │  2. fetch candles via MarketDataProvider (the seam) for the timeframe window
   │  3. ask the Overlay Registry for overlay layers
   ▼
ChartOverlayRegistry              app/Domain/MarketData/Chart/Overlays/ChartOverlayRegistry.php
   │  ordered list of providers — EMPTY in Sprint 8
   ▼
ChartOverlayProvider[]            app/Domain/MarketData/Chart/Contracts/ChartOverlayProvider.php
   │  each reads its own engine, scoped to the context + visible window,
   │  and returns drawing primitives (never touches the chart or the candles)
   ▼
MarketContext                     app/Domain/MarketData/Context/MarketContext.php
      the one instrument / expiry / capture the whole page shares (see MARKET_CONTEXT.md)
```

The base candles and the overlays travel to the browser in **one payload** (`ChartRead`), where the
JS (`resources/js/market-detail-chart.js`, an Alpine factory over Lightweight Charts) draws candles +
volume and iterates the overlay layers. In Sprint 8 the overlay array is always `[]`.

## 2 · Why MarketContext is the base, not a parameter

The chart resolves the **same** `MarketContext` every other card on the page uses. That is what makes
overlays line up with the rest of the surface: when the Option Walls overlay lands, it reads
`$ctx->captureId` — the identical capture the Option Structure card read — so the wall drawn on the
chart is the wall in the card. Candles come from the `MarketDataProvider` seam (never a broker API
directly); the context anchors *which* instrument/session, the seam supplies the *bars*.

Freshness note: the chart's "as of" label is the **last candle's** timestamp (a price chart's
freshness is its last bar), while the context still anchors the instrument/expiry/capture for overlays.

## 3 · The extension seam (how a future overlay is added)

An overlay is **one class** implementing `ChartOverlayProvider`:

```php
interface ChartOverlayProvider {
    public function key(): string;          // 'price-structure' — layer id + toggle key
    public function title(): string;        // 'Price Structure'
    public function defaultVisible(): bool;
    public function collect(MarketContext $context, ChartWindow $window): OverlaySet;
}
```

It reads its own engine (Price Structure, Liquidity, Option Structure, …) **scoped to the shared
context and the visible window**, and returns an `OverlaySet` built from four drawing primitives.
Then you register it in one place:

```php
// DomainServiceProvider — the ONLY wiring change an overlay needs
new ChartOverlayRegistry([
    $app->make(PriceStructureOverlayProvider::class),   // ← add this line
]);
```

Nothing else changes: `ChartReadModel` already calls the registry, `ChartRead` already carries the
`overlays` array, the payload already ships it, and the JS `renderOverlays()` loop already iterates
it. That is the whole contract.

### The primitive vocabulary

Four primitives cover every named overlay (`app/Domain/MarketData/Chart/Overlays/Primitives/`):

| Primitive | Shape | Lightweight Charts call | Serves |
|---|---|---|---|
| `OverlayLine` | horizontal price line | `series.createPriceLine()` | Option walls, max pain, liquidity barriers, risk SL/TP |
| `OverlayMarker` | point at a bar | `series.setMarkers()` | Trade entry/exit, journal notes, replay steps, AI annotations |
| `OverlayZone` | price band (± time bounds) | v4 pane primitive (box) | Liquidity zones, FVG, order blocks, value areas |
| `OverlaySegment` | two-point line | v4 pane primitive (line) | BOS / CHoCH breaks, swing connectors, trendlines |

A provider returns an `OverlaySet { key, title, visible, lines[], markers[], zones[], segments[] }`.
The registry drops empty sets, so the client only receives layers with something to draw.

### The eight future overlays → primitives

| Overlay | Reads | Primarily emits |
|---|---|---|
| Price Structure | structure_facts (BOS/CHoCH/FVG/OB) | segments + zones |
| Liquidity | LiquidityEngine barriers/zones | lines + zones |
| Option Walls | Option Structure (call/put wall, max pain) @ `$ctx->captureId` | lines |
| Trade Markers | user executions | markers |
| Replay | timeline of a trade | markers (+ data up to T) |
| Journal | journal entries | markers |
| Risk | plan SL/TP levels | lines |
| AI annotations | AI explanation layer | markers |

None are implemented in Sprint 8 — this table is the build map for Sprint 9+.

## 4 · Data flow

- **First paint** — `MarketChart::render()` embeds `ChartRead::toArray()` into the Alpine
  `x-data`; the JS draws candles + volume and fits the view. The canvas is `wire:ignore`, so Livewire
  never touches it after mount.
- **Timeframe switch** — `setTimeframe()` re-reads and dispatches `chart-reload` with the full new
  `ChartRead`; the JS `setData`s and re-fits.
- **Live** — `wire:poll.15s="tick"` dispatches `chart-tick` with only the **tail** (last few bars +
  overlays); the JS `series.update()`s them, so the user's zoom/scroll is preserved. Overlays refresh
  with the tail. (Only the header and this chart poll; the other cards are static per load.)

## 5 · Files

```
app/Domain/MarketData/Chart/
  Query/ChartReadModel.php              resolve context → candles → overlays → ChartRead
  DTOs/ChartRead.php                    the payload (bars, volume, overlays, tail())
  DTOs/ChartWindow.php                  instrument + timeframe + [from,to] handed to overlays
  Contracts/ChartOverlayProvider.php    the extension interface
  Overlays/ChartOverlayRegistry.php     ordered providers (EMPTY in v1)
  Overlays/OverlaySet.php               one overlay's contribution
  Overlays/Primitives/{OverlayLine,OverlayMarker,OverlayZone,OverlaySegment}.php
app/Livewire/Market/Detail/MarketChart.php
resources/views/livewire/market/detail/market-chart.blade.php
resources/js/market-detail-chart.js
```

## 6 · Rules for future development

1. **An overlay never touches the chart JS or the candle series.** It emits primitives from
   `collect()`. If a primitive kind is missing, add it to the vocabulary (+ its JS draw branch) once,
   for all overlays — don't special-case a layer in the renderer.
2. **Overlays scope to `MarketContext` + `ChartWindow`.** Read `$ctx->instrument`/`$ctx->captureId`
   for identity and `$window` for the visible range; never run an independent capture/expiry query
   (same rule as `MARKET_CONTEXT.md`).
3. **Register in the registry, nowhere else.** Adding a provider to the registry list is the entire
   wiring surface.
4. **Candles come only from `MarketDataProvider`.** No broker API in the chart path.
5. **No fabricated bars.** Empty warehouse → honest "Collecting price data…", never invented candles.

## 7 · Known limitations (Sprint 8, deliberate)

- **No overlays** — registry is empty by design; the eight layers are Sprint 9+.
- **Poll payload** — the live poll re-renders the component, so the base `ChartRead` is re-embedded
  each cycle even though the JS only consumes the dispatched tail. Acceptable for the foundation;
  optimise later by splitting the initial-embed from the poll (e.g. embed once, poll dispatches tail
  only) if payload size warrants it.
- **Timezone** — bar times are UTC epoch seconds (matching the existing Price Terminal / Liquidity
  chart convention); intraday axis renders in the viewer's locale. An IST-pinned axis is a later
  refinement, applied uniformly across all charts.
- **No drawing tools / indicators / replay** — out of scope; replay arrives as an overlay provider.
